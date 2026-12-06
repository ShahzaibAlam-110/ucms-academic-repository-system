<?php
/**
 * UCMS Unified Digital Campus Portal
 * Password Update & Security Enforcement Handler
 * Pure PHP 8+ PDO & MySQL with strict verification of existing password.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

sendSecurityHeaders();

$user = requireAuth('index.php');
$userId = (int)$user['id'];

$pdo = Database::getConnection();

$currentPassword = $_POST['current_password'] ?? '';
$newPassword     = $_POST['new_password'] ?? '';
$confirmPassword = $_POST['confirm_password'] ?? '';
$csrfToken       = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

$response = ['success' => false, 'message' => ''];

// 1. Verify CSRF Token (REQUIRED for both AJAX and standard forms)
if (!verifyCsrfToken($csrfToken)) {
    $response['message'] = 'Security validation failed (CSRF token missing or invalid).';
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
    $_SESSION['password_error'] = $response['message'];
    header('Location: index.php');
    exit;
}

// 2. Validate Password Rules
if (strlen($newPassword) < 8) {
    $response['message'] = 'New password must contain at least 8 characters.';
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
    $_SESSION['password_error'] = $response['message'];
    header('Location: index.php');
    exit;
}

if ($newPassword !== $confirmPassword) {
    $response['message'] = 'New password and confirmation do not match.';
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
    $_SESSION['password_error'] = $response['message'];
    header('Location: index.php');
    exit;
}

// 3. Verify Existing Password (REQUIRED for all standard password updates)
$stmt = $pdo->prepare("SELECT password_hash, has_changed_password FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $userId]);
$userRecord = $stmt->fetch();

if (!$userRecord) {
    $response['message'] = 'User account record not found.';
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
    $_SESSION['password_error'] = $response['message'];
    header('Location: index.php');
    exit;
}

// Only exempt from current-password check when the database confirms first-login setup is pending
$isPendingFirstLogin = ((int)$userRecord['has_changed_password'] === 0);
if (!$isPendingFirstLogin) {
    if (empty($currentPassword) || !password_verify($currentPassword, $userRecord['password_hash'])) {
        $response['message'] = 'Current password is incorrect. Verification failed.';
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode($response);
            exit;
        }
        $_SESSION['password_error'] = $response['message'];
        header('Location: index.php');
        exit;
    }
}

// 4. Update Password with BCRYPT Hash
$newHash = password_hash($newPassword, PASSWORD_BCRYPT);
$upStmt = $pdo->prepare("
    UPDATE users 
    SET password_hash = :hash, has_changed_password = 1, updated_at = NOW() 
    WHERE id = :id
");
$upStmt->execute([
    ':hash' => $newHash,
    ':id'   => $userId
]);

// Update active session state
$_SESSION['user']['has_changed_password'] = 1;
session_regenerate_id(true);

// 5. Audit Logging
logAudit($pdo, $userId, 'PASSWORD_CHANGE', 'User successfully changed institutional password credentials.');

$response['success'] = true;
$response['message'] = 'Password updated successfully! Your credentials have been secured.';

if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

$_SESSION['success_flash'] = $response['message'];
header('Location: index.php');
exit;
