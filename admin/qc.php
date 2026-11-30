<?php
require_once __DIR__ . '/includes/bootstrap.php';

$can_manage_qc = in_array($admin_role, ['Admin', 'Jr. Admin'], true);
$action_message = '';
$action_error = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['submit_qc_review'])) {
    $lead_id = filter_input(INPUT_POST, 'lead_id', FILTER_VALIDATE_INT) ?: 0;
    $qa_status = (string)($_POST['qa_status'] ?? '');
    $comments = trim((string)($_POST['comments'] ?? ''));
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!$can_manage_qc) {
        $action_message = 'Your account has read-only access to QC reviews.';
        $action_error = true;
    } elseif (
        !hash_equals($admin_csrf_token, $submitted_token)
        || $lead_id <= 0
        || !in_array($qa_status, ['reviewed', 'correction_needed'], true)
    ) {
        $action_message = 'The QC review request was invalid. Refresh and try again.';
        $action_error = true;
    } else {
        $review_stmt = $conn->prepare(
            "UPDATE leads SET qa_comments = ?, qa_status = ?, qa_reviewed_at = NOW()
             WHERE id = ? AND (
                 (recordings_json IS NOT NULL AND recordings_json NOT IN ('', '[]'))
                 OR (qa_recording_path IS NOT NULL AND qa_recording_path <> '')
             )"
        );
        if (!$review_stmt) {
            error_log('[Admin QC] Review prepare failed: ' . $conn->error);
            $action_message = 'The QC review could not be saved.';
            $action_error = true;
        } else {
            $review_stmt->bind_param('ssi', $comments, $qa_status, $lead_id);
            if (!$review_stmt->execute()) {
                error_log('[Admin QC] Review update failed: ' . $review_stmt->error);
                $action_message = 'The QC review could not be saved.';
                $action_error = true;
            } else {
                $action_message = 'QC review saved.';
            }
            $review_stmt->close();
        }
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['assign_qc'])) {
    $lead_id = filter_input(INPUT_POST, 'lead_id', FILTER_VALIDATE_INT) ?: 0;
    $verifier_id = filter_input(INPUT_POST, 'verifier_id', FILTER_VALIDATE_INT) ?: 0;
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!$can_manage_qc) {
        $action_message = 'Your account has read-only access to QC assignments.';
        $action_error = true;
    } elseif (!hash_equals($admin_csrf_token, $submitted_token) || $lead_id <= 0 || $verifier_id <= 0) {
        $action_message = 'The QC assignment request was invalid. Refresh and try again.';
        $action_error = true;
    } else {
        $verifier_stmt = $conn->prepare("SELECT username FROM users WHERE id = ? AND role = 'Verifier' LIMIT 1");
        $verifier = null;
        if ($verifier_stmt) {
            $verifier_stmt->bind_param('i', $verifier_id);
            if ($verifier_stmt->execute()) $verifier = $verifier_stmt->get_result()->fetch_assoc();
            else error_log('[Admin QC] Verifier lookup failed: ' . $verifier_stmt->error);
            $verifier_stmt->close();
        } else {
            error_log('[Admin QC] Verifier lookup prepare failed: ' . $conn->error);
        }

        if (!$verifier) {
            $action_message = 'Choose a verifier for the QC review.';
            $action_error = true;
        } else {
            $assign_stmt = $conn->prepare(
                "UPDATE leads SET qa_verifier_id = ?, qa_status = 'pending_qc',
                        qa_comments = NULL, qa_reviewed_at = NULL
                WHERE id = ? AND (
                    (recordings_json IS NOT NULL AND recordings_json NOT IN ('', '[]'))
                    OR (qa_recording_path IS NOT NULL AND qa_recording_path <> '')
                )"
            );
            if (!$assign_stmt) {
                error_log('[Admin QC] Assignment prepare failed: ' . $conn->error);
                $action_message = 'The QC assignment could not be saved.';
                $action_error = true;
            } else {
                $assign_stmt->bind_param('ii', $verifier_id, $lead_id);
                $executed = $assign_stmt->execute();
                $updated = $executed && $assign_stmt->affected_rows > 0;
                if ($executed && !$updated) {
                    $confirm_stmt = $conn->prepare(
                        "SELECT id FROM leads
                         WHERE id = ? AND qa_verifier_id = ? AND qa_status = 'pending_qc'
                           AND ((recordings_json IS NOT NULL AND recordings_json NOT IN ('', '[]'))
                                OR (qa_recording_path IS NOT NULL AND qa_recording_path <> ''))
                         LIMIT 1"
                    );
                    if ($confirm_stmt) {
                        $confirm_stmt->bind_param('ii', $lead_id, $verifier_id);
                        $updated = $confirm_stmt->execute() && (bool)$confirm_stmt->get_result()->fetch_assoc();
                        $confirm_stmt->close();
                    }
                }
                if (!$updated) error_log('[Admin QC] Assignment update failed or lead was no longer posted: ' . $assign_stmt->error);
                $assign_stmt->close();
                if ($updated) {
                    try {
                        if (function_exists('notify')) notify($verifier_id, 'A qualified lead has been assigned for QC review.', 'verifier/qc.php', $conn);
                    } catch (Throwable $notification_error) {
                        error_log('[Admin QC] Assignment notification failed: ' . $notification_error->getMessage());
                    }
                    $action_message = 'QC review assigned to ' . $verifier['username'] . '.';
                } else {
                    $action_message = 'This lead is no longer available for QC assignment.';
                    $action_error = true;
                }
            }
        }
    }
}

$active_verifiers = [];
$verifier_result = $conn->query("SELECT id, username FROM users WHERE role = 'Verifier' ORDER BY username");
if ($verifier_result) {
    while ($verifier = $verifier_result->fetch_assoc()) $active_verifiers[] = $verifier;
} else {
    error_log('[Admin QC] Active verifier list failed: ' . $conn->error);
}

$leads = [];
$page_error = '';
$query = "SELECT l.id, l.customer_name, l.first_name, l.last_name, l.vertical,
                 l.phone, l.status AS lead_status, l.qa_verifier_id, l.qa_status, l.qa_comments,
                 l.qa_reviewed_at, l.verifier_application_text, l.recordings_json, l.qa_recording_path,
                 l.call_transcription, l.updated_at,
                 l.verifier_name, v.username AS verifier_username,
                 qc.username AS qc_username
          FROM leads l
          LEFT JOIN users v ON v.id = l.verifier_id
          LEFT JOIN users qc ON qc.id = l.qa_verifier_id
          WHERE (l.recordings_json IS NOT NULL AND l.recordings_json NOT IN ('', '[]'))
             OR (l.qa_recording_path IS NOT NULL AND l.qa_recording_path <> '')
          ";
$query .= " ORDER BY CASE WHEN l.qa_status = 'pending_qc' THEN 0 ELSE 1 END, l.updated_at DESC";

$stmt = $conn->prepare($query);
if (!$stmt) {
    error_log('[Admin QC] Query prepare failed: ' . $conn->error);
    $page_error = 'QC records could not be loaded.';
} else {
    if (!$stmt->execute()) {
        error_log('[Admin QC] Query failed: ' . $stmt->error);
        $page_error = 'QC records could not be loaded.';
    } else {
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) $leads[] = decrypt_fields($row);
    }
    $stmt->close();
}

$page_title = 'QC Review';
require __DIR__ . '/includes/header.php';
?>
<header class="page-heading">
    <div>
        <h1>Quality control</h1>
        <p>Track QC assignments and review outcomes for qualified leads.</p>
    </div>
    <div class="heading-count"><?= count($leads) ?> records</div>
</header>
<?php if ($action_message !== ''): ?><div class="notice <?= $action_error ? 'error' : '' ?>" role="status"><?= admin_h($action_message) ?></div><?php endif; ?>
<?php if ($page_error !== ''): ?><div class="notice error" role="alert"><?= admin_h($page_error) ?></div><?php endif; ?>
<div class="table-wrap">
    <table class="datatable" data-empty-message="No leads with uploaded recordings were found.">
        <thead><tr>
            <th>Name</th><th>Vertical</th><th>Phone Number</th><th>Receptionist</th>
            <th>QC reviewer</th><th>Status</th><th>Reviewed at</th><th>Assignment</th><th>Review / Perform QC</th>
        </tr></thead>
        <tbody>
            <?php foreach ($leads as $lead):
                $qa_status = (string)($lead['qa_status'] ?? 'unassigned');
                $report = trim((string)($lead['verifier_application_text'] ?? ''));
                $notes = trim((string)($lead['qa_comments'] ?? ''));
                $report = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", html_entity_decode($report, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
                $report = trim(str_ireplace(['[PASS]', '[FAIL]'], '', $report));
                $verifier = trim((string)($lead['verifier_name'] ?? '')) ?: (string)($lead['verifier_username'] ?? '');
                $recordings = json_decode((string)($lead['recordings_json'] ?? '[]'), true);
                if (!is_array($recordings) && trim((string)($lead['recordings_json'] ?? '')) !== '') {
                    $recordings = [(string)$lead['recordings_json']];
                }
                $recordings = is_array($recordings) ? $recordings : [];
                $recordings = array_values(array_filter(array_map(static function ($recording): string {
                    if (is_string($recording)) return trim($recording);
                    if (is_array($recording)) return trim((string)($recording['path'] ?? $recording['url'] ?? ''));
                    return '';
                }, $recordings)));
                $qa_recording = trim((string)($lead['qa_recording_path'] ?? ''));
                if (!$recordings && $qa_recording !== '') $recordings[] = $qa_recording;
                $modal_id = 'qc-modal-' . (int)$lead['id'];
            ?>
                <tr>
                    <td><strong><?= admin_h(admin_lead_name($lead)) ?></strong></td>
                    <td><?= admin_h($lead['vertical'] ?? '—') ?></td>
                    <td><span class="click-to-call" data-phone="<?= admin_h($lead['phone'] ?? '') ?>" style="cursor: pointer;" title="Double-click to call"><?= admin_h($lead['phone'] ?? '—') ?></span></td>
                    <td><?= admin_h($verifier ?: '—') ?></td>
                    <td><?= admin_h($lead['qc_username'] ?? '—') ?></td>
                    <td><span class="badge <?= $qa_status === 'pending_qc' ? 'badge-amber' : ($qa_status === 'reviewed' ? 'badge-green' : 'badge-neutral') ?>"><?= admin_h($qa_status) ?></span></td>
                    <td><?= !empty($lead['qa_reviewed_at']) ? admin_h(date('M j, Y g:i A', strtotime($lead['qa_reviewed_at']))) : '—' ?></td>
                    <td>
                        <?php if ($can_manage_qc): ?>
                            <form method="post" class="assign-form">
                                <input type="hidden" name="csrf_token" value="<?= admin_h($admin_csrf_token) ?>">
                                <input type="hidden" name="lead_id" value="<?= (int)$lead['id'] ?>">
                                <select name="verifier_id" required aria-label="Assign QC reviewer">
                                    <option value="">Choose reviewer</option>
                                    <?php foreach ($active_verifiers as $verifier): ?><option value="<?= (int)$verifier['id'] ?>" <?= (int)($lead['qa_verifier_id'] ?? 0) === (int)$verifier['id'] ? 'selected' : '' ?>><?= admin_h($verifier['username']) ?></option><?php endforeach; ?>
                                </select>
                                <button class="primary-button" type="submit" name="assign_qc" value="1" <?= !$active_verifiers ? 'disabled' : '' ?>>Assign</button>
                            </form>
                        <?php else: ?>Read only<?php endif; ?>
                    </td>
                    <td>
                        <button class="secondary-button" type="button" data-open-modal="<?= admin_h($modal_id) ?>">Review / Perform QC</button>
                        <div class="admin-modal-backdrop" id="<?= admin_h($modal_id) ?>" role="dialog" aria-modal="true" aria-labelledby="<?= admin_h($modal_id) ?>-title">
                            <section class="admin-modal">
                                <div class="admin-modal-head">
                                    <h2 id="<?= admin_h($modal_id) ?>-title">QC review: <?= admin_h(admin_lead_name($lead)) ?></h2>
                                    <button class="admin-modal-close" type="button" aria-label="Close">&times;</button>
                                </div>
                                <div class="admin-modal-body">
                                    <h3>Call recordings</h3>
                                    <?php if ($recordings): foreach ($recordings as $recording):
                                        $recording_path = trim($recording);
                                        if (!preg_match('#^https?://#i', $recording_path)) {
                                            $recording_path = ltrim($recording_path, '/');
                                            $recording_path = strpos($recording_path, 'uploads/') === 0 ? '../' . $recording_path : '/' . $recording_path;
                                        }
                                    ?>
                                        <audio controls preload="metadata" src="<?= admin_h($recording_path) ?>" style="width:100%;margin-bottom:8px;"></audio>
                                    <?php endforeach; else: ?>
                                        <p>No call recordings are available.</p>
                                    <?php endif; ?>
                                    <h3>Call transcription</h3>
                                    <pre class="admin-report-text"><?= admin_h($lead['call_transcription'] ?? 'No transcription is available.') ?></pre>
                                    <h3>Verifier report</h3>
                                    <pre class="admin-report-text"><?= admin_h($report !== '' ? $report : 'No verifier report is available.') ?></pre>
                                    <?php if ($notes !== ''): ?>
                                        <h3>Previous QC comments</h3>
                                        <pre class="admin-report-text"><?= admin_h($notes) ?></pre>
                                    <?php endif; ?>
                                    <?php if ($can_manage_qc): ?>
                                        <form method="post" class="filter-form" style="margin-top:16px;">
                                            <input type="hidden" name="csrf_token" value="<?= admin_h($admin_csrf_token) ?>">
                                            <input type="hidden" name="lead_id" value="<?= (int)$lead['id'] ?>">
                                            <label class="field-label" for="qc-comments-<?= (int)$lead['id'] ?>">QC comments</label>
                                            <textarea id="qc-comments-<?= (int)$lead['id'] ?>" name="comments" rows="4" style="min-width:100%;"><?= admin_h($notes) ?></textarea>
                                            <label class="field-label" for="qc-result-<?= (int)$lead['id'] ?>">Review result</label>
                                            <select id="qc-result-<?= (int)$lead['id'] ?>" name="qa_status">
                                                <option value="reviewed">Reviewed</option>
                                                <option value="correction_needed">Correction needed</option>
                                            </select>
                                            <button class="primary-button" type="submit" name="submit_qc_review" value="1">Save QC review</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </section>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<script>
    document.querySelectorAll('[data-open-modal]').forEach((button) => {
        button.addEventListener('click', () => document.getElementById(button.dataset.openModal)?.classList.add('open'));
    });
    document.querySelectorAll('.admin-modal-close').forEach((button) => {
        button.addEventListener('click', () => button.closest('.admin-modal-backdrop').classList.remove('open'));
    });
    document.querySelectorAll('.admin-modal-backdrop').forEach((modal) => {
        modal.addEventListener('click', (event) => {
            if (event.target === modal) modal.classList.remove('open');
        });
    });
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
