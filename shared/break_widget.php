<?php
require_once __DIR__ . '/attendance.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['break_csrf_token'])) {
    $_SESSION['break_csrf_token'] = bin2hex(random_bytes(32));
}

if (isset($conn) && $conn instanceof mysqli) {
    try {
        ensure_attendance_schema($conn);
    } catch (RuntimeException $attendanceSchemaError) {
        error_log('[Attendance] Break widget schema initialization failed: ' . $attendanceSchemaError->getMessage());
    }
}

$break_is_active = false;
$break_user_id = (int)($_SESSION['user_id'] ?? 0);
$break_user_state = 'Offline';
$break_team = $_SESSION['team'] ?? 'Team1';
$break_allowed_minutes = 0;
$break_used_seconds = 0;
$break_active_started_at = null;

if ($break_user_id > 0 && isset($conn) && $conn instanceof mysqli) {
    $user_state_stmt = $conn->prepare('SELECT u.status_state, u.team, COALESCE(t.allowed_break_minutes, 0) AS allowed_break_minutes
                                       FROM users u LEFT JOIN teams t ON t.name = u.team WHERE u.id = ? LIMIT 1');
    if ($user_state_stmt) {
        $user_state_stmt->bind_param('i', $break_user_id);
        $user_state_stmt->execute();
        $user_state = $user_state_stmt->get_result()->fetch_assoc();
        $user_state_stmt->close();
        if ($user_state) {
            $break_user_state = (string)($user_state['status_state'] ?? 'Offline');
            $break_team = $user_state['team'] ?: $break_team;
            $break_allowed_minutes = max(0, (int)($user_state['allowed_break_minutes'] ?? 0));
        }
    }

    $break_table = $conn->query("SHOW TABLES LIKE 'break_logs'");
    if ($break_table && $break_table->num_rows > 0) {
        $active_break_stmt = $conn->prepare("SELECT id, start_time FROM break_logs WHERE user_id = ? AND end_time IS NULL AND start_time >= NOW() - INTERVAL 16 HOUR ORDER BY start_time DESC LIMIT 1");
        if ($active_break_stmt) {
            $active_break_stmt->bind_param('i', $break_user_id);
            $active_break_stmt->execute();
            $active_break = $active_break_stmt->get_result()->fetch_assoc();
            $break_is_active = (bool)$active_break;
            $break_active_started_at = $active_break['start_time'] ?? null;
            $active_break_stmt->close();
        }

        $usage_stmt = $conn->prepare("
            SELECT COALESCE(SUM(
                CASE
                    WHEN end_time IS NULL THEN TIMESTAMPDIFF(SECOND, start_time, NOW())
                    ELSE COALESCE(duration_seconds, TIMESTAMPDIFF(SECOND, start_time, end_time))
                END
            ), 0) AS used_seconds
            FROM break_logs
            WHERE user_id = ?
              AND start_time >= (
                  SELECT COALESCE(MAX(login_time), NOW() - INTERVAL 14 HOUR)
                  FROM daily_attendance
                  WHERE user_id = ?
              )
        ");
        if ($usage_stmt) {
            $usage_stmt->bind_param('ii', $break_user_id, $break_user_id);
            $usage_stmt->execute();
            $break_used_seconds = (int)($usage_stmt->get_result()->fetch_assoc()['used_seconds'] ?? 0);
            $usage_stmt->close();
        }
    }
}

$break_is_verifier = ($_SESSION['role'] ?? '') === 'Verifier';
$break_is_on_shift = function_exists('is_on_shift') ? is_on_shift($break_team) : true;
$break_remaining_seconds = max(0, ($break_allowed_minutes * 60) - $break_used_seconds);

$break_timezone = new DateTimeZone('Asia/Kolkata');
$break_now = new DateTimeImmutable('now', $break_timezone);
$break_schedule = function_exists('get_team_schedule') ? get_team_schedule($break_team) : ['18:00', '03:00'];
$break_today = $break_now->setTime(0, 0);

$break_login_parts = array_map('intval', explode(':', $break_schedule[0]));
$break_logout_parts = array_map('intval', explode(':', $break_schedule[1]));
$break_login_minutes = ($break_login_parts[0] * 60) + ($break_login_parts[1] ?? 0);
$break_logout_minutes = ($break_logout_parts[0] * 60) + ($break_logout_parts[1] ?? 0);

$break_today_logout = $break_today->setTime($break_logout_parts[0], $break_logout_parts[1] ?? 0);
$break_today_login = $break_today->setTime($break_login_parts[0], $break_login_parts[1] ?? 0);

$break_is_overnight = $break_login_minutes > $break_logout_minutes;

if ($break_is_overnight && $break_now >= $break_today_login) {
    $break_logout_at = $break_today_logout->modify('+1 day');
} elseif ($break_now <= $break_today_logout || $break_user_state !== 'Offline') {
    $break_logout_at = $break_today_logout;
} else {
    $break_logout_at = $break_today_logout->modify('+1 day');
}

$break_is_overtime = $break_user_state !== 'Offline' && $break_now > $break_logout_at;
$break_is_active = $break_is_active || $break_user_state === 'On Break';

$break_status_label = !$break_is_on_shift ? 'Out of Hours' : ($break_is_active ? 'On Break' : ($break_user_state === 'Offline' ? 'Offline' : ($break_is_overtime ? 'OT Active' : 'Active')));
$break_status_class = !$break_is_on_shift ? 'status-out-of-hours' : ($break_is_active ? 'status-break' : ($break_user_state === 'Offline' ? 'status-offline' : ($break_is_overtime ? 'status-overtime' : 'status-active')));
?>

<style>
    .break-widget-pill {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        flex-wrap: wrap;
        gap: 8px;
        color: #e2e8f0;
        font-size: 12px;
        white-space: nowrap;
    }

    .break-status-badge {
        padding: 5px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
    }

    .break-status-badge.status-active {
        background: rgba(34, 197, 94, .18);
        color: #86efac;
    }

    .break-status-badge.status-break {
        background: rgba(234, 179, 8, .2);
        color: #fde047;
    }

    .break-status-badge.status-overtime {
        background: rgba(168, 85, 247, .2);
        color: #d8b4fe;
    }

    .break-status-badge.status-offline {
        background: rgba(239, 68, 68, .2);
        color: #fca5a5;
    }

    .break-status-badge.status-out-of-hours {
        background: #991b1b;
        color: #fff;
    }

    .break-shift-detail {
        color: #cbd5e1;
    }

    #break-overtime-label {
        color: #d8b4fe;
        font-weight: 700;
    }

    #take-break-button {
        min-height: 32px;
        padding: 6px 11px;
        border: 1px solid rgba(255, 255, 255, .18);
        border-radius: 6px;
        background: #eab308;
        color: #172033;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: 0.2s;
    }

    #take-break-button:hover {
        background: #facc15;
    }

    #take-break-button[hidden] {
        display: none;
    }

    /* Modern Popups */
    .break-overlay {
        position: fixed;
        inset: 0;
        z-index: 1000001;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 20px;
        background: rgba(15, 23, 42, 0.85);
        backdrop-filter: blur(4px);
    }

    .break-dialog {
        width: min(100%, 420px);
        padding: 35px;
        background: #ffffff;
        color: #1e293b;
        border-radius: 16px;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4);
        text-align: center;
    }

    .break-session-card {
        width: min(100%, 460px);
        padding: 32px;
        border: 1px solid rgba(255, 255, 255, .72);
        border-radius: 18px;
        background: linear-gradient(155deg, #ffffff 0%, #f2f7fb 100%);
        box-shadow: 0 28px 80px rgba(2, 12, 27, .38);
        color: #142b3b;
        text-align: center;
    }

    .break-session-card h2 {
        margin: 0 0 8px;
        color: #142b3b;
        font-size: 24px;
        font-weight: 800;
    }

    .break-session-card>p {
        margin: 0 0 18px;
        color: #536879;
        font-size: 14px;
        line-height: 1.5;
    }

    #break-timer-display {
        margin: 14px 0 18px;
        color: #087e8b;
        font-size: 56px;
        font-variant-numeric: tabular-nums;
        font-weight: 800;
        line-height: 1;
    }

    .break-dialog h2 {
        margin: 0 0 10px;
        font-size: 24px;
        color: #0f172a;
        font-weight: 800;
    }

    .break-dialog p {
        line-height: 1.6;
        color: #64748b;
        font-size: 14px;
        margin-bottom: 20px;
    }

    .break-dialog label {
        display: block;
        text-align: left;
        font-size: 12px;
        font-weight: 700;
        color: #475569;
        margin-bottom: 8px;
        text-transform: uppercase;
    }

    .break-dialog textarea {
        box-sizing: border-box;
        width: 100%;
        min-height: 100px;
        padding: 14px;
        border-radius: 10px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        font-size: 14px;
        resize: none;
        margin-bottom: 20px;
        font-family: inherit;
        outline: none;
        transition: 0.2s;
    }

    .break-dialog textarea:focus {
        border-color: #3b82f6;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
    }

    .break-dialog button {
        width: 100%;
        min-height: 48px;
        padding: 8px 16px;
        border: 0;
        border-radius: 10px;
        background: #3b82f6;
        color: #fff;
        font-size: 15px;
        font-weight: 700;
        cursor: pointer;
        transition: 0.2s;
    }

    .break-dialog button:hover {
        background: #2563eb;
        transform: translateY(-1px);
    }

    #idle-warning-count {
        display: block;
        font-size: 48px;
        font-weight: 900;
        color: #ef4444;
        margin: 20px 0;
        line-height: 1;
    }

    #idle-continue-button {
        background: #0f172a;
    }

    #idle-continue-button:hover {
        background: #1e293b;
    }

    #break-action-status {
        min-height: 20px;
        color: #ef4444;
        font-size: 13px;
        font-weight: 600;
        margin-bottom: 10px;
    }
</style>

<div class="break-widget-pill" aria-label="Shift status">
    <span id="break-status-badge" class="break-status-badge <?= htmlspecialchars($break_status_class, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($break_status_label, ENT_QUOTES, 'UTF-8') ?></span>
    <span id="break-shift-countdown" class="break-shift-detail" data-logout-at="<?= $break_logout_at->getTimestamp() * 1000 ?>" data-required-time="<?= htmlspecialchars($break_logout_at->format('g:i A'), ENT_QUOTES, 'UTF-8') ?>">Required logout: <?= htmlspecialchars($break_logout_at->format('g:i A'), ENT_QUOTES, 'UTF-8') ?></span>
    <span id="break-overtime-label" <?= $break_is_overtime ? '' : ' hidden' ?>>Over Time: <?= (int)floor(max(0, $break_now->getTimestamp() - $break_logout_at->getTimestamp()) / 60) ?>m</span>
    <button id="take-break-button" type="button" <?= $break_user_state === 'Active' && !$break_is_active ? '' : ' hidden' ?>>Take Break</button>
</div>

<div id="idle-warning-overlay" class="break-overlay" role="alertdialog" aria-modal="true" aria-labelledby="idle-warning-text">
    <div class="break-dialog">
        <h2>Idle warning</h2>
        <p id="idle-warning-text">You look inactive. Your session will pause in <span id="idle-warning-count">5</span> seconds.</p>
        <button id="idle-continue-button" type="button">Continue</button>
    </div>
</div>

<div id="auto-break-overlay" class="break-overlay" role="dialog" aria-modal="true" aria-labelledby="auto-break-title">
    <div class="break-dialog break-session-card">
        <h2 id="auto-break-title">Your session is paused</h2>
        <p>Your break has been recorded. Add an optional reason, then resume when ready.</p>
        <div id="break-timer-display">00:00</div>
        <label for="break-reason">Reason (optional)</label>
        <textarea id="break-reason" maxlength="1000"></textarea>
        <p id="break-action-status" role="status"></p>
        <button id="break-resume-button" type="button">Resume</button>
    </div>
</div>

<script>
    (function() {
        const warningOverlay = document.getElementById('idle-warning-overlay');
        const warningCount = document.getElementById('idle-warning-count');
        const continueButton = document.getElementById('idle-continue-button');
        const breakOverlay = document.getElementById('auto-break-overlay');
        const resumeButton = document.getElementById('break-resume-button');
        const statusText = document.getElementById('break-action-status');
        const statusBadge = document.getElementById('break-status-badge');
        const shiftCountdown = document.getElementById('break-shift-countdown');
        const overtimeLabel = document.getElementById('break-overtime-label');
        const takeBreakButton = document.getElementById('take-break-button');
        const breakTimerDisplay = document.getElementById('break-timer-display');

        const isVerifier = <?= $break_is_verifier ? 'true' : 'false' ?>;
        const isAdmin = <?= in_array($_SESSION['role'] ?? '', ['Admin', 'Jr. Admin', 'Jr Admin', 'Jr_Admin'], true) ? 'true' : 'false' ?>;
        const isOnShift = <?= $break_is_on_shift ? 'true' : 'false' ?>;
        const totalBreakSeconds = <?= (int)$break_used_seconds ?>;

        let breakStarting = false;
        let liveBreakTimer = null;
        let countdownTimer = null;
        let countdown = 5;
        let breakStarted = <?= $break_is_active ? 'true' : 'false' ?>;
        let sessionStatus = <?= json_encode($break_user_state) ?>;

        if (breakStarted) breakOverlay.style.display = 'flex';

        function updateShiftStatus() {
            const now = Date.now();
            const logoutAt = Number(shiftCountdown.dataset.logoutAt);
            const requiredTime = shiftCountdown.dataset.requiredTime;
            const overtimeSeconds = Math.max(0, Math.floor((now - logoutAt) / 1000));
            const isOvertime = sessionStatus !== 'Offline' && overtimeSeconds > 0;
            const isOnBreak = breakStarted || sessionStatus === 'On Break';

            let statusLabel = 'Active';
            let statusClass = 'status-active';

            if (!isOnShift) {
                statusLabel = 'Out of Hours';
                statusClass = 'status-out-of-hours';
            } else if (sessionStatus === 'Offline') {
                statusLabel = 'Offline';
                statusClass = 'status-offline';
            } else if (isOnBreak) {
                statusLabel = 'On Break';
                statusClass = 'status-break';
            } else if (isOvertime) {
                statusLabel = 'OT Active';
                statusClass = 'status-overtime';
            }

            statusBadge.textContent = statusLabel;
            statusBadge.className = 'break-status-badge ' + statusClass;
            overtimeLabel.hidden = !isOvertime;
            if (isOvertime) {
                overtimeLabel.textContent = 'Over Time: ' + Math.floor(overtimeSeconds / 60) + 'm';
            }

            if (now < logoutAt) {
                const remainingSeconds = Math.ceil((logoutAt - now) / 1000);
                const hours = Math.floor(remainingSeconds / 3600);
                const minutes = Math.floor((remainingSeconds % 3600) / 60);
                shiftCountdown.textContent = 'Logout in ' + (hours ? hours + 'h ' : '') + minutes + 'm | ' + requiredTime;
            } else {
                shiftCountdown.textContent = 'Required logout: ' + requiredTime;
            }
            takeBreakButton.hidden = breakStarted || sessionStatus !== 'Active';
        }

        updateShiftStatus();
        window.setInterval(updateShiftStatus, 1000);

        function clearWarning() {
            if (countdownTimer !== null) {
                clearInterval(countdownTimer);
                countdownTimer = null;
            }
            warningOverlay.style.display = 'none';
        }

        function sendIdleReset() {
            if (window.electronAPI && typeof window.electronAPI.resetSystemIdle === 'function') {
                window.electronAPI.resetSystemIdle();
            }
        }

        function startLiveTimer(offset) {
            if (liveBreakTimer !== null) clearInterval(liveBreakTimer);
            let elapsedSeconds = totalBreakSeconds + offset;

            const updateDisplay = function() {
                const hours = Math.floor(elapsedSeconds / 3600);
                const minutes = Math.floor((elapsedSeconds % 3600) / 60);
                const seconds = elapsedSeconds % 60;
                const formattedTime = hours > 0 ?
                    String(hours).padStart(2, '0') + ':' + String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0') :
                    String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
                breakTimerDisplay.textContent = formattedTime;
                elapsedSeconds += 1;
            };
            updateDisplay();
            liveBreakTimer = window.setInterval(updateDisplay, 1000);
        }

        function postBreakAction(action, reason, idleOffset = 0) {
            const data = new FormData();
            data.append('action', action);
            data.append('reason', reason || '');
            data.append('idle_offset', String(idleOffset));
            data.append('csrf_token', <?= json_encode($_SESSION['break_csrf_token']) ?>);
            return fetch('../shared/break_action.php', {
                method: 'POST',
                body: data,
                credentials: 'same-origin'
            }).then(response => response.json());
        }

        window.triggerAutoBreak = function(isIdleTrigger = false) {
            if (isAdmin) return;
            if (breakStarted || breakStarting) return;

            const idleOffset = isIdleTrigger ? 125 : 0;
            clearWarning();
            breakStarting = true;
            statusText.textContent = 'Recording break...';

            postBreakAction('start', '', idleOffset).then(result => {
                if (result.status !== 'success') throw new Error(result.message || 'Unable to record break');
                breakStarted = true;
                sessionStatus = 'On Break';
                updateShiftStatus();
                breakOverlay.style.display = 'flex';
                statusText.textContent = '';
                startLiveTimer(idleOffset);
            }).catch(error => {
                statusText.textContent = error.message || 'Unable to record break.';
            }).finally(() => {
                breakStarting = false;
            });
        };

        takeBreakButton.addEventListener('click', function() {
            window.triggerAutoBreak(false);
        });

        function startWarning() {
            if (breakStarted || countdownTimer !== null) return;
            countdown = 5;
            warningCount.textContent = countdown;
            warningOverlay.style.display = 'flex';
            countdownTimer = setInterval(function() {
                countdown -= 1;
                warningCount.textContent = countdown;
                if (countdown <= 0) {
                    clearWarning();
                    window.triggerAutoBreak(true);
                }
            }, 1000);
        }

        continueButton.addEventListener('click', function() {
            clearWarning();
            sendIdleReset();
        });

        resumeButton.addEventListener('click', function() {
            resumeButton.disabled = true;
            statusText.textContent = 'Resuming...';
            postBreakAction('resume', document.getElementById('break-reason').value.trim())
                .then(result => {
                    if (result.status !== 'success') throw new Error(result.message || 'Unable to resume');
                    breakStarted = false;
                    sessionStatus = 'Active';
                    updateShiftStatus();
                    breakOverlay.style.display = 'none';
                    resumeButton.textContent = 'Resume';
                    if (liveBreakTimer !== null) {
                        clearInterval(liveBreakTimer);
                        liveBreakTimer = null;
                    }
                    document.getElementById('break-reason').value = '';
                    sendIdleReset();
                })
                .catch(error => {
                    statusText.textContent = error.message || 'Unable to resume.';
                })
                .finally(() => {
                    resumeButton.disabled = false;
                });
        });

        window.addEventListener('electron-system-idle', startWarning);
        window.addEventListener('electron-system-active', function() {
            if (!breakStarted && countdownTimer !== null) clearWarning();
        });
        window.addEventListener('pointerdown', function() {
            if (!breakStarted && countdownTimer !== null) {
                clearWarning();
                sendIdleReset();
            }
        }, {
            passive: true
        });

        if (breakStarted) startLiveTimer(0);
    })();
</script>