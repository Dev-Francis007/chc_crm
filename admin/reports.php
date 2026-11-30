<?php
require_once __DIR__ . '/includes/bootstrap.php';

$selected_verifier = filter_input(INPUT_GET, 'verifier_id', FILTER_VALIDATE_INT) ?: 0;
$verifiers = [];
$verifier_result = $conn->query("SELECT DISTINCT l.verifier_id, COALESCE(NULLIF(l.verifier_name, ''), u.username) AS display_name FROM leads l LEFT JOIN users u ON u.id = l.verifier_id WHERE l.status IN ('NU', 'DNQ', 'Reverify') AND l.verifier_id IS NOT NULL ORDER BY display_name");
if ($verifier_result) {
    while ($verifier = $verifier_result->fetch_assoc()) $verifiers[] = $verifier;
}

$query = "SELECT l.id, l.customer_name, l.first_name, l.last_name, l.vertical, l.verifier_name, l.verifier_id, l.qa_verifier_id, l.status, l.quiz_progress, l.verification_history, l.verifier_application_text, l.updated_at, u.username AS verifier_username, qc.username AS qc_username FROM leads l LEFT JOIN users u ON u.id = l.verifier_id LEFT JOIN users qc ON qc.id = l.qa_verifier_id WHERE l.status IN ('NU', 'DNQ', 'Reverify')";
if ($selected_verifier > 0) $query .= ' AND l.verifier_id = ?';
$query .= ' ORDER BY l.updated_at DESC LIMIT 500';
$report_stmt = $conn->prepare($query);
if ($selected_verifier > 0) $report_stmt->bind_param('i', $selected_verifier);
$report_stmt->execute();
$report_result = $report_stmt->get_result();
$reports = [];
while ($report = $report_result->fetch_assoc()) {
    $report = decrypt_fields($report);
    $progress = json_decode((string)($report['quiz_progress'] ?? ''), true);
    $history = json_decode((string)($report['verification_history'] ?? ''), true);
    $last_history = is_array($history) ? end($history) : null;
    $score_value = is_array($last_history) ? (string)($last_history['score'] ?? '') : '';
    if (!preg_match('/^(\d+)\/(\d+)$/', $score_value, $score_parts)) {
        $progress = is_array($progress) ? $progress : [];
        $score = $progress['score'] ?? null;
        $total = $progress['total'] ?? count(is_array($progress['userAnswers'] ?? null) ? $progress['userAnswers'] : []);
        $score_value = is_numeric($score) && (int)$total > 0 ? (int)$score . '/' . (int)$total : '';
    }
    if (preg_match('/^(\d+)\/(\d+)$/', $score_value, $score_parts) && (int)$score_parts[2] > 0) {
        $report['score_label'] = (int)round(((int)$score_parts[1] / (int)$score_parts[2]) * 100) . '%';
    } else {
        $report['score_label'] = admin_score(is_array($progress) ? $progress : []);
    }
    $reports[] = $report;
}
$report_stmt->close();
$format_report_text = static function ($text): string {
    $decoded_text = html_entity_decode((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $decoded_text));
};

$page_title = 'Receptionist Reports';
require __DIR__ . '/includes/header.php';
?>
<div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 25px; border-bottom: 2px solid #f1f5f9; padding-bottom: 15px;">
    <div>
        <h2 style="margin: 0; font-size: 24px; color: var(--primary-navy);">Receptionist reports</h2>
        <p style="color: #64748B; margin: 8px 0 0 0; font-size: 14px;">Review processed receptionist decisions and graded application reports.</p>
    </div>
    <div style="background: #e8f0fe; color: #2563eb; padding: 8px 16px; border-radius: 8px; font-weight: bold; font-size: 14px;"><?= count($reports) ?> records</div>
</div>
<form class="filter-form" method="get" style="display: flex; align-items: flex-end; gap: 10px; margin-bottom: 18px;"><label class="field-label" style="display: grid; gap: 6px; color: #64748B; font-size: 13px;">Assigned receptionist<select name="verifier_id" style="padding: 8px; border-radius: 6px; border: 1px solid #cbd5e1; outline: none; font-size: 13px;">
            <option value="">All receptionists</option><?php foreach ($verifiers as $verifier): ?><option value="<?= (int)$verifier['verifier_id'] ?>" <?= $selected_verifier === (int)$verifier['verifier_id'] ? 'selected' : '' ?>><?= admin_h($verifier['display_name'] ?? 'Unknown') ?></option><?php endforeach; ?>
        </select></label><button class="btn" style="background: var(--electric-blue); color: white;" type="submit">Filter</button><?php if ($selected_verifier): ?><a class="btn" style="background: #3b82f6; color: white;" href="reports.php">Clear</a><?php endif; ?></form>
<div class="card" style="overflow-x: auto; padding-bottom: 50px;">
    <table class="table datatable" style="min-width: 1000px; margin: 0;">
        <thead>
            <tr style="background: #f8fafc;">
                <th>Customer Name</th>
                <th>Vertical</th>
                <th>Assigned Receptionist</th>
                <th>Assigned QC</th>
                <th>Final Decision</th>
                <th>Quiz Report &amp; Score</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($reports as $report):
                $decision = (string)$report['status'];
                $decision_label = ['NU' => 'Posted', 'DNQ' => 'DNQ', 'Reverify' => 'QC needed'][$decision] ?? $decision;
                $badge_class = $decision === 'NU' ? 'badge-green' : ($decision === 'DNQ' ? 'badge-red' : 'badge-amber');
                $assigned_receptionist = trim((string)($report['verifier_name'] ?? '')) ?: (string)($report['verifier_username'] ?? '');
            ?>
                <tr>
                    <td style="padding: 12px 15px;"><strong><?= admin_h(admin_lead_name($report)) ?></strong></td>
                    <td style="padding: 12px 15px;"><?= admin_h($report['vertical'] ?? '—') ?></td>
                    <td style="padding: 12px 15px;"><?= admin_h($assigned_receptionist ?: '—') ?></td>
                    <td style="padding: 12px 15px;"><?= admin_h($report['qc_username'] ?? '—') ?></td>
                    <td style="padding: 12px 15px;"><span class="badge <?= $badge_class ?>"><?= admin_h($decision_label) ?></span></td>
                    <td style="padding: 12px 15px;">
                        <strong>Score:</strong> <?= admin_h($report['score_label']) ?><br>
                        <button class="btn report-detail" data-report="<?= admin_h(json_encode([
                                                                            'customer' => admin_lead_name($report),
                                                                            'text' => $format_report_text($report['verifier_application_text'] ?? '')
                                                                        ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}') ?>" type="button">View Report</button>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<div class="admin-modal-backdrop" id="report-modal" role="dialog" aria-modal="true" aria-labelledby="report-title">
    <section class="admin-modal">
        <div class="admin-modal-head">
            <h2 id="report-title">Quiz report</h2><button class="admin-modal-close" type="button" aria-label="Close">&times;</button>
        </div>
        <div id="report-modal-content" class="admin-modal-body"></div>
    </section>
</div>
<script>
    (() => {
        const modal = document.getElementById('report-modal');
        const content = document.getElementById('report-modal-content');
        const close = () => modal.classList.remove('open');

        document.querySelectorAll('.report-detail').forEach((button) => button.addEventListener('click', () => {
            const report = JSON.parse(button.dataset.report || '{}');
            document.getElementById('report-title').textContent = `Quiz report: ${report.customer || 'Customer'}`;
            const reportText = document.createElement('div');
            reportText.className = 'admin-report-text';
            reportText.textContent = report.text || 'No graded report was saved for this lead.';
            content.replaceChildren(reportText);
            modal.classList.add('open');
        }));

        modal.addEventListener('click', (event) => {
            if (event.target === modal) close();
        });
        modal.querySelector('.admin-modal-close').addEventListener('click', close);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') close();
        });
    })();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>