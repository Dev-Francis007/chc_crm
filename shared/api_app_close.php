<?php
require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

if (($_SESSION['role'] ?? '') === 'Admin') {
    echo json_encode(['status' => 'success', 'break_started' => false]);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$active_break_stmt = $conn->prepare('SELECT id FROM break_logs WHERE user_id = ? AND end_time IS NULL LIMIT 1');
if (!$active_break_stmt) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to check existing breaks']);
    exit;
}
$active_break_stmt->bind_param('i', $user_id);
if (!$active_break_stmt->execute()) {
    $active_break_stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to check existing breaks']);
    exit;
}
$active_break = $active_break_stmt->get_result()->fetch_assoc();
$active_break_stmt->close();

if ($active_break) {
    echo json_encode(['status' => 'success', 'break_started' => false]);
    exit;
}

$break_stmt = $conn->prepare("INSERT INTO break_logs (user_id, start_time, reason) VALUES (?, NOW(), 'App Closed')");
if (!$break_stmt) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to prepare break record']);
    exit;
}
$break_stmt->bind_param('i', $user_id);
if (!$break_stmt->execute()) {
    $break_stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to record app closure']);
    exit;
}
$break_stmt->close();

echo json_encode(['status' => 'success', 'break_started' => true]);
?>
