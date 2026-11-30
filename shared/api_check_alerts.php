<?php
// FILE: workspace/shared/api_check_alerts.php
session_start();
require_once '../config/db.php';
header('Content-Type: application/json');

$ghosted_users = $conn->query("SELECT id, last_seen, role FROM users WHERE status_state = 'Active' AND TIMESTAMPDIFF(MINUTE, last_seen, NOW()) > 30");
if (!$ghosted_users) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Unable to find inactive users"]);
    exit;
}

$active_break_stmt = $conn->prepare('SELECT id FROM break_logs WHERE user_id = ? AND end_time IS NULL LIMIT 1');
$insert_break_stmt = $conn->prepare("INSERT INTO break_logs (user_id, start_time, reason) VALUES (?, ?, 'Connection Lost')");
if (!$active_break_stmt || !$insert_break_stmt) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Unable to prepare break logging"]);
    exit;
}

while ($ghosted_user = $ghosted_users->fetch_assoc()) {
    $ghosted_user_id = (int)$ghosted_user['id'];
    if (($ghosted_user['role'] ?? '') !== 'Admin') {
        $active_break_stmt->bind_param('i', $ghosted_user_id);
        if (!$active_break_stmt->execute()) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => "Unable to check existing breaks"]);
            exit;
        }
        $active_break = $active_break_stmt->get_result()->fetch_assoc();
        if (!$active_break) {
            $last_seen = $ghosted_user['last_seen'];
            $insert_break_stmt->bind_param('is', $ghosted_user_id, $last_seen);
            if (!$insert_break_stmt->execute()) {
                http_response_code(500);
                echo json_encode(["status" => "error", "message" => "Unable to record connection loss"]);
                exit;
            }
        }
    }
}
$active_break_stmt->close();
$insert_break_stmt->close();
$ghosted_users->free();

if (!$conn->query("UPDATE users SET status_state = 'Offline', logged_out_at = NOW() WHERE status_state = 'Active' AND TIMESTAMPDIFF(MINUTE, last_seen, NOW()) > 30")) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Unable to mark inactive users offline"]);
    exit;
}

// Stop here if the user isn't logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit;
}

$user_id = $_SESSION['user_id'];
$query = "SELECT id, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC";
$stmt = $conn->prepare($query);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

$notifications = [];
while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
    $conn->query("UPDATE notifications SET is_read = 1 WHERE id = " . $row['id']);
}

echo json_encode([
    "status" => "success",
    "has_new" => count($notifications) > 0,
    "notifications" => $notifications
]);
?>