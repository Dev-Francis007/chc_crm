<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/db.php';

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

$action = (string)($data['action'] ?? '');
$vertical = trim((string)($data['vertical'] ?? ''));
if ($action === 'replace_vertical') {
    $questions = $data['questions'] ?? null;
    if ($vertical === '' || strlen($vertical) > 150 || !is_array($questions) || !$questions) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => 'Invalid quiz mapping']);
        exit;
    }

    $mapped_questions = [];
    foreach ($questions as $question) {
        if (!is_array($question)) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Invalid quiz mapping question']);
            exit;
        }
        $display_question = trim((string)($question['display_question'] ?? ''));
        $hidden_keyword = $question['hidden_keyword'] ?? null;
        if (
            $display_question === '' || strlen($display_question) > 65535
            || ($hidden_keyword !== null && (!is_string($hidden_keyword) || strlen($hidden_keyword) > 1000))
        ) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Invalid quiz mapping question']);
            exit;
        }
        $mapped_questions[] = [
            'display_question' => $display_question,
            'hidden_keyword' => $hidden_keyword === null || trim($hidden_keyword) === '' ? null : trim($hidden_keyword)
        ];
    }

    if (!$conn->begin_transaction()) {
        error_log('[Quiz sync API] Unable to start mapping replacement transaction: ' . $conn->error);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
        exit;
    }

    $delete_stmt = $conn->prepare('DELETE FROM vertical_quiz_questions WHERE vertical = ?');
    if (!$delete_stmt) {
        error_log('[Quiz sync API] Mapping delete prepare failed: ' . $conn->error);
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
        exit;
    }
    $delete_stmt->bind_param('s', $vertical);
    if (!$delete_stmt->execute()) {
        error_log('[Quiz sync API] Mapping delete failed: ' . $delete_stmt->error);
        $delete_stmt->close();
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
        exit;
    }
    $delete_stmt->close();

    $insert_stmt = $conn->prepare(
        'INSERT INTO vertical_quiz_questions (vertical, display_question, hidden_keyword, question_text, question_type, keywords) VALUES (?, ?, ?, ?, ?, ?)'
    );
    if (!$insert_stmt) {
        error_log('[Quiz sync API] Mapping insert prepare failed: ' . $conn->error);
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
        exit;
    }

    $question_type = 'text';
    foreach ($mapped_questions as $question) {
        $display_question = $question['display_question'];
        $hidden_keyword = $question['hidden_keyword'];
        $legacy_keywords = $hidden_keyword ?? '';
        $insert_stmt->bind_param('ssssss', $vertical, $display_question, $hidden_keyword, $display_question, $question_type, $legacy_keywords);
        if (!$insert_stmt->execute()) {
            error_log('[Quiz sync API] Mapping insert failed: ' . $insert_stmt->error);
            $insert_stmt->close();
            $conn->rollback();
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
            exit;
        }
    }
    $insert_stmt->close();
    if (!$conn->commit()) {
        error_log('[Quiz sync API] Mapping replacement commit failed: ' . $conn->error);
        $conn->rollback();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to replace quiz mapping']);
        exit;
    }
    if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
    echo json_encode(['status' => 'success', 'count' => count($mapped_questions)], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$question_id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
if ($question_id === false || $question_id === null || $question_id <= 0) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'Invalid question ID']);
    exit;
}

if ($action === 'delete') {
    $stmt = $conn->prepare('DELETE FROM vertical_quiz_questions WHERE id = ?');
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to prepare question deletion']);
        exit;
    }
    $stmt->bind_param('i', $question_id);
    if (!$stmt->execute()) {
        error_log('[Quiz sync API] Delete failed: ' . $stmt->error);
        $stmt->close();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Unable to delete question']);
        exit;
    }
    $stmt->close();
    echo json_encode(['status' => 'success']);
    exit;
}

$question_text = trim((string)($data['question_text'] ?? ''));
$question_type = (string)($data['question_type'] ?? '');
$keywords = trim((string)($data['keywords'] ?? ''));
$display_question = trim((string)($data['display_question'] ?? $question_text));
$hidden_keyword = $data['hidden_keyword'] ?? $keywords;
if (
    $action !== 'upsert' || $vertical === '' || strlen($vertical) > 150
    || $question_text === '' || strlen($question_text) > 65535
    || !in_array($question_type, ['text', 'yesno'], true)
    || $keywords === '' || strlen($keywords) > 1000
    || $display_question === '' || strlen($display_question) > 65535
    || ($hidden_keyword !== null && (!is_string($hidden_keyword) || strlen($hidden_keyword) > 1000))
) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'Invalid quiz question']);
    exit;
}

$hidden_keyword = $hidden_keyword === null || trim((string)$hidden_keyword) === '' ? null : trim((string)$hidden_keyword);
$stmt = $conn->prepare('INSERT INTO vertical_quiz_questions (id, vertical, display_question, hidden_keyword, question_text, question_type, keywords) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE vertical = VALUES(vertical), display_question = VALUES(display_question), hidden_keyword = VALUES(hidden_keyword), question_text = VALUES(question_text), question_type = VALUES(question_type), keywords = VALUES(keywords)');
if (!$stmt) {
    error_log('[Quiz sync API] Prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to prepare question save']);
    exit;
}
$stmt->bind_param('issssss', $question_id, $vertical, $display_question, $hidden_keyword, $question_text, $question_type, $keywords);
if (!$stmt->execute()) {
    error_log('[Quiz sync API] Upsert failed: ' . $stmt->error);
    $stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to save question']);
    exit;
}
$stmt->close();
if (function_exists('workspace_close_db_connections')) workspace_close_db_connections();
echo json_encode(['status' => 'success', 'id' => $question_id], JSON_INVALID_UTF8_SUBSTITUTE);
