<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../shared/attendance.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data) || !hash_equals('MakeMoney$$', (string)($data['auth_key'] ?? ''))) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$team_name = trim((string)($data['name'] ?? $data['team_name'] ?? ''));
$previous_name = trim((string)($data['previous_name'] ?? ''));
$login_time = trim((string)($data['login_time'] ?? ''));
$logout_time = trim((string)($data['logout_time'] ?? ''));
$allowed_break_minutes = filter_var($data['allowed_break_minutes'] ?? null, FILTER_VALIDATE_INT);
if (
    $team_name === '' || strlen($team_name) > 100
    || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $login_time)
    || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $logout_time)
    || $allowed_break_minutes === false || $allowed_break_minutes < 0
) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'Invalid team schedule']);
    exit;
}

try {
    ensure_attendance_schema($conn);
} catch (RuntimeException $schemaError) {
    error_log('[Team sync API] Schema initialization failed: ' . $schemaError->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to initialize team schema']);
    exit;
}

$conn->begin_transaction();
if ($previous_name !== '' && $previous_name !== $team_name) {
    $rename_stmt = $conn->prepare('UPDATE teams SET name = ? WHERE name = ?');
    if (!$rename_stmt) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to update team name']);
        exit;
    }
    $rename_stmt->bind_param('ss', $team_name, $previous_name);
    if (!$rename_stmt->execute()) {
        error_log('[Team sync API] Rename failed: ' . $rename_stmt->error);
        $rename_stmt->close();
        $conn->rollback();
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'Team name already exists or could not be renamed']);
        exit;
    }
    $rename_stmt->close();
    $assignment_stmt = $conn->prepare('UPDATE users SET team = ? WHERE team = ?');
    if (!$assignment_stmt) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to update team assignments']);
        exit;
    }
    $assignment_stmt->bind_param('ss', $team_name, $previous_name);
    if (!$assignment_stmt->execute()) {
        error_log('[Team sync API] Assignment rename failed: ' . $assignment_stmt->error);
        $assignment_stmt->close();
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to update team assignments']);
        exit;
    }
    $assignment_stmt->close();
}

$stmt = $conn->prepare("INSERT INTO teams (name, login_time, logout_time, allowed_break_minutes)
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            login_time = VALUES(login_time),
                            logout_time = VALUES(logout_time),
                            allowed_break_minutes = VALUES(allowed_break_minutes)");
if (!$stmt) {
    error_log('[Team sync API] Prepare failed: ' . $conn->error);
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to save team']);
    exit;
}
$stmt->bind_param('sssi', $team_name, $login_time, $logout_time, $allowed_break_minutes);
if (!$stmt->execute()) {
    error_log('[Team sync API] Upsert failed: ' . $stmt->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to save team']);
    $stmt->close();
    $conn->rollback();
    exit;
}
$stmt->close();
$conn->commit();
if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
echo json_encode(['status' => 'success', 'team' => $team_name]);
