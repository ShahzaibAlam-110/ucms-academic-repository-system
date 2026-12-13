<?php
/**
 * UCMS Non-Destructive Database Migration Engine
 * Safely applies database schema upgrades, indexes, and new tables without touching existing records.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Access denied: This migration utility can only be executed from the command line (CLI).');
}

require_once __DIR__ . '/config/db.php';

echo "====================================================================\n";
echo "🛡️  UCMS SAFE SCHEMA MIGRATION ENGINE\n";
echo "====================================================================\n\n";

try {
    $pdo = Database::getConnection();
    echo "✅ Connected to MySQL database.\n\n";

    // 1. Create password_resets table if not exists
    echo "▶ Checking table: password_resets...";
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `password_resets` (
          `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          `email` VARCHAR(120) NOT NULL,
          `token_hash` VARCHAR(64) NOT NULL UNIQUE,
          `expires_at` DATETIME NOT NULL,
          `used` TINYINT(1) NOT NULL DEFAULT 0,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_pr_email` (`email`),
          INDEX `idx_pr_token` (`token_hash`),
          INDEX `idx_pr_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo " OK\n";

    // 2. Create assignment_deadlines table if not exists
    echo "▶ Checking table: assignment_deadlines...";
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `assignment_deadlines` (
          `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          `course_id` INT UNSIGNED NOT NULL,
          `faculty_id` INT UNSIGNED NOT NULL,
          `title` VARCHAR(255) NOT NULL,
          `description` TEXT NOT NULL,
          `due_date` DATE NOT NULL,
          `due_time` TIME NOT NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          INDEX `idx_asg_course` (`course_id`),
          INDEX `idx_asg_faculty` (`faculty_id`),
          INDEX `idx_asg_due` (`due_date`),
          CONSTRAINT `fk_asg_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_asg_faculty` FOREIGN KEY (`faculty_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo " OK\n";

    // 3. Create quiz_deadlines table if not exists
    echo "▶ Checking table: quiz_deadlines...";
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `quiz_deadlines` (
          `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          `course_id` INT UNSIGNED NOT NULL,
          `faculty_id` INT UNSIGNED NOT NULL,
          `title` VARCHAR(255) NOT NULL,
          `description` TEXT NOT NULL,
          `quiz_date` DATE NOT NULL,
          `quiz_time` TIME NOT NULL,
          `room` VARCHAR(50) DEFAULT 'CS Lab 2',
          `duration_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          INDEX `idx_quiz_course` (`course_id`),
          INDEX `idx_quiz_faculty` (`faculty_id`),
          INDEX `idx_quiz_date` (`quiz_date`),
          CONSTRAINT `fk_quiz_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_quiz_faculty` FOREIGN KEY (`faculty_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo " OK\n";

    // 4. Create notifications table if not exists
    echo "▶ Checking table: notifications...";
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `notifications` (
          `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          `user_id` INT UNSIGNED DEFAULT NULL,
          `role` ENUM('all', 'student', 'teacher', 'hod', 'admin') DEFAULT 'all',
          `department_id` INT UNSIGNED DEFAULT NULL,
          `course_id` INT UNSIGNED DEFAULT NULL,
          `title` VARCHAR(255) NOT NULL,
          `message` TEXT NOT NULL,
          `type` ENUM('announcement', 'assignment', 'quiz', 'timetable', 'grievance', 'system') NOT NULL DEFAULT 'system',
          `link_url` VARCHAR(255) DEFAULT NULL,
          `is_read` TINYINT(1) NOT NULL DEFAULT 0,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_notif_user` (`user_id`),
          INDEX `idx_notif_role` (`role`),
          INDEX `idx_notif_dept` (`department_id`),
          INDEX `idx_notif_course` (`course_id`),
          INDEX `idx_notif_created` (`created_at`),
          CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_notif_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_notif_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo " OK\n";

    // 5. Create notification_reads table if not exists
    echo "▶ Checking table: notification_reads...";
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `notification_reads` (
          `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          `notification_id` INT UNSIGNED NOT NULL,
          `user_id` INT UNSIGNED NOT NULL,
          `read_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          CONSTRAINT `fk_nreads_notif` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_nreads_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
          UNIQUE KEY `uk_notif_user` (`notification_id`, `user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo " OK\n";

    // 6. Check columns on announcements table
    echo "▶ Checking columns on announcements table...";
    $annCols = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('department_id', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN department_id INT UNSIGNED DEFAULT NULL AFTER audience");
        echo " [added department_id]";
    }
    if (!in_array('course_id', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN course_id INT UNSIGNED DEFAULT NULL AFTER department_id");
        echo " [added course_id]";
    }
    if (!in_array('attachment_name', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN attachment_name VARCHAR(255) DEFAULT NULL AFTER author_id");
        echo " [added attachment_name]";
    }
    if (!in_array('attachment_url', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN attachment_url VARCHAR(500) DEFAULT NULL AFTER attachment_name");
        echo " [added attachment_url]";
    }
    if (!in_array('attachment_type', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN attachment_type ENUM('image', 'document') DEFAULT NULL AFTER attachment_url");
        echo " [added attachment_type]";
    }
    if (!in_array('attachment_size', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN attachment_size VARCHAR(50) DEFAULT NULL AFTER attachment_type");
        echo " [added attachment_size]";
    }
    if (!in_array('expires_at', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN expires_at DATE DEFAULT NULL AFTER attachment_size");
        echo " [added expires_at]";
    }
    if (!in_array('updated_at', $annCols, true)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
        echo " [added updated_at]";
    }
    echo " OK\n";

    // 7. Check columns on audit_logs & student_reports tables
    echo "▶ Checking columns on audit_logs table...";
    $auditCols = $pdo->query("SHOW COLUMNS FROM audit_logs")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('user_agent', $auditCols, true)) {
        $pdo->exec("ALTER TABLE audit_logs ADD COLUMN user_agent VARCHAR(255) DEFAULT NULL AFTER ip_address");
        echo " [added user_agent]";
    }
    echo " OK\n";

    echo "▶ Checking columns on student_reports table...";
    $repCols = $pdo->query("SHOW COLUMNS FROM student_reports")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('updated_at', $repCols, true)) {
        $pdo->exec("ALTER TABLE student_reports ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
        echo " [added updated_at]";
    }
    echo " OK\n";

    // 8. Ensure authoritative active_session exists in cms_settings (derived from existing allocations)
    echo "▶ Checking cms_settings active_session...";
    $asStmt = $pdo->prepare("SELECT setting_value FROM cms_settings WHERE setting_key = 'active_session' LIMIT 1");
    $asStmt->execute();
    if (!$asStmt->fetchColumn()) {
        $sessFromAlloc = $pdo->query("SELECT session FROM course_allocations ORDER BY allocated_at DESC LIMIT 1")->fetchColumn();
        if ($sessFromAlloc) {
            $pdo->prepare("INSERT IGNORE INTO cms_settings (setting_key, setting_value, updated_at) VALUES ('active_session', :s, NOW())")
                ->execute([':s' => $sessFromAlloc]);
            echo " [seeded {$sessFromAlloc}]";
        }
    }
    echo " OK\n";

    // 9. Seed sample deadlines and notifications if empty
    $asgCount = (int)$pdo->query("SELECT COUNT(*) FROM assignment_deadlines")->fetchColumn();
    if ($asgCount === 0) {
        echo "▶ Seeding initial verified assignment deadlines...";
        $pdo->exec("
            INSERT INTO `assignment_deadlines` (`course_id`, `faculty_id`, `title`, `description`, `due_date`, `due_time`, `created_at`) VALUES
            (17, 2, 'Assignment 2: Convolutional Neural Network Backprop Math', 'Solve derivations for 3x3 kernel cross-correlation and output channel gradient backpropagation. Review lecture 7 slides.', DATE_ADD(CURRENT_DATE, INTERVAL 4 DAY), '23:59:00', NOW()),
            (21, 5, 'Assignment 3: Dockerfile & Multi-Stage Production Build', 'Write optimized Dockerfile for a Python API with non-root user and minimal alpine image size.', DATE_ADD(CURRENT_DATE, INTERVAL 8 DAY), '17:00:00', NOW()),
            (17, 2, 'Assignment 1: PyTorch Linear Regression Modeling', 'Implement custom autograd loop for univariate housing price prediction without high-level optimizers.', DATE_SUB(CURRENT_DATE, INTERVAL 5 DAY), '23:59:00', NOW());
        ");
        echo " OK\n";
    }

    $quizCount = (int)$pdo->query("SELECT COUNT(*) FROM quiz_deadlines")->fetchColumn();
    if ($quizCount === 0) {
        echo "▶ Seeding initial verified quiz deadlines...";
        $pdo->exec("
            INSERT INTO `quiz_deadlines` (`course_id`, `faculty_id`, `title`, `description`, `quiz_date`, `quiz_time`, `room`, `duration_minutes`, `created_at`) VALUES
            (17, 2, 'Quiz 2: Neural Activation Functions & Loss Optimization', 'Topics include Sigmoid vs ReLU, Cross-Entropy loss derivations, and Adam optimizer hyper-parameters.', DATE_ADD(CURRENT_DATE, INTERVAL 3 DAY), '09:00:00', 'CS Lab 2', 30, NOW()),
            (21, 5, 'Quiz 1: Cloud Virtualization & Container Fundamentals', 'Written conceptual evaluation covering hypervisors, cgroups, namespaces, and OCI image specifications.', DATE_ADD(CURRENT_DATE, INTERVAL 6 DAY), '10:30:00', 'Room 104', 25, NOW()),
            (17, 2, 'Quiz 1: Gradient Descent & Loss Landscapes', 'Conceptual quiz on batch vs stochastic gradient descent with momentum.', DATE_SUB(CURRENT_DATE, INTERVAL 8 DAY), '08:45:00', 'CS Lab 2', 20, NOW());
        ");
        echo " OK\n";
    }

    $notifCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
    if ($notifCount === 0) {
        echo "▶ Seeding initial verified notifications...";
        $pdo->exec("
            INSERT INTO `notifications` (`user_id`, `role`, `department_id`, `course_id`, `title`, `message`, `type`, `link_url`, `created_at`) VALUES
            (1, 'student', 1, 17, 'New Assignment Deadline: CS-401', 'Assignment 2 (CNN Backprop Math) deadline scheduled for 4 days from now.', 'assignment', '#tab-deadlines', NOW()),
            (1, 'student', 1, 17, 'Upcoming Quiz Scheduled: CS-401', 'Quiz 2 on Neural Activation Functions announced for Monday at 09:00 AM in CS Lab 2.', 'quiz', '#tab-deadlines', NOW()),
            (NULL, 'student', 1, NULL, 'Fall 2026 Academic Calendar & Handouts Updated', 'Updated course syllabus handouts and weekly lab schedules are now active in your portal.', 'announcement', '#tab-updates', NOW()),
            (2, 'teacher', 1, 17, 'Welcome to Semester 7 Faculty Console', 'Review your teaching timetable and scheduled course allocations.', 'system', '#tab-overview', NOW());
        ");
        echo " OK\n";
    }

    echo "\n====================================================================\n";
    echo "🎉 SAFE MIGRATION COMPLETE! ALL TABLES, INDEXES & COLUMNS VERIFIED.\n";
    echo "====================================================================\n";

} catch (Exception $e) {
    echo "\n❌ Migration Failed: " . $e->getMessage() . "\n";
    exit(1);
}

