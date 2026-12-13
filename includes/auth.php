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

// Configure safe error handling globally across all PHP entrypoints
$__ucmsIsDev = (getenv('APP_ENV') === 'development');
ini_set('display_errors', $__ucmsIsDev ? '1' : '0');
ini_set('display_startup_errors', $__ucmsIsDev ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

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
 * Get currently authenticated user array (revalidated against DB once per request) or null.
 * Suspended/inactive/deleted accounts lose access immediately; changed roles, departments,
 * semesters, and has_changed_password take effect immediately.
 */
function getCurrentUser(): ?array {
    static $revalidated = false;
    validateSessionTimeout();

    if (empty($_SESSION['user']['id'])) {
        return null;
    }

    if (!$revalidated) {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT u.id, u.username, u.email, u.full_name, u.role, u.department_id,
                       u.semester, u.roll_number, u.designation, u.has_changed_password, u.status,
                       d.name AS department_name, d.code AS department_code
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE u.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => (int)$_SESSION['user']['id']]);
            $fresh = $stmt->fetch();

            if (!$fresh || ($fresh['status'] ?? '') !== 'active') {
                $_SESSION = [];
                if (ini_get("session.use_cookies")) {
                    $params = session_get_cookie_params();
                    setcookie(session_name(), '', time() - 42000,
                        $params["path"], $params["domain"],
                        $params["secure"], $params["httponly"]
                    );
                }
                session_destroy();
                $revalidated = true;
                return null;
            }

            $_SESSION['user'] = array_merge($_SESSION['user'], $fresh);
            $revalidated = true;
        } catch (Exception $e) {
            error_log('Session revalidation failed: ' . $e->getMessage());
            return null;
        }
    }

    return $_SESSION['user'] ?? null;
}

/**
 * Retrieve the authoritative active academic session from cms_settings.
 * Returns empty string if unconfigured (never invents or guesses a session).
 */
function getActiveAcademicSession(PDO $pdo): string {
    static $cached = false;
    static $activeSession = '';

    if ($cached) {
        return $activeSession;
    }

    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM cms_settings WHERE setting_key = 'active_session' LIMIT 1");
        $stmt->execute();
        $val = trim((string)($stmt->fetchColumn() ?: ''));
        $activeSession = $val;
    } catch (Exception $e) {
        error_log('Failed to read active_session: ' . $e->getMessage());
        $activeSession = '';
    }

    $cached = true;
    return $activeSession;
}

/**
 * Verify that a teacher has an active course allocation for the CURRENT academic session.
 */
function isTeacherAllocatedToCourse(PDO $pdo, int $facultyId, int $courseId): bool {
    if ($facultyId <= 0 || $courseId <= 0) {
        return false;
    }
    $activeSession = getActiveAcademicSession($pdo);
    if ($activeSession === '') {
        return false;
    }
    $stmt = $pdo->prepare("
        SELECT id FROM course_allocations
        WHERE course_id = :cid AND faculty_id = :fid AND session = :sess
        LIMIT 1
    ");
    $stmt->execute([':cid' => $courseId, ':fid' => $facultyId, ':sess' => $activeSession]);
    return (bool)$stmt->fetch();
}

/**
 * Build SQL WHERE condition restricting student_reports (joined with student `users u`)
 * to students enrolled in courses actively assigned to the teacher for the current session.
 */
function buildTeacherInquiryScopeSql(PDO $pdo, int $teacherId, array &$params): string {
    if ($teacherId <= 0) {
        return '1=0';
    }
    $activeSession = getActiveAcademicSession($pdo);
    if ($activeSession === '') {
        return '1=0';
    }
    $params[':ti_fid']  = $teacherId;
    $params[':ti_sess'] = $activeSession;
    return "(
        u.role = 'student'
        AND u.department_id IS NOT NULL
        AND u.semester IS NOT NULL
        AND EXISTS (
            SELECT 1
            FROM courses c_ti
            JOIN course_allocations ca_ti ON ca_ti.course_id = c_ti.id
            WHERE ca_ti.faculty_id = :ti_fid
              AND ca_ti.session = :ti_sess
              AND c_ti.department_id = u.department_id
              AND c_ti.semester = u.semester
        )
    )";
}

/**
 * Verify server-side whether a teacher is authorized to view or manage a specific student report.
 */
function isTeacherAuthorizedForReport(PDO $pdo, int $teacherId, int $reportId): bool {
    if ($teacherId <= 0 || $reportId <= 0) {
        return false;
    }
    $params = [':ti_rid' => $reportId];
    $scopeSql = buildTeacherInquiryScopeSql($pdo, $teacherId, $params);
    $stmt = $pdo->prepare("
        SELECT sr.id
        FROM student_reports sr
        JOIN users u ON sr.student_id = u.id
        WHERE sr.id = :ti_rid AND {$scopeSql}
        LIMIT 1
    ");
    $stmt->execute($params);
    return (bool)$stmt->fetch();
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
        error_log('Login rate limit check failed (failing closed): ' . $e->getMessage());
        return false; // Fail closed on DB error to prevent brute-force bypass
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

/**
 * Build strict SQL WHERE clause for notification visibility & recipient targeting.
 * Enforces individual recipient, role, department, semester, and teacher course-assignment rules.
 */
function buildNotificationVisibilitySql(array $user, array &$params): string {
    $uid  = (int)($user['id'] ?? 0);
    $role = $user['role'] ?? 'student';
    $did  = (int)($user['department_id'] ?? 0);
    $sem  = (int)($user['semester'] ?? 0);

    $params[':nv_uid']  = $uid;
    $params[':nv_role'] = $role;
    $params[':nv_did']  = $did;

    $courseClause = 'n.course_id IS NULL';
    if ($role === 'student') {
        $params[':nv_cdid'] = $did;
        $params[':nv_csem'] = $sem;
        $courseClause = "(n.course_id IS NULL OR EXISTS (SELECT 1 FROM courses nc WHERE nc.id = n.course_id AND nc.department_id = :nv_cdid AND nc.semester = :nv_csem))";
    } elseif ($role === 'teacher') {
        $activeSession = getActiveAcademicSession(Database::getConnection());
        if ($activeSession !== '') {
            $params[':nv_cuid'] = $uid;
            $params[':nv_csess'] = $activeSession;
            $courseClause = "(n.course_id IS NULL OR EXISTS (SELECT 1 FROM course_allocations nca WHERE nca.course_id = n.course_id AND nca.faculty_id = :nv_cuid AND nca.session = :nv_csess))";
        } else {
            $courseClause = "n.course_id IS NULL";
        }
    } elseif ($role === 'hod') {
        $params[':nv_cdid'] = $did;
        $courseClause = "(n.course_id IS NULL OR EXISTS (SELECT 1 FROM courses nc WHERE nc.id = n.course_id AND nc.department_id = :nv_cdid))";
    } elseif ($role === 'admin') {
        $courseClause = '1=1';
    }

    return "(
        n.user_id = :nv_uid
        OR (
            n.user_id IS NULL
            AND (n.role = 'all' OR n.role = :nv_role)
            AND (n.department_id IS NULL OR n.department_id = :nv_did)
            AND {$courseClause}
        )
    )";
}

/**
 * Verify whether a user is authorized to view or modify a specific notification.
 */
function isUserEligibleForNotification(PDO $pdo, array $user, int $notifId): bool {
    if ($notifId <= 0) {
        return false;
    }
    $params = [':nv_target_id' => $notifId];
    $whereSql = buildNotificationVisibilitySql($user, $params);
    $stmt = $pdo->prepare("SELECT n.id FROM notifications n WHERE n.id = :nv_target_id AND {$whereSql} LIMIT 1");
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}

/**
 * Resolve the Computer Science department ID dynamically from the `departments` table
 * using its unique institutional code ('CS').
 * Returns null if missing or ambiguous (never hardcodes numeric ID 1).
 */
function getComputerScienceDepartmentId(PDO $pdo): ?int {
    static $cached = false;
    static $csDeptId = null;

    if ($cached) {
        return $csDeptId;
    }

    try {
        $stmt = $pdo->query("SELECT id FROM departments WHERE UPPER(TRIM(code)) = 'CS'");
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1 && (int)$ids[0] > 0) {
            $csDeptId = (int)$ids[0];
        } else {
            error_log('Security Config Error: Computer Science department (code=CS) is missing or ambiguous. Count=' . count($ids));
            $csDeptId = null;
        }
    } catch (Exception $e) {
        error_log('Failed to resolve CS department ID: ' . $e->getMessage());
        $csDeptId = null;
    }

    $cached = true;
    return $csDeptId;
}

/**
 * Determine if the authenticated user belongs to the Computer Science department.
 */
function isComputerScienceUser(PDO $pdo, array $user): bool {
    $userDid = (int)($user['department_id'] ?? 0);
    if ($userDid <= 0) {
        return false;
    }
    $csDeptId = getComputerScienceDepartmentId($pdo);
    return ($csDeptId !== null && $userDid === $csDeptId);
}

/**
 * Build strict SQL WHERE clause for announcement visibility & targeting.
 * Enforces role audience, database-verified CS-only targeting, department, semester/course, and expiration rules.
 */
function buildAnnouncementVisibilitySql(array $user, array &$params, ?PDO $pdo = null): string {
    $uid  = (int)($user['id'] ?? 0);
    $role = $user['role'] ?? 'student';
    $did  = (int)($user['department_id'] ?? 0);
    $sem  = (int)($user['semester'] ?? 0);

    if ($role === 'admin') {
        return '1=1';
    }

    if ($pdo === null) {
        $pdo = Database::getConnection();
    }

    $isCsUser = isComputerScienceUser($pdo, $user);

    $params[':av_did'] = $did;
    $expiryClause = '(a.expires_at IS NULL OR a.expires_at >= CURDATE())';

    if ($role === 'student') {
        $params[':av_cdid'] = $did;
        $params[':av_csem'] = $sem;
        $audList = $isCsUser
            ? "('all', 'students', 'cs_only', 'department', 'course')"
            : "('all', 'students', 'department', 'course')";
        $courseClause = "(a.course_id IS NULL OR EXISTS (SELECT 1 FROM courses ac WHERE ac.id = a.course_id AND ac.department_id = :av_cdid AND ac.semester = :av_csem))";
    } elseif ($role === 'teacher') {
        $activeSession = getActiveAcademicSession($pdo);
        $audList = $isCsUser
            ? "('all', 'teachers', 'cs_only', 'department', 'course')"
            : "('all', 'teachers', 'department', 'course')";
        if ($activeSession !== '') {
            $params[':av_cuid'] = $uid;
            $params[':av_csess'] = $activeSession;
            $courseClause = "(a.course_id IS NULL OR EXISTS (SELECT 1 FROM course_allocations aca WHERE aca.course_id = a.course_id AND aca.faculty_id = :av_cuid AND aca.session = :av_csess))";
        } else {
            $courseClause = "a.course_id IS NULL";
        }
    } elseif ($role === 'hod') {
        $params[':av_cdid'] = $did;
        $audList = $isCsUser
            ? "('all', 'teachers', 'cs_only', 'department', 'course')"
            : "('all', 'teachers', 'department', 'course')";
        $courseClause = "(a.course_id IS NULL OR EXISTS (SELECT 1 FROM courses ac WHERE ac.id = a.course_id AND ac.department_id = :av_cdid))";
    } else {
        return '1=0';
    }

    return "(
        a.audience IN {$audList}
        AND (a.department_id IS NULL OR a.department_id = :av_did)
        AND {$courseClause}
        AND {$expiryClause}
    )";
}

/**
 * Verify whether a user is authorized to view or mark-read a specific announcement.
 */
function isUserEligibleForAnnouncement(PDO $pdo, array $user, int $annId): bool {
    if ($annId <= 0) {
        return false;
    }
    $params = [':av_target_id' => $annId];
    $whereSql = buildAnnouncementVisibilitySql($user, $params, $pdo);
    $stmt = $pdo->prepare("SELECT a.id FROM announcements a WHERE a.id = :av_target_id AND {$whereSql} LIMIT 1");
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}
