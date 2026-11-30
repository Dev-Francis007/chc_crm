<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/security.php';
if (file_exists(__DIR__ . '/../shared/smart_sync.php')) {
    require_once __DIR__ . '/../shared/smart_sync.php';
}

header('Content-Type: application/json; charset=utf-8');
protect('Verifier');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$lead_id = (int)($_POST['lead_id'] ?? 0);
$verifier_id = (int)($_SESSION['user_id'] ?? 0);
if ($lead_id <= 0 || $verifier_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid lead']);
    exit;
}

$select_stmt = $conn->prepare('SELECT id_upload_token, id_front_path, id_back_path, phone_hash FROM leads WHERE id = ? AND verifier_id = ? LIMIT 1');
$select_stmt->bind_param('ii', $lead_id, $verifier_id);
$select_stmt->execute();
$lead = $select_stmt->get_result()->fetch_assoc();
$select_stmt->close();
if (!$lead) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Lead not found']);
    exit;
}

$document_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
$workspace_upload_roots = array_values(array_unique(array_filter([
    realpath(__DIR__ . '/../uploads'),
    $document_root !== '' ? realpath($document_root . '/workspace/uploads') : false
])));
$mat_upload_roots = array_values(array_unique(array_filter([
    realpath(__DIR__ . '/../../mat-upload'),
    $document_root !== '' ? realpath($document_root . '/mat-upload') : false
])));
$root_upload_roots = array_values(array_unique(array_filter([
    $document_root !== '' ? realpath($document_root . '/uploads') : false
])));

$resolve_upload_path = static function ($stored_path) use ($workspace_upload_roots, $mat_upload_roots, $root_upload_roots): ?string {
    $stored_path = trim((string)$stored_path);
    if ($stored_path === '') return null;
    $parsed_path = parse_url($stored_path, PHP_URL_PATH);
    $path = str_replace('\\', '/', is_string($parsed_path) ? $parsed_path : $stored_path);

    if (preg_match('~(?:^|/)mat-upload/([^/].*)$~', $path, $matches)) {
        $roots = $mat_upload_roots;
    } elseif (preg_match('~(?:^|/)workspace/uploads/([^/].*)$~', $path, $matches)) {
        $roots = $workspace_upload_roots;
    } elseif (preg_match('~(?:^|/)uploads/([^/].*)$~', $path, $matches)) {
        $roots = array_merge($workspace_upload_roots, $root_upload_roots);
    } else {
        return null;
    }
    $relative_path = $matches[1];
    foreach ($roots as $root) {
        $real_root = realpath($root);
        if (!$real_root) continue;
        $candidate = realpath($real_root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative_path));
        if (
            $candidate && is_file($candidate)
            && strpos($candidate, $real_root . DIRECTORY_SEPARATOR) === 0
        ) {
            return $candidate;
        }
    }
    return null;
};

$conn->begin_transaction();
$clear_stmt = $conn->prepare('UPDATE leads SET id_front_path = NULL, id_back_path = NULL WHERE id = ? AND verifier_id = ?');
if (!$clear_stmt) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to clear ID references']);
    exit;
}
$clear_stmt->bind_param('ii', $lead_id, $verifier_id);
if (!$clear_stmt->execute()) {
    error_log('[ID deletion] Database update failed: ' . $clear_stmt->error);
    $clear_stmt->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to clear ID references']);
    exit;
}
$clear_stmt->close();
$conn->commit();

$deleted_files = 0;
foreach (['id_front_path', 'id_back_path'] as $field) {
    $path = $resolve_upload_path($lead[$field] ?? '');
    if ($path && @unlink($path)) $deleted_files++;
}

$local_sync_url = 'https://consumerhealthcarecompliance.com/api/delete_id.php';
$sync_payload = json_encode([
    'id'         => $lead_id,
    'phone_hash' => $lead['phone_hash'] ?? '',
    'auth_key'   => 'MakeMoney$$'
], JSON_INVALID_UTF8_SUBSTITUTE);

$sync_live = static function () use ($local_sync_url, $sync_payload, $lead_id, $lead): void {
    if (function_exists('workspace_post_smart_sync_payload')) {
        workspace_post_smart_sync_payload([
            'id'            => $lead_id,
            'phone_hash'    => (string)($lead['phone_hash'] ?? ''),
            'id_front_path' => '',
            'id_back_path'  => '',
            'auth_key'      => 'MakeMoney$$'
        ]);
    }

    if (!function_exists('curl_init') || $sync_payload === false) {
        error_log('[ID deletion] Live sync unavailable: cURL or JSON encoding unavailable.');
        return;
    }
    $curl = curl_init($local_sync_url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_POST, true);
    curl_setopt($curl, CURLOPT_POSTFIELDS, $sync_payload);
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($curl, CURLOPT_TIMEOUT, 5);
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
    $response = curl_exec($curl);
    $http_status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($response === false || $http_status < 200 || $http_status >= 300) {
        error_log('[ID deletion] Live sync failed: ' . curl_error($curl) . ' (HTTP ' . $http_status . ')');
    }
    curl_close($curl);
};

if (function_exists('fastcgi_finish_request')) {
    echo json_encode(['status' => 'success', 'deleted_files' => $deleted_files]);
    fastcgi_finish_request();
    $sync_live();
} else {
    register_shutdown_function($sync_live);
    echo json_encode(['status' => 'success', 'deleted_files' => $deleted_files]);
}
