<?php
/**
 * UCMS Secure Password Reset Finalization
 * Pure HTML5, CSS3, Vanilla JS, PHP 8+ PDO & MySQL
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

sendSecurityHeaders();

$pdo = Database::getConnection();
$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$tokenHash = !empty($token) ? hash('sha256', $token) : '';

$feedbackMessage = '';
$feedbackType = '';
$tokenValid = false;
$resetSuccess = false;
$userEmail = '';

if (empty($token)) {
    $feedbackMessage = 'Invalid or missing password recovery token. Please request a new link.';
    $feedbackType = 'error';
} else {
    // Check if token exists, is unused, and not expired
    $chkStmt = $pdo->prepare("
        SELECT pr.*, u.id AS user_id, u.full_name, u.username
        FROM password_resets pr
        JOIN users u ON pr.email = u.email
        WHERE pr.token_hash = :hash AND pr.used = 0 AND pr.expires_at > NOW()
        LIMIT 1
    ");
    $chkStmt->execute([':hash' => $tokenHash]);
    $resetRecord = $chkStmt->fetch();

    if (!$resetRecord) {
        $feedbackMessage = 'This password reset link is invalid, has already been used, or has expired. Please initiate a new recovery request.';
        $feedbackType = 'error';
    } else {
        $tokenValid = true;
        $userEmail = $resetRecord['email'];

        // Handle POST submission
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $csrf = $_POST['csrf_token'] ?? '';
            if (!verifyCsrfToken($csrf)) {
                $feedbackMessage = 'Security validation failed (CSRF mismatch). Please refresh and try again.';
                $feedbackType = 'error';
            } else {
                $newPass = $_POST['new_password'] ?? '';
                $confPass = $_POST['confirm_password'] ?? '';

                if (strlen($newPass) < 8) {
                    $feedbackMessage = 'Password must be at least 8 characters long.';
                    $feedbackType = 'error';
                } elseif ($newPass !== $confPass) {
                    $feedbackMessage = 'New password and confirmation do not match.';
                    $feedbackType = 'error';
                } else {
                    $newHash = password_hash($newPass, PASSWORD_BCRYPT);

                    // Update user's password and mark first login complete
                    $upUser = $pdo->prepare("
                        UPDATE users 
                        SET password_hash = :hash, has_changed_password = 1, updated_at = NOW() 
                        WHERE id = :uid
                    ");
                    $upUser->execute([
                        ':hash' => $newHash,
                        ':uid'  => $resetRecord['user_id']
                    ]);

                    // Invalidate this token and all other tokens for this email
                    $invToken = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE email = :email");
                    $invToken->execute([':email' => $userEmail]);

                    // Log audit trail
                    logAudit(
                        $pdo, 
                        (int)$resetRecord['user_id'], 
                        'PASSWORD_RESET_SUCCESS', 
                        "User #{$resetRecord['user_id']} ({$resetRecord['username']}) successfully reset their password via token."
                    );

                    $resetSuccess = true;
                    $tokenValid = false;
                }
            }
        }
    }
}

$csrfToken = getCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reset Security Credentials | UCMS Khanewal</title>
  <link rel="stylesheet" href="css/style.css">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&family=Playfair+Display:ital,wght@0,600;0,700;1,600&display=swap" rel="stylesheet">
  <link rel="icon" type="image/png" href="assets/aistudio/logo_c68140aa.png">
</head>
<body class="ucms-solid-bg" style="min-height:100vh; display:flex; flex-direction:column; justify-content:space-between;">

  <!-- Header -->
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
    <a href="index.php" class="ucms-btn ucms-btn-secondary" style="padding:0.4rem 0.85rem; font-size:0.8rem; text-decoration:none;">&larr; Portal Home</a>
  </header>

  <!-- Body -->
  <main style="flex:1; display:flex; align-items:center; justify-content:center; padding:2rem 1rem;">
    <div class="ucms-card" style="max-width:480px; width:100%; background:#ffffff; box-shadow:0 12px 32px rgba(30,58,138,0.1); border:1px solid #cbd5e1; border-radius:16px; padding:2rem;">

      <?php if ($resetSuccess): ?>
        <div style="text-align:center; padding:1rem 0;">
          <div style="width:64px; height:64px; border-radius:50%; background:#ecfdf5; border:2px solid #16a34a; color:#16a34a; font-size:2rem; display:inline-flex; align-items:center; justify-content:center; margin-bottom:1rem;">
            ✓
          </div>
          <h1 style="font-size:1.35rem; font-weight:900; color:#0f172a; margin-bottom:0.5rem;">Password Successfully Reset!</h1>
          <p style="font-size:0.85rem; color:#64748b; line-height:1.5; margin-bottom:1.5rem;">
            Your institutional access credentials have been securely updated. You can now log into your portal with your new password.
          </p>
          <a href="index.php#portal-login-card" class="ucms-btn ucms-btn-primary" style="background:#1e3a8a; text-decoration:none; padding:0.75rem 1.5rem; font-size:0.875rem; display:inline-flex; justify-content:center;">
            Proceed to Portal Login &rarr;
          </a>
        </div>

      <?php elseif ($tokenValid): ?>
        <div style="text-align:center; margin-bottom:1.5rem;">
          <div style="width:56px; height:56px; border-radius:50%; background:#eff6ff; border:2px solid #1e3a8a; display:inline-flex; align-items:center; justify-content:center; font-size:1.75rem; margin-bottom:0.75rem;">
            🔒
          </div>
          <h1 style="font-size:1.35rem; font-weight:900; color:#1e3a8a; margin-bottom:0.25rem;">Set New Password</h1>
          <p style="font-size:0.825rem; color:#64748b; line-height:1.5;">
            Resetting credentials for <strong><?= htmlspecialchars($resetRecord['full_name']); ?></strong> (<?= htmlspecialchars($userEmail); ?>).
          </p>
        </div>

        <?php if (!empty($feedbackMessage)): ?>
          <div class="ucms-alert ucms-alert-danger" style="margin-bottom:1.25rem;">
            <?= htmlspecialchars($feedbackMessage); ?>
          </div>
        <?php endif; ?>

        <form method="POST" action="reset_password.php" style="display:flex; flex-direction:column; gap:1rem;">
          <input type="hidden" name="token" value="<?= htmlspecialchars($token); ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken); ?>">

          <div>
            <label class="ucms-label" for="new-pass">New Secure Password *</label>
            <input type="password" id="new-pass" name="new_password" required minlength="8" placeholder="At least 8 characters" class="ucms-input" style="width:100%; font-size:0.875rem;" autofocus>
            <span style="font-size:0.72rem; color:#64748b; margin-top:0.25rem; display:block;">Use letters, numbers, and symbols for high security.</span>
          </div>

          <div>
            <label class="ucms-label" for="conf-pass">Confirm New Password *</label>
            <input type="password" id="conf-pass" name="confirm_password" required minlength="8" placeholder="Re-enter password" class="ucms-input" style="width:100%; font-size:0.875rem;">
          </div>

          <button type="submit" class="ucms-btn ucms-btn-primary" style="background:#1e3a8a; padding:0.75rem; font-size:0.875rem; justify-content:center; margin-top:0.5rem;">
            Update &amp; Secure Account &rarr;
          </button>
        </form>

      <?php else: ?>
        <div style="text-align:center; padding:1rem 0;">
          <div style="width:64px; height:64px; border-radius:50%; background:#fef2f2; border:2px solid #dc2626; color:#dc2626; font-size:2rem; display:inline-flex; align-items:center; justify-content:center; margin-bottom:1rem;">
            ✕
          </div>
          <h1 style="font-size:1.35rem; font-weight:900; color:#0f172a; margin-bottom:0.5rem;">Invalid or Expired Token</h1>
          <p style="font-size:0.85rem; color:#64748b; line-height:1.5; margin-bottom:1.5rem;">
            <?= htmlspecialchars($feedbackMessage); ?>
          </p>
          <a href="forgot_password.php" class="ucms-btn ucms-btn-primary" style="background:#1e3a8a; text-decoration:none; padding:0.75rem 1.5rem; font-size:0.875rem; display:inline-flex; justify-content:center;">
            Request New Reset Link &rarr;
          </a>
        </div>
      <?php endif; ?>

    </div>
  </main>

  <footer style="background:#0f172a; color:#94a3b8; font-size:0.75rem; padding:1.25rem; text-align:center;">
    &copy; <?= date('Y'); ?> University College of Management and Sciences (UCMS), Khanewal. All rights reserved.
  </footer>

</body>
</html>

