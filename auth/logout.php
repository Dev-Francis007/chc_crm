<?php
session_start();
require_once '../config/db.php';
require_once __DIR__ . '/../shared/attendance.php';

if (isset($_SESSION['user_id'])) {
    $user_id = (int)$_SESSION['user_id'];
    if (($_SESSION['role'] ?? '') !== 'Admin') {
        $active_break_stmt = $conn->prepare('SELECT id FROM break_logs WHERE user_id = ? AND end_time IS NULL LIMIT 1');
        if ($active_break_stmt) {
            $active_break_stmt->bind_param('i', $user_id);
            if ($active_break_stmt->execute()) {
                $active_break = $active_break_stmt->get_result()->fetch_assoc();
                $active_break_stmt->close();
                if (!$active_break) {
                    $break_stmt = $conn->prepare("INSERT INTO break_logs (user_id, start_time, reason) VALUES (?, NOW(), 'Logged Out')");
                    if ($break_stmt) {
                        $break_stmt->bind_param('i', $user_id);
                        if (!$break_stmt->execute()) {
                            error_log('[Break] Logout break insert failed: ' . $break_stmt->error);
                        }
                        $break_stmt->close();
                    } else {
                        error_log('[Break] Logout break insert preparation failed: ' . $conn->error);
                    }
                }
            } else {
                error_log('[Break] Logout active-break check failed: ' . $active_break_stmt->error);
                $active_break_stmt->close();
            }
        } else {
            error_log('[Break] Logout active-break check preparation failed: ' . $conn->error);
        }
    }
    try {
        refresh_daily_attendance($conn, $user_id, new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')));
    } catch (RuntimeException $attendanceError) {
        error_log('[Attendance] Logout record failed: ' . $attendanceError->getMessage());
    }
    mysqli_query($conn, "UPDATE users SET status_state = 'Offline', logged_out_at = NOW() WHERE id = $user_id");

    require_once __DIR__ . '/../shared/attendance_sheets_sync.php';
    $syncEnv = workspace_load_env();
    if (trim((string)($syncEnv['GOOGLE_SHEETS_WEBHOOK_URL'] ?? '')) !== '') {
        register_shutdown_function(static function () use ($conn): void {
            try {
                sync_attendance_to_google_sheet($conn, 'daily');
            } catch (Throwable $syncError) {
                error_log('[Attendance Sheets] Logout sync failed: ' . $syncError->getMessage());
            }
        });
    }
}

// Destroy session after marking logout
$_SESSION = array();
session_destroy();
session_write_close();
header("Location: login.php");
exit();
?>
