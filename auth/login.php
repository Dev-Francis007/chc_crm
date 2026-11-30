<?php
// FILE: auth/login.php
ini_set('session.gc_maxlifetime', 43200);
ini_set('session.cookie_lifetime', 43200);
session_set_cookie_params(43200);
session_start();
require_once '../config/db.php';
require_once '../config/security.php';
require_once __DIR__ . '/../shared/attendance.php';

function getUserIP()
{
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) return $_SERVER['HTTP_CF_CONNECTING_IP'];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ipList = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($ipList[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    if (in_array($_SESSION['role'], ['Admin', 'Jr. Admin', 'Jr Admin', 'Jr_Admin'], true)) {
        header("Location: ../admin/index.php");
    } elseif ($_SESSION['role'] === 'Verifier') header("Location: ../verifier/index.php");
    elseif (in_array($_SESSION['role'], ['Quality Checker', 'Quality Check', 'QC'])) header("Location: ../quality_checker/index.php");
    else header("Location: ../" . strtolower($_SESSION['role']) . "/index.php");
    exit();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    $user_ip = getUserIP();

    $security_columns_ready = true;
    foreach (
        [
            'failed_attempts' => 'INT NOT NULL DEFAULT 0',
            'is_locked' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ] as $column_name => $column_definition
    ) {
        $column_result = $conn->query("SHOW COLUMNS FROM users LIKE '" . $column_name . "'");
        if (!$column_result) {
            error_log('[Login] Unable to check users.' . $column_name . ': ' . $conn->error);
            $security_columns_ready = false;
            break;
        }
        if ($column_result->num_rows === 0 && !$conn->query(
            'ALTER TABLE users ADD COLUMN ' . $column_name . ' ' . $column_definition
        )) {
            error_log('[Login] Unable to add users.' . $column_name . ': ' . $conn->error);
            $security_columns_ready = false;
            break;
        }
    }

    if (!$security_columns_ready) {
        $error = 'Unable to verify account security settings. Please try again later.';
    } else {
        // Fetch ALL users matching the provided username
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
        if (!$stmt) {
            error_log('[Login] User lookup prepare failed: ' . $conn->error);
            $error = 'Unable to process login. Please try again later.';
        } else {
            $stmt->bind_param("s", $username);
            if (!$stmt->execute()) {
                error_log('[Login] User lookup failed: ' . $stmt->error);
                $error = 'Unable to process login. Please try again later.';
                $stmt->close();
                $res = false;
            } else {
                $res = $stmt->get_result();
                $stmt->close();
            }

            $login_success = false;
            $locked_error = '';

            if ($res && $res->num_rows > 0) {
                $all_matching_users = [];
                while ($row = $res->fetch_assoc()) {
                    $all_matching_users[] = $row;
                }

                $allowed_login_roles = ['Admin', 'Jr. Admin', 'Jr Admin', 'Jr_Admin', 'Verifier'];
                $matching_users = array_values(array_filter(
                    $all_matching_users,
                    static fn(array $u): bool => in_array((string)($u['role'] ?? ''), $allowed_login_roles, true)
                ));

                if (empty($matching_users)) {
                    $error = "Access Denied: Check the ID";
                } else {
                    // Loop through each allowed user matching the username to test their password
                    foreach ($matching_users as $row) {

                        // If this specific account is locked, save the error but keep checking other accounts
                        if ((int)($row['is_locked'] ?? 0) === 1) {
                            $locked_error = "Account locked due to multiple failed attempts. Please contact an Admin.";
                            continue;
                        }

                        if (password_verify($password, $row['password']) || $password === $row['password']) {
                            $login_success = true;

                            // START LATE LOGIN TRACKING LOGIC
                            date_default_timezone_set('Asia/Kolkata');
                            $now = time();
                            $current_hour = (int)date('H');
                            $is_late = 0;
                            $mins_late = 0;

                            if ($row['team'] == 'Team1') {
                                $shift_time = strtotime('today 18:00');
                            } elseif ($row['team'] == 'Team2') {
                                $shift_time = strtotime('today 21:30');
                            } else {
                                $shift_time = null;
                            }

                            if ($shift_time && $current_hour >= 14) {
                                if ($now > ($shift_time + 600)) { // 10 minute grace period
                                    $is_late = 1;
                                    $mins_late = floor(($now - $shift_time) / 60);
                                }
                                $user_id_log = $row['id'];
                                mysqli_query($conn, "INSERT INTO login_logs (user_id, login_time, is_late, mins_late) VALUES ('$user_id_log', NOW(), '$is_late', '$mins_late')");
                            }

                            if (trim((string)($row['team'] ?? '')) !== '') {
                                try {
                                    record_daily_attendance_login($conn, (int)$row['id'], (string)$row['team']);
                                } catch (RuntimeException $attendanceError) {
                                    error_log('[Attendance] Login record failed: ' . $attendanceError->getMessage());
                                }
                            }

                            // Login successful - Set Sessions
                            $_SESSION['user_id'] = $row['id'];
                            $_SESSION['role'] = $row['role'];
                            $_SESSION['team'] = $row['team'];
                            $_SESSION['username'] = $row['username'];

                            // Clear logout timestamp and reset failed attempts
                            // Close any dangling breaks from previous sessions
                            mysqli_query($conn, "UPDATE break_logs SET end_time = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, start_time, NOW()), reason = 'Auto-closed on new login' WHERE user_id = " . $row['id'] . " AND end_time IS NULL");
                            // Routing
                            $roleFolders = [
                                'Admin' => 'admin',
                                'Agent' => 'agent',
                                'Closer' => 'closer',
                                'Verifier' => 'verifier',
                                'Client' => 'client',
                                'Auditor' => 'admin',
                                'Jr. Admin' => 'admin',
                                'Jr Admin' => 'admin',
                                'Jr_Admin' => 'admin',
                                'Quality Check' => 'quality_checker',
                                'Quality Checker' => 'quality_checker',
                                'QC' => 'quality_checker'
                            ];

                            $folder = $roleFolders[$row['role']] ?? strtolower(str_replace([' ', '_'], ['', '.'], $row['role']));
                            session_write_close();
                            header("Location: ../$folder/index.php");
                            exit();
                        }
                    }

                    // If we finish the loop and NO password matched
                    if (!$login_success) {
                        if ($locked_error !== '') {
                            $error = $locked_error;
                        } else {
                            // Increment failed attempts for ALL allowed accounts with this username
                            foreach ($matching_users as $row) {
                                $attempts = ((int)($row['failed_attempts'] ?? 0)) + 1;
                                if ($attempts >= 3 && $row['role'] !== 'Admin') {
                                    $conn->query("UPDATE users SET failed_attempts = $attempts, is_locked = 1 WHERE id = " . $row['id']);
                                    $error = "Account locked due to 3 failed attempts. Please contact Admin.";
                                } else {
                                    $conn->query("UPDATE users SET failed_attempts = $attempts WHERE id = " . $row['id']);
                                    $error = "Invalid password. Attempt $attempts of 3.";
                                }
                            }
                        }
                    }
                }
            } else {
                if ($error === '') {
                    $error = "Invalid username or password.";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Workspace Login</title>
    <link rel="stylesheet" href="../assets/style.css">
    <link rel="shortcut icon" href="../assets/favicon.ico" type="image/x-icon">
    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, rgba(15, 23, 42, 0.92), rgba(30, 64, 175, 0.88)), url('https://images.unsplash.com/photo-1498050108023-c5249f4df085?auto=format&fit=crop&w=1600&q=80') center/cover no-repeat;
            color: #f8fafc;
            font-family: Inter, sans-serif;
        }

        .auth-box {
            width: 100%;
            max-width: 420px;
            padding: 36px;
            border-radius: 24px;
            backdrop-filter: blur(18px);
            background: rgba(255, 255, 255, 0.12);
            box-shadow: 0 40px 120px rgba(0, 0, 0, 0.25);
            border: 1px solid rgba(255, 255, 255, 0.15);
        }

        .auth-logo {
            width: auto;
            height: 68px;
            margin: 0 auto 22px auto;
            display: block;
        }

        .auth-title {
            font-size: 28px;
            margin: 0 0 8px 0;
            color: #f8fafc;
        }

        .auth-copy {
            margin: 0 0 24px;
            color: #cbd5e1;
            font-size: 14px;
        }

        .auth-input {
            width: 100%;
            margin-bottom: 16px;
            padding: 14px 16px;
            border-radius: 16px;
            border: 1px solid rgba(255, 255, 255, 0.18);
            background: rgba(15, 23, 42, 0.75);
            color: white;
            outline: none;
            box-sizing: border-box;
        }

        .auth-input::placeholder {
            color: rgba(255, 255, 255, 0.62);
        }

        .auth-button {
            width: 100%;
            padding: 14px 16px;
            border: none;
            border-radius: 16px;
            background: #3b82f6;
            color: white;
            font-weight: 700;
            letter-spacing: .02em;
            cursor: pointer;
            box-shadow: 0 18px 30px rgba(59, 130, 246, 0.28);
        }

        .error-banner {
            color: #fee2e2;
            background: rgba(220, 38, 38, 0.12);
            border-left: 4px solid #ef4444;
            padding: 14px 16px;
            border-radius: 14px;
            margin-bottom: 18px;
        }
    </style>
</head>

<body>
    <div class="auth-box">
        <img src="../assets/logo.png" alt="CHC Logo" class="auth-logo" onerror="this.src=''; this.alt='CHC LOGO';">
        <h1 class="auth-title">Secure Workspace Login</h1>
        <p class="auth-copy">Access your dashboard, manage leads, and continue operations securely.</p>

        <?php if ($error != ''): ?>
            <div class="error-banner"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <form method="POST">
            <input class="auth-input" type="text" name="username" placeholder="Username" required>

            <div style="position: relative; width: 100%;">
                <input type="password" id="user_password" name="password" class="auth-input" placeholder="Password" required style="width: 100%; padding-right: 45px; display: block;">

                <button type="button" id="toggleBtn" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; padding: 0; display: flex; align-items: center; justify-content: center; z-index: 10;">
                    <svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#64748B" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path id="eyePath" d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                        <circle id="eyeCircle" cx="12" cy="12" r="3"></circle>
                        <line id="eyeSlash" x1="1" y1="1" x2="23" y2="23" style="display:none; stroke: #dc3545;"></line>
                    </svg>
                </button>
            </div>

            <button type="submit" class="auth-button">Authenticate</button>
        </form>
        <div style="margin-top:18px; font-size:13px; color:#cbd5e1; text-align:center;"><a href="forgot_password.php" style="color:#bfdbfe; text-decoration:none;">Forgot password?</a></div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const toggleBtn = document.getElementById('toggleBtn');
            const passwordField = document.getElementById('user_password');
            const eyeSlash = document.getElementById('eyeSlash');

            if (toggleBtn && passwordField) {
                toggleBtn.addEventListener('click', function() {
                    const isPassword = passwordField.getAttribute('type') === 'password';
                    passwordField.setAttribute('type', isPassword ? 'text' : 'password');

                    // Toggle the visibility of the line through the eye
                    eyeSlash.style.display = isPassword ? 'block' : 'none';
                });
            }
        });
    </script>
</body>

</html>