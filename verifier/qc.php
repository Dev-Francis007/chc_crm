<?php
require_once '../config/db.php';
require_once '../config/security.php';
protect('Verifier');

$verifier_id = (int)$_SESSION['user_id'];
foreach (
    [
        'qa_comments' => 'TEXT NULL',
        'qa_reviewed_at' => 'DATETIME NULL',
        'qa_verifier_id' => 'INT NULL',
        'qa_status' => 'VARCHAR(50) NULL',
        'recordings_json' => 'LONGTEXT NULL',
        'call_transcription' => 'TEXT NULL',
        'qa_recording_uploaded_at' => 'DATETIME NULL'
    ] as $column_name => $column_type
) {
    $column = mysqli_query($conn, "SHOW COLUMNS FROM leads LIKE '" . $column_name . "'");
    if ($column && mysqli_num_rows($column) === 0) {
        if (!mysqli_query($conn, "ALTER TABLE leads ADD COLUMN " . $column_name . ' ' . $column_type)) {
            error_log('[QC] Unable to add leads.' . $column_name . ': ' . mysqli_error($conn));
        }
    } elseif (!$column) {
        error_log('[QC] Unable to check leads.' . $column_name . ': ' . mysqli_error($conn));
    }
}

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_qc'])) {
    $lead_id = (int)($_POST['lead_id'] ?? 0);
    $comments = trim($_POST['comments'] ?? '');
    $stmt = $conn->prepare("UPDATE leads SET qa_status = 'reviewed', qa_comments = ?, qa_reviewed_at = NOW() WHERE id = ? AND qa_verifier_id = ?");
    if (!$stmt) {
        error_log('[QC] Review update prepare failed: ' . $conn->error);
        $message = 'Unable to submit the QC review.';
    } else {
        $stmt->bind_param('sii', $comments, $lead_id, $verifier_id);
        if (!$stmt->execute()) {
            error_log('[QC] Review update failed: ' . $stmt->error);
            $message = 'Unable to submit the QC review.';
        } else {
            $message = $stmt->affected_rows === 1 ? 'QC review submitted.' : 'This lead is no longer assigned to you.';
        }
        $stmt->close();
    }
}

$stmt = $conn->prepare("SELECT id, customer_name, first_name, last_name, vertical, status, qa_status, qa_comments, recordings_json, call_transcription, verifier_application_text
                        FROM leads WHERE qa_verifier_id = ?
                        ORDER BY CASE WHEN qa_status = 'pending_qc' THEN 0 ELSE 1 END, qa_recording_uploaded_at DESC");
$leads = [];
if (!$stmt) {
    error_log('[QC] Lead lookup prepare failed: ' . $conn->error);
    $message = $message !== '' ? $message : 'Unable to load pending QC leads.';
} else {
    $stmt->bind_param('i', $verifier_id);
    if (!$stmt->execute()) {
        error_log('[QC] Lead lookup failed: ' . $stmt->error);
        $message = $message !== '' ? $message : 'Unable to load pending QC leads.';
    } else {
        $result = $stmt->get_result();
        while ($lead = $result->fetch_assoc()) {
            $lead = decrypt_fields($lead);
            $lead['customer_display_name'] = trim((string)($lead['customer_name'] ?? ''));
            if ($lead['customer_display_name'] === '') {
                $lead['customer_display_name'] = trim((string)($lead['first_name'] ?? '') . ' ' . (string)($lead['last_name'] ?? ''));
            }
            $recordings = json_decode((string)($lead['recordings_json'] ?? '[]'), true);
            $lead['recordings'] = is_array($recordings)
                ? array_values(array_filter($recordings, 'is_string'))
                : [];
            $leads[] = $lead;
        }
    }
    $stmt->close();
}

function qcWebPath($path)
{
    $path = trim((string)$path);
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    $path = ltrim($path, '/');
    return strpos($path, 'uploads/') === 0 ? '../' . $path : '../' . $path;
}

include 'includes/header.php';
?>
<style>
    .qc-page {
        max-width: 1100px;
        margin: 24px auto;
        padding: 24px;
        color: #1e293b;
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        box-shadow: 0 12px 32px rgb(15 23 42 / 10%);
    }

    .qc-page h2 {
        margin: 0 0 18px;
        color: #0f172a;
        font-size: 22px;
    }

    .qc-message {
        margin: 0 0 16px;
        padding: 12px 14px;
        color: #166534;
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        border-radius: 6px;
    }

    .qc-table-wrap {
        overflow-x: auto;
    }

    .qc-table {
        width: 100%;
        border-collapse: collapse;
        text-align: left;
    }

    .qc-table th,
    .qc-table td {
        padding: 13px 15px;
        border-bottom: 1px solid #e2e8f0;
    }

    .qc-table th {
        color: #475569;
        background: #f8fafc;
        font-size: 12px;
        text-transform: uppercase;
    }

    .qc-table td {
        color: #334155;
        font-size: 14px;
    }

    .qc-empty {
        padding: 28px !important;
        color: #64748b !important;
        text-align: center;
    }

    .qc-review-button,
    .qc-submit-button {
        padding: 9px 14px;
        color: #fff;
        background: #2563eb;
        border: 0;
        border-radius: 6px;
        font: inherit;
        font-weight: 600;
        cursor: pointer;
    }

    .qc-review-button:hover,
    .qc-submit-button:hover {
        background: #1d4ed8;
    }

    .qc-modal {
        position: fixed;
        inset: 0;
        z-index: 1000000;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 18px;
        background: rgb(15 23 42 / 72%);
        box-sizing: border-box;
    }

    .qc-modal.is-open {
        display: flex;
    }

    .qc-modal-panel {
        width: min(820px, 100%);
        max-height: 90vh;
        display: flex;
        flex-direction: column;
        overflow: hidden;
        background: #fff;
        border-radius: 10px;
        box-shadow: 0 24px 70px rgb(0 0 0 / 35%);
    }

    .qc-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 18px 22px;
        border-bottom: 1px solid #e2e8f0;
    }

    .qc-modal-header h2 {
        margin: 0;
        font-size: 18px;
    }

    .qc-modal-close {
        padding: 0 4px;
        color: #64748b;
        background: transparent;
        border: 0;
        font-size: 28px;
        line-height: 1;
        cursor: pointer;
    }

    .qc-modal-body {
        overflow-y: auto;
        padding: 20px 22px;
    }

    .qc-section {
        margin: 0 0 20px;
    }

    .qc-section h3 {
        margin: 0 0 9px;
        color: #334155;
        font-size: 14px;
    }

    .qc-audio-list {
        display: grid;
        gap: 10px;
    }

    .qc-audio-list audio {
        width: 100%;
    }

    .qc-scroll-content {
        max-height: 40vh;
        overflow-y: auto;
        padding: 15px;
        color: #334155;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
        line-height: 1.6;
    }

    .qc-review-form label {
        display: block;
        margin-bottom: 7px;
        color: #334155;
        font-size: 13px;
        font-weight: 600;
    }

    .qc-review-form textarea {
        width: 100%;
        min-height: 100px;
        margin-bottom: 12px;
        padding: 10px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        box-sizing: border-box;
        font: inherit;
        resize: vertical;
    }

    body.qc-modal-open {
        overflow: hidden;
    }

    @media (max-width: 600px) {
        .qc-page {
            margin: 14px 10px;
            padding: 16px;
        }

        .qc-modal {
            padding: 8px;
        }

        .qc-modal-header,
        .qc-modal-body {
            padding-right: 15px;
            padding-left: 15px;
        }
    }
</style>
<main class="qc-page">
    <h2>Quality Control</h2>
    <?php if ($message !== ''): ?><p class="qc-message" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <div class="qc-table-wrap">
        <table class="qc-table">
            <thead>
                <tr>
                    <th>Customer Name</th>
                    <th>Vertical</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$leads): ?>
                    <tr>
                        <td class="qc-empty" colspan="3">No leads pending QC</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($leads as $lead): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($lead['customer_display_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><?= htmlspecialchars((string)($lead['vertical'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><button class="qc-review-button" type="button" data-open-modal="qc-modal-<?= (int)$lead['id'] ?>">Review Lead</button></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
<?php foreach ($leads as $lead): ?>
    <?php
    $lead_id = (int)$lead['id'];
    $transcription = (string)($lead['call_transcription'] ?? '');
    $report = (string)($lead['verifier_application_text'] ?? '');
    ?>
    <div class="qc-modal" id="qc-modal-<?= $lead_id ?>" role="dialog" aria-modal="true" aria-labelledby="qc-title-<?= $lead_id ?>" aria-hidden="true">
        <section class="qc-modal-panel">
            <header class="qc-modal-header">
                <h2 id="qc-title-<?= $lead_id ?>">Review: <?= htmlspecialchars($lead['customer_display_name'], ENT_QUOTES, 'UTF-8') ?></h2>
                <button class="qc-modal-close" type="button" aria-label="Close review">&times;</button>
            </header>
            <div class="qc-modal-body">
                <section class="qc-section">
                    <h3>Call recordings</h3>
                    <div class="qc-audio-list">
                        <?php if ($lead['recordings']): ?>
                            <?php foreach ($lead['recordings'] as $recording_path):
                                $audio_url = qcWebPath($recording_path);
                                $ext = strtolower(pathinfo($recording_path, PATHINFO_EXTENSION));
                                $mime = match ($ext) {
                                    'mp3' => 'audio/mpeg',
                                    'wav' => 'audio/wav',
                                    'm4a', 'aac' => 'audio/mp4',
                                    'ogg' => 'audio/ogg',
                                    'webm' => 'audio/webm',
                                    'flac' => 'audio/flac',
                                    default => 'audio/mpeg'
                                };
                            ?>
                                <div style="margin-bottom:8px;">
                                    <audio controls preload="metadata" style="width:100%;">
                                        <source src="<?= htmlspecialchars($audio_url, ENT_QUOTES, 'UTF-8') ?>" type="<?= $mime ?>">
                                    </audio>
                                    <a href="<?= htmlspecialchars($audio_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" style="font-size:12px;color:#2563eb;">Open / Download Recording (<?= htmlspecialchars(basename($recording_path), ENT_QUOTES, 'UTF-8') ?>)</a>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="qc-scroll-content">No recordings are available for this lead.</div>
                        <?php endif; ?>
                    </div>
                </section>
                <section class="qc-section">
                    <h3>Call transcription</h3>
                    <div class="qc-scroll-content"><?= htmlspecialchars($transcription, ENT_QUOTES, 'UTF-8') ?></div>
                </section>
                <section class="qc-section">
                    <h3>Receptionist report</h3>
                    <div class="qc-scroll-content"><?php echo html_entity_decode($report, ENT_QUOTES); ?></div>
                </section>
                <form class="qc-review-form" method="post">
                    <input type="hidden" name="lead_id" value="<?= $lead_id ?>">
                    <label for="qc-comments-<?= $lead_id ?>">QC comments</label>
                    <textarea id="qc-comments-<?= $lead_id ?>" name="comments" rows="5"><?= htmlspecialchars((string)($lead['qa_comments'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                    <button type="submit" name="submit_qc" value="1" class="qc-submit-button">Submit QC review</button>
                </form>
            </div>
        </section>
    </div>
<?php endforeach; ?>
<script>
    (() => {
        let activeTrigger = null;

        function closeModal(modal) {
            if (!modal) return;
            modal.classList.remove('is-open');
            modal.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('qc-modal-open');
            if (activeTrigger) activeTrigger.focus();
            activeTrigger = null;
        }

        document.querySelectorAll('[data-open-modal]').forEach((trigger) => {
            trigger.addEventListener('click', () => {
                const modal = document.getElementById(trigger.dataset.openModal);
                if (!modal) return;
                activeTrigger = trigger;
                modal.classList.add('is-open');
                modal.setAttribute('aria-hidden', 'false');
                document.body.classList.add('qc-modal-open');
                modal.querySelector('.qc-modal-close').focus();
            });
        });

        document.querySelectorAll('.qc-modal').forEach((modal) => {
            modal.querySelector('.qc-modal-close').addEventListener('click', () => closeModal(modal));
            modal.addEventListener('click', (event) => {
                if (event.target === modal) closeModal(modal);
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeModal(document.querySelector('.qc-modal.is-open'));
        });
    })();
</script>
<?php include 'includes/footer.php'; ?>