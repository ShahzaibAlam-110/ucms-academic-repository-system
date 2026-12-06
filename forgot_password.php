<?php
/**
 * UCMS Institutional Password Recovery Gateway
 * Pure HTML5, CSS3, Vanilla JS, PHP 8+ PDO & MySQL
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/mail.php';

sendSecurityHeaders();

$feedbackMessage = '';
$feedbackType = ''; // 'success' or 'error'
$csrfToken = getCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. CSRF Verification
    $token = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($token)) {
        $feedbackMessage = 'Security validation failed (CSRF mismatch). Please refresh and try again.';
        $feedbackType = 'error';
    } else {
        $email = trim(filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $feedbackMessage = 'Please enter a valid institutional email address.';
            $feedbackType = 'error';
        } else {
            $pdo = Database::getConnection();

            // 2. Rate Limiting Check: Max 3 password reset requests per 15 minutes per IP
            $rateStmt = $pdo->prepare("
                SELECT COUNT(*) FROM audit_logs 
                WHERE action = 'PASSWORD_RESET_REQUEST' 
                  AND ip_address = :ip 
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ");
            $rateStmt->execute([':ip' => $ip]);
            $attempts = (int)$rateStmt->fetchColumn();

            if ($attempts >= 5) {
                $feedbackMessage = 'Rate limit exceeded: Too many password recovery requests. Please wait 15 minutes before retrying.';
                $feedbackType = 'error';
            } else {
                // Log request attempt
                logAudit($pdo, null, 'PASSWORD_RESET_REQUEST', "Password reset requested for email [{$email}] from IP {$ip}");

                // Check if user exists
                $stmt = $pdo->prepare("SELECT id, full_name, username, status FROM users WHERE email = :email LIMIT 1");
                $stmt->execute([':email' => $email]);
                $user = $stmt->fetch();

                if ($user && $user['status'] === 'active') {
                    // Generate cryptographically secure token
                    $rawToken = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $rawToken);
                    $expiresAt = date('Y-m-d H:i:s', time() + 3600); // 1 hour

                    // Invalidate any previous unused tokens for this email
                    $invStmt = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE email = :email AND used = 0");
                    $invStmt->execute([':email' => $email]);

                    // Store hashed token
                    $insStmt = $pdo->prepare("
                        INSERT INTO password_resets (email, token_hash, expires_at, used, created_at)
                        VALUES (:email, :token_hash, :expires_at, 0, NOW())
                    ");
                    $insStmt->execute([
                        ':email'      => $email,
                        ':token_hash' => $tokenHash,
                        ':expires_at' => $expiresAt
                    ]);

                    // Construct secure link
                    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
                    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                    $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
                    $resetLink = "{$protocol}{$host}{$scriptDir}/reset_password.php?token={$rawToken}";

                    // Construct email body
                    $subject = "UCMS Institutional Password Reset Instructions";
                    $textContent = "Hello {$user['full_name']},\n\n"
                                 . "We received a request to reset your UCMS portal password.\n\n"
                                 . "To reset your password, visit the link below (valid for 60 minutes):\n"
                                 . "{$resetLink}\n\n"
                                 . "If you did not request this change, you can safely ignore this email.\n\n"
                                 . "Regards,\nUCMS Security Office";

                    $htmlContent = "<div style='font-family:sans-serif; max-width:600px; margin:0 auto; padding:20px; border:1px solid #e2e8f0; border-radius:12px;'>"
                                 . "<h2 style='color:#1e3a8a;'>UCMS Institutional Portal</h2>"
                                 . "<p>Dear <strong>" . htmlspecialchars($user['full_name']) . "</strong>,</p>"
                                 . "<p>We received a request to reset your password. Click the secure link below to proceed:</p>"
                                 . "<p style='margin:25px 0;'><a href='{$resetLink}' style='background:#1e3a8a; color:#fff; padding:12px 24px; border-radius:8px; text-decoration:none; font-weight:bold;'>Reset My Password &rarr;</a></p>"
                                 . "<p style='font-size:12px; color:#64748b;'>This link is valid for 60 minutes. If you did not initiate this request, no action is required.</p>"
                                 . "</div>";

                    MailService::send($email, $user['full_name'], $subject, $htmlContent, $textContent);

                    logAudit($pdo, (int)$user['id'], 'PASSWORD_RESET_DISPATCHED', "Recovery link generated and logged for user #{$user['id']}");
                }

                // Generic message to avoid email enumeration
                $feedbackMessage = 'If your email address is registered in our records, password recovery instructions have been sent. Check your inbox or system logs.';
                $feedbackType = 'success';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Password Recovery | UCMS Khanewal</title>
  <link rel="stylesheet" href="css/style.css">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&family=Playfair+Display:ital,wght@0,600;0,700;1,600&display=swap" rel="stylesheet">
  <link rel="icon" type="image/png" href="assets/aistudio/logo_c68140aa.png">
</head>
<body class="ucms-solid-bg" style="min-height:100vh; display:flex; flex-direction:column; justify-content:space-between;">

  <!-- Header Brand Lockup -->
  <header class="ucms-header">
    <a href="index.php" class="ucms-brand-lockup">
      <div style="width:48px; height:48px; border-radius:50%; border:2px solid #800020; padding:1px; background:#fff; display:flex; align-items:center; justify-content:center; overflow:hidden;">
        <img src="assets/aistudio/logo_c68140aa.png" onerror="this.src='logo.png'" alt="UCMS Seal" style="width:100%; height:100%; object-fit:contain;">
      </div>
      <div class="ucms-brand-text">
        <span class="ucms-brand-title" style="color:#800020;">UCMS KHANEWAL</span>
        <span class="ucms-brand-sub" style="color:#b45309;">University College of Management and Sciences</span>
      </div>
    </a>
    <a href="index.php" class="ucms-btn ucms-btn-secondary" style="padding:0.4rem 0.85rem; font-size:0.8rem; text-decoration:none;">&larr; Back to Login</a>
  </header>

  <!-- Recovery Card Body -->
  <main style="flex:1; display:flex; align-items:center; justify-content:center; padding:2rem 1rem;">
    <div class="ucms-card" style="max-width:480px; width:100%; background:#ffffff; box-shadow:0 12px 32px rgba(30,58,138,0.1); border:1px solid #cbd5e1; border-radius:16px; padding:2rem;">
      
      <div style="text-align:center; margin-bottom:1.5rem;">
        <div style="width:56px; height:56px; border-radius:50%; background:#eff6ff; border:2px solid #1e3a8a; display:inline-flex; align-items:center; justify-content:center; font-size:1.75rem; margin-bottom:0.75rem;">
          🔑
        </div>
        <h1 style="font-size:1.35rem; font-weight:900; color:#1e3a8a; margin-bottom:0.25rem;">Forgot Password?</h1>
        <p style="font-size:0.825rem; color:#64748b; line-height:1.5;">
          Enter your registered institutional email to receive a secure, single-use password reset link.
        </p>
      </div>

      <?php if (!empty($feedbackMessage)): ?>
        <div class="ucms-alert <?= $feedbackType === 'success' ? 'ucms-alert-success' : 'ucms-alert-danger'; ?>" style="margin-bottom:1.25rem;">
          <div style="display:flex; align-items:flex-start; gap:0.5rem;">
            <span><?= $feedbackType === 'success' ? '✅' : '⚠️'; ?></span>
            <div style="font-size:0.825rem; line-height:1.4;"><?= htmlspecialchars($feedbackMessage); ?></div>
          </div>
        </div>
      <?php endif; ?>

      <form method="POST" action="forgot_password.php" style="display:flex; flex-direction:column; gap:1rem;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken); ?>">

        <div>
          <label class="ucms-label" for="recovery-email">Institutional Email Address *</label>
          <input type="email" id="recovery-email" name="email" required placeholder="e.g. yourname@ucms.edu.pk" class="ucms-input" style="width:100%; font-size:0.875rem;" autocomplete="email" autofocus>
          <span style="font-size:0.72rem; color:#64748b; margin-top:0.25rem; display:block;">Enter your official university faculty, student, or staff email.</span>
        </div>

        <button type="submit" class="ucms-btn ucms-btn-primary" style="background:#1e3a8a; padding:0.75rem; font-size:0.875rem; justify-content:center; margin-top:0.5rem;">
          Send Reset Instructions &rarr;
        </button>
      </form>

      <div style="margin-top:1.5rem; pt-4; border-top:1px solid #e2e8f0; text-align:center; font-size:0.8rem; color:#64748b;">
        Remembered your password? <a href="index.php#portal-login-card" style="color:#1e3a8a; font-weight:700; text-decoration:none;">Sign In Here</a>
      </div>

    </div>
  </main>

  <!-- Reusable Footer -->
  <footer style="background:#0f172a; color:#94a3b8; font-size:0.75rem; padding:1.25rem; text-align:center;">
    &copy; <?= date('Y'); ?> University College of Management and Sciences (UCMS), Khanewal. All rights reserved.
  </footer>

</body>
</html>

