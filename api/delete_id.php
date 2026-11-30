<?php
header('Content-Type: application/json; charset=utf-8');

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

$phone_hash = trim((string)($data['phone_hash'] ?? ''));
if ($phone_hash === '') {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'A phone hash is required']);
    exit;
}

require_once __DIR__ . '/../config/db.php';

$select_stmt = $conn->prepare('SELECT id_front_path, id_back_path FROM leads WHERE phone_hash = ?');
if (!$select_stmt) {
    error_log('[ID deletion API] Path lookup prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to look up ID images']);
    exit;
}
$select_stmt->bind_param('s', $phone_hash);
if (!$select_stmt->execute()) {
    error_log('[ID deletion API] Path lookup failed: ' . $select_stmt->error);
    $select_stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to look up ID images']);
    exit;
}
$result = $select_stmt->get_result();
if (!$result) {
    error_log('[ID deletion API] Path lookup result failed: ' . $select_stmt->error);
    $select_stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to look up ID images']);
    exit;
}
$lead_paths = [];
while ($row = $result->fetch_assoc()) {
    $lead_paths[] = $row;
}
$result->free();
$select_stmt->close();

if (!$lead_paths) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Lead not found']);
    exit;
}

$clear_stmt = $conn->prepare('UPDATE leads SET id_front_path = NULL, id_back_path = NULL WHERE phone_hash = ?');
if (!$clear_stmt) {
    error_log('[ID deletion API] Update prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to clear ID references']);
    exit;
}
$clear_stmt->bind_param('s', $phone_hash);
if (!$clear_stmt->execute()) {
    error_log('[ID deletion API] Database update failed: ' . $clear_stmt->error);
    $clear_stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to clear ID references']);
    exit;
}
$clear_stmt->close();

$document_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
$upload_roots = [
    'mat-upload' => array_values(array_unique(array_filter([
        realpath(__DIR__ . '/../../mat-upload'),
        $document_root !== '' ? realpath($document_root . '/mat-upload') : false
    ]))),
    'workspace/uploads' => array_values(array_unique(array_filter([
        realpath(__DIR__ . '/../uploads'),
        realpath(__DIR__ . '/../../workspace/uploads'),
        $document_root !== '' ? realpath($document_root . '/workspace/uploads') : false
    ]))),
    'uploads' => array_values(array_unique(array_filter([
        realpath(__DIR__ . '/../uploads'),
        $document_root !== '' ? realpath($document_root . '/uploads') : false
    ])))
];

$resolve_upload_path = static function ($stored_path) use ($upload_roots): ?string {
    $stored_path = trim((string)$stored_path);
    if ($stored_path === '') return null;

    $parsed_path = parse_url($stored_path, PHP_URL_PATH);
    $path = str_replace('\\', '/', is_string($parsed_path) ? $parsed_path : $stored_path);
    if (preg_match('~(?:^|/)mat-upload/([^/].*)$~', $path, $matches)) {
        $roots = $upload_roots['mat-upload'];
    } elseif (preg_match('~(?:^|/)workspace/uploads/([^/].*)$~', $path, $matches)) {
        $roots = $upload_roots['workspace/uploads'];
    } elseif (preg_match('~(?:^|/)uploads/([^/].*)$~', $path, $matches)) {
        $roots = $upload_roots['uploads'];
    } else {
        return null;
    }

    foreach ($roots as $root) {
        $real_root = realpath($root);
        if (!$real_root) continue;
        $candidate = realpath($real_root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $matches[1]));
        if (
            $candidate && is_file($candidate)
            && strpos($candidate, $real_root . DIRECTORY_SEPARATOR) === 0
        ) {
            return $candidate;
        }
    }
    return null;
};

foreach ($lead_paths as $lead_path) {
    foreach (['id_front_path', 'id_back_path'] as $field) {
        $path = $resolve_upload_path($lead_path[$field] ?? '');
        if (!$path) continue;
        if (!@unlink($path)) {
            error_log('[ID deletion API] Unable to remove image file: ' . $path);
        }
    }
}

if (function_exists('workspace_close_db_connections')) {
    workspace_close_db_connections();
}
echo json_encode([
    'status' => 'success'
], JSON_INVALID_UTF8_SUBSTITUTE);
