<?php
// FILE: workspace/verifier/api_upload_audio.php
session_start();
require_once '../config/db.php';

// Security: Must be Verifier and POST request
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Verifier' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit('unauthorized');
}

$lead_id = (int)($_POST['lead_id'] ?? 0);
$my_id = (int)$_SESSION['user_id'];
if ($lead_id <= 0) exit('error');

$stmt = $conn->prepare('SELECT recordings_json FROM leads WHERE id = ? AND verifier_id = ? LIMIT 1');
if (!$stmt) {
    error_log('[Verifier audio upload] Lead lookup prepare failed: ' . $conn->error);
    exit('error');
}
$stmt->bind_param('ii', $lead_id, $my_id);
if (!$stmt->execute()) {
    error_log('[Verifier audio upload] Lead lookup failed: ' . $stmt->error);
    $stmt->close();
    exit('error');
}
$lead = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$lead) exit('unauthorized lead');

$paths = json_decode($lead['recordings_json'] ?? '[]', true);
if (!is_array($paths)) $paths = [];
$newly_uploaded_files = [];
$files = $_FILES['recordings'] ?? null;
$upload_dir = __DIR__ . '/../uploads/qa_recordings/';
if ($files && is_array($files['name'] ?? null)) {
    if (!is_dir($upload_dir) && !mkdir($upload_dir, 0777, true) && !is_dir($upload_dir)) exit('error');
    $allowed_exts = ['mp3', 'wav', 'm4a', 'ogg', 'aac', 'flac', 'webm'];

    foreach ($files['name'] as $index => $original_name) {
        $error = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error !== UPLOAD_ERR_OK) exit('error');

        $file_ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
        if (!in_array($file_ext, $allowed_exts, true)) exit('error');

        $filename = 'QA_' . $lead_id . '_' . bin2hex(random_bytes(8)) . '.' . $file_ext;
        $dest = $upload_dir . $filename;
        if (!move_uploaded_file($files['tmp_name'][$index], $dest)) exit('error');
        $paths[] = 'uploads/qa_recordings/' . $filename;
        $newly_uploaded_files[] = $dest;
    }
}

if (!$paths) exit('error');
$recordings_json = json_encode(array_values($paths), JSON_INVALID_UTF8_SUBSTITUTE);
$call_transcription = trim((string)($_POST['call_transcription'] ?? ''));
if ($recordings_json === false) exit('error');

if (!$conn->begin_transaction()) {
    error_log('[Verifier audio upload] Transaction start failed: ' . $conn->error);
    foreach ($newly_uploaded_files as $uploaded_file) {
        if (is_file($uploaded_file) && !unlink($uploaded_file)) {
            error_log('[Verifier audio upload] Unable to remove uncommitted file: ' . $uploaded_file);
        }
    }
    exit('error');
}

$stmt = $conn->prepare("UPDATE leads
    SET recordings_json = ?,
        call_transcription = ?,
        qa_status = COALESCE(NULLIF(qa_status, ''), 'pending_qc'),
        qa_verifier_id = COALESCE(
            qa_verifier_id,
            (SELECT id FROM users WHERE role = 'Verifier' AND status_state = 'Active' AND id <> leads.verifier_id ORDER BY RAND() LIMIT 1),
            (SELECT id FROM users WHERE role = 'Verifier' AND id <> leads.verifier_id ORDER BY RAND() LIMIT 1),
            leads.verifier_id
        ),
        qa_recording_uploaded_at = NOW(),
        updated_at = NOW()
    WHERE id = ? AND verifier_id = ?");
if (!$stmt) {
    error_log('[Verifier audio upload] Lead update prepare failed: ' . $conn->error);
    $conn->rollback();
    foreach ($newly_uploaded_files as $uploaded_file) {
        if (is_file($uploaded_file) && !unlink($uploaded_file)) {
            error_log('[Verifier audio upload] Unable to remove uncommitted file: ' . $uploaded_file);
        }
    }
    exit('error');
}
$stmt->bind_param('ssii', $recordings_json, $call_transcription, $lead_id, $my_id);
$success = $stmt->execute();
if ($success && $stmt->affected_rows === 0) {
    $confirm_stmt = $conn->prepare('SELECT id FROM leads WHERE id = ? AND verifier_id = ? LIMIT 1');
    if (!$confirm_stmt) {
        error_log('[Verifier audio upload] Update confirmation prepare failed: ' . $conn->error);
        $success = false;
    } else {
        $confirm_stmt->bind_param('ii', $lead_id, $my_id);
        $success = $confirm_stmt->execute() && (bool)$confirm_stmt->get_result()->fetch_assoc();
        if (!$success) error_log('[Verifier audio upload] Lead disappeared before the recording update completed.');
        $confirm_stmt->close();
    }
}
if (!$success) {
    error_log('[Verifier audio upload] Lead update failed: ' . $stmt->error);
    $stmt->close();
    $conn->rollback();
    foreach ($newly_uploaded_files as $uploaded_file) {
        if (is_file($uploaded_file) && !unlink($uploaded_file)) {
            error_log('[Verifier audio upload] Unable to remove uncommitted file: ' . $uploaded_file);
        }
    }
    exit('error');
}
$stmt->close();
if (!$conn->commit()) {
    error_log('[Verifier audio upload] Transaction commit failed: ' . $conn->error);
    $conn->rollback();
    exit('error');
}
exit('success');
