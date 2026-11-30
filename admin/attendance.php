<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../shared/attendance.php';
require_once __DIR__ . '/../shared/attendance_sheets_sync.php';
date_default_timezone_set('Asia/Kolkata');

$selected_date = (string)($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $selected_date, $date_parts)
    || !checkdate((int)$date_parts[2], (int)$date_parts[3], (int)$date_parts[1])) {
    $selected_date = date('Y-m-d');
}
$selected_mode = (string)($_GET['mode'] ?? 'daily');
if (!in_array($selected_mode, ['daily', 'weekly'], true)) {
    $selected_mode = 'daily';
}
$date = new DateTimeImmutable($selected_date);
$start_date = $selected_mode === 'weekly' ? $date->modify('-6 days')->format('Y-m-d') : $selected_date;
$page_error = '';
$page_message = '';
$env_path = __DIR__ . '/../config/.env';
$env_values = workspace_load_env($env_path);
$configured_webhook = trim((string)($env_values['GOOGLE_SHEETS_WEBHOOK_URL'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($admin_csrf_token, $submitted_token)) {
        http_response_code(403);
        if (($_POST['action'] ?? '') === 'sync') {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Invalid request token. Refresh and try again.']);
        } else {
            $page_error = 'Invalid request token. Refresh and try again.';
        }
    } elseif (($_POST['action'] ?? '') === 'sync') {
        $sync_mode = (string)($_POST['mode'] ?? 'daily');
        $sync_date = (string)($_POST['date'] ?? date('Y-m-d'));
        try {
            $sync_result = sync_attendance_to_google_sheet($conn, $sync_mode, $sync_date);
            header('Content-Type: application/json');
            echo json_encode($sync_result, JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (Throwable $sync_error) {
            error_log('[Admin attendance] Google Sheets sync failed: ' . $sync_error->getMessage());
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => $sync_error->getMessage()]);
        }
        exit;
    } elseif (($_POST['action'] ?? '') === 'configure_webhook') {
        $webhook_url = trim((string)($_POST['webhook_url'] ?? ''));
        if (
            !filter_var($webhook_url, FILTER_VALIDATE_URL)
            || strtolower((string)parse_url($webhook_url, PHP_URL_SCHEME)) !== 'https'
            || preg_match('/["\r\n]/', $webhook_url)
        ) {
            $page_error = 'Enter a valid HTTPS Google Apps Script or webhook URL.';
        } elseif (!is_file($env_path) || !is_writable($env_path)) {
            $page_error = 'The server configuration file is not writable. Configure GOOGLE_SHEETS_WEBHOOK_URL in config/.env.';
        } else {
            $env_contents = file_get_contents($env_path);
            if ($env_contents === false) {
                $page_error = 'Unable to read the server configuration file.';
            } else {
                $line = 'GOOGLE_SHEETS_WEBHOOK_URL="' . $webhook_url . '"';
                if (preg_match('/^[ \t]*GOOGLE_SHEETS_WEBHOOK_URL=.*$/m', $env_contents)) {
                    $updated_contents = preg_replace_callback(
                        '/^[ \t]*GOOGLE_SHEETS_WEBHOOK_URL=.*$/m',
                        static fn(): string => $line,
                        $env_contents
                    );
                } else {
                    $updated_contents = rtrim($env_contents) . PHP_EOL . PHP_EOL
                        . '; Google Sheets attendance webhook' . PHP_EOL . $line . PHP_EOL;
                }
                if ($updated_contents === null || file_put_contents($env_path, $updated_contents, LOCK_EX) === false) {
                    $page_error = 'Unable to save the webhook URL. Configure GOOGLE_SHEETS_WEBHOOK_URL in config/.env.';
                } else {
                    header('Location: attendance.php?date=' . rawurlencode($selected_date)
                        . '&mode=' . rawurlencode($selected_mode) . '&webhook=saved');
                    exit;
                }
            }
        }
    }
}

if (isset($_GET['webhook']) && $_GET['webhook'] === 'saved') {
    $page_message = 'Google Sheets webhook URL saved.';
    $env_values = workspace_load_env($env_path);
    $configured_webhook = trim((string)($env_values['GOOGLE_SHEETS_WEBHOOK_URL'] ?? ''));
}

try {
    ensure_attendance_schema($conn);
    $active_sessions_stmt = $conn->prepare(
        'SELECT DISTINCT user_id
         FROM daily_attendance
         WHERE actual_logout_time IS NULL AND work_date BETWEEN ? AND ?'
    );
    if (!$active_sessions_stmt) {
        throw new RuntimeException('Unable to prepare active attendance refresh: ' . $conn->error);
    }
    $active_sessions_stmt->bind_param('ss', $start_date, $selected_date);
    if (!$active_sessions_stmt->execute()) {
        $active_sessions_error = $active_sessions_stmt->error;
        $active_sessions_stmt->close();
        throw new RuntimeException('Unable to load active attendance sessions: ' . $active_sessions_error);
    }
    $active_sessions_result = $active_sessions_stmt->get_result();
    $active_user_ids = [];
    while ($active_session = $active_sessions_result->fetch_assoc()) {
        $active_user_ids[] = (int)$active_session['user_id'];
    }
    $active_sessions_stmt->close();
    foreach ($active_user_ids as $active_user_id) {
        refresh_daily_attendance($conn, $active_user_id);
    }
} catch (Throwable $schema_error) {
    error_log('[Admin attendance] Attendance schema/refresh failed: ' . $schema_error->getMessage());
    $page_error = 'Attendance reporting is temporarily unavailable.';
}

$break_schema_sql = "CREATE TABLE IF NOT EXISTS break_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    start_time DATETIME NOT NULL,
    end_time DATETIME NULL,
    duration_seconds INT UNSIGNED NULL,
    reason TEXT NULL,
    INDEX idx_break_logs_user_start (user_id, start_time),
    INDEX idx_break_logs_open (user_id, end_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if (!$conn->query($break_schema_sql)) {
    error_log('[Admin attendance] Break log table initialization failed: ' . $conn->error);
    if ($page_error === '') $page_error = 'Attendance break records could not be initialized.';
}

$attendance = [];
$sql = "SELECT da.id, da.user_id, da.work_date, da.login_time, da.actual_logout_time,
               da.required_logout_time, da.overtime_minutes, da.base_shift_start,
               da.base_shift_end,
               TIMESTAMPDIFF(MINUTE, da.base_shift_start, da.base_shift_end) AS shift_minutes,
               u.username, u.role, u.team,
               t.login_time AS team_login_time, t.logout_time AS team_logout_time,
               GREATEST(0, TIMESTAMPDIFF(MINUTE, da.login_time, da.base_shift_start)) AS early_minutes,
               GREATEST(0, TIMESTAMPDIFF(MINUTE, da.base_shift_start, da.login_time)) AS late_minutes,
               COALESCE(SUM(CASE WHEN b.id IS NULL THEN 0 ELSE GREATEST(0,
                   TIMESTAMPDIFF(SECOND, b.start_time,
                       LEAST(COALESCE(b.end_time, NOW()), COALESCE(da.actual_logout_time, NOW())))
               ) END), 0) AS break_seconds
        FROM daily_attendance da
        INNER JOIN users u ON u.id = da.user_id
        LEFT JOIN teams t ON t.name = u.team
        LEFT JOIN break_logs b
            ON b.user_id = da.user_id
           AND b.start_time >= da.base_shift_start
           AND b.start_time < COALESCE(da.actual_logout_time, NOW())
        WHERE da.work_date BETWEEN ? AND ?
        GROUP BY da.id, da.user_id, da.work_date, da.login_time, da.actual_logout_time,
                 da.required_logout_time, da.overtime_minutes, da.base_shift_start,
                 da.base_shift_end, u.username, u.role, u.team, t.login_time, t.logout_time
        ORDER BY da.work_date DESC, u.username";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log('[Admin attendance] Query prepare failed: ' . $conn->error);
    if ($page_error === '') $page_error = 'Attendance records could not be loaded.';
} else {
    $stmt->bind_param('ss', $start_date, $selected_date);
    if (!$stmt->execute()) {
        error_log('[Admin attendance] Query failed: ' . $stmt->error);
        if ($page_error === '') $page_error = 'Attendance records could not be loaded.';
    } else {
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) $attendance[] = $row;
    }
    $stmt->close();
}

$format_duration = static function ($seconds): string {
    if ($seconds === null || !is_numeric($seconds)) return '—';
    $seconds = max(0, (int)$seconds);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
};

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if ($page_error !== '') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $page_error;
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-' . $selected_mode . '-' . $selected_date . '.csv"');
    $output = fopen('php://output', 'w');
    if ($output !== false) {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, [
            'Work date', 'Username', 'Role', 'Team', 'Shift hours', 'Login time',
            'Early login minutes', 'Late login minutes', 'Break minutes',
            'Required logout time', 'Actual logout time', 'Overtime minutes',
        ]);
        foreach ($attendance as $row) {
            fputcsv($output, [
                $row['work_date'],
                $row['username'],
                $row['role'],
                $row['team'] ?? '',
                round(((int)$row['shift_minutes']) / 60, 2),
                $row['login_time'],
                (int)$row['early_minutes'],
                (int)$row['late_minutes'],
                round(((int)$row['break_seconds']) / 60, 2),
                $row['required_logout_time'],
                $row['actual_logout_time'],
                (int)$row['overtime_minutes'],
            ]);
        }
        fclose($output);
    }
    exit;
}

$page_title = 'Attendance';
require __DIR__ . '/includes/header.php';
?>
<header class="page-heading">
    <div>
        <h1>Attendance &amp; overtime</h1>
        <p>Shift attendance, early/late login, break usage, and total overtime.</p>
    </div>
    <div class="heading-count"><?= count($attendance) ?> records</div>
</header>
<?php if ($page_message !== ''): ?><div class="notice" role="status"><?= admin_h($page_message) ?></div><?php endif; ?>
<?php if ($page_error !== ''): ?><div class="notice error" role="alert"><?= admin_h($page_error) ?></div><?php endif; ?>
<form class="filter-form" method="get">
    <label class="field-label" for="attendance-date">Reference date</label>
    <input id="attendance-date" type="date" name="date" value="<?= admin_h($selected_date) ?>" required>
    <label class="field-label" for="attendance-mode">Range</label>
    <select id="attendance-mode" name="mode">
        <option value="daily" <?= $selected_mode === 'daily' ? 'selected' : '' ?>>Selected day</option>
        <option value="weekly" <?= $selected_mode === 'weekly' ? 'selected' : '' ?>>Past 7 days</option>
    </select>
    <button class="primary-button" type="submit">View attendance</button>
    <button class="secondary-button" type="submit" name="export" value="csv">Export CSV</button>
    <button class="secondary-button" id="open-gas-modal" type="button">Configure Google Sheet Webhook URL</button>
    <button class="primary-button" id="sync-daily" type="button">Sync Daily to Google Sheet</button>
    <button class="primary-button" id="sync-weekly" type="button">Sync Weekly to Google Sheet</button>
</form>
<p id="sync-status" class="notice" role="status" aria-live="polite">
    <?= $configured_webhook !== '' ? 'Google Sheets webhook configured.' : 'Configure a webhook URL before syncing.' ?>
</p>
<div class="table-wrap">
    <table class="datatable">
        <thead><tr>
            <th>Username</th><th>Role</th><th>Team</th><th>Shift hours</th><th>Login time</th>
            <th>Login status</th><th>Break time used</th><th>Required logout time</th>
            <th>Actual logout time</th><th>Overtime minutes</th>
        </tr></thead>
        <tbody>
            <?php foreach ($attendance as $row):
                $early = (int)$row['early_minutes'];
                $late = (int)$row['late_minutes'];
                $break_minutes = (int)floor((int)$row['break_seconds'] / 60);
            ?>
                <tr>
                    <td><strong><?= admin_h($row['username']) ?></strong></td>
                    <td><?= admin_h($row['role']) ?></td>
                    <td><?= admin_h($row['team'] ?? '—') ?></td>
                    <td><?= admin_h(number_format(((int)$row['shift_minutes']) / 60, 2)) ?></td>
                    <td><?= admin_h(date('M j, Y g:i A', strtotime($row['login_time']))) ?></td>
                    <td>
                        <?php if ($early > 0): ?><span class="badge badge-green"><?= $early ?> min early</span>
                        <?php elseif ($late > 0): ?><span class="badge badge-amber"><?= $late ?> min late</span>
                        <?php else: ?><span class="badge badge-green">On time</span><?php endif; ?>
                    </td>
                    <td><?= admin_h($format_duration($row['break_seconds'])) ?> (<?= $break_minutes ?> min)</td>
                    <td><?= admin_h(date('M j, Y g:i A', strtotime($row['required_logout_time']))) ?></td>
                    <td><?= !empty($row['actual_logout_time']) ? admin_h(date('M j, Y g:i A', strtotime($row['actual_logout_time']))) : '<span class="badge badge-amber">Still logged in</span>' ?></td>
                    <td><strong><?= (int)$row['overtime_minutes'] ?></strong></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$attendance && $page_error === ''): ?><tr><td class="empty-state" colspan="10">No attendance records in this date range.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<div class="admin-modal-backdrop" id="gas-modal" role="dialog" aria-modal="true" aria-labelledby="gas-title">
    <section class="admin-modal">
        <div class="admin-modal-head"><h2 id="gas-title">Configure Google Sheets sync</h2><button class="admin-modal-close" id="close-gas-modal" type="button" aria-label="Close">&times;</button></div>
        <div class="admin-modal-body">
            <ol>
                <li>Open a Google Sheet and choose <strong>Extensions &gt; Apps Script</strong>.</li>
                <li>Paste the script below, save, and deploy as a Web App.</li>
                <li>Paste the deployed HTTPS URL and save it. It will also be used by automatic logout sync.</li>
            </ol>
            <textarea id="gas-code" readonly rows="20" style="width:100%;font:12px/1.45 monospace;">function doPost(e) {
  try {
    var payload = JSON.parse(e.postData.contents);
    if (!payload.date_range || !Array.isArray(payload.rows)) throw new Error('Invalid attendance payload');
    var name = payload.mode + '_' + payload.date_range.end;
    var sheet = SpreadsheetApp.getActiveSpreadsheet().getSheetByName(name) ||
      SpreadsheetApp.getActiveSpreadsheet().insertSheet(name);
    var headers = ['work_date', 'username', 'role', 'team', 'login_time',
      'required_logout_time', 'actual_logout_time', 'break_minutes',
      'overtime_minutes', 'break_details'];
    var values = [headers].concat(payload.rows.map(function(row) {
      return headers.map(function(key) {
        return key === 'break_details' ? JSON.stringify(row[key] || []) : (row[key] == null ? '' : row[key]);
      });
    }));
    sheet.clearContents();
    sheet.getRange(1, 1, values.length, headers.length).setValues(values);
    return ContentService.createTextOutput(JSON.stringify({ok: true, count: payload.rows.length}))
      .setMimeType(ContentService.MimeType.JSON);
  } catch (error) {
    return ContentService.createTextOutput(JSON.stringify({ok: false, error: String(error)}))
      .setMimeType(ContentService.MimeType.JSON);
  }
}</textarea>
            <button class="secondary-button" id="copy-gas-code" type="button">Copy Apps Script</button>
            <form method="post" class="filter-form" style="margin-top:16px;">
                <input type="hidden" name="csrf_token" value="<?= admin_h($admin_csrf_token) ?>">
                <input type="hidden" name="action" value="configure_webhook">
                <input type="hidden" name="date" value="<?= admin_h($selected_date) ?>">
                <input type="hidden" name="mode" value="<?= admin_h($selected_mode) ?>">
                <label class="field-label" for="webhook-url">Google Sheets Webhook URL</label>
                <input id="webhook-url" type="url" name="webhook_url" value="<?= admin_h($configured_webhook) ?>" placeholder="https://script.google.com/macros/s/.../exec" required>
                <button class="primary-button" type="submit">Save webhook URL</button>
            </form>
        </div>
    </section>
</div>
<script>
(() => {
    const modal = document.getElementById('gas-modal');
    const status = document.getElementById('sync-status');
    const csrf = <?= json_encode($admin_csrf_token, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const date = <?= json_encode($selected_date, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    document.getElementById('open-gas-modal').addEventListener('click', () => modal.classList.add('open'));
    document.getElementById('close-gas-modal').addEventListener('click', () => modal.classList.remove('open'));
    modal.addEventListener('click', (event) => { if (event.target === modal) modal.classList.remove('open'); });
    document.getElementById('copy-gas-code').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(document.getElementById('gas-code').value);
            document.getElementById('copy-gas-code').textContent = 'Copied';
        } catch (error) {
            document.getElementById('gas-code').select();
            status.textContent = 'Select and copy the Apps Script code manually.';
        }
    });
    async function sync(mode) {
        status.classList.remove('error');
        status.textContent = `Syncing ${mode} attendance…`;
        const body = new FormData();
        body.append('action', 'sync');
        body.append('mode', mode);
        body.append('date', date);
        body.append('csrf_token', csrf);
        try {
            const response = await fetch('attendance.php', {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const result = await response.json();
            if (!response.ok || result.status !== 'success') throw new Error(result.message || 'Attendance sync failed.');
            status.textContent = `Synced ${result.row_count} rows (${result.date_range.start} to ${result.date_range.end}).`;
        } catch (error) {
            status.textContent = error.message || 'Attendance sync failed.';
            status.classList.add('error');
        }
    }
    document.getElementById('sync-daily').addEventListener('click', () => sync('daily'));
    document.getElementById('sync-weekly').addEventListener('click', () => sync('weekly'));
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
