<?php
require_once __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

$stmt = $conn->prepare("SELECT id, message FROM notifications WHERE user_id = ? AND is_read = 0 AND (message LIKE '%waiting in the receptionist queue%' OR message LIKE '%has been waiting%') ORDER BY created_at DESC LIMIT 10");
$stmt->bind_param('i', $admin_user_id);
$stmt->execute();
$result = $stmt->get_result();
$notifications = [];
$notification_ids = [];
while ($row = $result->fetch_assoc()) {
    $notifications[] = ['id' => (int)$row['id'], 'message' => $row['message']];
    $notification_ids[] = (int)$row['id'];
}
$stmt->close();

if ($notification_ids) {
    $mark_stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND id = ? AND is_read = 0');
    foreach ($notification_ids as $notification_id) {
        $mark_stmt->bind_param('ii', $admin_user_id, $notification_id);
        $mark_stmt->execute();
    }
    $mark_stmt->close();
}

echo json_encode($notifications, JSON_INVALID_UTF8_SUBSTITUTE);
