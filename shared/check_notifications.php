<?php
require_once '../config/db.php'; 
require_once '../config/security.php'; 
if (!isset($_SESSION['user_id'])) {
    header('Content-Type: application/json');
    echo json_encode([]);
    workspace_close_db_connections();
    exit();
}
$user_id = $_SESSION['user_id'];
$data = [];
$select_stmt = $conn->prepare('SELECT id, message, link FROM notifications WHERE user_id = ? AND is_read = 0');
if ($select_stmt) {
    $select_stmt->bind_param('i', $user_id);
    if ($select_stmt->execute()) {
        $result = $select_stmt->get_result();
        $update_stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
        if (!$update_stmt) {
            error_log('[Notifications] Read-status update prepare failed: ' . $conn->error);
        }
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
            if ($update_stmt) {
                $notification_id = (int)$row['id'];
                $update_stmt->bind_param('ii', $notification_id, $user_id);
                if (!$update_stmt->execute()) {
                    error_log('[Notifications] Read-status update failed: ' . $update_stmt->error);
                }
            }
        }
        if ($update_stmt) {
            $update_stmt->close();
        }
    } else {
        error_log('[Notifications] Notification lookup failed: ' . $select_stmt->error);
    }
    $select_stmt->close();
} else {
    error_log('[Notifications] Notification lookup prepare failed: ' . $conn->error);
}
header('Content-Type: application/json');
echo json_encode($data);
workspace_close_db_connections();
?>
