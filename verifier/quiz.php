<?php
require_once '../config/db.php';
require_once '../config/security.php';
require_once __DIR__ . '/quiz_engine.php';
protect('Verifier');

$lead_id = (int)($_GET['id'] ?? $_POST['lead_id'] ?? 0);
$lead_query = mysqli_query($conn, "SELECT l.*, u.username as closer_name FROM leads l LEFT JOIN users u ON l.closer_id = u.id WHERE l.id = '$lead_id'");

if (mysqli_num_rows($lead_query) === 0) {
    die("<div style='padding: 20px;'><h3>Lead Not Found</h3><a href='index.php'>Return</a></div>");
}

$lead = mysqli_fetch_assoc($lead_query);
if ($lead['verifier_id'] != $_SESSION['user_id']) {
    header("Location: index.php?error=unauthorized");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_quiz'])) {
    header('Content-Type: application/json');
    $reset_stmt = $conn->prepare('UPDATE leads SET quiz_progress = NULL WHERE id = ? AND verifier_id = ?');
    if (!$reset_stmt) {
        http_response_code(500);
        echo json_encode(['status' => 'error']);
        exit;
    }
    $reset_stmt->bind_param('ii', $lead_id, $_SESSION['user_id']);
    $reset_ok = $reset_stmt->execute();
    $reset_stmt->close();
    if (!$reset_ok) http_response_code(500);
    echo json_encode(['status' => $reset_ok ? 'success' : 'error']);
    exit;
}

$lead = decrypt_fields($lead);

// Fetch existing progress if any
$quiz_progress = json_decode($lead['quiz_progress'] ?? '{}', true);
if (!is_array($quiz_progress)) $quiz_progress = [];
$stored_answers = is_array($quiz_progress['userAnswers'] ?? null) ? $quiz_progress['userAnswers'] : [];
$quiz_progress['userAnswers'] = [];
foreach ($stored_answers as $key => $answer) {
    if (is_array($answer) && array_key_exists('selected', $answer)) {
        $quiz_progress['userAnswers'][$key] = ['selected' => $answer['selected']];
    }
}
$app_text = $lead['application_text'] ?? '';
$quizData = verifier_build_quiz($lead);
$publicQuizData = array_map(function ($question) {
    unset($question['correct']);
    return $question;
}, $quizData);

// =========================================================
// AJAX HANDLERS
// =========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_quiz_progress'])) {
    $progress = [
        'currentQ' => (int)$_POST['currentQ'],
        'score' => (int)$_POST['score'],
        'userAnswers' => json_decode($_POST['userAnswers'] ?? '{}', true),
        'extraAnswers' => json_decode($_POST['extraAnswers'] ?? '{}', true)
    ];
    $progress_data = json_encode($progress);
    $stmt = $conn->prepare('UPDATE leads SET quiz_progress = ? WHERE id = ? AND verifier_id = ?');
    $stmt->bind_param('sii', $progress_data, $lead_id, $_SESSION['user_id']);
    $stmt->execute();
    $stmt->close();
    exit(json_encode(["status" => "success"]));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['grade_quiz'])) {
    $answers = json_decode($_POST['userAnswers'] ?? '{}', true);
    $extra = json_decode($_POST['extraAnswers'] ?? '{}', true);
    $grade = verifier_grade_quiz($quizData, is_array($answers) ? $answers : [], is_array($extra) ? $extra : []);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'success',
        'score' => $grade['score'],
        'total' => $grade['total'],
        'full_report' => $grade['full_report'],
        'report' => $grade['report'],
    ]);
    exit;
}

// Helper for Web Paths
function getWebPath($db_path)
{
    $path = trim((string)$db_path);
    if ($path === '') return '';

    $path = str_replace('\\', '/', $path);
    $path = preg_replace('~^https?://[^/]+/?~i', '', $path);
    if (preg_match('~(?:^|/)(mat-upload/|workspace/uploads/|uploads/)~i', $path, $matches, PREG_OFFSET_CAPTURE)) {
        $path = substr($path, $matches[1][1]);
    }
    $path = preg_replace('~^(?:(?:\.\.?)/|/)+~', '', $path);

    return 'https://consumerhealthcarecompliance.com/' . $path;
}

function getAdditionalDocList($lead): array
{
    $candidate_keys = [
        'additional_records' => 'Additional Record',
        'document_path'      => 'Signed Document',
        'additional_docs_json' => 'Additional Doc',
        'additional_documents_json' => 'Additional Doc',
        'extra_docs_json'    => 'Additional Doc',
        'additional_docs'    => 'Additional Doc',
        'additional_documents' => 'Additional Doc',
        'documents_json'     => 'Document',
        'uploaded_docs_json' => 'Document'
    ];

    $docs = [];
    foreach ($candidate_keys as $key => $source_label) {
        if (!array_key_exists($key, $lead) || $lead[$key] === null) {
            continue;
        }
        $raw = $lead[$key];
        if (is_array($raw)) {
            $items = $raw;
        } else {
            $trimmed = trim((string)$raw);
            if ($trimmed === '' || $trimmed === '[]' || $trimmed === 'null') {
                continue;
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = $decoded;
            } elseif (preg_match('/[\r\n,]/', $trimmed) && !preg_match('~^https?://~i', $trimmed)) {
                $items = preg_split('/[\r\n,]+/', $trimmed) ?: [];
            } else {
                $items = [$trimmed];
            }
        }

        foreach ($items as $item) {
            $path = is_array($item)
                ? trim((string)($item['path'] ?? $item['document_path'] ?? $item['url'] ?? $item['file_path'] ?? $item['doc_path'] ?? ''))
                : (is_string($item) ? trim($item) : '');
            if ($path === '') {
                continue;
            }
            $clean_path = parse_url($path, PHP_URL_PATH) ?: $path;
            $label = is_array($item) && !empty($item['name'])
                ? (string)$item['name']
                : basename($clean_path);
            $ext = strtolower(pathinfo($clean_path, PATHINFO_EXTENSION));
            $type = match ($ext) {
                'pdf' => 'PDF',
                'doc', 'docx' => 'DOC',
                'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp' => 'Image',
                default => ($ext !== '' ? strtoupper($ext) : 'File')
            };
            $url = getWebPath($path);
            if ($url === '') {
                continue;
            }
            $docs[$url] = [
                'label' => $label,
                'type'  => $source_label . ' · ' . $type,
                'url'   => $url
            ];
        }
    }

    return array_values($docs);
}

// Fetch Dynamic IDs specifically for the Ajax live-refresh
if ($_SERVER['REQUEST_METHOD'] == 'GET' && isset($_GET['fetch_ids'])) {
    $q = mysqli_query($conn, "SELECT id_front_path, id_back_path FROM leads WHERE id = '$lead_id'");
    if ($row = mysqli_fetch_assoc($q)) {
        echo json_encode([
            "front" => getWebPath($row['id_front_path'] ?? ''),
            "back" => getWebPath($row['id_back_path'] ?? '')
        ]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['fetch_status'])) {
    header('Content-Type: application/json');
    $status_stmt = $conn->prepare('SELECT status FROM leads WHERE id = ? AND verifier_id = ? LIMIT 1');
    if (!$status_stmt) {
        http_response_code(500);
        echo json_encode(['status' => 'error']);
        exit;
    }
    $status_stmt->bind_param('ii', $lead_id, $_SESSION['user_id']);
    $status_stmt->execute();
    $status_row = $status_stmt->get_result()->fetch_assoc();
    $status_stmt->close();
    if (!$status_row) {
        http_response_code(404);
        echo json_encode(['status' => 'error']);
        exit;
    }
    echo json_encode(['status' => $status_row['status']]);
    exit;
}

// Prepare strings
$raw_name = trim((string)($lead['customer_name'] ?? ''));
if ($raw_name === '') {
    $raw_name = trim((string)($lead['first_name'] ?? '') . ' ' . (string)($lead['last_name'] ?? ''));
}
$name = htmlspecialchars($raw_name !== '' ? $raw_name : 'N/A', ENT_QUOTES, 'UTF-8');
$first_name = htmlspecialchars((string)($lead['first_name'] ?? ''), ENT_QUOTES, 'UTF-8');
$phone_raw = trim((string)($lead['phone'] ?? ''));
$phone = htmlspecialchars($phone_raw !== '' ? $phone_raw : 'N/A', ENT_QUOTES, 'UTF-8');
$phone_dial = htmlspecialchars($phone_raw, ENT_QUOTES, 'UTF-8');
$email_raw = trim((string)($lead['email'] ?? ''));
$email = htmlspecialchars($email_raw !== '' ? $email_raw : 'N/A', ENT_QUOTES, 'UTF-8');

$address_parts = array_filter([
    trim((string)($lead['address'] ?? ''), " \t\n\r\0\x0B,"),
    trim((string)($lead['city'] ?? ''), " \t\n\r\0\x0B,"),
    trim((string)($lead['state'] ?? ''), " \t\n\r\0\x0B,"),
    trim((string)($lead['zip_code'] ?? ''), " \t\n\r\0\x0B,")
], static fn($part) => $part !== '');
$address_formatted = implode(', ', $address_parts);
$address = htmlspecialchars($address_formatted !== '' ? $address_formatted : 'N/A', ENT_QUOTES, 'UTF-8');
$dob = !empty($lead['dob']) ? date('M d, Y', strtotime($lead['dob'])) : 'N/A';

$id_front_web = getWebPath(!empty($lead['id_front_path']) ? $lead['id_front_path'] : '');
$id_back_web  = getWebPath(!empty($lead['id_back_path']) ? $lead['id_back_path'] : '');
$additional_docs = getAdditionalDocList($lead);
$recordings = json_decode($lead['recordings_json'] ?? '[]', true);
if (!is_array($recordings)) $recordings = [];
$recordings = array_values(array_filter($recordings, 'is_string'));
$audio_uploaded = !empty($recordings);

include 'includes/header.php';
?>

<style>
    .quiz-card {
        background: white;
        padding: 40px;
        border-radius: 12px;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
        border: 1px solid #E5E7EB;
        margin-bottom: 20px;
    }

    .quiz-btn,
    .quiz-input {
        display: block;
        width: 100%;
        padding: 15px 20px;
        margin-bottom: 12px;
        border: 2px solid #E5E7EB;
        border-radius: 8px;
        background: #F9FAFB;
        font-size: 15px;
        text-align: left;
        color: #1F2937;
        font-weight: 500;
        font-family: inherit;
        box-sizing: border-box;
    }

    .quiz-btn {
        cursor: pointer;
        transition: all 0.2s ease;
    }

    .quiz-btn:hover:not(:disabled) {
        border-color: #2563EB;
        background: #f0f4f8;
    }

    .quiz-btn:disabled {
        cursor: not-allowed;
        opacity: 0.7;
    }

    .quiz-input {
        outline: none;
        transition: border-color 0.2s ease;
    }

    .quiz-input:focus {
        border-color: #2563EB;
    }

    .quiz-autocomplete {
        position: relative;
        margin-bottom: 12px;
    }

    .quiz-autocomplete .quiz-input {
        display: block;
        margin-bottom: 0;
    }

    .quiz-autocomplete-menu {
        margin-top: 5px;
        color: #1f2937;
        font-size: 13px;
    }

    .quiz-autocomplete-option {
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        padding: 8px 12px;
        background: white;
        color: #1f2937;
        font: inherit;
        text-align: left;
        cursor: pointer;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.12);
    }

    .app-result-box {
        background: #111827;
        color: #f8f9fa;
        padding: 30px;
        border-radius: 8px;
        font-family: monospace;
        font-size: 14px;
        line-height: 1.8;
        white-space: pre-wrap;
    }

    .additional-docs-btn {
        background: #0f172a;
        color: #ffffff;
        border: none;
        padding: 9px 14px;
        border-radius: 6px;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .additional-docs-btn:hover {
        background: #1e293b;
    }

    .additional-doc-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 12px 14px;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        background: #f8fafc;
        color: #0f172a;
        text-decoration: none;
        font-size: 14px;
        font-weight: 600;
    }

    .additional-doc-item:hover {
        border-color: #2563eb;
        background: #eff6ff;
    }

    .additional-doc-badge {
        background: #dbeafe;
        color: #1d4ed8;
        padding: 3px 8px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        white-space: nowrap;
    }
</style>

<div style="max-width: 1000px; margin: 40px auto; padding-bottom: 100px;">

    <!-- Top Display Banner -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
        <a href="review_lead.php?id=<?= $lead_id ?>" style="text-decoration: none; color: #6B7280; font-weight: bold;">&larr; Back to App Review</a>
        <span style="background: #e8f0fe; color: #2563EB; padding: 5px 12px; border-radius: 20px; font-size: 12px; font-weight: bold;">Live Call: <?= $name ?></span>
        <button id="reset-quiz-top" type="button" class="btn" style="background: #b91c1c; color: white;">Reset Quiz</button>
    </div>

    <!-- Customer Information & Live ID Fetcher -->
    <div style="display: flex; flex-wrap: wrap; gap: 20px; margin-bottom: 20px;">
        <!-- Left: Customer Info (Stacked vertically) -->
        <div class="card" style="flex: 1; min-width: 280px; background: white; padding: 20px; border-radius: 12px; border: 1px solid #E5E7EB; box-shadow: 0 4px 15px rgba(0,0,0,0.05);">
            <h4 style="margin-top: 0; color: #0f172a; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px;">Customer Information</h4>
            <div style="display: flex; flex-direction: column; gap: 10px; font-size: 14px; color: #334155;">
                <div><strong>Customer Name:</strong> <?= $name ?></div>
                <div><strong>Phone Number:</strong> <span class="click-to-call" data-phone="<?= $phone_dial ?>" style="cursor: pointer;" title="Double-click to call"><?= $phone ?></span></div>
                <div style="overflow-wrap: anywhere;"><strong>Email:</strong> <?= $email ?></div>
                <div style="overflow-wrap: anywhere;"><strong>Address:</strong> <?= $address ?></div>
                <div><strong>DOB:</strong> <?= $dob ?></div>
            </div>
        </div>

        <!-- Right: Live ID Container + Additional Docs Button -->
        <div class="card" id="id-display-container" style="flex: 1.5; min-width: 300px; display: flex; flex-direction: column; justify-content: space-between; gap: 15px; background: white; padding: 15px; border-radius: 12px; border: 1px solid #E5E7EB; box-shadow: 0 4px 15px rgba(0,0,0,0.05);">
            <div style="display: flex; flex-wrap: wrap; gap: 15px; justify-content: center; align-items: center; flex: 1;">
                <?php if (!empty($id_front_web)): ?>
                    <div style="text-align: center;">
                        <span style="font-size: 11px; font-weight: bold; color: #64748b; text-transform: uppercase;">ID Front</span><br>
                        <a href="<?= htmlspecialchars($id_front_web) ?>" target="_blank" rel="noopener noreferrer">
                            <img src="<?= htmlspecialchars($id_front_web) ?>" style="max-height: 140px; max-width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; margin-top: 5px; object-fit: contain;">
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (!empty($id_back_web)): ?>
                    <div style="text-align: center;">
                        <span style="font-size: 11px; font-weight: bold; color: #64748b; text-transform: uppercase;">ID Back</span><br>
                        <a href="<?= htmlspecialchars($id_back_web) ?>" target="_blank" rel="noopener noreferrer">
                            <img src="<?= htmlspecialchars($id_back_web) ?>" style="max-height: 140px; max-width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; margin-top: 5px; object-fit: contain;">
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (empty($id_front_web) && empty($id_back_web)): ?>
                    <div style="color: #64748b; font-weight: bold; text-align: center;">
                        No ID documents uploaded yet.<br>
                        <button type="button" onclick="refreshIDs()" class="btn" style="margin-top: 10px; background: #f1f5f9; color: #0f172a; border: 1px solid #cbd5e1; padding: 6px 12px; font-size: 11px; border-radius: 4px; cursor: pointer;">
                            <i class="fas fa-sync-alt"></i> Refresh IDs
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; align-items: center; border-top: 1px solid #f1f5f9; padding-top: 12px;">
                <button type="button" onclick="openAdditionalDocsModal()" class="additional-docs-btn">
                    <i class="fas fa-folder-open"></i> Additional Docs (<?= count($additional_docs) ?>)
                </button>
                <?php if (!empty($lead['id_upload_token']) || !empty($lead['id_front_path']) || !empty($lead['id_back_path'])): ?>
                    <button type="button" class="delete-id-documents btn" style="background: #b91c1c; color: white; padding: 9px 14px; font-size: 12px; border-radius: 6px;">Delete ID Documents</button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ==================== STEP 1 ==================== -->
    <div id="step-1" class="quiz-card" style="display: none;">
        <h3 style="color: #0f172a; margin-top: 0; border-bottom: 2px solid #f0f0f0; padding-bottom: 10px;">Step 1: Opening Script</h3>
        <div style="background: #f8fafc; padding: 20px; border-radius: 8px; border: 1px solid #cbd5e1; margin-bottom: 20px; font-size: 15px; line-height: 1.6; color: #1e293b;">
            <p><strong>Hi, may I speak with <?= $name ?>?</strong></p>
            <p>Hi <?= $first_name ?>, my name is <?= htmlspecialchars($_SESSION['username']) ?>, and I’m calling from Consumer Healthcare Compliance.</p>
            <p>We received the information you submitted regarding a potential claim involving <strong><?= htmlspecialchars($lead['vertical'] ?? 'your claim') ?></strong>. We’re calling to collect a few additional details so we can prepare your file for attorney review.</p>
            <p><strong>Is this a good time to talk?</strong></p>
            <p>Before we get started, I also want to let you know that this call may be recorded for quality assurance and training purposes.<br>Thank you.</p>
        </div>

        <div style="margin-bottom: 25px;">
            <label style="font-weight: bold; color: #1e293b; display: block; margin-bottom: 10px;">To begin, are you submitting this claim on your own behalf, or are you providing information on behalf of someone else?</label>
            <div style="display: flex; gap: 20px;">
                <label style="cursor: pointer; background: #f1f5f9; padding: 10px 20px; border-radius: 6px; border: 1px solid #cbd5e1;"><input type="radio" name="behalf" value="Myself"> Myself</label>
                <label style="cursor: pointer; background: #f1f5f9; padding: 10px 20px; border-radius: 6px; border: 1px solid #cbd5e1;"><input type="radio" name="behalf" value="Loved Ones"> Loved Ones</label>
            </div>
        </div>

        <div style="background: #f8fafc; padding: 20px; border-radius: 8px; border: 1px solid #cbd5e1; margin-bottom: 20px; font-size: 15px; line-height: 1.6; color: #1e293b;">
            <p>To make sure we have your contact information correctly, could you please confirm your current mailing address, email address, and date of birth?</p>
            <p><em>(Wait for confirmation)</em> Thank you for confirming that.</p>
        </div>

        <div style="margin-bottom: 30px;">
            <label style="font-weight: bold; color: #1e293b; display: block; margin-bottom: 10px;">Is this the best phone number for us to reach you if we need to contact you regarding your claim?</label>
            <input type="text" id="best_phone" placeholder="Enter alternative number if provided..." class="quiz-input" style="max-width: 400px;">
        </div>

        <button onclick="goToStep2Intro()" class="btn" style="background: #2563EB; color: white; padding: 12px 30px; font-size: 16px; border-radius: 8px; width: 100%;">Next: Proceed to Questions</button>
    </div>

    <!-- ==================== STEP 2 (INTRO) ==================== -->
    <div id="step-2-intro" class="quiz-card" style="display:none; text-align: center; padding: 60px 40px;">
        <div style="width: 80px; height: 80px; background: #e8f0fe; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px auto;">
            <span style="font-size: 35px;"><i class="fas fa-clipboard-list" style="color: #2563EB;"></i></span>
        </div>
        <h3 style="color: #0f172a; font-size: 24px; margin-bottom: 15px;">Step 2: Case Verification</h3>
        <p style="color: #475569; font-size: 16px; margin-bottom: 30px;">
            <strong>Script:</strong> "I’d like to ask you a few questions about your situation so we can make sure we have the necessary information in your file."
        </p>
        <div style="display: flex; justify-content: center; gap: 15px; flex-wrap: wrap;">
            <button onclick="startQuiz()" class="btn" style="background: #28a745; font-size: 16px; padding: 12px 30px; border-radius: 30px; color: white; border: none; cursor: pointer; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">Continue with Questions</button>
            <button onclick="showCallback()" class="btn" style="background: #f59e0b; font-size: 16px; padding: 12px 30px; border-radius: 30px; color: white; border: none; cursor: pointer; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">Schedule Callback</button>
        </div>
        <div id="quiz-callback-box" style="display:none; margin-top: 30px; background: #f8fafc; border: 1px solid #cbd5e1; padding: 20px; border-radius: 8px; max-width: 400px; margin-left: auto; margin-right: auto;">
            <form id="quiz-callback-form" action="../api/v1/process_decision.php" method="POST" style="display: flex; flex-direction: column; gap: 15px;">
                <input type="hidden" name="lead_id" value="<?= $lead_id ?>">
                <input type="hidden" name="decision" value="cb">
                <input type="datetime-local" name="cb_time" class="quiz-input" style="padding: 10px;" required>
                <select name="callback_timezone" class="quiz-input" style="padding: 10px;" required>
                    <option value="EST">EST (Eastern)</option>
                    <option value="CST">CST (Central)</option>
                    <option value="MST">MST (Mountain)</option>
                    <option value="PST">PST (Pacific)</option>
                    <option value="IST">IST (India)</option>
                </select>
                <button type="submit" class="btn" style="background: #0f172a; color: white; padding: 12px; border-radius: 6px;">Confirm Callback</button>
            </form>
        </div>
    </div>

    <!-- ==================== STEP 2 (QUIZ) ==================== -->
    <div id="quiz-screen" class="quiz-card" style="display: none;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 2px solid #f0f0f0; padding-bottom: 15px;">
            <span style="font-weight: bold; color: #0f172a;" id="q-counter">Question 1</span>
        </div>
        <h3 id="q-text" style="color: #1F2937; margin-bottom: 25px; font-size: 20px; line-height: 1.4;">Question Text</h3>
        <div id="options-container"></div>
        <button id="next-btn" onclick="nextQuestion()" class="btn" style="display: none; margin-top: 30px; width: 100%; padding: 15px; font-size: 16px; border:none; border-radius:8px; cursor:pointer; background: #2563EB; color: white;"></button>
        <button id="reset-quiz-bottom" type="button" class="btn" style="margin-top: 14px; background: #b91c1c; color: white;">Reset Quiz</button>
    </div>

    <!-- ==================== STEP 3 (RESULTS & CLOSING) ==================== -->
    <div id="result-screen" style="display: none;">
        <div class="card" style="margin-bottom: 20px; background: white; padding: 30px; border-radius: 12px; border: 1px solid #E5E7EB;">
            <h3 style="color: #0f172a; margin-top: 0;">Step 3: Closing &amp; ID Upload Instructions</h3>
            <div style="color: #334155; line-height: 1.7;">
                <p>We’re just at the final steps, I’ll quickly walk you through what you need to do next.</p>
                <p>You will receive a secure link by text message to the phone number you provided. This link will allow you to submit your government-issued ID through the attorney’s secure portal.<br>
                    Once you receive the link, please open it and follow the instructions on the screen.</p>
                <p>The portal may ask for your permission to access and verify the information you previously provided. Please review the information carefully and confirm that everything is accurate before proceeding.</p>
                <p>Once you have confirmed your information, look for the section labeled “Upload Government-Issued ID” and select “Start.”<br>
                    You will then have two options to upload your ID:</p>
                <ul>
                    <li><strong>Take a Photo:</strong> Select the camera option and take a clear picture of your government-issued ID.</li>
                    <li><strong>Upload a Photo:</strong> If you already have a clear picture saved on your device, select the “Browse” option and upload the image.</li>
                </ul>
                <p>Please make sure the image of your ID is clear, fully visible, and free from glare, reflections, or blur.<br>
                    When taking the photo, please hold the ID in the palm of your hand as instructed by the portal, and make sure all information on the ID is clearly readable.<br>
                    Once the upload is successfully completed, you can Close the portal.</p>
                <p>Based on the information you've provided, we will submit your file to our Attorney Review Department for further review.<br>
                    If additional information is needed, someone from the appropriate department may contact you.<br>
                    Please keep any relevant medical records or supporting documentation available in case they are requested during the review process.</p>
                <p>Thank you for taking the time to speak with me and for providing the requested information to Consumer Healthcare Compliance.<br>
                    We appreciate your time and cooperation.<br>
                    <strong>Have a great day, <?= $name ?>.</strong>
                </p>
            </div>
        </div>
        <div class="card" style="margin-bottom: 20px; background: white; padding: 30px; border-radius: 12px; border: 1px solid #E5E7EB;">
            <h3 style="color: #0f172a; margin-top: 0; border-bottom: 1px solid #eee; padding-bottom: 10px;">Step 3: Verification Complete</h3>

            <div style="text-align: center; margin-top: 10px; margin-bottom: 20px;">
                <h1 id="score-display" style="color: #0f172a; font-size: 30px; margin: 5px 0;">Final Score: 0/0</h1>
            </div>

            <div style="background: #111827; color: #f8f9fa; padding: 30px; border-radius: 8px; font-family: monospace; font-size: 14px; line-height: 1.8;">
                <h4 style="color: #cbd5e1; margin-top: 0; border-bottom: 1px solid #334155; padding-bottom: 10px; margin-bottom: 15px;">Graded Application Report</h4>
                <div id="graded-application" style="white-space: pre-wrap; overflow-wrap: break-word;"></div>
            </div>
            <button type="button" id="save-report-btn" class="btn btn-primary" onclick="openSaveReportModal()" style="width: 100%; margin-top: 15px;">Save Report</button>

            <div style="text-align: center; margin-top: 30px; padding-top: 25px; border-top: 1px dashed #cbd5e1;">
                <h4 style="margin-bottom: 15px; color: #0f172a; font-weight: bold;">Post-Call Actions</h4>

                <!-- ID Link Generation -->
                <?php if (!empty($lead['id_upload_token'])): ?>
                    <div id="id-link-container" style="background: #e8f0fe; padding: 15px; border-radius: 8px; margin-bottom: 15px;">
                        <p style="margin:0; font-size: 13px; font-weight:bold; color: #0A2540;">Secure ID Upload Link Generated:</p>
                        <input type="text" id="id-upload-url" readonly value="https://consumerhealthcarecompliance.com/uploads?token=<?= htmlspecialchars($lead['id_upload_token']) ?>" style="width:100%; padding:10px; margin-top:8px; margin-bottom:10px; border-radius:6px; border:1px solid #ccc; font-size:12px; font-family:monospace; text-align: center;" onclick="this.select();">
                        <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
                            <button type="button" id="copySmsTemplate" class="btn">Copy Message to Clipboard</button>
                            <button type="button" id="regenerateIdLinkBtn" onclick="regenerateIdLink()" class="btn" style="background: #f59e0b; color: #0f172a; font-weight: bold;">
                                <i class="fas fa-sync-alt"></i> Regenerate Link
                            </button>
                        </div>
                    </div>
                <?php else: ?>
                    <div id="id-generate-section" style="margin-bottom: 15px;">
                        <button type="button" onclick="generateIdLink()" class="btn" style="background: #2563eb; color: white; padding: 12px 25px; font-weight: bold; border-radius: 6px; border: none; cursor: pointer;">
                            <i class="fas fa-link"></i> Generate Secure ID Upload Link
                        </button>
                    </div>
                    <div id="id-link-container" style="display:none; background: #e8f0fe; padding: 15px; border-radius: 8px; margin-bottom: 15px;">
                        <p style="margin:0; font-size: 13px; font-weight:bold; color: #0A2540;">Secure ID Upload Link:</p>
                        <input type="text" id="id-upload-url" readonly style="width: 100%; padding: 12px; margin-bottom:10px; border: 1px solid #ccc; border-radius: 6px; font-family: monospace; font-size: 14px; text-align: center;" onclick="this.select();">
                        <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
                            <button type="button" id="copySmsTemplate" class="btn">Copy Message to Clipboard</button>
                            <button type="button" id="regenerateIdLinkBtn" onclick="regenerateIdLink()" class="btn" style="background: #f59e0b; color: #0f172a; font-weight: bold;">
                                <i class="fas fa-sync-alt"></i> Regenerate Link
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Audio Upload for QC -->
                <div style="padding: 20px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px;">
                    <h4 style="margin-top: 0; margin-bottom: 15px; color: #0f172a; font-weight: bold;"><i class="fas fa-file-audio"></i> Upload Call Recording (For QA Check)</h4>
                    <div id="audio-upload-container">
                        <input type="file" id="recordings" name="recordings[]" multiple accept="audio/*" class="input-style" <?= $audio_uploaded ? '' : 'required' ?> style="margin-bottom: 10px; max-width: 300px;">
                        <div id="audio-preview-list" style="display: grid; gap: 10px; margin-bottom: 12px;">
                            <?php foreach ($recordings as $recording_path): ?>
                                <audio controls preload="metadata" src="<?= htmlspecialchars(getWebPath($recording_path)) ?>" style="width: 100%;"></audio>
                            <?php endforeach; ?>
                        </div>
                        <textarea id="call-transcription" name="call_transcription" placeholder="Paste call transcription here..." rows="6" style="display:block; width:100%; box-sizing:border-box; margin-bottom:12px; padding:10px;"><?= htmlspecialchars($lead['call_transcription'] ?? '') ?></textarea>
                        <button type="button" onclick="uploadQaAudio()" class="btn" style="background: #10b981; color: white; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer;">Save Recording &amp; Transcription</button>
                    </div>
                    <p id="audio-upload-status" style="margin-top: 10px; font-size: 13px; font-weight: bold;"><?= $audio_uploaded ? 'Call recording already uploaded.' : '' ?></p>
                </div>
            </div>
        </div>

        <!-- Final Decision Router -->
        <div class="card" style="background: white; padding: 30px; border-radius: 12px; border: 1px solid #E5E7EB;">
            <h3 style="margin-top: 0; color: #0f172a; border-bottom: 1px solid #eee; padding-bottom: 10px;">Final Decision & Routing</h3>
            <form id="final-decision-form">
                <input type="hidden" name="lead_id" value="<?= $lead_id ?>">
                <input type="hidden" name="score" id="form-score" value="">
                <input type="hidden" name="verifier_application_text" id="verifier_application_text" value="">

                <div style="margin-top: 15px; padding: 15px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px;">
                    <label style="display: block; font-weight: bold; font-size: 13px; color: #475569; margin-bottom: 8px;">Receptionist Name (Required)</label>
                    <input type="text" name="actual_verifier_name" value="<?= htmlspecialchars($_SESSION['username']) ?>" readonly required style="width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 6px; font-size: 14px;">
                </div>

                <div id="final-decision-buttons" style="display: flex; gap: 15px; margin-top: 20px;">
                    <button type="button" value="dnq" onclick="submitFinal('dnq')" class="btn" style="background:#dc3545; flex:1; font-weight: bold; font-size: 15px; padding: 15px; color: white; border:none; border-radius:6px; cursor:pointer;">DNQ</button>
                    <button type="button" value="reverify" onclick="submitFinal('reverify')" class="btn" style="background:#ffc107; flex:1; font-weight: bold; font-size: 15px; padding: 15px; color: black; border:none; border-radius:6px; cursor:pointer;">QC needed</button>
                    <button type="button" value="nu" onclick="submitFinal('nu')" class="btn" style="background:#2563eb; flex:1; font-weight: bold; font-size: 15px; padding: 15px; color: white; border:none; border-radius:6px; cursor:pointer;">Finalize &amp; Post to Admin</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ADDITIONAL DOCS MODAL -->
    <div id="additionalDocsModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(2px); padding: 16px;">
        <div style="background: white; padding: 25px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15); width: 100%; max-width: 560px; max-height: 85vh; display: flex; flex-direction: column; text-align: left;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px;">
                <h3 style="margin: 0; color: #0A2540; font-size: 18px;">Additional Documents Uploaded</h3>
                <button type="button" onclick="closeAdditionalDocsModal()" style="background:none; border:none; font-size: 24px; color:#94a3b8; cursor:pointer; line-height: 1;">&times;</button>
            </div>
            <div style="overflow-y: auto; display: flex; flex-direction: column; gap: 10px;">
                <?php if (empty($additional_docs)): ?>
                    <p style="margin: 0; color: #64748b; font-size: 14px;">No additional documents uploaded for this lead.</p>
                <?php else: ?>
                    <?php foreach ($additional_docs as $doc): ?>
                        <a href="<?= htmlspecialchars($doc['url'], ENT_QUOTES, 'UTF-8') ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            onclick="openExternalDoc(event, this.href)"
                            class="additional-doc-item">
                            <span style="display: flex; align-items: center; gap: 10px; overflow-wrap: anywhere;">
                                <i class="fas fa-file-alt" style="color: #2563eb;"></i>
                                <span><?= htmlspecialchars($doc['label'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="additional-doc-badge"><?= htmlspecialchars($doc['type'], ENT_QUOTES, 'UTF-8') ?> &nearr;</span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div style="display: flex; justify-content: flex-end; margin-top: 18px; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                <button type="button" onclick="closeAdditionalDocsModal()" class="btn" style="background: #e2e8f0; color: #1e293b; padding: 9px 18px; border-radius: 6px; font-weight: bold; border: none; cursor: pointer;">Close</button>
            </div>
        </div>
    </div>

    <!-- SAVE REPORT MODAL -->
    <div id="saveReportModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(2px);">
        <div style="background: white; padding: 25px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1); width: 100%; max-width: 500px; text-align: left;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <h3 style="margin: 0; color: #0A2540; font-size: 18px;">Save Verification Report</h3>
                <button type="button" onclick="closeSaveReportModal()" style="background:none; border:none; font-size: 24px; color:#94a3b8; cursor:pointer;">&times;</button>
            </div>
            <p style="color: #64748B; font-size: 13px; margin-top: 0; margin-bottom: 15px;">You can add an optional comment for the Admin and Closer before sending this report.</p>
            <textarea id="saveReportComment" class="input-style" rows="4" placeholder="Type your comment here (optional)..." style="width: 100%; box-sizing: border-box; margin-bottom: 20px; font-family: inherit; font-size: 13px; padding: 12px;"></textarea>
            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeSaveReportModal()" class="btn" style="background: #e2e8f0; color: #1e293b; padding: 10px 20px; border-radius: 6px; font-weight: bold; border: none; cursor: pointer;">Cancel</button>
                <button type="button" id="confirmSaveReportBtn" onclick="submitSaveReport()" class="btn" style="background: #2563eb; color: white; padding: 10px 20px; border-radius: 6px; font-weight: bold; border: none; cursor: pointer;">Send Report</button>
            </div>
        </div>
    </div>

    <script>
        const quizData = <?= json_encode($publicQuizData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        const quizProgress = <?= json_encode($quiz_progress) ?>;
        const customerFirstName = <?= json_encode($lead['first_name'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        let qaAudioUploaded = <?= $audio_uploaded ? 'true' : 'false' ?>;
        let gradeReady = false;

        let currentQ = (quizProgress && typeof quizProgress.currentQ === 'number') ? quizProgress.currentQ : 0;
        let score = (quizProgress && typeof quizProgress.score === 'number') ? quizProgress.score : 0;
        let userAnswers = Object.assign({}, (quizProgress && quizProgress.userAnswers) ? quizProgress.userAnswers : {});
        let extraAnswers = Object.assign({}, (quizProgress && quizProgress.extraAnswers) ? quizProgress.extraAnswers : {});
        let hasUnsavedChanges = false;

        // Initialization Routing
        window.addEventListener('load', function() {
            const startAtQuestionOne = new URLSearchParams(window.location.search).get('start_quiz') === '1';
            if (startAtQuestionOne && quizData.length > 0) {
                currentQ = 0;
                document.getElementById('quiz-screen').style.display = 'block';
                loadQuestion();
                window.history.replaceState({}, document.title, 'quiz.php?id=<?= $lead_id ?>');
            } else if (currentQ > 0 && currentQ < quizData.length) {
                document.getElementById('quiz-screen').style.display = 'block';
                loadQuestion();
            } else if (currentQ >= quizData.length && quizData.length > 0) {
                showResults();
            } else {
                document.getElementById('step-1').style.display = 'block';
            }
            setInterval(() => {
                if (hasUnsavedChanges) {
                    saveQuizProgress(true);
                    hasUnsavedChanges = false;
                }
            }, 30000);
        });

        function openAdditionalDocsModal() {
            document.getElementById('additionalDocsModal').style.display = 'flex';
        }

        function closeAdditionalDocsModal() {
            document.getElementById('additionalDocsModal').style.display = 'none';
        }

        function openExternalDoc(event, url) {
            if (!url) return;
            if (window.electronAPI && typeof window.electronAPI.openExternal === 'function') {
                event.preventDefault();
                window.electronAPI.openExternal(url);
                return;
            }
            if (window.require) {
                try {
                    const {
                        shell
                    } = window.require('electron');
                    if (shell && typeof shell.openExternal === 'function') {
                        event.preventDefault();
                        shell.openExternal(url);
                        return;
                    }
                } catch (e) {}
            }
            const win = window.open(url, '_blank', 'noopener,noreferrer');
            if (win) {
                event.preventDefault();
            }
        }

        document.getElementById('additionalDocsModal')?.addEventListener('click', function(event) {
            if (event.target === this) closeAdditionalDocsModal();
        });

        // ----------------------------------------------------
        // LIVE ID REFRESH LOGIC
        // ----------------------------------------------------
        function refreshIDs() {
            const btn = document.querySelector('button[onclick="refreshIDs()"]');
            if (btn) btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Checking...';

            fetch('quiz.php?id=<?= $lead_id ?>&fetch_ids=1')
                .then(r => r.json())
                .then(data => {
                    window.location.reload();
                });
        }

        function deleteIDDocuments() {
            if (!confirm('Delete the uploaded ID documents so the customer can re-upload using the same link?')) return;
            const fd = new FormData();
            fd.append('lead_id', '<?= $lead_id ?>');
            fetch('delete_id_documents.php', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.status !== 'success') throw new Error(data.message || 'Unable to delete ID documents.');
                    window.location.reload();
                })
                .catch(error => alert(error.message || 'Unable to delete ID documents.'));
        }
        document.getElementById('id-display-container').addEventListener('click', event => {
            if (event.target.closest('.delete-id-documents')) deleteIDDocuments();
        });

        // Step 1 to Step 2 Transition
        function goToStep2Intro() {
            const behalfInput = document.querySelector('input[name="behalf"]:checked');
            const phoneInput = document.getElementById('best_phone').value;
            if (!behalfInput) {
                alert("Please select if they are submitting on their own behalf or for loved ones.");
                return;
            }
            extraAnswers.behalf = behalfInput.value;
            extraAnswers.bestPhone = phoneInput.trim() !== '' ? phoneInput.trim() : 'Same as file';

            hasUnsavedChanges = true;
            document.getElementById('step-1').style.display = 'none';
            document.getElementById('step-2-intro').style.display = 'block';
        }

        function startQuiz() {
            document.getElementById('step-2-intro').style.display = 'none';
            if (quizData.length === 0) {
                currentQ = 0;
                showResults();
                return;
            }
            document.getElementById('quiz-screen').style.display = 'block';
            loadQuestion();
        }

        function showCallback() {
            document.getElementById('quiz-callback-box').style.display = 'block';
        }

        function resetQuiz() {
            if (!confirm('Reset all quiz progress and start again at question 1?')) return;
            const buttons = [document.getElementById('reset-quiz-top'), document.getElementById('reset-quiz-bottom')];
            buttons.forEach(button => {
                if (button) button.disabled = true;
            });
            const data = new FormData();
            data.append('lead_id', '<?= $lead_id ?>');
            data.append('reset_quiz', '1');
            fetch('quiz.php?id=<?= $lead_id ?>', {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin'
                })
                .then(response => response.json())
                .then(result => {
                    if (result.status !== 'success') throw new Error('Unable to reset quiz progress.');
                    window.location.href = 'quiz.php?id=<?= $lead_id ?>&start_quiz=1';
                })
                .catch(error => {
                    buttons.forEach(button => {
                        if (button) button.disabled = false;
                    });
                    alert(error.message || 'Unable to reset quiz progress.');
                });
        }
        document.getElementById('reset-quiz-top').addEventListener('click', resetQuiz);
        document.getElementById('reset-quiz-bottom').addEventListener('click', resetQuiz);

        // Dynamic Quiz Engine
        function loadQuestion() {
            const q = quizData[currentQ];
            document.getElementById('q-counter').innerText = `Question ${currentQ + 1} of ${quizData.length}`;
            document.getElementById('q-text').innerText = q.question_text;

            const container = document.getElementById('options-container');
            container.innerHTML = '';

            if (q.type === 'text') {
                const quickFillContainer = document.createElement('div');
                quickFillContainer.style.cssText = 'display:flex; gap:8px; flex-wrap:wrap; margin-bottom:10px;';
                const autocomplete = document.createElement('div');
                autocomplete.className = 'quiz-autocomplete';
                let ta = document.createElement('textarea');
                ta.className = 'quiz-input';
                ta.rows = 3;
                ta.placeholder = "Type customer response...";
                const expectedAnswer = String(q.expected_answer || '').trim();
                if (expectedAnswer) ta.dataset.expectedAnswer = expectedAnswer;
                autocomplete.appendChild(ta);

                if (!q.no_quickfill) {
                    ['Customer Denied', 'Customer Confused', "I don't know"].forEach(response => {
                        const quickFillButton = document.createElement('button');
                        quickFillButton.type = 'button';
                        quickFillButton.className = 'btn';
                        quickFillButton.textContent = response;
                        quickFillButton.addEventListener('click', () => {
                            ta.value = response;
                            selectOption(ta, response, q.key, true);
                            nextQuestion();
                        });
                        quickFillContainer.appendChild(quickFillButton);
                    });
                    container.appendChild(quickFillContainer);
                }

                if (ta.dataset.expectedAnswer) {
                    const suggestionMenu = document.createElement('div');
                    suggestionMenu.className = 'quiz-autocomplete-menu';
                    suggestionMenu.hidden = true;
                    const suggestionOption = document.createElement('button');
                    suggestionOption.type = 'button';
                    suggestionOption.className = 'quiz-autocomplete-option';
                    suggestionOption.setAttribute('aria-label', 'Complete response');
                    suggestionOption.textContent = ta.dataset.expectedAnswer;
                    suggestionMenu.appendChild(suggestionOption);
                    autocomplete.appendChild(suggestionMenu);

                    const completeSuggestion = () => {
                        ta.value = ta.dataset.expectedAnswer;
                        suggestionMenu.hidden = true;
                        ta.focus();
                    };
                    ta.addEventListener('input', () => {
                        const typed = ta.value.trim().toLowerCase();
                        const target = (ta.dataset.expectedAnswer || '').toLowerCase();
                        const matches = typed.length >= 2 && target.includes(typed);
                        if (suggestionMenu) suggestionMenu.hidden = !matches;
                    });
                    ta.addEventListener('keydown', event => {
                        if (event.key === 'Tab' && !suggestionMenu.hidden) {
                            event.preventDefault();
                            completeSuggestion();
                        }
                    });
                    suggestionOption.addEventListener('click', completeSuggestion);
                }
                container.appendChild(autocomplete);

                let btn = document.createElement('button');
                btn.innerText = "Submit Answer";
                btn.className = "btn";
                btn.style.background = "#2563eb";
                btn.style.color = "white";
                btn.onclick = () => selectOption(ta, ta.value.trim() === '' ? 'N/A' : ta.value.trim(), q.key, true);
                container.appendChild(btn);
            } else {
                let options = [];
                if (q.type === 'yesno_strict' || q.type === 'yesno_unscored') {
                    options = ['Yes', 'No'];
                } else if (q.type === 'yesno') {
                    options = ['Yes', 'No', 'Customer Confused', 'Refused to answer', 'I don\'t know'];
                }

                options.forEach(opt => {
                    let btn = document.createElement('button');
                    btn.className = 'quiz-btn fixed-btn';
                    btn.innerText = opt;
                    btn.onclick = () => selectOption(btn, opt, q.key, false);
                    container.appendChild(btn);
                });

            }

            let nextBtn = document.getElementById('next-btn');
            nextBtn.style.display = 'none';
            if (currentQ === quizData.length - 1) {
                nextBtn.innerText = "View Final Verification Results";
                nextBtn.style.background = "#0f172a";
            } else {
                nextBtn.innerText = "Next Question";
                nextBtn.style.background = "#2563EB";
            }
        }

        function selectOption(element, selected, key, isInput) {
            let buttons = document.querySelectorAll('.fixed-btn');
            let inputElements = document.querySelectorAll('.quiz-input');

            buttons.forEach(b => {
                b.disabled = true;
                if (b !== element) b.style.opacity = '0.5';
            });
            inputElements.forEach(i => {
                i.disabled = true;
                if (!isInput) i.style.opacity = '0.5';
            });

            if (element.tagName === 'BUTTON' && !isInput) {
                element.style.background = '#e8f0fe';
                element.style.borderColor = '#2563EB';
                element.style.color = '#1F2937';
            }

            userAnswers[key] = {
                selected: selected
            };
            hasUnsavedChanges = true;
            document.getElementById('next-btn').style.display = 'block';
        }

        function nextQuestion() {
            currentQ++;
            hasUnsavedChanges = true;
            if (currentQ < quizData.length) {
                loadQuestion();
            } else {
                showResults();
            }
        }

        function showResults() {
            document.getElementById('step-1').style.display = 'none';
            document.getElementById('quiz-screen').style.display = 'none';
            document.getElementById('result-screen').style.display = 'block';
            document.getElementById('score-display').innerText = 'Grading responses...';
            const data = new FormData();
            data.append('lead_id', '<?= $lead_id ?>');
            data.append('grade_quiz', '1');
            data.append('userAnswers', JSON.stringify(userAnswers));
            data.append('extraAnswers', JSON.stringify(extraAnswers));
            fetch('quiz.php?id=<?= $lead_id ?>', {
                    method: 'POST',
                    body: data
                })
                .then(response => response.json())
                .then(result => {
                    if (result.status !== 'success') throw new Error('Unable to grade quiz');
                    score = Number(result.score) || 0;
                    const total = Number(result.total) || 0;
                    document.getElementById('form-score').value = `${score}/${total}`;
                    document.getElementById('score-display').innerText = `Final Score: ${score} / ${total}`;
                    document.getElementById('graded-application').innerHTML = result.full_report;
                    document.getElementById('verifier_application_text').value = result.report;
                    gradeReady = true;
                    saveQuizProgress(true);
                })
                .catch(() => {
                    document.getElementById('score-display').innerText = 'Unable to grade responses. Please retry.';
                });
        }

        // Storage and Finalization APIs
        function saveQuizProgress(silent = true) {
            let fd = new FormData();
            fd.append('save_quiz_progress', '1');
            fd.append('lead_id', '<?= $lead_id ?>');
            fd.append('currentQ', currentQ);
            fd.append('score', score);
            fd.append('userAnswers', JSON.stringify(userAnswers));
            fd.append('extraAnswers', JSON.stringify(extraAnswers));
            if (silent) navigator.sendBeacon('quiz.php?id=<?= $lead_id ?>', fd);
            else fetch('quiz.php?id=<?= $lead_id ?>', {
                method: 'POST',
                body: fd
            });
        }

        function generateIdLink() {
            let fd = new FormData();
            fd.append('lead_id', '<?= $lead_id ?>');
            fetch('api_generate_id_link.php', {
                method: 'POST',
                body: fd
            }).then(res => res.json()).then(data => {
                if (data.url) {
                    document.getElementById('id-upload-url').value = data.url;
                    document.getElementById('id-link-container').style.display = 'block';
                    document.getElementById('id-generate-section').style.display = 'none';
                    const copyBtn = document.getElementById('copySmsTemplate');
                    if (copyBtn) copyBtn.textContent = 'Copy Message to Clipboard';
                } else alert("Failed to generate link.");
            });
        }

        function regenerateIdLink() {
            if (!confirm('Generate a new ID upload link? The previous link will stop working once replaced.')) return;
            const btn = document.getElementById('regenerateIdLinkBtn');
            const copyBtn = document.getElementById('copySmsTemplate');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Regenerating...';
            }

            const fd = new FormData();
            fd.append('lead_id', '<?= $lead_id ?>');
            fd.append('regenerate', '1');

            fetch('api_generate_id_link.php', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                })
                .then(res => res.json())
                .then(data => {
                    if (data.url) {
                        document.getElementById('id-upload-url').value = data.url;
                        document.getElementById('id-link-container').style.display = 'block';
                        const genSection = document.getElementById('id-generate-section');
                        if (genSection) genSection.style.display = 'none';
                        if (copyBtn) copyBtn.textContent = 'Copy Message to Clipboard';
                    } else {
                        alert('Failed to regenerate link.');
                    }
                })
                .catch(() => alert('Unable to regenerate link.'))
                .finally(() => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-sync-alt"></i> Regenerate Link';
                    }
                });
        }

        document.getElementById('copySmsTemplate')?.addEventListener('click', async function() {
            const uploadUrl = document.getElementById('id-upload-url')?.value.trim();
            if (!uploadUrl) {
                alert('Generate the secure upload link first.');
                return;
            }
            const btn = this;
            const originalText = btn.textContent;
            const message = `Dear ${customerFirstName},\n\nyour call with a Consumer Healthcare Compliance representative is about to end. To complete identity verification and protect against fraud, please upload a clear photo of your government-issued ID while holding it in your hand. Please use the secure upload portal: ${uploadUrl}\n\nThank you,\nConsumer Healthcare Compliances.`;

            try {
                await navigator.clipboard.writeText(message);
            } catch (error) {
                alert('Unable to copy the message. Please check clipboard permissions.');
                return;
            }

            btn.disabled = true;
            btn.textContent = 'Copied & Sending Email...';

            try {
                const fd = new FormData();
                fd.append('lead_id', '<?= $lead_id ?>');
                fd.append('action', 'send_id_email');

                const response = await fetch('api_generate_id_link.php', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                });
                const result = await response.json();

                if (!response.ok || result.status !== 'success') {
                    throw new Error(result.message || 'Copied to clipboard, but email could not be sent.');
                }
                btn.textContent = 'Copied & Email Sent';
            } catch (error) {
                btn.textContent = originalText;
                alert(error.message || 'Copied to clipboard, but email could not be sent.');
            } finally {
                btn.disabled = false;
            }
        });

        const recordingInput = document.getElementById('recordings');
        const audioPreviewList = document.getElementById('audio-preview-list');
        const selectedAudioUrls = [];
        recordingInput.addEventListener('change', function() {
            audioPreviewList.querySelectorAll('[data-selected-preview]').forEach(preview => preview.remove());
            selectedAudioUrls.forEach(url => URL.revokeObjectURL(url));
            selectedAudioUrls.length = 0;
            Array.from(this.files).forEach(file => {
                const preview = document.createElement('div');
                const label = document.createElement('p');
                const audio = document.createElement('audio');
                const objectUrl = URL.createObjectURL(file);
                selectedAudioUrls.push(objectUrl);
                preview.dataset.selectedPreview = 'true';
                label.textContent = file.name;
                label.style.margin = '0';
                audio.controls = true;
                audio.preload = 'metadata';
                audio.src = objectUrl;
                audio.style.width = '100%';
                preview.append(label, audio);
                audioPreviewList.appendChild(preview);
            });
        });

        function uploadQaAudio() {
            const fileInput = document.getElementById('recordings');
            if (!fileInput.files.length && !qaAudioUploaded) {
                alert('Please select at least one audio file first.');
                return;
            }
            const fd = new FormData();
            fd.append('lead_id', '<?= $lead_id ?>');
            Array.from(fileInput.files).forEach(file => fd.append('recordings[]', file));
            fd.append('call_transcription', document.getElementById('call-transcription').value);
            document.getElementById('audio-upload-status').innerText = 'Uploading... please wait.';
            document.getElementById('audio-upload-status').style.color = '#f59e0b';
            fetch('api_upload_audio.php', {
                method: 'POST',
                body: fd
            }).then(r => r.text()).then(res => {
                if (res === 'success') {
                    document.getElementById('audio-upload-status').innerText = 'Recording uploaded successfully!';
                    document.getElementById('audio-upload-status').style.color = '#10b981';
                    fileInput.required = false;
                    fileInput.value = '';
                    qaAudioUploaded = true;
                } else {
                    document.getElementById('audio-upload-status').innerText = 'Error uploading recording.';
                    document.getElementById('audio-upload-status').style.color = '#ef4444';
                }
            });
        }

        function openSaveReportModal() {
            if (!gradeReady) {
                alert('Wait for the verification report to finish grading.');
                return;
            }
            document.getElementById('saveReportComment').value = '';
            document.getElementById('saveReportModal').style.display = 'flex';
        }

        function closeSaveReportModal() {
            document.getElementById('saveReportModal').style.display = 'none';
        }

        async function submitSaveReport() {
            const optionalMessage = document.getElementById('saveReportComment').value.trim();
            const confirmBtn = document.getElementById('confirmSaveReportBtn');
            const saveButton = document.getElementById('save-report-btn');
            confirmBtn.disabled = true;
            confirmBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
            saveButton.disabled = true;

            const data = new FormData();
            data.append('lead_id', '<?= $lead_id ?>');
            data.append('decision', 'save_report');
            data.append('userAnswers', JSON.stringify(userAnswers));
            data.append('extraAnswers', JSON.stringify(extraAnswers));
            data.append('optional_message', optionalMessage);

            try {
                const response = await fetch('../api/v1/process_decision.php', {
                    method: 'POST',
                    body: data
                });
                const result = await response.json();
                if (!response.ok || result.status !== 'success') {
                    throw new Error(result.message || 'Unable to send the report.');
                }
                saveButton.innerText = 'Report Sent';
                saveButton.style.backgroundColor = '#10b981';
                closeSaveReportModal();
            } catch (error) {
                alert(error.message || 'Unable to send the report.');
                saveButton.disabled = false;
            } finally {
                confirmBtn.disabled = false;
                confirmBtn.innerText = 'Send Report';
            }
        }

        function submitFinal(decision) {
            const form = document.getElementById('final-decision-form');
            if (!qaAudioUploaded && decision !== 'processing') {
                alert('Upload the call recording before submitting a final decision.');
                document.getElementById('recordings').focus();
                return;
            }
            if (!gradeReady) {
                alert('Wait for the verification report to finish grading.');
                return;
            }
            if (!form.reportValidity()) return;
            const submitButton = decision === 'processing' ?
                document.getElementById('save-report-btn') :
                form.querySelector(`button[value="${decision}"]`);
            const allButtons = [...form.querySelectorAll('button'), document.getElementById('save-report-btn')].filter(Boolean);
            allButtons.forEach(btn => btn.disabled = true);
            if (submitButton) submitButton.innerText = 'Saving...';
            const data = new FormData(form);
            data.set('decision', decision);
            data.set('save_quiz_progress', '1');

            if (decision === 'reverify') {
                data.set('currentQ', '0');
                data.set('score', '0');
                data.set('userAnswers', '{}');
                data.set('extraAnswers', '{}');
            } else {
                data.set('currentQ', currentQ);
                data.set('score', score);
                data.set('userAnswers', JSON.stringify(userAnswers));
                data.set('extraAnswers', JSON.stringify(extraAnswers));
            }

            fetch('../api/v1/process_decision.php', {
                method: 'POST',
                body: data
            }).then(response => response.json()).then(data => {
                if (data.status === 'success') {
                    if (decision === 'processing') {
                        alert('Report saved. Please return to the dashboard or wait for approval.');
                        submitButton.innerText = 'Report Sent';
                        allButtons.forEach(btn => btn.disabled = false);
                        return;
                    }
                    setTimeout(() => window.location.href = "index.php", 800);
                } else {
                    alert(data.message);
                    allButtons.forEach(btn => btn.disabled = false);
                    submitButton.innerText = 'Error';
                }
            });
        }

        const quizCallbackForm = document.getElementById('quiz-callback-form');
        if (quizCallbackForm) {
            quizCallbackForm.addEventListener('submit', async function(event) {
                event.preventDefault();
                if (!quizCallbackForm.reportValidity()) return;
                const submitButton = quizCallbackForm.querySelector('button[type="submit"]');
                submitButton.disabled = true;
                try {
                    const response = await fetch(quizCallbackForm.action, {
                        method: 'POST',
                        body: new FormData(quizCallbackForm),
                        credentials: 'same-origin'
                    });
                    const result = await response.json();
                    if (!response.ok || result.status !== 'success') {
                        throw new Error(result.message || 'Unable to schedule callback.');
                    }
                    window.location.href = 'index.php';
                } catch (error) {
                    submitButton.disabled = false;
                    window.alert(error.message || 'Unable to schedule callback.');
                }
            });
        }
    </script>
</div>
<?php include 'includes/footer.php'; ?>