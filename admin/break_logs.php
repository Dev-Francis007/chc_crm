<?php
require_once __DIR__ . '/includes/bootstrap.php';
date_default_timezone_set('Asia/Kolkata');

$selected_date = (string)($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $selected_date, $date_parts)
    || !checkdate((int)$date_parts[2], (int)$date_parts[3], (int)$date_parts[1])) {
    $selected_date = date('Y-m-d');
}
$selected_user_id = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
$selected_user_id = $selected_user_id && $selected_user_id > 0 ? $selected_user_id : 0;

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
    error_log('[Admin break logs] Break log table initialization failed: ' . $conn->error);
}

$users = [];
$user_stmt = $conn->prepare('SELECT id, username FROM users ORDER BY username');
if ($user_stmt) {
    if ($user_stmt->execute()) {
        $user_result = $user_stmt->get_result();
        while ($user = $user_result->fetch_assoc()) $users[] = $user;
    } else {
        error_log('[Admin break logs] User list failed: ' . $user_stmt->error);
    }
    $user_stmt->close();
} else {
    error_log('[Admin break logs] User list prepare failed: ' . $conn->error);
}

$logs = [];
$page_error = '';
$sql = "SELECT b.id, b.user_id, u.username, u.role, u.team, b.start_time, b.end_time,
               GREATEST(0, TIMESTAMPDIFF(SECOND, b.start_time, COALESCE(b.end_time, NOW()))) AS duration_seconds,
               b.reason
        FROM break_logs b
        INNER JOIN users u ON u.id = b.user_id
        WHERE b.start_time >= CONCAT(?, ' 00:00:00')
          AND b.start_time < DATE_ADD(?, INTERVAL 1 DAY)";
if ($selected_user_id > 0) $sql .= ' AND b.user_id = ?';
$sql .= ' ORDER BY b.start_time DESC';
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log('[Admin break logs] Query prepare failed: ' . $conn->error);
    $page_error = 'Break logs could not be loaded.';
} else {
    if ($selected_user_id > 0) {
        $stmt->bind_param('ssi', $selected_date, $selected_date, $selected_user_id);
    } else {
        $stmt->bind_param('ss', $selected_date, $selected_date);
    }
    if (!$stmt->execute()) {
        error_log('[Admin break logs] Query failed: ' . $stmt->error);
        $page_error = 'Break logs could not be loaded.';
    } else {
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) $logs[] = $row;
    }
    $stmt->close();
}

$format_duration = static function ($seconds): string {
    $seconds = max(0, (int)$seconds);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
};
$break_frequencies = [];
foreach ($logs as $log) {
    $user_id = (int)$log['user_id'];
    if (!isset($break_frequencies[$user_id])) {
        $break_frequencies[$user_id] = [
            'username' => (string)$log['username'],
            'count' => 0,
            'duration_seconds' => 0,
        ];
    }
    $break_frequencies[$user_id]['count']++;
    $break_frequencies[$user_id]['duration_seconds'] += (int)$log['duration_seconds'];
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if ($page_error !== '') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo $page_error;
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="break-logs-' . $selected_date . '.csv"');
    $output = fopen('php://output', 'w');
    if ($output !== false) {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Username', 'Role', 'Team', 'Break start', 'Break end', 'Duration', 'Reason']);
        foreach ($logs as $log) {
            fputcsv($output, [
                $log['username'],
                $log['role'],
                $log['team'] ?? '',
                $log['start_time'],
                $log['end_time'] ?? 'Ongoing',
                $format_duration($log['duration_seconds']),
                $log['reason'] ?? '',
            ]);
        }
        fclose($output);
    }
    exit;
}

$page_title = 'Break Logs';
require __DIR__ . '/includes/header.php';
?>
<header class="page-heading">
    <div>
        <h1>Break logs</h1>
        <p>Break start/end records and durations for all workspace users.</p>
    </div>
    <div class="heading-count"><?= count($logs) ?> records</div>
</header>
<form class="filter-form" method="get">
    <label class="field-label" for="break-date">Work date</label>
    <input id="break-date" type="date" name="date" value="<?= admin_h($selected_date) ?>" required>
    <label class="field-label" for="break-user">User</label>
    <select id="break-user" name="user_id">
        <option value="">All users</option>
        <?php foreach ($users as $user): ?><option value="<?= (int)$user['id'] ?>" <?= $selected_user_id === (int)$user['id'] ? 'selected' : '' ?>><?= admin_h($user['username']) ?></option><?php endforeach; ?>
    </select>
    <button class="primary-button" type="submit">Filter</button>
    <button class="secondary-button" type="submit" name="export" value="csv">Download CSV</button>
</form>
<?php if ($page_error !== ''): ?><div class="notice error" role="alert"><?= admin_h($page_error) ?></div><?php endif; ?>
<h2>Break frequency per user</h2>
<div class="table-wrap">
    <table class="datatable" data-empty-message="No break frequency for this date.">
        <thead><tr><th>User</th><th>Break frequency</th><th>Total break duration</th></tr></thead>
        <tbody>
            <?php foreach ($break_frequencies as $frequency): ?>
                <tr>
                    <td><strong><?= admin_h($frequency['username']) ?></strong></td>
                    <td><?= (int)$frequency['count'] ?></td>
                    <td><?= admin_h($format_duration($frequency['duration_seconds'])) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<h2>Break log details</h2>
<div class="table-wrap">
    <table class="datatable" data-empty-message="No break records for this date.">
        <thead><tr><th>User</th><th>Start Time</th><th>End Time</th><th>Duration</th><th>Reason</th></tr></thead>
        <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><strong><?= admin_h($log['username']) ?></strong></td>
                    <td><?= admin_h(date('M j, Y g:i:s A', strtotime($log['start_time']))) ?></td>
                    <td><?= !empty($log['end_time']) ? admin_h(date('M j, Y g:i:s A', strtotime($log['end_time']))) : '<span class="badge badge-amber">Ongoing</span>' ?></td>
                    <td><?= admin_h($format_duration($log['duration_seconds'])) ?></td>
                    <td><?= admin_h($log['reason'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
