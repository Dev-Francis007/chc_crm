<?php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';

$admin_allowed_roles = ['Admin', 'Jr. Admin', 'Jr Admin', 'Jr_Admin', 'Auditor'];
protect($admin_allowed_roles);

$admin_user_id = (int)($_SESSION['user_id'] ?? 0);
if ($admin_user_id <= 0) {
    header('Location: ' . BASE_PATH . 'auth/login.php');
    exit;
}

$role_stmt = $conn->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
$role_stmt->bind_param('i', $admin_user_id);
$role_stmt->execute();
$role_row = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();

if (!$role_row) {
    session_destroy();
    header('Location: ' . BASE_PATH . 'auth/login.php');
    exit;
}

$_SESSION['role'] = $role_row['role'];
$admin_role = $_SESSION['role'];
if (in_array($admin_role, ['Jr Admin', 'Jr_Admin'], true)) {
    $admin_role = 'Jr. Admin';
}

if (!in_array($admin_role, $admin_allowed_roles, true)) {
    header('Location: ' . BASE_PATH . 'auth/login.php');
    exit;
}

$is_admin = $admin_role === 'Admin';
$admin_current_page = basename($_SERVER['PHP_SELF'] ?? 'index.php');
if (!$is_admin && in_array($admin_current_page, ['users.php'], true)) {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}
$admin_csrf_token = $_SESSION['admin_csrf_token'];

function admin_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function admin_lead_name(array $lead): string
{
    $name = trim((string)($lead['customer_name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($lead['first_name'] ?? '') . ' ' . (string)($lead['last_name'] ?? ''));
    }
    return $name !== '' ? $name : 'Unknown';
}

function admin_score(array $progress): string
{
    $score = $progress['score'] ?? null;
    return is_numeric($score) ? (string)(int)$score . ' correct' : '—';
}
