<?php
require_once __DIR__ . '/includes/bootstrap.php';

$leads = [];
$page_error = '';
$stmt = $conn->prepare(
    "SELECT l.id, l.customer_name, l.first_name, l.last_name, l.phone, l.email,
            l.vertical, l.application_text, l.verifier_application_text,
            l.recordings_json, l.qa_recording_path, l.call_transcription,
            l.verifier_name, l.updated_at,
            v.username AS verifier_username
     FROM leads l
     LEFT JOIN users v ON v.id = l.verifier_id
     WHERE l.status IN ('NU', 'U', 'DOC', 'Approved', 'Paid')
       AND (l.selected_client_id IS NOT NULL OR COALESCE(l.client_name, '') <> '')
     ORDER BY l.updated_at DESC"
);
if (!$stmt) {
    error_log('[Admin posted leads] Query prepare failed: ' . $conn->error);
    $page_error = 'Posted leads could not be loaded.';
} elseif (!$stmt->execute()) {
    error_log('[Admin posted leads] Query failed: ' . $stmt->error);
    $page_error = 'Posted leads could not be loaded.';
    $stmt->close();
} else {
    $result = $stmt->get_result();
    while ($lead = $result->fetch_assoc()) {
        $leads[] = decrypt_fields($lead);
    }
    $stmt->close();
}

$failed_questions = static function ($value): string {
    $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $value = preg_replace('/<\s*\/?\s*(?:br|p|div|li|tr)\b[^>]*>/i', "\n", $value);
    $value = trim(strip_tags((string)$value));
    preg_match_all('/\[FAIL\][^\r\n]*/i', $value, $matches);
    $failed = [];
    foreach ($matches[0] as $line) {
        if (preg_match('/^\[FAIL\]\s*(.*?)\s*:-.*?\(\s*Typed:\s*([^)]+)\s*\)/i', trim($line), $typed_match)) {
            $failed[] = '[FAIL] ' . trim($typed_match[1]) . ' :- ' . trim($typed_match[2]) . ' (Criteria failed)';
        } elseif (preg_match('/^\[FAIL\]\s*(.*?)(?:\s*:-.*)?$/i', trim($line), $question_match)) {
            $failed[] = '[FAIL] ' . trim($question_match[1]) . ' (Criteria failed)';
        }
    }
    return implode("\n", $failed);
};
$recording_web_path = static function ($path): string {
    $path = trim((string)$path);
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    $path = ltrim($path, '/');
    if (strpos($path, 'workspace/') === 0) return '/' . $path;
    if (strpos($path, 'uploads/') === 0) return '../' . $path;
    return '/' . $path;
};

$page_title = 'Posted Leads';
require __DIR__ . '/includes/header.php';
?>
<header class="page-heading">
    <div>
        <h1>Posted leads</h1>
        <p>Qualified leads ready for attorney review.</p>
    </div>
    <div class="heading-count"><?= count($leads) ?> leads</div>
</header>
<?php if ($page_error !== ''): ?><div class="notice error" role="alert"><?= admin_h($page_error) ?></div><?php endif; ?>
<div class="table-wrap">
    <table class="datatable" data-empty-message="No posted leads with a client were found.">
        <thead><tr>
            <th>Name</th><th>Vertical</th><th>Phone Number</th><th>Email</th>
            <th>Timestamp</th><th>Verifier</th><th>Application</th>
        </tr></thead>
        <tbody>
            <?php foreach ($leads as $lead):
                    $application_source = trim((string)($lead['verifier_application_text'] ?? ''));
                    if ($application_source === '') $application_source = (string)($lead['application_text'] ?? '');
                    $failed_application = $failed_questions($application_source);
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
                    $verifier_name = trim((string)($lead['verifier_name'] ?? ''))
                        ?: (string)($lead['verifier_username'] ?? '');
                $modal_id = 'posted-lead-modal-' . (int)$lead['id'];
            ?>
                <tr>
                    <td><strong><?= admin_h(admin_lead_name($lead)) ?></strong></td>
                    <td><?= admin_h($lead['vertical'] ?? '—') ?></td>
                    <td><span class="click-to-call" data-phone="<?= admin_h($lead['phone'] ?? '') ?>" style="cursor: pointer;" title="Double-click to call"><?= admin_h($lead['phone'] ?? '—') ?></span></td>
                    <td><?= admin_h($lead['email'] ?? '—') ?></td>
                    <td><?= !empty($lead['updated_at']) ? admin_h(date('M j, Y g:i A', strtotime($lead['updated_at']))) : '—' ?></td>
                    <td><?= admin_h($verifier_name !== '' ? $verifier_name : '—') ?></td>
                    <td>
                        <pre class="posted-failed-summary"><?= admin_h($failed_application !== '' ? $failed_application : 'No failed questions are recorded.') ?></pre>
                        <button class="secondary-button" type="button" data-open-modal="<?= admin_h($modal_id) ?>">Listen / view details</button>
                <div class="admin-modal-backdrop" id="<?= admin_h($modal_id) ?>" role="dialog" aria-modal="true" aria-labelledby="<?= admin_h($modal_id) ?>-title">
                    <section class="admin-modal">
                        <div class="admin-modal-head">
                            <h2 id="<?= admin_h($modal_id) ?>-title"><?= admin_h(admin_lead_name($lead)) ?> — Application &amp; Verifier Report</h2>
                            <button class="admin-modal-close" type="button" aria-label="Close">&times;</button>
                        </div>
                        <div class="admin-modal-body">
                            <h3>Failed application questions</h3>
                            <pre class="admin-report-text"><?= admin_h($failed_application !== '' ? $failed_application : 'No failed questions are recorded.') ?></pre>
                            <h3>Call recordings</h3>
                            <div class="admin-modal-audio">
                                <?php if ($recordings): foreach ($recordings as $recording): ?>
                                    <audio controls preload="metadata" src="<?= admin_h($recording_web_path($recording)) ?>"></audio>
                                <?php endforeach; else: ?>
                                    <p>No call recordings are available.</p>
                                <?php endif; ?>
                            </div>
                            <h3>Call transcription</h3>
                            <pre class="admin-report-text"><?= admin_h(trim((string)($lead['call_transcription'] ?? '')) ?: 'No call transcription is available.') ?></pre>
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
