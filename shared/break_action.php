<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/attendance.php';

header('Content-Type: application/json');

$allowed_roles = ['Admin', 'Jr. Admin', 'Jr Admin', 'Jr_Admin', 'Verifier'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', $allowed_roles, true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

if (!hash_equals($_SESSION['break_csrf_token'] ?? '', (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request token']);
    exit;
}

ensure_attendance_schema($conn);

$action = $_POST['action'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$reason = trim((string)($_POST['reason'] ?? ''));

if (!in_array($action, ['start', 'resume'], true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
    exit;
}

$create_table = "CREATE TABLE IF NOT EXISTS break_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    start_time DATETIME NOT NULL,
    end_time DATETIME NULL,
    duration_seconds INT UNSIGNED NULL,
    reason TEXT NULL,
    INDEX idx_break_logs_user_start (user_id, start_time),
    INDEX idx_break_logs_open (user_id, end_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (!$conn->query($create_table)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to initialize break log']);
    exit;
}

if ($action === 'start') {
    $stmt = $conn->prepare('SELECT id, start_time FROM break_logs WHERE user_id = ? AND end_time IS NULL ORDER BY start_time DESC LIMIT 1');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $active_break = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($active_break) {
        echo json_encode(['status' => 'success', 'break_id' => (int)$active_break['id'], 'start_time' => $active_break['start_time']]);
        exit;
    }

    $remaining_seconds = null;
    if (($_SESSION['role'] ?? '') === 'Verifier') {
        $team_stmt = $conn->prepare('SELECT COALESCE(t.allowed_break_minutes, 0) AS allowed_break_minutes
                                     FROM users u LEFT JOIN teams t ON t.name = u.team
                                     WHERE u.id = ? LIMIT 1');
        $team_stmt->bind_param('i', $user_id);
        $team_stmt->execute();
        $team_row = $team_stmt->get_result()->fetch_assoc();
        $team_stmt->close();
        $allowed_seconds = max(0, (int)($team_row['allowed_break_minutes'] ?? 0)) * 60;

        $usage_stmt = $conn->prepare("SELECT COALESCE(SUM(
                CASE
                    WHEN end_time IS NULL THEN TIMESTAMPDIFF(SECOND, start_time, NOW())
                    ELSE COALESCE(duration_seconds, TIMESTAMPDIFF(SECOND, start_time, end_time))
                END
            ), 0) AS used_seconds
            FROM break_logs
            WHERE user_id = ? 
              AND start_time >= (
                  SELECT COALESCE(MAX(login_time), NOW() - INTERVAL 14 HOUR)
                  FROM daily_attendance
                  WHERE user_id = ?
              )");
        $usage_stmt->bind_param('ii', $user_id, $user_id);
        $usage_stmt->execute();
        $used_seconds = (int)($usage_stmt->get_result()->fetch_assoc()['used_seconds'] ?? 0);
        $usage_stmt->close();

        $remaining_seconds = max(0, $allowed_seconds - $used_seconds);
        // REMOVED: Limit exceeded check
    }

    $idle_offset = max(0, min(300, (int)($_POST['idle_offset'] ?? 0)));
    $stmt = $conn->prepare('INSERT INTO break_logs (user_id, start_time) VALUES (?, NOW() - INTERVAL ? SECOND)');
    $stmt->bind_param('ii', $user_id, $idle_offset);
    $ok = $stmt->execute();
    $break_id = $stmt->insert_id;
    $stmt->close();

    if ($ok) {
        $stmt = $conn->prepare("UPDATE users SET status_state = 'On Break' WHERE id = ?");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->close();

        echo json_encode([
            'status' => 'success',
            'break_id' => $break_id,
            'remaining_seconds' => $remaining_seconds
        ]);
        exit;
    }
} else {
    $stmt = $conn->prepare('UPDATE break_logs SET end_time = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, start_time, NOW()), reason = ? WHERE user_id = ? AND end_time IS NULL ORDER BY start_time DESC LIMIT 1');
    $stmt->bind_param('si', $reason, $user_id);
    $ok = $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();

    if ($ok) {
        $stmt = $conn->prepare("UPDATE users SET status_state = 'Active', last_seen = NOW() WHERE id = ?");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->close();

        try {
            refresh_daily_attendance($conn, $user_id);
        } catch (RuntimeException $attendanceError) {
            error_log('[Attendance] Break refresh failed: ' . $attendanceError->getMessage());
        }

        echo json_encode(['status' => 'success', 'closed' => $changed > 0]);
        exit;
    }
}

http_response_code(500);
echo json_encode(['status' => 'error', 'message' => 'Unable to update break status']);
