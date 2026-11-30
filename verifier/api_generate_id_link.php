<?php
// FILE: workspace/verifier/api_generate_id_link.php
session_start();
require_once '../config/db.php';
require_once '../config/security.php';
require_once '../shared/smart_sync.php';

if (file_exists('../shared/mailer_engine.php')) {
    require_once '../shared/mailer_engine.php';
} elseif (file_exists('../shared/mailer.php')) {
    require_once '../shared/mailer.php';
}

protect('Verifier');

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['lead_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
    exit;
}

$lead_id = (int)$_POST['lead_id'];
$verifier_id = (int)$_SESSION['user_id'];
$action = trim((string)($_POST['action'] ?? 'generate'));

$stmt = $conn->prepare("SELECT customer_name, first_name, email, phone, vertical, phone_hash, id_upload_token FROM leads WHERE id = ? AND verifier_id = ? LIMIT 1");
if (!$stmt) {
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
    exit;
}
$stmt->bind_param('ii', $lead_id, $verifier_id);
$stmt->execute();
$q = $stmt->get_result();
if (!$q || $q->num_rows === 0) {
    $stmt->close();
    echo json_encode(['status' => 'error', 'message' => 'Lead not found']);
    exit;
}

$row = decrypt_fields($q->fetch_assoc());
$stmt->close();

$token = trim((string)($row['id_upload_token'] ?? ''));
$phone_hash = (string)($row['phone_hash'] ?? '');

if ($token === '') {
    $token = bin2hex(random_bytes(16));

    $upd = $conn->prepare("UPDATE leads SET id_upload_token = ? WHERE id = ?");
    if ($upd) {
        $upd->bind_param("si", $token, $lead_id);
        $upd->execute();
        $upd->close();
    }
}

$upload_url = 'https://consumerhealthcarecompliance.com/uploads?token=' . $token;

// Sync id_upload_token directly to live hosting database
$synced = false;
if (function_exists('workspace_post_smart_sync_payload')) {
    $synced = workspace_post_smart_sync_payload([
        'id'              => $lead_id,
        'phone_hash'      => $phone_hash,
        'id_upload_token' => $token,
        'auth_key'        => 'MakeMoney$$'
    ]);
}

// Send "ID Upload Link" email template when Copy button is clicked
if ($action === 'send_id_email') {
    $to_email = trim((string)($row['email'] ?? ''));
    if ($to_email === '' || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode([
            'status' => 'error',
            'url'    => $upload_url,
            'synced' => $synced,
            'message' => 'Customer does not have a valid email address on file.'
        ]);
        exit;
    }

    $sent = false;
    if (function_exists('send_dynamic_email')) {
        $sent = send_dynamic_email('ID Upload Link', $to_email, [
            'first_name'    => (string)($row['first_name'] ?? ''),
            'customer_name' => (string)($row['customer_name'] ?? ''),
            'email'         => $to_email,
            'phone'         => (string)($row['phone'] ?? ''),
            'vertical'      => (string)($row['vertical'] ?? ''),
            'upload_url'    => $upload_url,
            'id_upload_url' => $upload_url,
            'token'         => $token
        ]);
    }

    echo json_encode([
        'status'     => $sent ? 'success' : 'error',
        'url'        => $upload_url,
        'synced'     => $synced,
        'email_sent' => $sent,
        'message'    => $sent
            ? 'Copied and sent ID Upload Link email to customer.'
            : 'Link copied, but sending the ID Upload Link email failed.'
    ]);
    exit;
}

echo json_encode([
    'status' => 'success',
    'url'    => $upload_url,
    'synced' => $synced
]);
exit;
