<?php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SESSION['role'] ?? '') !== 'Verifier') {
    http_response_code(403);
    echo json_encode(['status' => 'error']);
    exit;
}

$notified_lead_ids = $_SESSION['notified_lead_ids'] ?? [];
if (!is_array($notified_lead_ids)) {
    $notified_lead_ids = [];
}

$verifier_id = (int)$_SESSION['user_id'];
$lead_id = (int)($_POST['lead_id'] ?? 0);
if ($lead_id > 0 && isset($notified_lead_ids[$lead_id])) {
    echo json_encode(['status' => 'already_notified']);
    exit;
}

$column = mysqli_query($conn, "SHOW COLUMNS FROM leads LIKE 'overdue_notified_at'");
if ($column && mysqli_num_rows($column) === 0) {
    mysqli_query($conn, "ALTER TABLE leads ADD COLUMN overdue_notified_at DATETIME NULL");
}

$stmt = $conn->prepare("SELECT customer_name, first_name, last_name FROM leads
                        WHERE id = ? AND verifier_id = ? AND status = 'Pending Verification'
                        AND updated_at <= NOW() - INTERVAL 5 MINUTE");
$stmt->bind_param('ii', $lead_id, $verifier_id);
$stmt->execute();
$lead = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$lead) {
    echo json_encode(['status' => 'skipped']);
    exit;
}
$lead = decrypt_fields($lead);
$name = trim($lead['customer_name'] ?? '') ?: trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? ''));

$stmt = $conn->prepare("UPDATE leads SET overdue_notified_at = NOW()
                        WHERE id = ? AND verifier_id = ? AND status = 'Pending Verification'
                        AND (overdue_notified_at IS NULL OR overdue_notified_at <= NOW() - INTERVAL 5 MINUTE)");
$stmt->bind_param('ii', $lead_id, $verifier_id);
$stmt->execute();
$should_notify = $stmt->affected_rows === 1;
$stmt->close();

$notification_sent = false;
if ($should_notify && function_exists('notify')) {
    $message = "Lead $name has been waiting in the receptionist queue for at least 5 minutes.";
    $notification_sent = (bool)notify($verifier_id, $message, 'verifier/index.php', $conn);
    if ($notification_sent) {
        $_SESSION['notified_lead_ids'][$lead_id] = true;
    }
    $admins = $conn->query("SELECT id FROM users WHERE role = 'Admin'");
    if ($admins) {
        while ($admin = $admins->fetch_assoc()) {
            notify((int)$admin['id'], $message, 'verifier/index.php', $conn);
        }
    }
}

echo json_encode(['status' => $notification_sent ? 'notified' : 'throttled']);
