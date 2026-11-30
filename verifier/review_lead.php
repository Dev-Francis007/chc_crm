<?php
require_once '../config/db.php';
require_once '../config/security.php';
require_once '../config/pusher.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Verifier') {
    session_write_close();
    header("Location: ../index.php");
    exit();
}

$lead_id = (int)$_GET['id'];
$lead_query = mysqli_query($conn, "SELECT l.*, u.username as closer_name FROM leads l LEFT JOIN users u ON l.closer_id = u.id WHERE l.id = '$lead_id'");

if (mysqli_num_rows($lead_query) === 0) {
    die("<div style='padding: 20px;'><h3>Lead Not Found</h3><a href='index.php'>Return</a></div>");
}

$lead = mysqli_fetch_assoc($lead_query);
if ($lead['verifier_id'] != $_SESSION['user_id']) {
    session_write_close();
    header("Location: index.php?error=unauthorized");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_verification_call'])) {
    header('Content-Type: application/json');
    $status_stmt = $conn->prepare("UPDATE leads SET status = 'On Call', closer_status = 'On Call' WHERE id = ? AND verifier_id = ?");
    if (!$status_stmt) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Status update failed']);
        exit;
    }
    $status_stmt->bind_param('ii', $lead_id, $_SESSION['user_id']);
    $updated = $status_stmt->execute();
    $status_stmt->close();
    if (!$updated) http_response_code(500);
    echo json_encode(['status' => $updated ? 'success' : 'error']);
    exit;
}

$lead = decrypt_fields($lead);

// Prepare Customer Info
$customer_id_val = htmlspecialchars($lead['customer_id'] ?? 'N/A');
$name = htmlspecialchars($lead['customer_name'] ?? '');
$phone_raw = preg_replace('/[^\d]/', '', $lead['phone'] ?? '');
$phone_dial = htmlspecialchars($lead['phone'] ?? '', ENT_QUOTES, 'UTF-8');

if (strlen($phone_raw) == 11 && substr($phone_raw, 0, 1) == '1') {
    $phone = '+1 (' . substr($phone_raw, 1, 3) . ') ' . substr($phone_raw, 4, 3) . '-' . substr($phone_raw, 7);
} elseif (strlen($phone_raw) == 10) {
    $phone = '+1 (' . substr($phone_raw, 0, 3) . ') ' . substr($phone_raw, 3, 3) . '-' . substr($phone_raw, 6);
} else {
    $phone = htmlspecialchars($lead['phone'] ?? 'N/A');
}

$address = trim(htmlspecialchars($lead['address'] ?? '') . ', ' . htmlspecialchars($lead['city'] ?? '') . ', ' . htmlspecialchars($lead['state'] ?? '') . ' ' . htmlspecialchars($lead['zip_code'] ?? ''), ', ');
if (empty(str_replace(',', '', $address))) $address = 'N/A';
$dob = !empty($lead['dob']) ? date('M d, Y', strtotime($lead['dob'])) : 'N/A';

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

$id_front_web = getWebPath(!empty($lead['id_front_path']) ? $lead['id_front_path'] : '');
$id_back_web  = getWebPath(!empty($lead['id_back_path']) ? $lead['id_back_path'] : '');

include 'includes/header.php';
?>

<div style="max-width: 1000px; margin: 40px auto; padding-bottom: 100px;">
    <div style="margin-bottom: 20px;">
        <a href="index.php" style="text-decoration: none; color: var(--electric-blue); font-weight: bold;">&larr; Back to Dashboard</a>
    </div>

    <!-- CUSTOMER & ID DETAILS -->
    <div class="card" style="background: white; padding: 25px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); border: 1px solid #E5E7EB; margin-bottom: 20px;">
        <div style="display: flex; flex-wrap: wrap; gap: 20px;">
            <div style="flex: 1; min-width: 250px; background: #f8fafc; padding: 20px; border-radius: 8px; border: 1px solid #e2e8f0;">
                <h4 style="margin-top: 0; color: var(--primary-navy); border-bottom: 1px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 12px;">Customer Details</h4>
                <p style="margin: 5px 0; font-size: 14px;"><strong>Name:</strong> <?= $name ?></p>
                <p style="margin: 5px 0; font-size: 14px;"><strong>Phone:</strong> <span class="click-to-call" data-phone="<?= $phone_dial ?>" style="cursor: pointer;" title="Double-click to call"><?= $phone ?></span></p>
                <p style="margin: 5px 0; font-size: 14px;"><strong>DOB:</strong> <?= $dob ?></p>
                <p style="margin: 5px 0; font-size: 14px; line-height: 1.4;"><strong>Address:</strong> <?= $address ?></p>
            </div>

            <div style="flex: 1.5; min-width: 300px; display: flex; gap: 15px; justify-content: center; align-items: center; background: #f8fafc; padding: 15px; border-radius: 8px; border: 1px solid #e2e8f0;">
                <?php if (!empty($id_front_web)): ?>
                    <div style="text-align: center;">
                        <span style="font-size: 11px; font-weight: bold; color: #64748b; text-transform: uppercase;">ID Front</span><br>
                        <a href="<?= htmlspecialchars($id_front_web) ?>" target="_blank">
                            <img src="<?= htmlspecialchars($id_front_web) ?>" style="max-height: 160px; max-width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; margin-top: 5px; object-fit: contain;">
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (!empty($id_back_web)): ?>
                    <div style="text-align: center;">
                        <span style="font-size: 11px; font-weight: bold; color: #64748b; text-transform: uppercase;">ID Back</span><br>
                        <a href="<?= htmlspecialchars($id_back_web) ?>" target="_blank">
                            <img src="<?= htmlspecialchars($id_back_web) ?>" style="max-height: 160px; max-width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; margin-top: 5px; object-fit: contain;">
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (empty($id_front_web) && empty($id_back_web)): ?>
                    <div style="color: #64748b; font-weight: bold; padding: 20px;">No ID documents uploaded yet.</div>
                <?php endif; ?>
            </div>
            <?php if (!empty($lead['id_upload_token']) || !empty($lead['id_front_path']) || !empty($lead['id_back_path'])): ?>
                <button id="delete-id-documents" type="button" class="btn" style="margin-top: 14px; background: #b91c1c; color: white;">Delete ID Documents</button>
            <?php endif; ?>
        </div>
    </div>

    <!-- ACTION SCREEN -->
    <div class="card" style="text-align: center; padding: 60px 40px; background: white; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); border: 1px solid #E5E7EB;">
        <div style="width: 80px; height: 80px; background: #e8f0fe; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px auto;">
            <span style="font-size: 35px;"><i class="fas fa-phone" style="color: var(--electric-blue);"></i></span>
        </div>
        <h2 style="color: var(--primary-navy); font-size: 28px; margin-bottom: 10px;">Verification Protocol</h2>

        <?php
        $v_count = (int)($lead['verification_count'] ?? 0);
        if ($v_count > 0):
        ?>
            <p style="color: #dc3545; font-size: 15px; font-weight: bold; margin-bottom: 30px;"><i class="fas fa-redo"></i> Reverification Attempt: <?php echo $v_count + 1; ?></p>
        <?php else: ?>
            <p style="color: #28a745; font-size: 16px; font-weight: bold; margin-bottom: 30px;"><i class="fas fa-check-circle"></i> Ready to Verify</p>
        <?php endif; ?>

        <div style="display: flex; justify-content: center; gap: 15px; margin-bottom: 15px; flex-wrap: wrap;">
            <!-- ROUTES DIRECTLY TO QUIZ.PHP -->
            <button type="button" onclick="startVerificationCall(<?= (int)$lead_id ?>, this)" class="btn" style="background: #28a745; font-size: 16px; padding: 12px 30px; border-radius: 30px; color: white; border: none; cursor: pointer; box-shadow: 0 4px 6px rgba(40,167,69,0.2);">
                Start Verification Call
            </button>

            <form id="vm-status-form" action="../api/v1/process_decision.php" method="POST" style="margin: 0;">
                <input type="hidden" name="lead_id" value="<?php echo $lead_id; ?>">
                <input type="hidden" name="decision" value="vm">
                <button type="submit" class="btn" style="background: #17a2b8; font-size: 16px; padding: 12px 30px; border-radius: 30px; color: white; border: none; cursor: pointer; box-shadow: 0 4px 6px rgba(23,162,184,0.2);">VM</button>
            </form>

            <form id="callback-status-form" action="../api/v1/process_decision.php" method="POST" style="margin: 0; display: flex; flex-direction: column; align-items: center; position: relative;">
                <input type="hidden" name="lead_id" value="<?php echo $lead_id; ?>">
                <input type="hidden" name="decision" value="cb">
                <button type="button" onclick="document.getElementById('cb-options').style.display='flex';" class="btn" style="background: #f59e0b; font-size: 16px; padding: 12px 30px; border-radius: 30px; color: white; border: none; cursor: pointer; box-shadow: 0 4px 6px rgba(245,158,11,0.2);">Callback</button>

                <div id="cb-options" style="display:none; gap: 10px; align-items: center; background: #f8fafc; padding: 15px; border-radius: 8px; border: 1px solid #cbd5e1; position: absolute; z-index: 10; margin-top: 50px; box-shadow: 0 4px 15px rgba(0,0,0,0.1);">
                    <label style="font-weight: bold; font-size: 14px; color: #475569;">Schedule Callback:</label>
                    <input type="datetime-local" name="cb_time" style="width: 200px; padding: 8px; border-radius: 6px; border: 1px solid #ccc;" required>
                    <select name="callback_timezone" required style="padding: 8px; border-radius: 4px; border: 1px solid #ccc;">
                        <option value="EST">EST (Eastern)</option>
                        <option value="CST">CST (Central)</option>
                        <option value="MST">MST (Mountain)</option>
                        <option value="PST">PST (Pacific)</option>
                        <option value="IST">IST (India)</option>
                    </select>
                    <button type="submit" class="btn" style="background: #2563eb; color: white; padding: 8px 15px; border-radius: 6px; font-weight: bold; border: none; cursor: pointer;">Confirm CB</button>
                    <button type="button" onclick="document.getElementById('cb-options').style.display='none';" class="btn" style="background: #e2e8f0; color: #1e293b; padding: 8px 10px; border-radius: 6px; font-weight: bold; border: none; cursor: pointer;">X</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    async function submitVerifierDecisionForm(form, submitButton) {
        if (!form.reportValidity()) return;
        submitButton.disabled = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin'
            });
            const result = await response.json();
            if (!response.ok || result.status !== 'success') {
                throw new Error(result.message || 'Unable to save the lead update.');
            }
            window.location.href = 'index.php';
        } catch (error) {
            submitButton.disabled = false;
            window.alert(error.message || 'Unable to save the lead update.');
        }
    }

    document.getElementById('vm-status-form').addEventListener('submit', function(event) {
        event.preventDefault();
        submitVerifierDecisionForm(this, this.querySelector('button[type="submit"]'));
    });

    document.getElementById('callback-status-form').addEventListener('submit', function(event) {
        event.preventDefault();
        submitVerifierDecisionForm(this, this.querySelector('button[type="submit"]'));
    });

    async function startVerificationCall(leadId, button) {
        button.disabled = true;
        const body = new FormData();
        body.append('start_verification_call', '1');

        try {
            const response = await fetch('review_lead.php?id=' + encodeURIComponent(leadId), {
                method: 'POST',
                body,
                credentials: 'same-origin'
            });
            const result = await response.json();
            if (!response.ok || result.status !== 'success') {
                throw new Error(result.message || 'Unable to start verification call.');
            }
            window.location.href = 'quiz.php?id=' + leadId;
        } catch (error) {
            button.disabled = false;
            window.alert(error.message || 'Unable to start verification call.');
        }
    }

    const deleteIdDocumentsButton = document.getElementById('delete-id-documents');
    if (deleteIdDocumentsButton) {
        deleteIdDocumentsButton.addEventListener('click', async function() {
            if (!window.confirm('Delete the uploaded ID documents so the customer can re-upload using the same link?')) return;
            deleteIdDocumentsButton.disabled = true;
            const body = new FormData();
            body.append('lead_id', <?= (int)$lead_id ?>);
            try {
                const response = await fetch('delete_id_documents.php', {
                    method: 'POST',
                    body,
                    credentials: 'same-origin'
                });
                const result = await response.json();
                if (!response.ok || result.status !== 'success') throw new Error(result.message || 'Unable to delete ID documents.');
                window.location.reload();
            } catch (error) {
                deleteIdDocumentsButton.disabled = false;
                window.alert(error.message || 'Unable to delete ID documents.');
            }
        });
    }
</script>

<?php include 'includes/footer.php'; ?>