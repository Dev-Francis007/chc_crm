<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals('MakeMoney$$', (string)($_POST['auth_key'] ?? ''))) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$query = "SELECT
            id,
            username,
            status_state,
            daily_login_time,
            last_seen,
            TIMESTAMPDIFF(MINUTE, daily_login_time, last_seen) AS total_shift_minutes
          FROM users
          WHERE role = 'Verifier'
          ORDER BY username ASC";
$result = $conn->query($query);
if (!$result) {
    error_log('[Verifier times API] Query failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to load receptionist times']);
    exit;
}

$data = [];
while ($row = $result->fetch_assoc()) {
    $data[] = $row;
}

if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
echo json_encode(['status' => 'success', 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE);
