<?php
/**
 * UCMS Unified Digital Campus Portal
 * Institutional Authentication Engine
 * Pure PHP 8+ PDO & MySQL with Session Regeneration & Brute-Force Rate Limiting
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

sendSecurityHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$identifier = trim($_POST['username'] ?? '');
$password   = trim($_POST['password'] ?? '');
$targetRole = trim($_POST['role'] ?? '');
$ip         = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

if (empty($identifier) || empty($password)) {
    $_SESSION['login_error'] = 'Please provide both your institutional username/email and password.';
    header('Location: index.php#portal-login-card');
    exit;
}

$pdo = Database::getConnection();

// Check Brute-Force Rate Limit (Max 5 failed attempts in past 15 mins)
if (!checkLoginRateLimit($pdo, $ip)) {
    $_SESSION['login_error'] = 'Access temporarily restricted: Too many failed login attempts. Please wait 15 minutes before retrying.';
    logAudit($pdo, null, 'LOGIN_LOCKED', "Brute-force limit triggered for identifier [{$identifier}] from IP {$ip}");
    header('Location: index.php#portal-login-card');
    exit;
}

// Query user by username or official institutional email
$stmt = $pdo->prepare("
    SELECT u.*, d.name AS department_name, d.code AS department_code 
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE (u.username = :ident1 OR u.email = :ident2)
    LIMIT 1
");
$stmt->execute([':ident1' => $identifier, ':ident2' => $identifier]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    // Record failed login attempt in audit trail
    logAudit($pdo, $user ? (int)$user['id'] : null, 'LOGIN_FAILED', "Failed login attempt for identifier [{$identifier}] from IP {$ip}");
    $_SESSION['login_error'] = 'Invalid institutional credentials. Please verify your username/email and password.';
    header('Location: index.php#portal-login-card');
    exit;
}

// Account status check
if ($user['status'] !== 'active') {
    logAudit($pdo, (int)$user['id'], 'LOGIN_BLOCKED', "Inactive/suspended user [{$user['username']}] attempted sign in.");
    $_SESSION['login_error'] = "Account status is '{$user['status']}'. Please contact the Chief Registrar Office.";
    header('Location: index.php#portal-login-card');
    exit;
}

// SECURITY: Regenerate session ID upon successful authentication to prevent session fixation
session_regenerate_id(true);

// Set authenticated session state
$_SESSION['user'] = [
    'id'                   => (int)$user['id'],
    'username'             => $user['username'],
    'email'                => $user['email'],
    'full_name'            => $user['full_name'],
    'role'                 => $user['role'],
    'department_id'        => $user['department_id'] ? (int)$user['department_id'] : null,
    'department_name'      => $user['department_name'] ?? 'General Administration',
    'department_code'      => $user['department_code'] ?? 'ADMIN',
    'semester'             => $user['semester'] ? (int)$user['semester'] : null,
    'roll_number'          => $user['roll_number'],
    'designation'          => $user['designation'],
    'has_changed_password' => (int)$user['has_changed_password'],
    'login_time'           => date('Y-m-d H:i:s'),
];
$_SESSION['last_activity'] = time();

// Clear any login error flags
unset($_SESSION['login_error']);

// Audit trail logging
logAudit($pdo, (int)$user['id'], 'USER_LOGIN', "Successful login to role workspace: " . strtoupper($user['role']));

// If AJAX request, return JSON
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    echo json_encode([
        'success'              => true,
        'user'                 => $_SESSION['user'],
        'has_changed_password' => (int)$user['has_changed_password'],
        'redirect'             => 'index.php'
    ]);
    exit;
}

header('Location: index.php');
exit;
