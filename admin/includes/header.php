<?php
require_once __DIR__ . '/bootstrap.php';
$page_title = $page_title ?? 'Admin Portal';
$active_page = basename($_SERVER['PHP_SELF'] ?? 'index.php');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= admin_h($page_title) ?> - Consumer Healthcare Compliance</title>
    <link rel="stylesheet" href="../assets/style.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="admin.css?v=2">
    <link rel="shortcut icon" href="../assets/favicon.ico" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/keytable/2.11.2/css/keyTable.dataTables.min.css">
    <style>
        .admin-filter-trigger {
            margin-left: 7px;
            padding: 3px 5px;
            color: #64748b;
            background: transparent;
            border: 0;
            border-radius: 4px;
            cursor: pointer;
        }

        .admin-filter-trigger:hover,
        .admin-filter-trigger[aria-expanded="true"] {
            color: #2563eb;
            background: #eff6ff;
        }

        .admin-filter-menu {
            position: fixed;
            z-index: 1000001;
            width: min(260px, calc(100vw - 16px));
            max-height: min(360px, calc(100vh - 16px));
            display: flex;
            flex-direction: column;
            padding: 10px;
            color: #1e293b;
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            box-shadow: 0 12px 30px rgb(15 23 42 / 18%);
            box-sizing: border-box;
        }

        .admin-filter-search {
            width: 100%;
            box-sizing: border-box;
            margin-bottom: 8px;
            padding: 8px;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
        }

        .admin-filter-options {
            overflow-y: auto;
            min-height: 0;
            display: grid;
            gap: 2px;
        }

        .admin-filter-option {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 5px;
            font-size: 12px;
            font-weight: 400;
            cursor: pointer;
            overflow-wrap: anywhere;
        }

        .admin-filter-option input {
            flex: 0 0 auto;
            margin: 0;
        }

        .admin-filter-clear {
            align-self: flex-start;
            margin-top: 8px;
            padding: 5px 2px;
            color: #2563eb;
            background: transparent;
            border: 0;
            cursor: pointer;
        }

        .admin-filter-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 8px;
        }

        .admin-filter-apply {
            padding: 7px 12px;
            color: #fff;
            background: #2563eb;
            border: 0;
            border-radius: 4px;
            cursor: pointer;
        }

        .admin-grid-search {
            display: flex;
            justify-content: flex-end;
            padding: 12px 14px;
            background: #fff;
            border-bottom: 1px solid #dce5e3;
        }

        .admin-grid-search input {
            width: min(420px, 100%);
            min-height: 42px;
            padding: 0 18px;
            border: 1px solid #d5dedb;
            border-radius: 24px;
            box-shadow: 0 1px 4px rgb(15 23 42 / 10%);
            font: 14px 'DM Sans', sans-serif;
        }

        table.dataTable tbody > tr > td.focus,
        table.dataTable tbody > tr > th.focus {
            outline: 2px solid #2563eb;
            outline-offset: -2px;
        }

        .admin-modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 1000002;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgb(15 23 42 / 70%);
            box-sizing: border-box;
        }

        .admin-modal-backdrop.open {
            display: flex;
        }

        .admin-modal {
            width: min(800px, 100%);
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            padding: 20px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 20px 60px rgb(0 0 0 / 30%);
            box-sizing: border-box;
        }

        .admin-modal-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .admin-modal-head h2 {
            margin: 0;
            color: #0f172a;
            font-size: 18px;
        }

        .admin-modal-close {
            padding: 0 4px;
            color: #64748b;
            background: transparent;
            border: 0;
            font-size: 26px;
            line-height: 1;
            cursor: pointer;
        }

        .admin-modal-body {
            min-height: 0;
            overflow-y: auto;
        }

        .admin-modal-audio {
            position: sticky;
            top: 0;
            z-index: 1;
            padding: 10px 0;
            background: #fff;
        }

        .admin-modal-audio audio {
            display: block;
            width: 100%;
        }

        .admin-report-text {
            max-height: 60vh;
            overflow-y: auto;
            margin: 0;
            padding: 15px;
            color: #1e293b;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-family: inherit;
            font-size: 13px;
            line-height: 1.6;
        }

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
            grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr) !important;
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
                <div class="agent-name"><?= admin_h($admin_role) ?>: <span><?= admin_h($_SESSION['username'] ?? 'Unknown') ?></span></div>
            </div>
            <div class="col-center">
                <?php if (file_exists(__DIR__ . '/../../shared/us_clock.php')) include __DIR__ . '/../../shared/us_clock.php'; ?>
            </div>
            <div class="col-right"></div>
        </div>
        <div class="nav-row-custom" style="grid-template-columns: 1fr auto 1fr !important;">
            <div class="col-left"><a href="../auth/logout.php" class="top-nav-btn nav-logout"><i class="fas fa-power-off" style="margin-right:5px;"></i> Logout</a></div>
            <div class="col-center nav-links-center" style="margin-left:0 !important;">
                <a href="index.php" class="top-nav-btn <?= $active_page === 'index.php' ? 'active' : '' ?>">Dashboard</a>
                <a href="posted_leads.php" class="top-nav-btn <?= $active_page === 'posted_leads.php' ? 'active' : '' ?>">Posted Leads</a>
                <a href="qc.php" class="top-nav-btn <?= $active_page === 'qc.php' ? 'active' : '' ?>">Quality Check</a>
                <a href="attendance.php" class="top-nav-btn <?= $active_page === 'attendance.php' ? 'active' : '' ?>">Attendance</a>
                <a href="break_logs.php" class="top-nav-btn <?= $active_page === 'break_logs.php' ? 'active' : '' ?>">Break Logs</a>
            </div>
            <div class="col-right"></div>
        </div>
    </div>
    <div id="main-wrapper" class="main">