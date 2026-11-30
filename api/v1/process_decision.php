<?php
// FILE: workspace/api/v1/process_decision.php
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Start an output buffer to swallow any stray PHP warnings so they don't corrupt the JSON
ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/env.php';
require_once __DIR__ . '/../../verifier/quiz_engine.php';

if (file_exists(__DIR__ . '/../../shared/mailer_engine.php')) {
    require_once __DIR__ . '/../../shared/mailer_engine.php';
} elseif (file_exists(__DIR__ . '/../../shared/mailer.php')) {
    require_once __DIR__ . '/../../shared/mailer.php';
}

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Verifier') {
    ob_end_clean();
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Session expired. Please log in again.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['log_attempt'])) {
    session_write_close();
    if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['status' => 'success', 'message' => 'Logged attempt.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ob_end_clean();
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

// --------------------------------------------------------------------------
// 1. EXTRACT SESSION VARS & UNLOCK SESSION
// --------------------------------------------------------------------------
$final_v_id = (int)$_SESSION['user_id'];
$final_v_name = mysqli_real_escape_string($conn, (string)$_SESSION['username']);

session_write_close();

// --------------------------------------------------------------------------
// 2. PROCESS DATABASE UPDATES
// --------------------------------------------------------------------------
$lead_id = (int)($_POST['lead_id'] ?? 0);
$decision = $_POST['decision'] ?? '';
$cb_time = $_POST['cb_time'] ?? null;
$callback_timezone = strtoupper(trim((string)($_POST['callback_timezone'] ?? '')));

$check_col = mysqli_query($conn, "SHOW COLUMNS FROM leads LIKE 'verifier_application_text'");
if (mysqli_num_rows($check_col) == 0) {
    mysqli_query($conn, "ALTER TABLE leads ADD COLUMN verifier_application_text TEXT");
}

$check_hist = mysqli_query($conn, "SHOW COLUMNS FROM leads LIKE 'verification_history'");
if (mysqli_num_rows($check_hist) == 0) {
    mysqli_query($conn, "ALTER TABLE leads ADD COLUMN verification_history TEXT");
}

$check_qc = mysqli_query($conn, "SHOW COLUMNS FROM leads LIKE 'qa_verifier_id'");
if ($check_qc && mysqli_num_rows($check_qc) === 0) {
    mysqli_query($conn, "ALTER TABLE leads ADD COLUMN qa_verifier_id INT NULL");
}

$verifier_app = function_exists('encryptData') ? encryptData('See blind verifier report.') : 'See blind verifier report.';
$lead_stmt = $conn->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
$lead_stmt->bind_param('i', $lead_id);
$lead_stmt->execute();
$lead_data_raw = $lead_stmt->get_result()->fetch_assoc();
$lead_stmt->close();
if (!$lead_data_raw || (int)$lead_data_raw['verifier_id'] !== $final_v_id) {
    ob_end_clean();
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'This lead is not assigned to your account.']);
    exit;
}

$recordings = json_decode($lead_data_raw['recordings_json'] ?? '[]', true);
if (!is_array($recordings)) $recordings = [];
if (in_array($decision, ['dnq', 'nu', 'reverify'], true) && empty($recordings)) {
    ob_end_clean();
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Upload the call recording before submitting this decision.']);
    exit;
}

$lead_data = function_exists('decrypt_fields') ? decrypt_fields($lead_data_raw) : $lead_data_raw;

$answer_data = json_decode($_POST['userAnswers'] ?? '', true);
$extra_data = json_decode($_POST['extraAnswers'] ?? '', true);
if (!is_array($answer_data)) {
    $saved_progress = json_decode($lead_data_raw['quiz_progress'] ?? '{}', true);
    $answer_data = is_array($saved_progress['userAnswers'] ?? null) ? $saved_progress['userAnswers'] : [];
}
if (!is_array($extra_data)) {
    $saved_progress = json_decode($lead_data_raw['quiz_progress'] ?? '{}', true);
    $extra_data = is_array($saved_progress['extraAnswers'] ?? null) ? $saved_progress['extraAnswers'] : [];
}
$quiz_questions = verifier_build_quiz($lead_data);
$quiz_grade = verifier_grade_quiz($quiz_questions, $answer_data, $extra_data);
$verifier_app_text_raw = $quiz_grade['report'];
$verifier_app_text = function_exists('encryptData') ? encryptData($verifier_app_text_raw) : $verifier_app_text_raw;
$server_score = $quiz_grade['score'] . '/' . $quiz_grade['total'];

if ($decision === 'save_report') {
    $optional_message = trim((string)($_POST['optional_message'] ?? ''));
    $chat_message = "<strong style='color: #ef4444;'>[VERIFICATION REPORT]</strong><br><br>"
        . $verifier_app_text_raw
        . "<br><br><strong style='color: #0A2540;'>Verifier Note:</strong><br>"
        . htmlspecialchars($optional_message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $c_id = (int)($lead_data_raw['closer_id'] ?? 0);
    $chat_stmt = $conn->prepare("INSERT INTO inhouse_chats (lead_id, closer_id, admin_id, message, sender_type, is_read) VALUES (?, ?, 0, ?, 'Verifier', 0)");
    if (!$chat_stmt) {
        error_log('[Verifier report] Chat insert prepare failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to save report to Admin Chat.']);
        exit;
    }

    $chat_stmt->bind_param('iis', $lead_id, $c_id, $chat_message);
    if (!$chat_stmt->execute()) {
        error_log('[Verifier report] Chat insert failed: ' . $chat_stmt->error);
        $chat_stmt->close();
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to save report to Admin Chat.']);
        exit;
    }
    $chat_stmt->close();

    if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['status' => 'success', 'message' => 'Report sent.']);
    exit;
}

$qc_query = $conn->prepare("SELECT id FROM users WHERE role = 'Verifier' AND status_state = 'Active' AND id <> ? ORDER BY RAND() LIMIT 1");
$qc_query->bind_param('i', $final_v_id);
$qc_query->execute();
$qc_row = $qc_query->get_result()->fetch_assoc();
$qc_query->close();
if (!$qc_row) {
    $qc_row = $conn->query("SELECT id FROM users WHERE role = 'Verifier' AND status_state = 'Active' ORDER BY RAND() LIMIT 1")->fetch_assoc();
}
$qa_verifier_id = (int)($qc_row['id'] ?? $final_v_id);

$c_id = $lead_data['closer_id'] ?? null;
$name = $lead_data['customer_name'] ?? null;
$raw_first_name = $lead_data['first_name'] ?? null;
$raw_email = $lead_data['email'] ?? null;

// ==========================================
// HANDLE CALLBACK
// ==========================================
if ($decision === 'cb') {
    $callback_timezones = [
        'EST' => 'America/New_York',
        'CST' => 'America/Chicago',
        'MST' => 'America/Denver',
        'PST' => 'America/Los_Angeles',
        'IST' => 'Asia/Kolkata'
    ];
    if (!isset($callback_timezones[$callback_timezone]) || !is_string($cb_time) || $cb_time === '') {
        ob_end_clean();
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Select a callback date, time, and timezone.']);
        exit;
    }
    $callback_date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $cb_time,
        new DateTimeZone($callback_timezones[$callback_timezone])
    );
    $date_errors = DateTimeImmutable::getLastErrors();
    if (!$callback_date || ($date_errors && ($date_errors['warning_count'] > 0 || $date_errors['error_count'] > 0))) {
        ob_end_clean();
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'The callback date or time is invalid.']);
        exit;
    }
    $callback_time_value = $callback_date
        ->setTimezone(new DateTimeZone('Asia/Kolkata'))
        ->format('Y-m-d H:i:s');

    $callbackColumn = $conn->query("SHOW COLUMNS FROM leads LIKE 'cb_notified'");
    if (!$callbackColumn) {
        error_log('[Verifier decision] Callback column check failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to prepare callback scheduling.']);
        exit;
    }
    if ($callbackColumn->num_rows === 0 && !$conn->query(
        'ALTER TABLE leads ADD COLUMN cb_notified TINYINT(1) NOT NULL DEFAULT 0'
    )) {
        error_log('[Verifier decision] Callback column creation failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to prepare callback scheduling.']);
        exit;
    }

    $timezone_column = $conn->query("SHOW COLUMNS FROM leads LIKE 'callback_timezone'");
    if (!$timezone_column) {
        error_log('[Verifier decision] Callback timezone column check failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to prepare callback timezone storage.']);
        exit;
    }
    if ($timezone_column->num_rows === 0 && !$conn->query(
        "ALTER TABLE leads ADD COLUMN callback_timezone VARCHAR(3) NOT NULL DEFAULT 'EST'"
    )) {
        error_log('[Verifier decision] Callback timezone column creation failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to prepare callback timezone storage.']);
        exit;
    }

    $callback_stmt = $conn->prepare("UPDATE leads SET
         status = 'Pending Verification (CB)',
         reminder_time = ?,
         callback_timezone = ?,
         verifier_id = ?,
         verifier_name = ?,
         cb_notified = 0,
         updated_at = NOW()
         WHERE id = ?");
    if (!$callback_stmt) {
        error_log('[Verifier decision] Callback update prepare failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to schedule callback.']);
        exit;
    }
    $callback_stmt->bind_param('ssisi', $callback_time_value, $callback_timezone, $final_v_id, $final_v_name, $lead_id);
    if (!$callback_stmt->execute()) {
        error_log('[Verifier decision] Callback update failed: ' . $callback_stmt->error);
        $callback_stmt->close();
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Unable to schedule callback.']);
        exit;
    }
    $callback_stmt->close();

    $msg = "System: " . $final_v_name . " scheduled a Callback for " . $callback_date->format('M d, h:i A') . ' ' . $callback_timezone;
    $callback_message_stmt = $conn->prepare('INSERT INTO messages (lead_id, sender_id, content) VALUES (?, ?, ?)');
    if (!$callback_message_stmt) {
        error_log('[Verifier decision] Callback message prepare failed: ' . $conn->error);
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Callback was scheduled, but its activity message could not be saved.']);
        exit;
    }
    $callback_message_stmt->bind_param('iis', $lead_id, $final_v_id, $msg);
    if (!$callback_message_stmt->execute()) {
        error_log('[Verifier decision] Callback message insert failed: ' . $callback_message_stmt->error);
        $callback_message_stmt->close();
        ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Callback was scheduled, but its activity message could not be saved.']);
        exit;
    }
    $callback_message_stmt->close();

    if (file_exists(__DIR__ . '/../../config/pusher.php')) {
        require_once __DIR__ . '/../../config/pusher.php';
        trigger_pusher_event($lead_id, 'cb');
    }

    if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();

    // Clean buffer and send pure JSON
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['status' => 'success', 'message' => 'Callback scheduled.']);
    exit;
}

// ==========================================
// HANDLE ALL OTHER DECISIONS
// ==========================================
$status_map = [
    'dnq' => 'DNQ',
    'nu' => 'NU',
    'reverify' => 'Reverify',
    'vm' => 'VM',
    'processing' => 'Processing the Information'
];

if (!isset($status_map[$decision])) {
    ob_end_clean();
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Invalid decision selected.']);
    exit;
}

$new_status = $status_map[$decision];
$msg = "System: " . $final_v_name . " marked lead as " . strtoupper($decision);

$history = [];
if (!empty($lead_data_raw['verification_history'])) {
    $dec_hist = function_exists('decryptData') ? decryptData($lead_data_raw['verification_history']) : $lead_data_raw['verification_history'];
    if ($dec_hist) {
        $history = json_decode($dec_hist, true);
    }
}
if (!is_array($history)) $history = [];

$history[] = [
    'attempt' => ((int)$lead_data_raw['verification_count']) + 1,
    'date' => date('M d, Y h:i A'),
    'verifier' => $final_v_name,
    'decision' => strtoupper($decision),
    'score' => $server_score,
    'graded_text' => $verifier_app_text_raw
];
$new_hist_enc = function_exists('encryptData') ? encryptData(json_encode($history)) : json_encode($history);

// Dynamically handle the new closer_status
$new_closer_status = ($decision === 'processing') ? 'Processing the Information' : (($decision === 'vm') ? 'VM' : 'Contacted');
$lead_update_sql = 'UPDATE leads SET
    status = ?,
    closer_status = ?,
    verifier_id = ?,
    verifier_name = ?,
    verifier_application = ?,
    verifier_application_text = ?,
    verification_history = ?,
    updated_at = NOW()';
if ($decision === 'reverify') {
    $lead_update_sql .= ',
        quiz_progress = NULL,
        verification_count = COALESCE(verification_count, 0) + 1';
}
if ($decision === 'nu') {
    $lead_update_sql .= ", admin_status = 'approved', qa_verifier_id = COALESCE(qa_verifier_id, ?), qa_status = COALESCE(NULLIF(qa_status, ''), 'pending_qc')";
}
$lead_update_sql .= ' WHERE id = ?';
$lead_update_stmt = $conn->prepare($lead_update_sql);
if (!$lead_update_stmt) {
    error_log('[Verifier decision] Lead update prepare failed: ' . $conn->error);
    ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Unable to save the verification decision.']);
    exit;
}
if ($decision === 'nu') {
    $lead_update_stmt->bind_param(
        'ssissssii',
        $new_status,
        $new_closer_status,
        $final_v_id,
        $final_v_name,
        $verifier_app,
        $verifier_app_text,
        $new_hist_enc,
        $qa_verifier_id,
        $lead_id
    );
} else {
    $lead_update_stmt->bind_param(
        'ssissssi',
        $new_status,
        $new_closer_status,
        $final_v_id,
        $final_v_name,
        $verifier_app,
        $verifier_app_text,
        $new_hist_enc,
        $lead_id
    );
}
$lead_update_result = $lead_update_stmt->execute();
if (!$lead_update_result) {
    error_log('[Verifier decision] Lead update failed: ' . $lead_update_stmt->error);
}
$lead_update_stmt->close();

if (!$lead_update_result) {
    ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Unable to save the verification decision.']);
    exit;
}

$message_stmt = $conn->prepare('INSERT INTO messages (lead_id, sender_id, content) VALUES (?, ?, ?)');
if (!$message_stmt) {
    error_log('[Verifier decision] Message insert prepare failed: ' . $conn->error);
    ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Decision was saved, but its activity message could not be recorded.']);
    exit;
}
$message_stmt->bind_param('iis', $lead_id, $final_v_id, $msg);
if (!$message_stmt->execute()) {
    error_log('[Verifier decision] Message insert failed: ' . $message_stmt->error);
    $message_stmt->close();
    ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Decision was saved, but its activity message could not be recorded.']);
    exit;
}
$message_stmt->close();

if ($decision !== 'vm' && !empty($quiz_grade['failed'])) {
    $handoff_db = isset($client_conn) && $client_conn instanceof mysqli ? $client_conn : $conn;
    $create_handoff_table = "CREATE TABLE IF NOT EXISTS closer_failed_questions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lead_id BIGINT UNSIGNED NOT NULL,
        closer_id BIGINT UNSIGNED NULL,
        question TEXT NOT NULL,
        customer_response TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_closer_failed_questions_lead (lead_id),
        INDEX idx_closer_failed_questions_closer (closer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if ($handoff_db->query($create_handoff_table)) {
        $failed_stmt = $handoff_db->prepare('INSERT INTO closer_failed_questions (lead_id, closer_id, question) VALUES (?, ?, ?)');
        if ($failed_stmt) {
            foreach ($quiz_grade['failed'] as $failed_question) {
                $failed_closer_id = $c_id ? (int)$c_id : null;
                $failed_question_text = $failed_question['question'];
                $failed_stmt->bind_param('iis', $lead_id, $failed_closer_id, $failed_question_text);
                $failed_stmt->execute();
            }
            $failed_stmt->close();
        }
    } else {
        error_log('[QC] Failed to create Closer failed-question handoff table: ' . $handoff_db->error);
    }
}

// --------------------------------------------------------------------------
// 3. SYNCHRONOUS EMAILS & NOTIFICATIONS
// --------------------------------------------------------------------------
if (file_exists(__DIR__ . '/../../config/pusher.php')) {
    require_once __DIR__ . '/../../config/pusher.php';
}

if ($decision === 'nu' && $qa_verifier_id && function_exists('notify')) {
    notify($qa_verifier_id, "Lead $name is assigned for QC review.", "verifier/qc.php", $conn);
}

if ($decision == 'nu') {
    $admins = mysqli_query($conn, "SELECT id FROM users WHERE role = 'Admin'");
    while ($adm = mysqli_fetch_assoc($admins)) {
        if (function_exists('notify')) notify($adm['id'], "New Qualified Lead: $name is ready to post.", "admin/posted_leads.php", $conn);
    }
    if ($c_id && function_exists('notify')) {
        notify($c_id, "Congratulations! Lead $name was Verified by $final_v_name and sent to Admin for posting.", "posted_leads.php", $conn);
    }
    if (!empty($raw_email) && function_exists('send_dynamic_email')) {
        send_dynamic_email('Lead Posted', $raw_email, [
            'first_name'    => (string)($raw_first_name ?? ''),
            'customer_name' => (string)($name ?? ''),
            'vertical'      => (string)($lead_data['vertical'] ?? ''),
            'email'         => (string)$raw_email,
            'phone'         => (string)($lead_data['phone'] ?? '')
        ]);
    }
} elseif ($decision == 'reverify') {
    if ($c_id && function_exists('notify')) {
        notify($c_id, "Action Needed: $name sent back for Reverification by $final_v_name.", "manage_lead.php?id=$lead_id", $conn);
    }
} elseif ($decision == 'vm') {
    if ($c_id && function_exists('notify')) {
        notify($c_id, "Your Lead $name is on VM sent back from $final_v_name.", "manage_lead.php?id=$lead_id", $conn);
    }
} elseif ($decision == 'dnq') {
    if ($c_id && function_exists('notify')) {
        notify($c_id, "Lead $name was Disqualified by $final_v_name.", "manage_lead.php?id=$lead_id", $conn);
    }
}

trigger_pusher_event($lead_id, $decision);

if (function_exists('workspace_close_db_connections')) {
    workspace_close_db_connections();
}

// --------------------------------------------------------------------------
// 4. SAFE JSON RESPONSE OUTPUT
// --------------------------------------------------------------------------
ob_end_clean();

header('Content-Type: application/json');
echo json_encode(['status' => 'success', 'message' => 'Decision recorded successfully.']);
if (ob_get_level() > 0) ob_end_flush();
flush();
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
exit;

// ==========================================================================
// HELPER FUNCTIONS
// ==========================================================================

function trigger_pusher_event($lead_id, $decision)
{
    if (function_exists('workspace_pusher_server')) {
        try {
            $pusher = workspace_pusher_server();
            $pusher->trigger('global-updates', 'lead-updated', ['lead_id' => $lead_id, 'decision' => $decision]);
        } catch (Exception $e) {
        }
    }
}
