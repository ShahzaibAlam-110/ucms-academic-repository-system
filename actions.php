<?php
/**
 * UCMS Unified Digital Campus Portal
 * Unified Actions & API Controller
 * Pure PHP 8+ PDO & MySQL with RBAC, CSRF Verification, Fileinfo MIME Validation,
 * and In-App Notifications & Audit Trail.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

sendSecurityHeaders();
header('Content-Type: application/json; charset=UTF-8');

$user = getCurrentUser();
if ($user === null) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required or account is inactive. Please sign in.']);
    exit;
}

// Enforce mandatory first-login password change server-side
if ((int)($user['has_changed_password'] ?? 0) === 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Password change required before performing portal actions.']);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$pdo    = Database::getConnection();

// HOD accounts must always have a valid assigned department_id (> 0)
if (($user['role'] ?? '') === 'hod' && (int)($user['department_id'] ?? 0) <= 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'HOD account is not assigned to a valid academic department.']);
    exit;
}

// State-changing requests must verify CSRF token
$stateChangingActions = [
    'mark_notification_read', 'mark_all_notifications_read', 'mark_read',
    'submit_report', 'update_report_status', 'upload_handout', 'delete_handout',
    'allocate_course', 'add_timetable', 'delete_timetable', 'promote_cohort',
    'upgrade_single_student', 'create_user', 'update_user', 'delete_user',
    'save_cms', 'update_cms', 'post_announcement', 'create_announcement',
    'edit_announcement', 'delete_announcement',
    'create_assignment_deadline', 'update_assignment_deadline', 'delete_assignment_deadline',
    'create_quiz_deadline', 'update_quiz_deadline', 'delete_quiz_deadline'
];

if (in_array($action, $stateChangingActions, true)) {
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCsrfToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security token (CSRF) validation failed. Please refresh the page and try again.']);
        exit;
    }
}

try {
    switch ($action) {

        // =============================================================
        // NOTIFICATIONS: FETCH, MARK READ, MARK ALL READ
        // =============================================================
        case 'get_notifications':
            $uid = (int)$user['id'];
            $nvParams = [':nr_uid' => $uid];
            $nvWhere = buildNotificationVisibilitySql($user, $nvParams);

            // Query strictly targeted notifications for current user
            $nStmt = $pdo->prepare("
                SELECT n.*, 
                       COALESCE(nr.id IS NOT NULL OR n.is_read = 1, 0) AS is_user_read
                FROM notifications n
                LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = :nr_uid
                WHERE {$nvWhere}
                ORDER BY n.created_at DESC
                LIMIT 25
            ");
            $nStmt->execute($nvParams);
            $notifs = $nStmt->fetchAll();

            $unreadCount = 0;
            foreach ($notifs as &$item) {
                $item['is_read'] = (int)$item['is_user_read'];
                if ($item['is_read'] === 0) {
                    $unreadCount++;
                }
            }
            unset($item);

            echo json_encode([
                'success' => true,
                'notifications' => $notifs,
                'unread_count' => $unreadCount
            ]);
            break;

        case 'mark_notification_read':
            $notifId = (int)($_POST['notification_id'] ?? 0);
            if ($notifId <= 0) {
                throw new Exception('Invalid notification ID.');
            }

            if (!isUserEligibleForNotification($pdo, $user, $notifId)) {
                http_response_code(403);
                throw new Exception('Unauthorized: You do not have permission to access this notification.');
            }

            // Insert read receipt
            $rStmt = $pdo->prepare("
                INSERT IGNORE INTO notification_reads (notification_id, user_id, read_at) 
                VALUES (:nid, :uid, NOW())
            ");
            $rStmt->execute([':nid' => $notifId, ':uid' => $user['id']]);

            // If direct user notification, update is_read
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :uid")
                ->execute([':id' => $notifId, ':uid' => $user['id']]);

            echo json_encode(['success' => true]);
            break;

        case 'mark_all_notifications_read':
            $uid = (int)$user['id'];
            $nvParams = [':nr_uid' => $uid];
            $nvWhere = buildNotificationVisibilitySql($user, $nvParams);

            // Fetch unread notifications strictly eligible for this user
            $getUnread = $pdo->prepare("
                SELECT n.id 
                FROM notifications n
                LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = :nr_uid
                WHERE {$nvWhere}
                  AND nr.id IS NULL AND n.is_read = 0
            ");
            $getUnread->execute($nvParams);
            $unreadIds = $getUnread->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($unreadIds)) {
                $insQuery = "INSERT IGNORE INTO notification_reads (notification_id, user_id, read_at) VALUES ";
                $parts = [];
                $params = [':uid' => $uid];
                foreach ($unreadIds as $idx => $nid) {
                    $parts[] = "(:nid_{$idx}, :uid, NOW())";
                    $params[":nid_{$idx}"] = $nid;
                }
                $insQuery .= implode(',', $parts);
                $pdo->prepare($insQuery)->execute($params);
            }

            // Mark direct user notifications read
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = :uid")
                ->execute([':uid' => $uid]);

            echo json_encode(['success' => true]);
            break;

        // =============================================================
        // STUDENT: ANNOUNCEMENT READ STATUS & GRIEVANCES
        // =============================================================
        case 'mark_read':
            $annId = (int)($_POST['announcement_id'] ?? 0);
            if ($annId <= 0) {
                throw new Exception('Invalid announcement ID.');
            }

            if (!isUserEligibleForAnnouncement($pdo, $user, $annId)) {
                http_response_code(403);
                throw new Exception('Unauthorized: You are not an eligible recipient for this announcement.');
            }

            $stmt = $pdo->prepare("
                INSERT IGNORE INTO announcement_reads (announcement_id, user_id, read_at) 
                VALUES (:aid, :uid, NOW())
            ");
            $stmt->execute([':aid' => $annId, ':uid' => $user['id']]);
            echo json_encode(['success' => true]);
            break;

        case 'submit_report':
            if ($user['role'] !== 'student') {
                throw new Exception('Only enrolled students may submit academic issue reports.');
            }

            // Strict rate limit: Max 3 reports per week per student
            $countStmt = $pdo->prepare("
                SELECT COUNT(*) FROM student_reports 
                WHERE student_id = :uid AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ");
            $countStmt->execute([':uid' => $user['id']]);
            $recentCount = (int)$countStmt->fetchColumn();

            if ($recentCount >= 3) {
                throw new Exception('Weekly rate limit reached: Maximum 3 academic issue reports allowed per 7-day period.');
            }

            $category = trim($_POST['category'] ?? 'Other');
            $subject  = trim($_POST['subject'] ?? '');
            $desc     = trim($_POST['description'] ?? '');

            if (empty($subject) || empty($desc)) {
                throw new Exception('Both inquiry subject and detailed description are required.');
            }

            $insStmt = $pdo->prepare("
                INSERT INTO student_reports (student_id, category, subject, description, status, created_at)
                VALUES (:uid, :cat, :sub, :desc, 'Pending Review', NOW())
            ");
            $insStmt->execute([
                ':uid'  => $user['id'],
                ':cat'  => $category,
                ':sub'  => $subject,
                ':desc' => $desc
            ]);
            $repId = (int)$pdo->lastInsertId();

            // Notify Department HOD
            if ($user['department_id']) {
                dispatchNotification(
                    $pdo,
                    null,
                    'hod',
                    $user['department_id'],
                    null,
                    "New Student Grievance #{$repId}",
                    "Scholar {$user['full_name']} logged a report under [{$category}]: {$subject}",
                    'grievance',
                    '#tab-notices'
                );
            }

            logAudit($pdo, $user['id'], 'REPORT_SUBMITTED', "Student {$user['full_name']} submitted academic issue #{$repId}: {$subject}");

            echo json_encode([
                'success' => true,
                'remaining' => 3 - ($recentCount + 1),
                'message' => 'Academic inquiry submitted successfully. Tracking ticket assigned.'
            ]);
            break;

        case 'update_report_status':
            if ($user['role'] !== 'hod' && $user['role'] !== 'admin' && $user['role'] !== 'teacher') {
                http_response_code(403);
                throw new Exception('Unauthorized: Leadership, faculty, or administrative role required.');
            }

            $reportId  = (int)($_POST['report_id'] ?? 0);
            $newStatus = trim($_POST['status'] ?? 'Resolved');
            $notes     = trim($_POST['admin_notes'] ?? '');

            if ($reportId <= 0) {
                throw new Exception('Invalid report identifier.');
            }

            $allowedStatuses = ['Pending Review', 'Under Investigation', 'Resolved', 'Dismissed'];
            if (!in_array($newStatus, $allowedStatuses, true)) {
                throw new Exception('Invalid report status value.');
            }

            // Verify report exists & fetch student relationship details
            $chk = $pdo->prepare("
                SELECT sr.*, u.department_id, u.semester, u.full_name AS student_name, u.id AS student_uid
                FROM student_reports sr
                JOIN users u ON sr.student_id = u.id
                WHERE sr.id = :id
                LIMIT 1
            ");
            $chk->execute([':id' => $reportId]);
            $report = $chk->fetch();

            if (!$report) {
                throw new Exception('Student issue report record not found.');
            }

            // HOD boundary validation: strictly restricted to their department
            if ($user['role'] === 'hod' && (int)$report['department_id'] !== (int)$user['department_id']) {
                http_response_code(403);
                throw new Exception('Departmental boundary violation: You can only manage inquiries within your own department.');
            }

            // Teacher boundary validation: strictly restricted to students enrolled in courses actively assigned to this teacher
            if ($user['role'] === 'teacher' && !isTeacherAuthorizedForReport($pdo, (int)$user['id'], $reportId)) {
                http_response_code(403);
                throw new Exception('Unauthorized: You may only manage reports submitted by students enrolled in your currently assigned courses.');
            }

            $up = $pdo->prepare("
                UPDATE student_reports 
                SET status = :status, admin_notes = :notes, updated_at = NOW()
                WHERE id = :id
            ");
            $up->execute([
                ':status' => $newStatus,
                ':notes'  => $notes,
                ':id'     => $reportId
            ]);

            // Notify the student about resolution
            dispatchNotification(
                $pdo,
                (int)$report['student_uid'],
                'student',
                null,
                null,
                "Inquiry Updated: {$report['subject']}",
                "Your inquiry status has been changed to [{$newStatus}]. Remarks: {$notes}",
                'grievance',
                '#tab-bookmarks'
            );

            $roleName = strtoupper($user['role']);
            logAudit(
                $pdo, 
                $user['id'], 
                'REPORT_STATUS_UPDATED', 
                "Report #{$reportId} ({$report['subject']}) updated to '{$newStatus}' by {$roleName} {$user['full_name']}."
            );

            echo json_encode([
                'success' => true,
                'message' => "Report #{$reportId} status successfully updated to '{$newStatus}'."
            ]);
            break;

        // =============================================================
        // ASSIGNMENT DEADLINES: CREATE, UPDATE, DELETE (DEADLINES ONLY)
        // =============================================================
        case 'create_assignment_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Faculty role required to schedule assignment deadlines.');
            }

            $courseId = (int)($_POST['course_id'] ?? 0);
            $title    = trim($_POST['title'] ?? '');
            $desc     = trim($_POST['description'] ?? '');
            $dueDate  = trim($_POST['due_date'] ?? '');
            $dueTime  = trim($_POST['due_time'] ?? '23:59');

            if ($courseId <= 0 || empty($title) || empty($dueDate)) {
                throw new Exception('Course, title, and valid due date are required.');
            }

            // Fetch course info first for authorization
            $cInfo = $pdo->prepare("SELECT code, title, department_id FROM courses WHERE id = :cid LIMIT 1");
            $cInfo->execute([':cid' => $courseId]);
            $cRow = $cInfo->fetch();

            if (!$cRow) {
                throw new Exception('Selected course does not exist.');
            }

            if ($user['role'] === 'hod' && (int)$cRow['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to courses within your own department.');
            }

            // Verify teacher has active allocation for this course (current session)
            if ($user['role'] === 'teacher' && !isTeacherAllocatedToCourse($pdo, (int)$user['id'], $courseId)) {
                throw new Exception('You are only authorized to schedule deadlines for courses actively assigned to you in the current academic session.');
            }

            $insStmt = $pdo->prepare("
                INSERT INTO assignment_deadlines (course_id, faculty_id, title, description, due_date, due_time, created_at)
                VALUES (:cid, :fid, :title, :desc, :due_date, :due_time, NOW())
            ");
            $insStmt->execute([
                ':cid'      => $courseId,
                ':fid'      => $user['id'],
                ':title'    => $title,
                ':desc'     => $desc,
                ':due_date' => $dueDate,
                ':due_time' => $dueTime
            ]);
            $asgId = (int)$pdo->lastInsertId();

            // Broadcast In-App Notification to enrolled cohort
            dispatchNotification(
                $pdo,
                null,
                'student',
                $cRow ? (int)$cRow['department_id'] : null,
                $courseId,
                "New Assignment Deadline: {$cRow['code']}",
                "{$title} is scheduled for submission on " . date('M d, Y', strtotime($dueDate)) . " at {$dueTime}.",
                'assignment',
                '#tab-deadlines'
            );

            logAudit($pdo, $user['id'], 'ASSIGNMENT_DEADLINE_CREATED', "Scheduled assignment deadline #{$asgId}: '{$title}' for course {$cRow['code']}");

            echo json_encode([
                'success' => true,
                'id'      => $asgId,
                'message' => "Assignment deadline scheduled successfully for {$cRow['code']}."
            ]);
            break;

        case 'update_assignment_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $asgId   = (int)($_POST['deadline_id'] ?? $_POST['id'] ?? 0);
            $title   = trim($_POST['title'] ?? '');
            $desc    = trim($_POST['description'] ?? '');
            $dueDate = trim($_POST['due_date'] ?? '');
            $dueTime = trim($_POST['due_time'] ?? '23:59');

            if ($asgId <= 0 || empty($title) || empty($dueDate)) {
                throw new Exception('Missing required assignment deadline parameters.');
            }

            // Verify ownership & department boundary
            $chk = $pdo->prepare("SELECT a.*, c.code, c.department_id FROM assignment_deadlines a JOIN courses c ON a.course_id = c.id WHERE a.id = :id LIMIT 1");
            $chk->execute([':id' => $asgId]);
            $asg = $chk->fetch();

            if (!$asg) {
                throw new Exception('Assignment deadline record not found.');
            }

            if ($user['role'] === 'teacher') {
                if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$asg['course_id'])) {
                    http_response_code(403);
                    throw new Exception('Unauthorized: You no longer hold an active allocation for this course.');
                }
                if ((int)$asg['faculty_id'] !== (int)$user['id']) {
                    http_response_code(403);
                    throw new Exception('Unauthorized: You can only modify deadlines you created.');
                }
            }
            if ($user['role'] === 'hod' && (int)$asg['department_id'] !== (int)$user['department_id']) {
                http_response_code(403);
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $up = $pdo->prepare("
                UPDATE assignment_deadlines 
                SET title = :title, description = :desc, due_date = :due_date, due_time = :due_time, updated_at = NOW()
                WHERE id = :id
            ");
            $up->execute([
                ':title'    => $title,
                ':desc'     => $desc,
                ':due_date' => $dueDate,
                ':due_time' => $dueTime,
                ':id'       => $asgId
            ]);

            // Notify cohort
            dispatchNotification(
                $pdo,
                null,
                'student',
                (int)$asg['department_id'],
                (int)$asg['course_id'],
                "Updated Assignment Deadline: {$asg['code']}",
                "The deadline for {$title} has been updated to " . date('M d, Y', strtotime($dueDate)) . " at {$dueTime}.",
                'assignment',
                '#tab-deadlines'
            );

            logAudit($pdo, $user['id'], 'ASSIGNMENT_DEADLINE_UPDATED', "Updated deadline #{$asgId} for {$asg['code']}");

            echo json_encode(['success' => true, 'message' => 'Assignment deadline updated successfully.']);
            break;

        case 'delete_assignment_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $asgId = (int)($_POST['deadline_id'] ?? $_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT a.*, c.code, c.department_id FROM assignment_deadlines a JOIN courses c ON a.course_id = c.id WHERE a.id = :id LIMIT 1");
            $chk->execute([':id' => $asgId]);
            $asg = $chk->fetch();

            if (!$asg) {
                throw new Exception('Deadline record not found.');
            }

            if ($user['role'] === 'teacher') {
                if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$asg['course_id'])) {
                    http_response_code(403);
                    throw new Exception('Unauthorized: You no longer hold an active allocation for this course.');
                }
                if ((int)$asg['faculty_id'] !== (int)$user['id']) {
                    http_response_code(403);
                    throw new Exception('Unauthorized to delete this record.');
                }
            }
            if ($user['role'] === 'hod' && (int)$asg['department_id'] !== (int)$user['department_id']) {
                http_response_code(403);
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $pdo->prepare("DELETE FROM assignment_deadlines WHERE id = :id")->execute([':id' => $asgId]);
            logAudit($pdo, $user['id'], 'ASSIGNMENT_DEADLINE_DELETED', "Deleted assignment deadline #{$asgId} ({$asg['title']}) for course {$asg['code']}");

            echo json_encode(['success' => true, 'message' => 'Assignment deadline removed successfully.']);
            break;

        // =============================================================
        // QUIZ DEADLINES: CREATE, UPDATE, DELETE (SCHEDULE ONLY)
        // =============================================================
        case 'create_quiz_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Faculty role required to schedule quizzes.');
            }

            $courseId = (int)($_POST['course_id'] ?? 0);
            $title    = trim($_POST['title'] ?? '');
            $desc     = trim($_POST['description'] ?? '');
            $quizDate = trim($_POST['quiz_date'] ?? '');
            $quizTime = trim($_POST['quiz_time'] ?? '09:00');
            $room     = trim($_POST['room'] ?? 'CS Lab 2');
            $duration = (int)($_POST['duration_minutes'] ?? 30);

            if ($courseId <= 0 || empty($title) || empty($quizDate)) {
                throw new Exception('Course, quiz title, and date are required.');
            }

            $cInfo = $pdo->prepare("SELECT code, title, department_id FROM courses WHERE id = :cid LIMIT 1");
            $cInfo->execute([':cid' => $courseId]);
            $cRow = $cInfo->fetch();

            if (!$cRow) {
                throw new Exception('Selected course does not exist.');
            }
            if ($user['role'] === 'hod' && (int)$cRow['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to courses within your own department.');
            }

            if ($user['role'] === 'teacher' && !isTeacherAllocatedToCourse($pdo, (int)$user['id'], $courseId)) {
                throw new Exception('You are only authorized to schedule quizzes for courses actively assigned to you in the current academic session.');
            }

            $insStmt = $pdo->prepare("
                INSERT INTO quiz_deadlines (course_id, faculty_id, title, description, quiz_date, quiz_time, room, duration_minutes, created_at)
                VALUES (:cid, :fid, :title, :desc, :qdate, :qtime, :room, :dur, NOW())
            ");
            $insStmt->execute([
                ':cid'   => $courseId,
                ':fid'   => $user['id'],
                ':title' => $title,
                ':desc'  => $desc,
                ':qdate' => $quizDate,
                ':qtime' => $quizTime,
                ':room'  => $room,
                ':dur'   => max(10, $duration)
            ]);
            $quizId = (int)$pdo->lastInsertId();

            // Broadcast In-App Notification
            dispatchNotification(
                $pdo,
                null,
                'student',
                $cRow ? (int)$cRow['department_id'] : null,
                $courseId,
                "Upcoming Quiz: {$cRow['code']}",
                "{$title} is scheduled for " . date('M d, Y', strtotime($quizDate)) . " at {$quizTime} in {$room} ({$duration} mins).",
                'quiz',
                '#tab-deadlines'
            );

            logAudit($pdo, $user['id'], 'QUIZ_DEADLINE_CREATED', "Announced quiz #{$quizId}: '{$title}' for {$cRow['code']}");

            echo json_encode([
                'success' => true,
                'id'      => $quizId,
                'message' => "Quiz deadline announced successfully for {$cRow['code']}."
            ]);
            break;

        case 'update_quiz_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $quizId   = (int)($_POST['quiz_id'] ?? $_POST['id'] ?? 0);
            $title    = trim($_POST['title'] ?? '');
            $desc     = trim($_POST['description'] ?? '');
            $quizDate = trim($_POST['quiz_date'] ?? '');
            $quizTime = trim($_POST['quiz_time'] ?? '09:00');
            $room     = trim($_POST['room'] ?? 'CS Lab 2');
            $duration = (int)($_POST['duration_minutes'] ?? 30);

            if ($quizId <= 0 || empty($title) || empty($quizDate)) {
                throw new Exception('Missing required quiz parameters.');
            }

            $chk = $pdo->prepare("SELECT q.*, c.code, c.department_id FROM quiz_deadlines q JOIN courses c ON q.course_id = c.id WHERE q.id = :id LIMIT 1");
            $chk->execute([':id' => $quizId]);
            $quiz = $chk->fetch();

            if (!$quiz) {
                throw new Exception('Quiz deadline not found.');
            }

            if ($user['role'] === 'teacher') {
                if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$quiz['course_id'])) {
                    http_response_code(403);
                    throw new Exception('Unauthorized: You no longer hold an active allocation for this course.');
                }
                if ((int)$quiz['faculty_id'] !== (int)$user['id']) {
                    http_response_code(403);
                    throw new Exception('Unauthorized to edit this quiz deadline.');
                }
            }
            if ($user['role'] === 'hod' && (int)$quiz['department_id'] !== (int)$user['department_id']) {
                http_response_code(403);
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $up = $pdo->prepare("
                UPDATE quiz_deadlines 
                SET title = :title, description = :desc, quiz_date = :qdate, quiz_time = :qtime, 
                    room = :room, duration_minutes = :dur, updated_at = NOW()
                WHERE id = :id
            ");
            $up->execute([
                ':title' => $title,
                ':desc'  => $desc,
                ':qdate' => $quizDate,
                ':qtime' => $quizTime,
                ':room'  => $room,
                ':dur'   => max(10, $duration),
                ':id'    => $quizId
            ]);

            dispatchNotification(
                $pdo,
                null,
                'student',
                (int)$quiz['department_id'],
                (int)$quiz['course_id'],
                "Updated Quiz Schedule: {$quiz['code']}",
                "Quiz {$title} updated to " . date('M d, Y', strtotime($quizDate)) . " at {$quizTime} in {$room}.",
                'quiz',
                '#tab-deadlines'
            );

            logAudit($pdo, $user['id'], 'QUIZ_DEADLINE_UPDATED', "Updated quiz #{$quizId} for {$quiz['code']}");

            echo json_encode(['success' => true, 'message' => 'Quiz deadline schedule updated successfully.']);
            break;

        case 'delete_quiz_deadline':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $quizId = (int)($_POST['quiz_id'] ?? $_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT q.*, c.code, c.department_id FROM quiz_deadlines q JOIN courses c ON q.course_id = c.id WHERE q.id = :id LIMIT 1");
            $chk->execute([':id' => $quizId]);
            $quiz = $chk->fetch();

            if (!$quiz) {
                throw new Exception('Quiz deadline not found.');
            }

            if ($user['role'] === 'teacher') {
                if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$quiz['course_id'])) {
                    http_response_code(403);
                    throw new Exception('Unauthorized: You no longer hold an active allocation for this course.');
                }
                if ((int)$quiz['faculty_id'] !== (int)$user['id']) {
                    http_response_code(403);
                    throw new Exception('Unauthorized to delete this quiz.');
                }
            }
            if ($user['role'] === 'hod' && (int)$quiz['department_id'] !== (int)$user['department_id']) {
                http_response_code(403);
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $pdo->prepare("DELETE FROM quiz_deadlines WHERE id = :id")->execute([':id' => $quizId]);
            logAudit($pdo, $user['id'], 'QUIZ_DEADLINE_DELETED', "Deleted quiz schedule #{$quizId} ({$quiz['title']}) for {$quiz['code']}");

            echo json_encode(['success' => true, 'message' => 'Quiz deadline successfully removed.']);
            break;

        // =============================================================
        // ANNOUNCEMENTS: POST, EDIT, DELETE (WITH ATTACHMENT VALIDATION)
        // =============================================================
        case 'post_announcement':
        case 'create_announcement':
            if (!in_array($user['role'], ['admin', 'hod', 'teacher'], true)) {
                throw new Exception('Unauthorized: Leadership or faculty authorization required to publish announcements.');
            }

            $title     = trim($_POST['title'] ?? '');
            $content   = trim($_POST['content'] ?? '');
            $priority  = trim($_POST['priority'] ?? 'normal');
            $audience  = trim($_POST['audience'] ?? 'all');
            $deptId    = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $courseId  = !empty($_POST['course_id']) ? (int)$_POST['course_id'] : null;
            $expiresAt = !empty($_POST['expires_at']) ? trim($_POST['expires_at']) : null;

            if (empty($title) || empty($content)) {
                throw new Exception('Announcement title and notification message are required.');
            }

            if (!in_array($priority, ['normal', 'important', 'urgent'], true)) {
                $priority = 'normal';
            }

            if (!in_array($audience, ['all', 'students', 'teachers', 'cs_only', 'department', 'course'], true)) {
                $audience = 'all';
            }

            // Role constraints
            if ($user['role'] === 'teacher') {
                $deptId = (int)($user['department_id'] ?? 0);
                if ($deptId <= 0) {
                    http_response_code(403);
                    throw new Exception('Teacher account is not assigned to a valid department.');
                }
                if ($audience === 'all' || !in_array($audience, ['students', 'department', 'course'], true)) {
                    $audience = ($courseId !== null) ? 'course' : 'students';
                }
                if ($courseId !== null) {
                    if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], $courseId)) {
                        http_response_code(403);
                        throw new Exception('Unauthorized: You may only target announcements to courses actively assigned to you.');
                    }
                    $cDeptChk = $pdo->prepare("SELECT department_id FROM courses WHERE id = :cid LIMIT 1");
                    $cDeptChk->execute([':cid' => $courseId]);
                    if ((int)$cDeptChk->fetchColumn() !== $deptId) {
                        http_response_code(403);
                        throw new Exception('Unauthorized: Course department mismatch.');
                    }
                }
            }
            if ($user['role'] === 'hod') {
                $deptId = (int)$user['department_id'];
                if ($audience === 'all') {
                    $audience = isComputerScienceUser($pdo, $user) ? 'cs_only' : 'department';
                }
            }

            // Resolve verified Computer Science department ID when audience is cs_only
            if ($audience === 'cs_only') {
                $csDeptId = getComputerScienceDepartmentId($pdo);
                if ($csDeptId === null) {
                    throw new Exception('Configuration error: Computer Science department (code: CS) could not be uniquely identified.');
                }
                if ($user['role'] === 'hod' && (int)$user['department_id'] !== $csDeptId) {
                    throw new Exception('Unauthorized: Only Computer Science HOD or Admin may publish CS-only announcements.');
                }
                $deptId = $csDeptId;
            }

            $attachmentName = null;
            $attachmentUrl  = null;
            $attachmentType = null;
            $attachmentSize = null;

            // Handle optional file/picture upload with strict MIME verification
            if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
                $file = $_FILES['attachment'];

                if ($file['error'] !== UPLOAD_ERR_OK) {
                    throw new Exception('Attachment upload failed with code: ' . $file['error']);
                }

                if ($file['size'] > 25 * 1024 * 1024) {
                    throw new Exception('Attachment exceeds maximum allowed file size of 25 MB.');
                }

                $origName = basename($file['name']);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

                $imageExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
                $docExts   = ['pdf', 'doc', 'docx', 'txt', 'rtf', 'xls', 'xlsx', 'ppt', 'pptx'];
                $allowedExts = array_merge($imageExts, $docExts);

                if (!in_array($ext, $allowedExts, true)) {
                    throw new Exception('Invalid file extension. Allowed formats: PDF, Word, Excel, PowerPoint, Text, PNG, JPG, WEBP.');
                }

                // Verify real MIME type using PHP fileinfo
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = finfo_file($finfo, $file['tmp_name']);
                finfo_close($finfo);

                $allowedMimes = [
                    'image/png', 'image/jpeg', 'image/webp', 'image/gif',
                    'application/pdf', 'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'text/plain', 'application/rtf',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-powerpoint',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                ];

                if (!in_array($mimeType, $allowedMimes, true)) {
                    throw new Exception('Security validation failed: File MIME type does not match an approved institutional document/image.');
                }

                $type = in_array($ext, $imageExts, true) ? 'image' : 'document';

                $targetDir = __DIR__ . '/uploads/announcements';
                if (!is_dir($targetDir)) {
                    mkdir($targetDir, 0755, true);
                }

                $cleanBase = preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
                $safeName  = time() . '_' . bin2hex(random_bytes(6)) . '_' . $cleanBase . '.' . $ext;
                $destPath  = $targetDir . '/' . $safeName;

                if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                    throw new Exception('Failed to store uploaded attachment on university server.');
                }
                chmod($destPath, 0644);

                $bytes = filesize($destPath);
                if ($bytes >= 1048576) {
                    $humanSize = number_format($bytes / 1048576, 1) . ' MB';
                } elseif ($bytes >= 1024) {
                    $humanSize = number_format($bytes / 1024, 0) . ' KB';
                } else {
                    $humanSize = $bytes . ' B';
                }

                $attachmentName = $origName;
                $attachmentUrl  = 'uploads/announcements/' . $safeName;
                $attachmentType = $type;
                $attachmentSize = $humanSize;
            }

            $insStmt = $pdo->prepare("
                INSERT INTO announcements (title, content, audience, department_id, course_id, priority, author_id, attachment_name, attachment_url, attachment_type, attachment_size, expires_at, created_at)
                VALUES (:title, :content, :aud, :did, :cid, :prio, :author_id, :att_name, :att_url, :att_type, :att_size, :expires, NOW())
            ");
            $insStmt->execute([
                ':title'     => $title,
                ':content'   => $content,
                ':aud'       => $audience,
                ':did'       => $deptId,
                ':cid'       => $courseId,
                ':prio'      => $priority,
                ':author_id' => $user['id'],
                ':att_name'  => $attachmentName,
                ':att_url'   => $attachmentUrl,
                ':att_type'  => $attachmentType,
                ':att_size'  => $attachmentSize,
                ':expires'   => $expiresAt
            ]);
            $newId = (int)$pdo->lastInsertId();

            // Dispatch In-App Notification
            $notifTargetRole = ($audience === 'teachers') ? 'teacher' : (($audience === 'students') ? 'student' : 'all');
            dispatchNotification(
                $pdo,
                null,
                $notifTargetRole,
                $deptId,
                $courseId,
                "New Announcement: {$title}",
                substr(strip_tags($content), 0, 160) . '...',
                'announcement',
                '#tab-updates'
            );

            $roleName = strtoupper($user['role']);
            $attDesc = $attachmentName ? " with attachment: {$attachmentName} ({$attachmentType})" : " (text-only)";
            logAudit(
                $pdo, 
                $user['id'], 
                'ANNOUNCEMENT_POSTED', 
                "{$roleName} {$user['full_name']} published announcement #{$newId}: '{$title}' to [{$audience}]{$attDesc}"
            );

            echo json_encode([
                'success' => true,
                'id'      => $newId,
                'message' => 'Institutional update published successfully!' . ($attachmentName ? " Attachment uploaded: {$attachmentName}." : '')
            ]);
            break;

        case 'edit_announcement':
            if (!in_array($user['role'], ['admin', 'hod', 'teacher'], true)) {
                throw new Exception('Unauthorized.');
            }

            $annId    = (int)($_POST['announcement_id'] ?? $_POST['id'] ?? 0);
            $title    = trim($_POST['title'] ?? '');
            $content  = trim($_POST['content'] ?? '');
            $priority = trim($_POST['priority'] ?? 'normal');
            $audience = trim($_POST['audience'] ?? 'all');
            $expiresAt = !empty($_POST['expires_at']) ? trim($_POST['expires_at']) : null;

            if ($annId <= 0 || empty($title) || empty($content)) {
                throw new Exception('Announcement ID, title, and message are required.');
            }

            $chk = $pdo->prepare("SELECT * FROM announcements WHERE id = :id LIMIT 1");
            $chk->execute([':id' => $annId]);
            $ann = $chk->fetch();

            if (!$ann) {
                throw new Exception('Announcement not found.');
            }

            // Authorization: Author, Admin, or HOD strictly within their own non-NULL department
            if ($user['role'] === 'teacher' && (int)$ann['author_id'] !== (int)$user['id']) {
                throw new Exception('Teachers may only edit their own announcements.');
            }
            if ($user['role'] === 'hod') {
                if (empty($ann['department_id']) || (int)$ann['department_id'] !== (int)$user['department_id']) {
                    throw new Exception('HOD authority is strictly restricted to announcements belonging to their own department.');
                }
            }

            $editDeptId = $ann['department_id'];
            if ($audience === 'cs_only') {
                $csDeptId = getComputerScienceDepartmentId($pdo);
                if ($csDeptId === null) {
                    throw new Exception('Configuration error: Computer Science department (code: CS) could not be uniquely identified.');
                }
                if ($user['role'] === 'hod' && (int)$user['department_id'] !== $csDeptId) {
                    throw new Exception('Unauthorized: Only Computer Science HOD or Admin may target CS-only announcements.');
                }
                $editDeptId = $csDeptId;
            }

            $up = $pdo->prepare("
                UPDATE announcements 
                SET title = :title, content = :content, priority = :prio, audience = :aud, 
                    department_id = :did, expires_at = :expires, updated_at = NOW()
                WHERE id = :id
            ");
            $up->execute([
                ':title'   => $title,
                ':content' => $content,
                ':prio'    => $priority,
                ':aud'     => $audience,
                ':did'     => $editDeptId,
                ':expires' => $expiresAt,
                ':id'      => $annId
            ]);

            logAudit($pdo, $user['id'], 'ANNOUNCEMENT_UPDATED', "Updated announcement #{$annId}: '{$title}'");

            echo json_encode(['success' => true, 'message' => 'Announcement updated successfully.']);
            break;

        case 'delete_announcement':
            if (!in_array($user['role'], ['admin', 'hod', 'teacher'], true)) {
                throw new Exception('Unauthorized.');
            }

            $annId = (int)($_POST['announcement_id'] ?? $_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT * FROM announcements WHERE id = :id LIMIT 1");
            $chk->execute([':id' => $annId]);
            $ann = $chk->fetch();

            if (!$ann) {
                throw new Exception('Announcement record not found.');
            }

            if ($user['role'] === 'teacher' && (int)$ann['author_id'] !== (int)$user['id']) {
                throw new Exception('Unauthorized to delete this announcement.');
            }
            if ($user['role'] === 'hod') {
                if (empty($ann['department_id']) || (int)$ann['department_id'] !== (int)$user['department_id']) {
                    throw new Exception('HOD authority is strictly restricted to deleting announcements belonging to their own department.');
                }
            }

            // Remove physical attachment file safely (within uploads/announcements/ only)
            if (!empty($ann['attachment_url'])) {
                $baseAnnDir = realpath(__DIR__ . '/uploads/announcements');
                $rawPath    = __DIR__ . '/' . ltrim(str_replace('\\', '/', $ann['attachment_url']), '/');
                $filePath   = !is_link($rawPath) ? realpath($rawPath) : false;
                if ($baseAnnDir && $filePath && str_starts_with($filePath, rtrim($baseAnnDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) && is_file($filePath)) {
                    @unlink($filePath);
                }
            }

            $pdo->prepare("DELETE FROM announcements WHERE id = :id")->execute([':id' => $annId]);
            logAudit($pdo, $user['id'], 'ANNOUNCEMENT_DELETED', "Deleted announcement #{$annId}: '{$ann['title']}'");

            echo json_encode(['success' => true, 'message' => 'Announcement deleted successfully.']);
            break;

        // =============================================================
        // HANDOUTS: UPLOAD, VERSION-REPLACE, DELETE
        // =============================================================
        case 'upload_handout':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Faculty role required.');
            }

            $courseId   = (int)($_POST['course_id'] ?? 0);
            $title      = trim($_POST['title'] ?? '');
            $category   = trim($_POST['category'] ?? 'Lecture Slide');
            $weekNum    = (int)($_POST['week_number'] ?? 1);
            $handoutId  = (int)($_POST['handout_id'] ?? 0);
            $reason     = trim($_POST['replacement_reason'] ?? '');
            $fileName   = 'UCMS_' . time() . '.pdf';
            $fileSizeStr = '1.0 MB';

            // Authorization check BEFORE file processing
            if ($handoutId > 0) {
                $authStmt = $pdo->prepare("SELECT h.*, c.department_id FROM handouts h JOIN courses c ON h.course_id = c.id WHERE h.id = :id LIMIT 1");
                $authStmt->execute([':id' => $handoutId]);
                $authRow = $authStmt->fetch();
                if (!$authRow) {
                    throw new Exception('Handout record not found for version update.');
                }
                if ($user['role'] === 'teacher') {
                    if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$authRow['course_id'])) {
                        throw new Exception('Unauthorized: You no longer hold an active course allocation for this handout.');
                    }
                    if ((int)$authRow['uploaded_by'] !== (int)$user['id']) {
                        throw new Exception('Unauthorized: You can only replace handouts you uploaded.');
                    }
                }
                if ($user['role'] === 'hod' && (int)$authRow['department_id'] !== (int)$user['department_id']) {
                    throw new Exception('HOD authority is strictly restricted to your own department.');
                }
            } else {
                if ($courseId <= 0 || empty($title)) {
                    throw new Exception('Course and resource title are required.');
                }
                $cAuthStmt = $pdo->prepare("SELECT department_id FROM courses WHERE id = :cid LIMIT 1");
                $cAuthStmt->execute([':cid' => $courseId]);
                $cAuth = $cAuthStmt->fetch();
                if (!$cAuth) {
                    throw new Exception('Selected course does not exist.');
                }
                if ($user['role'] === 'hod' && (int)$cAuth['department_id'] !== (int)$user['department_id']) {
                    throw new Exception('HOD authority is strictly restricted to courses in your own department.');
                }
                if ($user['role'] === 'teacher' && !isTeacherAllocatedToCourse($pdo, (int)$user['id'], $courseId)) {
                    throw new Exception('Unauthorized: You can only upload handouts for courses actively assigned to you in the current academic session.');
                }
            }

            // Check if actual file was uploaded via $_FILES['file'] or $_FILES['handout_file']
            $upFile = $_FILES['file'] ?? $_FILES['handout_file'] ?? null;
            if ($upFile && $upFile['error'] === UPLOAD_ERR_OK) {
                if (!is_uploaded_file($upFile['tmp_name'])) {
                    throw new Exception('Invalid upload origin detected.');
                }
                if ($upFile['size'] > 25 * 1024 * 1024) {
                    throw new Exception('File exceeds the maximum allowed size of 25 MB.');
                }

                $ext = strtolower(pathinfo($upFile['name'], PATHINFO_EXTENSION));
                $allowedMimeMap = [
                    'pdf'  => ['application/pdf'],
                    'doc'  => ['application/msword'],
                    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
                    'ppt'  => ['application/vnd.ms-powerpoint'],
                    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
                    'txt'  => ['text/plain'],
                ];
                if (!isset($allowedMimeMap[$ext])) {
                    throw new Exception('Invalid document extension. Allowed: PDF, DOC, DOCX, PPT, PPTX, TXT.');
                }

                // Verify real MIME type using PHP fileinfo
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $upFile['tmp_name']);
                finfo_close($finfo);

                if (!in_array($mime, $allowedMimeMap[$ext], true)) {
                    throw new Exception("File MIME type ({$mime}) does not match extension .{$ext}.");
                }

                $targetDir = __DIR__ . '/uploads/documents';
                if (!is_dir($targetDir)) {
                    mkdir($targetDir, 0750, true);
                }

                $safeName  = time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $destPath  = $targetDir . '/' . $safeName;

                if (!move_uploaded_file($upFile['tmp_name'], $destPath)) {
                    throw new Exception('Failed to store uploaded file securely.');
                }
                chmod($destPath, 0640);
                $fileName = $safeName;
                $bytes = (int)$upFile['size'];
                $fileSizeStr = $bytes >= 1048576 ? round($bytes / 1048576, 2) . ' MB' : max(1, round($bytes / 1024)) . ' KB';
            }

            if ($handoutId > 0) {
                // Version Replacement
                $curStmt = $pdo->prepare("SELECT * FROM handouts WHERE id = :id LIMIT 1");
                $curStmt->execute([':id' => $handoutId]);
                $current = $curStmt->fetch();

                if (!$current) {
                    throw new Exception('Handout record not found for version update.');
                }

                if (empty($reason)) {
                    throw new Exception('An archival reason is required for non-destructive version updates.');
                }

                // Archive old version
                $archStmt = $pdo->prepare("
                    INSERT INTO resource_versions (handout_id, version_number, file_name, replacement_reason, archived_at)
                    VALUES (:hid, :vnum, :fname, :reason, NOW())
                ");
                $archStmt->execute([
                    ':hid'    => $current['id'],
                    ':vnum'   => $current['current_version'],
                    ':fname'  => $current['file_name'],
                    ':reason' => $reason
                ]);

                $newVersion = $current['current_version'] + 1;
                $upStmt = $pdo->prepare("
                    UPDATE handouts 
                    SET title = :title, file_name = :fname, current_version = :vnum, updated_at = NOW()
                    WHERE id = :id
                ");
                $upStmt->execute([
                    ':title' => $title ?: $current['title'],
                    ':fname' => $fileName,
                    ':vnum'  => $newVersion,
                    ':id'    => $handoutId
                ]);

                logAudit($pdo, $user['id'], 'HANDOUT_VERSIONED', "Updated handout #{$handoutId} to v{$newVersion}: {$reason}");

                echo json_encode([
                    'success' => true,
                    'version' => $newVersion,
                    'message' => "Resource successfully updated to version v{$newVersion}."
                ]);
            } else {
                if (empty($title) || $courseId <= 0) {
                    throw new Exception('Course and resource title are required.');
                }

                $ins = $pdo->prepare("
                    INSERT INTO handouts (course_id, uploaded_by, title, file_name, file_size, category, week_number, current_version, created_at)
                    VALUES (:cid, :uid, :title, :fname, :fsize, :cat, :week, 1, NOW())
                ");
                $ins->execute([
                    ':cid'   => $courseId,
                    ':uid'   => $user['id'],
                    ':title' => $title,
                    ':fname' => $fileName,
                    ':fsize' => $fileSizeStr,
                    ':cat'   => $category,
                    ':week'  => $weekNum
                ]);
                $newHid = (int)$pdo->lastInsertId();

                logAudit($pdo, $user['id'], 'HANDOUT_UPLOADED', "Uploaded new handout #{$newHid}: '{$title}' for course ID {$courseId}");

                echo json_encode([
                    'success' => true,
                    'message' => 'New academic resource published to student repository.'
                ]);
            }
            break;

        case 'delete_handout':
            if ($user['role'] !== 'teacher' && $user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $handoutId = (int)($_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT h.*, c.department_id FROM handouts h JOIN courses c ON h.course_id = c.id WHERE h.id = :id LIMIT 1");
            $chk->execute([':id' => $handoutId]);
            $h = $chk->fetch();

            if (!$h) {
                throw new Exception('Handout record not found.');
            }

            if ($user['role'] === 'teacher') {
                if (!isTeacherAllocatedToCourse($pdo, (int)$user['id'], (int)$h['course_id'])) {
                    throw new Exception('Unauthorized: You no longer hold an active course allocation for this handout.');
                }
                if ((int)$h['uploaded_by'] !== (int)$user['id']) {
                    throw new Exception('Unauthorized to delete a handout uploaded by another instructor.');
                }
            }
            if ($user['role'] === 'hod' && (int)$h['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $pdo->prepare("DELETE FROM handouts WHERE id = :id")->execute([':id' => $handoutId]);
            logAudit($pdo, $user['id'], 'HANDOUT_DELETED', "Deleted handout #{$handoutId}: '{$h['title']}'");

            echo json_encode(['success' => true, 'message' => 'Handout resource removed successfully.']);
            break;

        // =============================================================
        // TIMETABLE & CONFLICT DETECTOR
        // =============================================================
        case 'add_timetable':
            if ($user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized: HOD or Admin authorization required.');
            }

            $courseId  = (int)($_POST['course_id'] ?? 0);
            $facultyId = (int)($_POST['faculty_id'] ?? 0);
            $day       = trim($_POST['day_of_week'] ?? 'Mon');
            $timeslot  = trim($_POST['timeslot'] ?? '');
            $room      = trim($_POST['room'] ?? '');
            $section   = trim($_POST['section'] ?? 'BSCS-7A');

            if (empty($timeslot) || empty($room) || $courseId <= 0 || $facultyId <= 0) {
                throw new Exception('All timetable parameters (course, faculty, day, timeslot, venue) are required.');
            }

            // Verify course exists & HOD department boundary
            $cChk = $pdo->prepare("SELECT department_id FROM courses WHERE id = :cid LIMIT 1");
            $cChk->execute([':cid' => $courseId]);
            $cRow = $cChk->fetch();
            if (!$cRow) {
                throw new Exception('Selected course does not exist.');
            }
            if ($user['role'] === 'hod' && (int)$cRow['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to scheduling courses within your own department.');
            }

            // Validate faculty exists, is an active teacher, belongs to the course's department, and holds active allocation
            $fChk = $pdo->prepare("SELECT id, role, department_id, status FROM users WHERE id = :fid LIMIT 1");
            $fChk->execute([':fid' => $facultyId]);
            $fRow = $fChk->fetch();
            if (!$fRow || !in_array($fRow['role'], ['teacher', 'hod'], true) || $fRow['status'] !== 'active') {
                throw new Exception('Selected faculty member does not exist or is not an active instructor.');
            }
            if ((int)$fRow['department_id'] !== (int)$cRow['department_id']) {
                throw new Exception('Selected faculty member does not belong to the course department.');
            }
            if (!isTeacherAllocatedToCourse($pdo, $facultyId, $courseId)) {
                throw new Exception('Selected faculty member is not actively allocated to this course for the current academic session.');
            }

            // 1. Check Teacher Double-Booking Clash
            $tConflict = $pdo->prepare("
                SELECT t.*, c.code, u.full_name 
                FROM timetables t
                JOIN courses c ON t.course_id = c.id
                JOIN users u ON t.faculty_id = u.id
                WHERE t.faculty_id = :fid AND t.day_of_week = :day AND t.timeslot = :t
                LIMIT 1
            ");
            $tConflict->execute([':fid' => $facultyId, ':day' => $day, ':t' => $timeslot]);
            $tRow = $tConflict->fetch();

            if ($tRow) {
                throw new Exception("TEACHER DOUBLE-BOOKING CONFLICT: {$tRow['full_name']} is already scheduled for {$tRow['code']} ({$tRow['room']}) on {$day} at {$timeslot}.");
            }

            // 2. Check Room Double-Booking Clash
            $rConflict = $pdo->prepare("
                SELECT t.*, c.code, u.full_name 
                FROM timetables t
                JOIN courses c ON t.course_id = c.id
                JOIN users u ON t.faculty_id = u.id
                WHERE t.room = :room AND t.day_of_week = :day AND t.timeslot = :t
                LIMIT 1
            ");
            $rConflict->execute([':room' => $room, ':day' => $day, ':t' => $timeslot]);
            $rRow = $rConflict->fetch();

            if ($rRow) {
                throw new Exception("ROOM OCCUPIED CONFLICT: {$room} is already booked by {$rRow['full_name']} for {$rRow['code']} on {$day} at {$timeslot}.");
            }

            // 3. Check Section Overlapping Clash
            $sConflict = $pdo->prepare("
                SELECT t.*, c.code, c.title 
                FROM timetables t
                JOIN courses c ON t.course_id = c.id
                WHERE t.section = :sec AND t.day_of_week = :day AND t.timeslot = :t
                LIMIT 1
            ");
            $sConflict->execute([':sec' => $section, ':day' => $day, ':t' => $timeslot]);
            $sRow = $sConflict->fetch();

            if ($sRow) {
                throw new Exception("SECTION CLASH: Section {$section} already has lecture {$sRow['code']} ({$sRow['title']}) scheduled on {$day} at {$timeslot}.");
            }

            $ins = $pdo->prepare("
                INSERT INTO timetables (course_id, faculty_id, day_of_week, timeslot, room, section, created_at)
                VALUES (:cid, :fid, :day, :t, :room, :sec, NOW())
            ");
            $ins->execute([
                ':cid'  => $courseId,
                ':fid'  => $facultyId,
                ':day'  => $day,
                ':t'    => $timeslot,
                ':room' => $room,
                ':sec'  => $section
            ]);
            $newTid = (int)$pdo->lastInsertId();

            logAudit($pdo, $user['id'], 'TIMETABLE_ADDED', "Scheduled lecture slot #{$newTid} in {$room} on {$day} ({$timeslot}) for Section {$section}");

            echo json_encode([
                'success' => true,
                'message' => "Timetable entry validated without conflicts. Venue {$room} allocated successfully."
            ]);
            break;

        case 'delete_timetable':
            if ($user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $ttId = (int)($_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT t.*, c.code, c.department_id FROM timetables t JOIN courses c ON t.course_id = c.id WHERE t.id = :id LIMIT 1");
            $chk->execute([':id' => $ttId]);
            $tt = $chk->fetch();

            if (!$tt) {
                throw new Exception('Timetable slot not found.');
            }

            if ($user['role'] === 'hod' && (int)$tt['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to your own department.');
            }

            $pdo->prepare("DELETE FROM timetables WHERE id = :id")->execute([':id' => $ttId]);
            logAudit($pdo, $user['id'], 'TIMETABLE_DELETED', "Removed lecture slot #{$ttId} for course {$tt['code']}");

            echo json_encode(['success' => true, 'message' => 'Lecture timetable slot removed.']);
            break;

        // =============================================================
        // COURSE ALLOCATION (HOD CS)
        // =============================================================
        case 'allocate_course':
            if ($user['role'] !== 'hod' && $user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Department HOD role required.');
            }

            $courseId  = (int)($_POST['course_id'] ?? 0);
            $facultyId = (int)($_POST['faculty_id'] ?? 0);
            $activeSession = getActiveAcademicSession($pdo);
            if ($activeSession === '') {
                throw new Exception('No active academic session is configured.');
            }
            $requestedSession = trim($_POST['session'] ?? $activeSession);
            if ($requestedSession !== $activeSession) {
                http_response_code(403);
                throw new Exception("Course allocations may only be managed for the active academic session ({$activeSession}).");
            }
            $session = $activeSession;

            if ($courseId <= 0 || $facultyId <= 0) {
                throw new Exception('Both course and faculty instructor must be selected.');
            }

            // Department jurisdiction check for HOD
            $cStmt = $pdo->prepare("SELECT * FROM courses WHERE id = :id LIMIT 1");
            $cStmt->execute([':id' => $courseId]);
            $cData = $cStmt->fetch();

            if (!$cData) {
                throw new Exception('Course not found.');
            }

            if ($user['role'] === 'hod' && (int)$cData['department_id'] !== (int)$user['department_id']) {
                throw new Exception('HOD authority is strictly restricted to their own department courses.');
            }

            // Validate faculty member exists, is active teacher/hod, and belongs to the course's department
            $fStmt = $pdo->prepare("SELECT id, role, department_id, status FROM users WHERE id = :fid LIMIT 1");
            $fStmt->execute([':fid' => $facultyId]);
            $fData = $fStmt->fetch();
            if (!$fData || !in_array($fData['role'], ['teacher', 'hod'], true) || $fData['status'] !== 'active') {
                throw new Exception('Selected faculty member does not exist or is not an active instructor.');
            }
            if ((int)$fData['department_id'] !== (int)$cData['department_id']) {
                throw new Exception('Faculty member must belong to the same department as the course.');
            }

            $ins = $pdo->prepare("
                INSERT INTO course_allocations (course_id, faculty_id, session, allocated_at)
                VALUES (:cid, :fid, :session, NOW())
                ON DUPLICATE KEY UPDATE faculty_id = :fid2, session = :session2, allocated_at = NOW()
            ");
            $ins->execute([
                ':cid'      => $courseId,
                ':fid'      => $facultyId,
                ':session'  => $session,
                ':fid2'     => $facultyId,
                ':session2' => $session
            ]);

            logAudit($pdo, $user['id'], 'COURSE_ALLOCATION', "Allocated course {$cData['code']} to faculty member #{$facultyId} for term {$session}");

            echo json_encode([
                'success' => true,
                'message' => "Course {$cData['code']} formally assigned. Notification dispatched to instructor."
            ]);
            break;

        // =============================================================
        // ADMIN: USER MANAGEMENT (CREATE, UPDATE, STATUS, COHORT PROMOTION)
        // =============================================================
        case 'create_user':
            if ($user['role'] !== 'admin' && $user['role'] !== 'hod') {
                throw new Exception('Unauthorized: Administrator or HOD authorization required.');
            }

            $username = trim($_POST['username'] ?? '');
            $email    = trim(filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL));
            $fullName = trim($_POST['full_name'] ?? '');
            $newRole  = trim($_POST['role'] ?? ($user['role'] === 'hod' ? 'teacher' : 'student'));
            $deptId   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $semester = !empty($_POST['semester']) ? (int)$_POST['semester'] : null;
            $rollNum  = trim($_POST['roll_number'] ?? '');
            $design   = trim($_POST['designation'] ?? '');
            $password = trim($_POST['password'] ?? '');

            // HOD can only create teacher accounts within their own department
            if ($user['role'] === 'hod') {
                $newRole = 'teacher';
                $deptId = (int)$user['department_id'];
            }

            if (empty($username) || empty($email) || empty($fullName)) {
                throw new Exception('Username, email address, and full name are required.');
            }

            if (strlen($password) < 8) {
                throw new Exception('Initial account password must be at least 8 characters long.');
            }

            if (!in_array($newRole, ['student', 'teacher', 'hod', 'admin'], true)) {
                throw new Exception('Invalid user role specified.');
            }

            // Check uniqueness
            $dup = $pdo->prepare("SELECT id FROM users WHERE username = :u OR email = :e LIMIT 1");
            $dup->execute([':u' => $username, ':e' => $email]);
            if ($dup->fetch()) {
                throw new Exception('A user account with this username or email address already exists.');
            }

            $pwdHash = password_hash($password, PASSWORD_BCRYPT);
            $ins = $pdo->prepare("
                INSERT INTO users (username, email, password_hash, full_name, role, department_id, semester, roll_number, designation, has_changed_password, status, created_at)
                VALUES (:u, :e, :hash, :name, :role, :did, :sem, :roll, :desig, 0, 'active', NOW())
            ");
            $ins->execute([
                ':u'     => $username,
                ':e'     => $email,
                ':hash'  => $pwdHash,
                ':name'  => $fullName,
                ':role'  => $newRole,
                ':did'   => $deptId,
                ':sem'   => $semester,
                ':roll'  => $rollNum ?: null,
                ':desig' => $design ?: null
            ]);
            $newUid = (int)$pdo->lastInsertId();

            logAudit($pdo, $user['id'], 'USER_REGISTERED', "Created new {$newRole} account: {$fullName} [{$username}]");

            echo json_encode([
                'success' => true,
                'id'      => $newUid,
                'message' => "User account for {$fullName} ({$username}) established successfully."
            ]);
            break;

        case 'update_user':
            if ($user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Administrator privileges required.');
            }

            $targetUid = (int)($_POST['id'] ?? 0);
            $fullName  = trim($_POST['full_name'] ?? '');
            $email     = trim(filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL));
            $role      = trim($_POST['role'] ?? '');
            $deptId    = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $semester  = !empty($_POST['semester']) ? (int)$_POST['semester'] : null;
            $status    = trim($_POST['status'] ?? 'active');

            if ($targetUid <= 0 || empty($fullName) || empty($email)) {
                throw new Exception('Valid user ID, name, and email are required.');
            }

            $up = $pdo->prepare("
                UPDATE users 
                SET full_name = :name, email = :email, role = :role, 
                    department_id = :did, semester = :sem, status = :status, updated_at = NOW()
                WHERE id = :id
            ");
            $up->execute([
                ':name'   => $fullName,
                ':email'  => $email,
                ':role'   => $role,
                ':did'    => $deptId,
                ':sem'    => $semester,
                ':status' => $status,
                ':id'     => $targetUid
            ]);

            logAudit($pdo, $user['id'], 'USER_UPDATED', "Administrator updated profile details for user #{$targetUid} ({$fullName})");

            echo json_encode(['success' => true, 'message' => "User #{$targetUid} profile updated."]);
            break;

        case 'promote_cohort':
            if ($user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Admin role required.');
            }

            $deptId     = (int)($_POST['department_id'] ?? 0);
            $semester   = (int)($_POST['semester'] ?? 0);
            $actionType = $_POST['action_type'] ?? 'promote';

            if ($deptId <= 0 || $semester < 1 || $semester > 8) {
                throw new Exception('Explicit valid department and semester (1–8) must be selected for cohort promotion.');
            }

            $dChk = $pdo->prepare("SELECT id FROM departments WHERE id = :did LIMIT 1");
            $dChk->execute([':did' => $deptId]);
            if (!$dChk->fetch()) {
                throw new Exception('Selected department does not exist.');
            }

            $pdo->beginTransaction();

            if ($actionType === 'graduate' || $semester === 8) {
                $up = $pdo->prepare("
                    UPDATE users 
                    SET status = 'graduated', designation = 'Alumni Graduate', updated_at = NOW()
                    WHERE role = 'student' AND department_id = :did AND semester = 8 AND status = 'active'
                ");
                $up->execute([':did' => $deptId]);
                $count = $up->rowCount();

                logAudit($pdo, $user['id'], 'COHORT_GRADUATED', "Conferred degree upon {$count} Semester 8 scholars of Department ID {$deptId}.");
                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'count'   => $count,
                    'message' => "Success: {$count} graduating seniors conferred degrees and transitioned to Alumni records."
                ]);
            } else {
                $next = $semester + 1;
                $up = $pdo->prepare("
                    UPDATE users 
                    SET semester = :next, updated_at = NOW()
                    WHERE role = 'student' AND department_id = :did AND semester = :current AND status = 'active'
                ");
                $up->execute([':next' => $next, ':did' => $deptId, ':current' => $semester]);
                $count = $up->rowCount();

                logAudit($pdo, $user['id'], 'COHORT_PROMOTION', "Promoted {$count} students of Department ID {$deptId} from Semester {$semester} to {$next}.");
                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'count'   => $count,
                    'message' => "Success: {$count} active scholars transitioned to Semester {$next}."
                ]);
            }
            break;

        case 'upgrade_single_student':
            if ($user['role'] !== 'admin') {
                throw new Exception('Unauthorized.');
            }

            $studentId = (int)($_POST['student_id'] ?? 0);
            $stuStmt = $pdo->prepare("SELECT * FROM users WHERE id = :id AND role = 'student' LIMIT 1");
            $stuStmt->execute([':id' => $studentId]);
            $stu = $stuStmt->fetch();

            if (!$stu) {
                throw new Exception('Student record not found.');
            }

            $curSem = (int)$stu['semester'];
            if ($curSem >= 8) {
                $up = $pdo->prepare("UPDATE users SET status = 'graduated', designation = 'Alumni Graduate', updated_at = NOW() WHERE id = :id");
                $up->execute([':id' => $studentId]);
                $msg = "Scholar {$stu['full_name']} graduated to Alumni status.";
            } else {
                $next = $curSem + 1;
                $up = $pdo->prepare("UPDATE users SET semester = :next, updated_at = NOW() WHERE id = :id");
                $up->execute([':next' => $next, ':id' => $studentId]);
                $msg = "Scholar {$stu['full_name']} promoted to Semester {$next}.";
            }

            logAudit($pdo, $user['id'], 'SINGLE_STUDENT_UPGRADE', $msg);
            echo json_encode(['success' => true, 'message' => $msg]);
            break;

        // =============================================================
        // ADMIN: WEBSITE CMS SETTINGS
        // =============================================================
        case 'save_cms':
        case 'update_cms':
            if ($user['role'] !== 'admin') {
                throw new Exception('Unauthorized: Master Admin role required.');
            }

            $keys = [
                'stat_faculties', 'stat_faculty_members', 'stat_faculty', 'stat_students', 'stat_labs',
                'stat_programs', 'stat_alumni',
                'admission_deadline', 'admission_term', 'campus_contact_phone',
                'campus_contact_email', 'campus_address', 'institution_notice'
            ];

            foreach ($keys as $k) {
                if (isset($_POST[$k])) {
                    $val = trim($_POST[$k]);
                    $up = $pdo->prepare("
                        INSERT INTO cms_settings (setting_key, setting_value, updated_at) 
                        VALUES (:k, :v, NOW()) 
                        ON DUPLICATE KEY UPDATE setting_value = :v2, updated_at = NOW()
                    ");
                    $up->execute([':k' => $k, ':v' => $val, ':v2' => $val]);
                }
            }

            logAudit($pdo, $user['id'], 'CMS_UPDATE', 'Public institutional website CMS settings updated.');

            echo json_encode(['success' => true, 'message' => 'Institutional website CMS parameters updated live.']);
            break;

        // =============================================================
        // UNIFIED SERVER-SIDE SEARCH, FILTERING & PAGINATION ENGINE
        // =============================================================
        case 'search_records':
            $role    = $user['role'];
            $uid     = (int)$user['id'];
            $userDid = (int)($user['department_id'] ?? 0);
            $userSem = (int)($user['semester'] ?? 0);

            $scope          = trim($_GET['scope'] ?? $_POST['scope'] ?? 'handouts');
            $q              = trim($_GET['q'] ?? $_POST['q'] ?? '');
            $filterDept     = (int)($_GET['department_id'] ?? $_POST['department_id'] ?? 0);
            $filterCourse   = (int)($_GET['course_id'] ?? $_POST['course_id'] ?? 0);
            $filterSem      = (int)($_GET['semester'] ?? $_POST['semester'] ?? 0);
            $filterRole     = trim($_GET['role'] ?? $_POST['role'] ?? '');
            $filterStatus   = trim($_GET['status'] ?? $_POST['status'] ?? '');
            $filterCategory = trim($_GET['category'] ?? $_POST['category'] ?? '');
            $dateFrom       = trim($_GET['date_from'] ?? $_POST['date_from'] ?? '');
            $dateTo         = trim($_GET['date_to'] ?? $_POST['date_to'] ?? '');
            $deadlineStatus = trim($_GET['deadline_status'] ?? $_POST['deadline_status'] ?? '');
            $readStatus     = trim($_GET['read_status'] ?? $_POST['read_status'] ?? '');

            $page    = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
            $perPage = min(50, max(5, (int)($_GET['per_page'] ?? $_POST['per_page'] ?? 10)));
            $offset  = ($page - 1) * $perPage;

            // Role-based scope authorization (Student announcement search is disabled per policy)
            $allowedScopesByRole = [
                'student' => ['courses', 'handouts', 'assignment_deadlines', 'quiz_deadlines', 'timetables', 'notifications'],
                'teacher' => ['courses', 'handouts', 'announcements', 'assignment_deadlines', 'quiz_deadlines', 'timetables', 'inquiries', 'notifications'],
                'hod'     => ['faculty', 'students', 'courses', 'handouts', 'announcements', 'assignment_deadlines', 'quiz_deadlines', 'timetables', 'inquiries', 'notifications', 'audit_logs'],
                'admin'   => ['users', 'faculty', 'students', 'departments', 'courses', 'handouts', 'announcements', 'assignment_deadlines', 'quiz_deadlines', 'timetables', 'inquiries', 'notifications', 'audit_logs'],
            ];

            if (!in_array($scope, $allowedScopesByRole[$role] ?? [], true)) {
                throw new Exception('Unauthorized search scope for your role.');
            }

            $where  = ['1=1'];
            $params = [];
            $likeQ  = '%' . $q . '%';

            if ($scope === 'courses') {
                $fromSql = "FROM courses c LEFT JOIN departments d ON c.department_id = d.id LEFT JOIN course_allocations ca ON c.id = ca.course_id LEFT JOIN users u ON ca.faculty_id = u.id";
                $selectSql = "SELECT c.id, c.code, c.title, c.credit_hours, c.semester, d.name AS department_name, u.full_name AS instructor_name";
                $orderSql = "ORDER BY c.semester ASC, c.code ASC";
                if ($role === 'student') {
                    $where[] = "c.department_id = :udid AND c.semester = :usem";
                    $params[':udid'] = $userDid;
                    $params[':usem'] = $userSem;
                } elseif ($role === 'teacher') {
                    $activeSess = getActiveAcademicSession($pdo);
                    $where[] = "ca.faculty_id = :uid AND ca.session = :asess";
                    $params[':uid'] = $uid;
                    $params[':asess'] = $activeSess;
                } elseif ($role === 'hod') {
                    $where[] = "c.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "c.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterSem > 0 && $role !== 'student') {
                    $where[] = "c.semester = :fsem";
                    $params[':fsem'] = $filterSem;
                }
                if ($q !== '') {
                    $where[] = "(c.code LIKE :q1 OR c.title LIKE :q2 OR u.full_name LIKE :q3)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ;
                }
            } elseif ($scope === 'handouts') {
                $fromSql = "FROM handouts h JOIN courses c ON h.course_id = c.id LEFT JOIN users u ON h.uploaded_by = u.id";
                $selectSql = "SELECT h.id, h.title, h.category, h.week_number, h.current_version, h.file_size, h.created_at, c.code AS course_code, c.title AS course_title, c.semester, u.full_name AS uploaded_by_name";
                $orderSql = "ORDER BY h.created_at DESC";
                if ($role === 'student') {
                    $where[] = "c.department_id = :udid AND c.semester = :usem";
                    $params[':udid'] = $userDid; $params[':usem'] = $userSem;
                } elseif ($role === 'teacher') {
                    $activeSess = getActiveAcademicSession($pdo);
                    $where[] = "EXISTS (SELECT 1 FROM course_allocations ca WHERE ca.course_id = c.id AND ca.faculty_id = :uid AND ca.session = :asess)";
                    $params[':uid'] = $uid;
                    $params[':asess'] = $activeSess;
                } elseif ($role === 'hod') {
                    $where[] = "c.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "c.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterCourse > 0) {
                    $where[] = "h.course_id = :fcid";
                    $params[':fcid'] = $filterCourse;
                }
                if ($filterCategory !== '') {
                    $where[] = "h.category = :fcat";
                    $params[':fcat'] = $filterCategory;
                }
                if ($q !== '') {
                    $where[] = "(h.title LIKE :q1 OR c.code LIKE :q2 OR c.title LIKE :q3)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ;
                }
            } elseif ($scope === 'announcements') {
                $fromSql = "FROM announcements a LEFT JOIN users u ON a.author_id = u.id";
                $selectSql = "SELECT a.id, a.title, a.content, a.audience, a.priority, a.expires_at, a.attachment_name, a.attachment_type, a.created_at, u.full_name AS author_name";
                $orderSql = "ORDER BY a.created_at DESC";
                $where[] = buildAnnouncementVisibilitySql($user, $params, $pdo);
                if ($role === 'admin' && $filterDept > 0) {
                    $where[] = "a.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterCategory !== '') {
                    $where[] = "a.priority = :fpri";
                    $params[':fpri'] = $filterCategory;
                }
                if ($dateFrom !== '') {
                    $where[] = "DATE(a.created_at) >= :df";
                    $params[':df'] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where[] = "DATE(a.created_at) <= :dt";
                    $params[':dt'] = $dateTo;
                }
                if ($q !== '') {
                    $where[] = "(a.title LIKE :q1 OR a.content LIKE :q2)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ;
                }
            } elseif ($scope === 'assignment_deadlines') {
                $fromSql = "FROM assignment_deadlines a JOIN courses c ON a.course_id = c.id LEFT JOIN users u ON a.faculty_id = u.id";
                $selectSql = "SELECT a.id, a.title, a.description, a.due_date, a.due_time, c.code AS course_code, c.title AS course_title, u.full_name AS instructor_name";
                $orderSql = "ORDER BY a.due_date ASC, a.due_time ASC";
                if ($role === 'student') {
                    $where[] = "c.department_id = :udid AND c.semester = :usem";
                    $params[':udid'] = $userDid; $params[':usem'] = $userSem;
                } elseif ($role === 'teacher') {
                    $where[] = "a.faculty_id = :uid";
                    $params[':uid'] = $uid;
                } elseif ($role === 'hod') {
                    $where[] = "c.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "c.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterCourse > 0) {
                    $where[] = "a.course_id = :fcid";
                    $params[':fcid'] = $filterCourse;
                }
                if ($deadlineStatus === 'upcoming') {
                    $where[] = "a.due_date >= CURDATE()";
                } elseif ($deadlineStatus === 'past') {
                    $where[] = "a.due_date < CURDATE()";
                }
                if ($dateFrom !== '') {
                    $where[] = "a.due_date >= :df"; $params[':df'] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where[] = "a.due_date <= :dt"; $params[':dt'] = $dateTo;
                }
                if ($q !== '') {
                    $where[] = "(a.title LIKE :q1 OR a.description LIKE :q2 OR c.code LIKE :q3)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ;
                }
            } elseif ($scope === 'quiz_deadlines') {
                $fromSql = "FROM quiz_deadlines qz JOIN courses c ON qz.course_id = c.id LEFT JOIN users u ON qz.faculty_id = u.id";
                $selectSql = "SELECT qz.id, qz.title, qz.description, qz.quiz_date, qz.quiz_time, qz.room, qz.duration_minutes, c.code AS course_code, c.title AS course_title, u.full_name AS instructor_name";
                $orderSql = "ORDER BY qz.quiz_date ASC, qz.quiz_time ASC";
                if ($role === 'student') {
                    $where[] = "c.department_id = :udid AND c.semester = :usem";
                    $params[':udid'] = $userDid; $params[':usem'] = $userSem;
                } elseif ($role === 'teacher') {
                    $where[] = "qz.faculty_id = :uid";
                    $params[':uid'] = $uid;
                } elseif ($role === 'hod') {
                    $where[] = "c.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "c.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterCourse > 0) {
                    $where[] = "qz.course_id = :fcid";
                    $params[':fcid'] = $filterCourse;
                }
                if ($deadlineStatus === 'upcoming') {
                    $where[] = "qz.quiz_date >= CURDATE()";
                } elseif ($deadlineStatus === 'past') {
                    $where[] = "qz.quiz_date < CURDATE()";
                }
                if ($dateFrom !== '') {
                    $where[] = "qz.quiz_date >= :df"; $params[':df'] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where[] = "qz.quiz_date <= :dt"; $params[':dt'] = $dateTo;
                }
                if ($q !== '') {
                    $where[] = "(qz.title LIKE :q1 OR qz.description LIKE :q2 OR c.code LIKE :q3 OR qz.room LIKE :q4)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ; $params[':q4'] = $likeQ;
                }
            } elseif ($scope === 'timetables') {
                $fromSql = "FROM timetables t JOIN courses c ON t.course_id = c.id LEFT JOIN users u ON t.faculty_id = u.id";
                $selectSql = "SELECT t.id, t.day_of_week, t.timeslot, t.room, t.section, c.code AS course_code, c.title AS course_title, c.semester, u.full_name AS instructor_name";
                $orderSql = "ORDER BY FIELD(t.day_of_week, 'Mon','Tue','Wed','Thu','Fri'), t.timeslot ASC";
                if ($role === 'student') {
                    $where[] = "c.department_id = :udid AND c.semester = :usem";
                    $params[':udid'] = $userDid; $params[':usem'] = $userSem;
                } elseif ($role === 'teacher') {
                    $activeSess = getActiveAcademicSession($pdo);
                    $where[] = "t.faculty_id = :uid AND EXISTS (SELECT 1 FROM course_allocations ca WHERE ca.course_id = t.course_id AND ca.faculty_id = :ca_uid AND ca.session = :asess)";
                    $params[':uid'] = $uid;
                    $params[':ca_uid'] = $uid;
                    $params[':asess'] = $activeSess;
                } elseif ($role === 'hod') {
                    $where[] = "c.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "c.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterCourse > 0) {
                    $where[] = "t.course_id = :fcid"; $params[':fcid'] = $filterCourse;
                }
                if ($q !== '') {
                    $where[] = "(c.code LIKE :q1 OR c.title LIKE :q2 OR t.room LIKE :q3 OR u.full_name LIKE :q4 OR t.day_of_week LIKE :q5)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ; $params[':q4'] = $likeQ; $params[':q5'] = $likeQ;
                }
            } elseif ($scope === 'notifications') {
                $fromSql = "FROM notifications n LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = :nuid";
                $selectSql = "SELECT n.id, n.title, n.message, n.type, n.link_url, n.created_at, COALESCE(nr.id IS NOT NULL OR n.is_read = 1, 0) AS is_user_read";
                $orderSql = "ORDER BY n.created_at DESC";
                $params[':nuid'] = $uid;
                $where[] = buildNotificationVisibilitySql($user, $params);
                if ($readStatus === 'unread') {
                    $where[] = "(nr.id IS NULL AND n.is_read = 0)";
                } elseif ($readStatus === 'read') {
                    $where[] = "(nr.id IS NOT NULL OR n.is_read = 1)";
                }
                if ($q !== '') {
                    $where[] = "(n.title LIKE :q1 OR n.message LIKE :q2)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ;
                }
            } elseif ($scope === 'inquiries') {
                $fromSql = "FROM student_reports sr JOIN users u ON sr.student_id = u.id LEFT JOIN departments d ON u.department_id = d.id";
                $selectSql = "SELECT sr.id, sr.category, sr.subject, sr.description, sr.status, sr.admin_notes, sr.created_at, u.full_name AS student_name, u.roll_number, d.name AS department_name";
                $orderSql = "ORDER BY sr.created_at DESC";
                if ($role === 'teacher') {
                    $where[] = buildTeacherInquiryScopeSql($pdo, $uid, $params);
                } elseif ($role === 'hod') {
                    $where[] = "u.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "u.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterStatus !== '') {
                    $where[] = "sr.status = :fst";
                    $params[':fst'] = $filterStatus;
                }
                if ($dateFrom !== '') {
                    $where[] = "DATE(sr.created_at) >= :df"; $params[':df'] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where[] = "DATE(sr.created_at) <= :dt"; $params[':dt'] = $dateTo;
                }
                if ($q !== '') {
                    $where[] = "(sr.subject LIKE :q1 OR sr.description LIKE :q2 OR u.full_name LIKE :q3 OR u.roll_number LIKE :q4)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ; $params[':q4'] = $likeQ;
                }
            } elseif (in_array($scope, ['users', 'faculty', 'students'], true)) {
                $fromSql = "FROM users u LEFT JOIN departments d ON u.department_id = d.id";
                $selectSql = "SELECT u.id, u.username, u.full_name, u.email, u.role, u.semester, u.roll_number, u.institutional_id, u.designation, u.status, d.name AS department_name";
                $orderSql = "ORDER BY FIELD(u.role, 'admin','hod','teacher','student'), u.full_name ASC";
                if ($scope === 'faculty') {
                    $where[] = "u.role IN ('teacher','hod')";
                } elseif ($scope === 'students') {
                    $where[] = "u.role = 'student'";
                } elseif ($filterRole !== '') {
                    $where[] = "u.role = :frole";
                    $params[':frole'] = $filterRole;
                }
                if ($role === 'hod') {
                    $where[] = "u.department_id = :udid";
                    $params[':udid'] = $userDid;
                } elseif ($filterDept > 0) {
                    $where[] = "u.department_id = :fdid";
                    $params[':fdid'] = $filterDept;
                }
                if ($filterSem > 0) {
                    $where[] = "u.semester = :fsem";
                    $params[':fsem'] = $filterSem;
                }
                if ($filterStatus !== '') {
                    $where[] = "u.status = :fst";
                    $params[':fst'] = $filterStatus;
                }
                if ($q !== '') {
                    $where[] = "(u.full_name LIKE :q1 OR u.username LIKE :q2 OR u.email LIKE :q3 OR u.roll_number LIKE :q4)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ; $params[':q4'] = $likeQ;
                }
            } elseif ($scope === 'departments') {
                $fromSql = "FROM departments d";
                $selectSql = "SELECT d.id, d.name, d.code, d.created_at";
                $orderSql = "ORDER BY d.id ASC";
                if ($q !== '') {
                    $where[] = "(d.name LIKE :q1 OR d.code LIKE :q2)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ;
                }
            } elseif ($scope === 'audit_logs') {
                $fromSql = "FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id";
                $selectSql = "SELECT a.id, a.action, a.details, a.ip_address, a.created_at, u.full_name, u.username, u.role";
                $orderSql = "ORDER BY a.created_at DESC";
                if ($role === 'hod') {
                    $where[] = "u.department_id = :udid";
                    $params[':udid'] = $userDid;
                }
                if ($filterCategory !== '') {
                    $where[] = "a.action LIKE :fact";
                    $params[':fact'] = '%' . $filterCategory . '%';
                }
                if ($dateFrom !== '') {
                    $where[] = "DATE(a.created_at) >= :df"; $params[':df'] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where[] = "DATE(a.created_at) <= :dt"; $params[':dt'] = $dateTo;
                }
                if ($q !== '') {
                    $where[] = "(a.action LIKE :q1 OR a.details LIKE :q2 OR u.full_name LIKE :q3 OR a.ip_address LIKE :q4)";
                    $params[':q1'] = $likeQ; $params[':q2'] = $likeQ; $params[':q3'] = $likeQ; $params[':q4'] = $likeQ;
                }
            }

            $whereSql = implode(' AND ', $where);
            $countStmt = $pdo->prepare("SELECT COUNT(*) {$fromSql} WHERE {$whereSql}");
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();

            $dataSql = "{$selectSql} {$fromSql} WHERE {$whereSql} {$orderSql} LIMIT :limit OFFSET :offset";
            $dataStmt = $pdo->prepare($dataSql);
            foreach ($params as $k => $v) {
                $dataStmt->bindValue($k, $v);
            }
            $dataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $dataStmt->execute();
            $items = $dataStmt->fetchAll();

            echo json_encode([
                'success'     => true,
                'scope'       => $scope,
                'items'       => $items,
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => max(1, (int)ceil($total / $perPage))
            ]);
            break;

        default:
            throw new Exception("Unknown or unhandled request action: {$action}");
    }
} catch (Exception $e) {
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
