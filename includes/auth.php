<?php
/**
 * UCMS Authentication, Session & Authorization Engine
 * Provides server-side Role-Based Access Control (RBAC), CSRF protection,
 * security headers, session lifecycle management, login rate limiting, and audit helpers.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    // Configure session cookie security flags
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        ini_set('session.cookie_secure', '1');
    }
    session_start();
}

require_once __DIR__ . '/../config/db.php';

/**
 * Send standard enterprise security headers
 */
function sendSecurityHeaders(): void {
    if (!headers_sent()) {
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('X-XSS-Protection: 1; mode=block');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
}

/**
 * Validate active session timeout (2 hours of inactivity)
 */
function validateSessionTimeout(): void {
    $timeout = 7200; // 2 hours
    if (isset($_SESSION['last_activity'])) {
        if (time() - $_SESSION['last_activity'] > $timeout) {
            // Session expired due to inactivity
            $_SESSION = [];
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $params["path"], $params["domain"],
                    $params["secure"], $params["httponly"]
                );
            }
            session_destroy();
            header('Location: index.php?timeout=1');
            exit;
        }
    }
    $_SESSION['last_activity'] = time();
}

/**
 * Get currently authenticated user array or null
 */
function getCurrentUser(): ?array {
    validateSessionTimeout();
    return $_SESSION['user'] ?? null;
}

/**
 * Enforce authentication: redirect or exit if not authenticated
 */
function requireAuth(?string $redirectUrl = 'index.php'): array {
    sendSecurityHeaders();
    $user = getCurrentUser();
    if ($user === null) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Authentication required. Please sign in.']);
            exit;
        }
        header("Location: {$redirectUrl}");
        exit;
    }
    return $user;
}

/**
 * Enforce role-based access control
 * @param array|string $allowedRoles e.g. ['admin', 'hod'] or 'student'
 */
function requireRole($allowedRoles, ?string $redirectUrl = 'index.php'): array {
    $user = requireAuth($redirectUrl);
    $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];

    if (!in_array($user['role'], $roles, true)) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Unauthorized: Access restricted to authorized roles.']);
            exit;
        }
        header("Location: {$redirectUrl}");
        exit;
    }

    return $user;
}

/**
 * Generate or retrieve CSRF token
 */
function getCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validate CSRF token
 */
function verifyCsrfToken(?string $token): bool {
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Sanitize string output for safe HTML display
 */
function e(?string $string): string {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Insert an audit log entry with IP and User-Agent
 */
function logAudit(PDO $pdo, ?int $userId, string $action, string $details): void {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', 0, 250);

        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, details, ip_address, user_agent, created_at)
            VALUES (:uid, :action, :details, :ip, :ua, NOW())
        ");
        $stmt->execute([
            ':uid'     => $userId,
            ':action'  => $action,
            ':details' => $details,
            ':ip'      => $ip,
            ':ua'      => $ua
        ]);
    } catch (Exception $e) {
        // Non-blocking failure for audit logs
        error_log("Audit log failed: " . $e->getMessage());
    }
}

/**
 * Check login brute-force rate limit (Max 5 failures per 15 minutes per IP)
 */
function checkLoginRateLimit(PDO $pdo, string $ip): bool {
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM audit_logs
            WHERE action = 'LOGIN_FAILED'
              AND ip_address = :ip
              AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ");
        $stmt->execute([':ip' => $ip]);
        $failures = (int)$stmt->fetchColumn();
        return $failures < 5;
    } catch (Exception $e) {
        return true; // Fail open for login availability if audit fails
    }
}

/**
 * Dispatch In-App Notification to targeted users/cohort
 */
function dispatchNotification(
    PDO $pdo,
    ?int $userId,
    string $role,
    ?int $departmentId,
    ?int $courseId,
    string $title,
    string $message,
    string $type,
    ?string $linkUrl = null
): void {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, role, department_id, course_id, title, message, type, link_url, is_read, created_at)
            VALUES (:uid, :role, :did, :cid, :title, :msg, :type, :link, 0, NOW())
        ");
        $stmt->execute([
            ':uid'   => $userId,
            ':role'  => $role,
            ':did'   => $departmentId,
            ':cid'   => $courseId,
            ':title' => $title,
            ':msg'   => $message,
            ':type'  => $type,
            ':link'  => $linkUrl
        ]);
    } catch (Exception $e) {
        error_log("Notification dispatch error: " . $e->getMessage());
    }
}
