<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('is_on_shift') && file_exists(__DIR__ . '/../../config/security.php')) {
    require_once __DIR__ . '/../../config/security.php';
}

$team = $_SESSION['team'] ?? 'Team1';

if (function_exists('is_on_shift')) {
    $shift_status = is_on_shift($team)
        ? '<span style="color: #28a745; font-weight: bold;"><i class="fas fa-circle"></i> Active</span>'
        : '<span style="color: #dc3545; font-weight: bold;"><i class="fas fa-circle-notch"></i> Offline</span>';
} else {
    $shift_status = '<span style="color: #28a745; font-weight: bold;"><i class="fas fa-circle"></i> Active</span>';
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receptionist Portal - Consumer Healthcare Compliance</title>

    <link rel="stylesheet" href="../assets/style.css?v=<?php echo time(); ?>">
    <link rel="shortcut icon" href="../assets/favicon.ico" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Securely pass the exact PHP session role to Electron
            if (window.electronAPI && window.electronAPI.setUserRole) {
                const currentRole = "<?php echo htmlspecialchars($_SESSION['role'] ?? '', ENT_QUOTES, 'UTF-8'); ?>";
                window.electronAPI.setUserRole(currentRole);
            }
        });
    </script>


    <style>
        html,
        body {
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            display: block !important;
            padding-top: 85px !important;
            background-color: #0B192C !important;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            overflow-x: hidden !important;
        }

        #master-top-nav {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            right: 0 !important;
            width: 100% !important;
            height: auto !important;
            background-color: #0A2540 !important;
            padding: 12px 30px !important;
            display: flex !important;
            flex-direction: column !important;
            gap: 12px !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
            z-index: 999999 !important;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.4) !important;
            box-sizing: border-box !important;
        }

        .nav-row-custom {
            display: grid !important;
            grid-template-columns: 1fr max-content 1fr !important;
            align-items: center !important;
            width: 100% !important;
            gap: 20px !important;
        }

        .col-left {
            justify-self: start !important;
        }

        .col-center {
            justify-self: center !important;
            display: flex !important;
            align-items: center !important;
            gap: 12px !important;
        }

        .col-right {
            justify-self: end !important;
            display: flex !important;
            gap: 10px !important;
            align-items: center !important;
        }

        .brand-group {
            display: flex !important;
            flex-direction: row !important;
            align-items: center !important;
            gap: 15px !important;
        }

        .brand-group img {
            height: 40px !important;
            background: #ffffff !important;
            padding: 4px 10px !important;
            border-radius: 6px !important;
            object-fit: contain !important;
        }

        .agent-name {
            color: #94a3b8 !important;
            font-size: 13px !important;
            font-weight: 600 !important;
            letter-spacing: 0.5px !important;
            white-space: nowrap !important;
        }

        .agent-name span {
            color: #ffffff !important;
        }

        .nav-links-center {
            display: flex !important;
            gap: 10px !important;
            align-items: center !important;
            flex-wrap: wrap !important;
            justify-content: center !important;
        }

        .top-nav-btn {
            color: #e2e8f0 !important;
            text-decoration: none !important;
            padding: 8px 16px !important;
            border-radius: 6px !important;
            font-weight: 600 !important;
            font-size: 13px !important;
            background: rgba(255, 255, 255, 0.08) !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            transition: all 0.2s ease-in-out !important;
            cursor: pointer !important;
            display: inline-flex !important;
            align-items: center !important;
            white-space: nowrap !important;
            box-sizing: border-box !important;
        }

        .top-nav-btn:hover {
            background: #007BFF !important;
            color: #ffffff !important;
            border-color: #007BFF !important;
        }

        .top-nav-btn.active {
            background: #007BFF !important;
            color: #ffffff !important;
            border-color: #007BFF !important;
            box-shadow: 0 4px 12px rgba(0, 123, 255, 0.3) !important;
        }

        .top-nav-btn.nav-logout {
            background: rgba(239, 68, 68, 0.15) !important;
            color: #fca5a5 !important;
            border-color: rgba(239, 68, 68, 0.3) !important;
        }

        .top-nav-btn.nav-logout:hover {
            background: #ef4444 !important;
            color: #ffffff !important;
        }

        .top-nav-btn.nav-updates {
            color: #38bdf8 !important;
            background: rgba(56, 189, 248, 0.15) !important;
            border-color: rgba(56, 189, 248, 0.3) !important;
        }

        .top-nav-btn.nav-updates:hover {
            background: #38bdf8 !important;
            color: #ffffff !important;
        }

        #main-wrapper,
        .main {
            margin-left: 0 !important;
            padding: 20px !important;
            width: 100% !important;
            box-sizing: border-box !important;
            display: block !important;
            background-color: #0B192C !important;
        }

        .sidebar,
        #sidebar,
        aside,
        .top-nav {
            display: none !important;
            width: 0 !important;
        }
    </style>
</head>

<body>

    <div id="master-top-nav">
        <div class="nav-row-custom">
            <div class="col-left brand-group">
                <img src="../assets/logo.png" alt="CHC Logo" onerror="this.src=''; this.alt='CHC LOGO'; this.style.background='transparent'; this.style.color='#fff'; this.style.fontWeight='bold';">
                <div class="agent-name">Receptionist: <span><?php echo htmlspecialchars($_SESSION['username'] ?? 'Unknown'); ?></span></div>
            </div>

            <div class="col-center">
                <?php
                if (file_exists(__DIR__ . '/../../shared/us_clock.php')) {
                    include __DIR__ . '/../../shared/us_clock.php';
                }
                ?>
            </div>

            <div class="col-right">
                <?php
                if (file_exists(__DIR__ . '/../../shared/break_widget.php')) {
                    include __DIR__ . '/../../shared/break_widget.php';
                }
                ?>
                <a href="../auth/logout.php" class="top-nav-btn nav-logout"><i class="fas fa-power-off" style="margin-right:5px;"></i> Logout</a>
            </div>
        </div>

        <div class="nav-row-custom" style="grid-template-columns: 1fr auto 1fr !important;">
            <div class="col-left"></div>

            <div class="col-center nav-links-center" style="margin-left: 0 !important;">
                <a href="index.php" class="top-nav-btn <?php echo (basename($_SERVER['PHP_SELF']) == 'index.php') ? 'active' : ''; ?>">Inqueries</a>
                <a href="qc.php" class="top-nav-btn <?php echo (basename($_SERVER['PHP_SELF']) == 'qc.php') ? 'active' : ''; ?>">Quality Checking</a>
                <button type="button" id="landline-btn" class="top-nav-btn" onclick="openZoomPhone()">
                    <i class="fas fa-phone-alt" style="margin-right: 6px;"></i> Landline
                </button>

                <script>
                    let zoomOpen = false;

                    function openZoomPhone() {
                        zoomOpen = !zoomOpen;
                        const btn = document.getElementById('landline-btn');

                        // Toggle visual active state on the button
                        if (zoomOpen) {
                            btn.classList.add('active');
                        } else {
                            btn.classList.remove('active');
                        }

                        // Tell Electron to show/hide the Chromium dialer view
                        if (window.electronAPI && typeof window.electronAPI.toggleZoomDialer === 'function') {
                            window.electronAPI.toggleZoomDialer(zoomOpen);
                        }
                    }
                </script>
            </div>

            <div class="col-right">
            </div>
        </div>
    </div>

    <!-- Main Content Area Starts Here -->
    <div id="main-wrapper" class="main">