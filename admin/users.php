<?php
require_once __DIR__ . '/includes/bootstrap.php';

$conn->query("CREATE TABLE IF NOT EXISTS break_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    start_time DATETIME NOT NULL,
    end_time DATETIME NULL,
    duration_seconds INT UNSIGNED NULL,
    reason TEXT NULL,
    INDEX idx_break_logs_user_start (user_id, start_time),
    INDEX idx_break_logs_open (user_id, end_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$users = [];
$user_result = $conn->query("SELECT u.id, u.username,
                                    CASE WHEN u.status_state = 'Active' THEN 'Online'
                                         WHEN u.status_state = 'On Break' THEN 'On Break'
                                         ELSE 'Offline' END AS current_status,
                                    da.work_date,
                                    da.login_time AS today_login_time,
                                    COALESCE(da.actual_logout_time, CASE WHEN u.status_state = 'Offline' THEN u.last_seen ELSE NULL END) AS today_logout_time,
                                    GREATEST(0, TIMESTAMPDIFF(MINUTE, da.base_shift_start, da.login_time)) AS mins_late,
                                    CASE WHEN da.login_time IS NULL THEN NULL ELSE GREATEST(0, TIMESTAMPDIFF(
                                        SECOND, da.login_time,
                                        COALESCE(da.actual_logout_time, CASE WHEN u.status_state = 'Offline' THEN u.last_seen ELSE NOW() END)
                                    )) END AS session_seconds,
                                    COALESCE(SUM(CASE WHEN b.id IS NULL THEN 0 ELSE GREATEST(0, TIMESTAMPDIFF(
                                        SECOND, b.start_time,
                                        LEAST(
                                            COALESCE(b.end_time, COALESCE(da.actual_logout_time, CASE WHEN u.status_state = 'Offline' THEN u.last_seen ELSE NOW() END)),
                                            COALESCE(da.actual_logout_time, CASE WHEN u.status_state = 'Offline' THEN u.last_seen ELSE NOW() END)
                                        )
                                    )) END), 0) AS total_break_seconds,
                                    GROUP_CONCAT(CASE WHEN b.id IS NULL THEN NULL ELSE CONCAT(
                                        DATE_FORMAT(b.start_time, '%m-%d %H:%i'),
                                        ' - ',
                                        COALESCE(DATE_FORMAT(b.end_time, '%H:%i'), 'ongoing')
                                    ) END ORDER BY b.start_time SEPARATOR ', ') AS break_periods
                             FROM users u
                             LEFT JOIN daily_attendance da ON da.user_id = u.id
                                 AND da.work_date = (
                                     SELECT MAX(da2.work_date)
                                     FROM daily_attendance da2
                                     WHERE da2.user_id = u.id
                                       AND da2.work_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND CURDATE()
                                 )
                             LEFT JOIN break_logs b ON b.user_id = u.id
                                 AND da.id IS NOT NULL
                                 AND b.start_time >= da.login_time
                                 AND b.start_time < COALESCE(da.actual_logout_time, CASE WHEN u.status_state = 'Offline' THEN u.last_seen ELSE NOW() END)
                             WHERE u.role = 'Verifier'
                             GROUP BY u.id, u.username, u.status_state, u.last_seen, da.id, da.work_date, da.login_time, da.actual_logout_time, da.base_shift_start
                             ORDER BY u.username");
if ($user_result) {
    while ($user = $user_result->fetch_assoc()) $users[] = $user;
}
$format_duration = static function ($seconds): string {
    if ($seconds === null || !is_numeric($seconds)) return '—';
    $seconds = max(0, (int)$seconds);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
};

$page_title = 'Receptionist Attendance';
require __DIR__ . '/includes/header.php';
?>
<div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 25px; border-bottom: 2px solid #f1f5f9; padding-bottom: 15px;">
    <div>
        <h2 style="margin: 0; font-size: 24px; color: var(--primary-navy);">Receptionist attendance</h2>
        <p style="color: #64748B; margin: 8px 0 0 0; font-size: 14px;">Daily login, logout, break, and net active time for Receptionists.</p>
    </div>
    <div style="background: #e8f0fe; color: #2563eb; padding: 8px 16px; border-radius: 8px; font-weight: bold; font-size: 14px;"><?= count($users) ?> receptionists</div>
</div>
<div class="card" style="overflow-x: auto; padding-bottom: 50px;">
    <table class="table datatable" style="min-width: 1000px; margin: 0;">
        <thead>
            <tr style="background: #f8fafc;">
                <th>Receptionist Name</th>
                <th>Current Status</th>
                <th>Login Time</th>
                <th>Logout Time</th>
                <th>Net Active Hours</th>
                <th>Break Periods</th>
                <th>Total Break Time</th>
                <th>Late Status</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($users as $user):
                $late_minutes = (int)($user['mins_late'] ?? 0);
                $net_active_seconds = $user['session_seconds'] === null
                    ? null
                    : max(0, (int)$user['session_seconds'] - (int)$user['total_break_seconds']);
            ?>
                <tr>
                    <td style="padding: 12px 15px;"><strong><?= admin_h($user['username']) ?></strong></td>
                    <td style="padding: 12px 15px;"><span class="badge <?= $user['current_status'] === 'Online' ? 'badge-green' : ($user['current_status'] === 'On Break' ? 'badge-amber' : 'badge-neutral') ?>"><?= admin_h($user['current_status']) ?></span></td>
                    <td style="padding: 12px 15px;"><?= !empty($user['today_login_time']) ? admin_h(date('M j, Y g:i:s A', strtotime($user['today_login_time']))) : 'No login today' ?></td>
                    <td style="padding: 12px 15px;"><?= !empty($user['today_logout_time']) ? admin_h(date('M j, Y g:i:s A', strtotime($user['today_logout_time']))) : 'In progress' ?></td>
                    <td style="padding: 12px 15px;"><?= admin_h($format_duration($net_active_seconds)) ?></td>
                    <td style="padding: 12px 15px;"><?= !empty($user['break_periods']) ? admin_h($user['break_periods']) : '—' ?></td>
                    <td style="padding: 12px 15px;"><?= admin_h($format_duration($user['total_break_seconds'])) ?></td>
                    <td style="padding: 12px 15px;"><?php if (empty($user['today_login_time'])): ?>—<?php elseif ($late_minutes > 0): ?><span class="badge badge-amber"><?= $late_minutes ?>m Late</span><?php else: ?><span class="badge badge-green">On-Time</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>