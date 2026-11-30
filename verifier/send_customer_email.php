<?php
require_once '../config/db.php'; // Or wherever your db is
require_once '../config/security.php'; // ADD THIS LINE
protect('Verifier');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $lead_id = (int)($_POST['lead_id'] ?? 0);

    // Generate a unique Customer ID
    $customer_id = 'CHC-' . rand(10000, 99999);

    $update_stmt = $conn->prepare("UPDATE leads SET customer_id = ?, status = 'Waiting on Customer' WHERE id = ?");
    if (!$update_stmt) {
        error_log('[Customer email] Lead update prepare failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to update the lead.');
    }
    $update_stmt->bind_param('si', $customer_id, $lead_id);
    if (!$update_stmt->execute()) {
        error_log('[Customer email] Lead update failed: ' . $update_stmt->error);
        $update_stmt->close();
        http_response_code(500);
        exit('Unable to update the lead.');
    }
    $update_stmt->close();

    // Fetch customer email and first name
    $lead_stmt = $conn->prepare('SELECT first_name, last_name, email FROM leads WHERE id = ?');
    if (!$lead_stmt) {
        error_log('[Customer email] Lead lookup prepare failed: ' . $conn->error);
        http_response_code(500);
        exit('Unable to load the lead.');
    }
    $lead_stmt->bind_param('i', $lead_id);
    if (!$lead_stmt->execute()) {
        error_log('[Customer email] Lead lookup failed: ' . $lead_stmt->error);
        $lead_stmt->close();
        http_response_code(500);
        exit('Unable to load the lead.');
    }
    $lead = $lead_stmt->get_result()->fetch_assoc();
    $lead_stmt->close();
    if (!$lead) {
        http_response_code(404);
        exit('Lead not found.');
    }
    $lead = function_exists('decrypt_fields') ? decrypt_fields($lead) : $lead;

    $to = (string)($lead['email'] ?? '');
    $subject = "Your Consumer Healthcare Compliances Secure Portal Link";
    $body = "Hello " . $lead['first_name'] . " " . $lead['last_name'] . ",\n\n" .
        "Please upload your required documents and ID using our secure portal.\n\n" .
        "Portal Link: https://consumerhealthcarecompliance.com/customer_login.php\n" .
        "Your Customer ID: " . $customer_id . "\n\n" .
        "Your password will be CHC_(4 letters of your first name and 2 letters of your last name with your birth year)\n" .
        "For example, if your name is John Doe and you were born in 1980, your password would be CHC_johdo1980\n\n" .
        "Thank you,\nCHC Verification Team";

    $headers = "From: support@consumerhealthcarecompliance.com\r\n";
    $headers .= "Reply-To: support@consumerhealthcarecompliance.com\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

    // Send the email
    mail($to, $subject, $body, $headers);

    // Log the action in the lead's history
    $v_id = (int)$_SESSION['user_id'];
    $msg = "System: Sent Customer ID ($customer_id) and portal link to email.";
    $message_stmt = $conn->prepare('INSERT INTO messages (lead_id, sender_id, content) VALUES (?, ?, ?)');
    if (!$message_stmt) {
        error_log('[Customer email] Message insert prepare failed: ' . $conn->error);
    } else {
        $message_stmt->bind_param('iis', $lead_id, $v_id, $msg);
        if (!$message_stmt->execute()) {
            error_log('[Customer email] Message insert failed: ' . $message_stmt->error);
        }
        $message_stmt->close();
    }

    // Redirect back to the review page with a success message
    session_write_close();
    header("Location: review_lead.php?id=$lead_id&success=email_sent");
    exit();
} else {
    session_write_close();
    header("Location: index.php");
    exit();
}
