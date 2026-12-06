<?php
require __DIR__ . '/api/config.php';
session_start();

header('Cache-Control: no-store');

if (!isset($_SESSION['user_id'])) {
    header('Location: login.html');
    exit;
}

$stmt = $pdo->prepare(
    "SELECT role, must_change_password,
            CASE
                WHEN password_reset_expires_at IS NULL OR password_reset_expires_at <= NOW()
                THEN 1 ELSE 0
            END AS reset_expired
     FROM users WHERE id = ?"
);
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();
if (!$user) {
    session_destroy();
    header('Location: login.html');
    exit;
}

if ((int) $user['must_change_password'] !== 1) {
    header('Location: ' . ($user['role'] === 'student' ? 'student-dashboard.html' : 'admin-dashboard.html'));
    exit;
}

$resetExpired = (int) $user['reset_expired'] === 1;
$dashboard = $user['role'] === 'student' ? 'student-dashboard.html' : 'admin-dashboard.html';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <title>Change Temporary Password - CTU E-Clinic</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="login.css?v=aegis-1">
</head>
<body>
    <div class="auth-split">
        <aside class="auth-brand-pane">
            <a class="back-home" href="landing.html">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                <span>Back to Overview</span>
            </a>
            <div class="brand-hero">
                <div class="brand-crest">
                    <img src="CTU Logo (Cebu Technological University).jpg" alt="CTU Logo" class="login-logo">
                    <div>
                        <span>Security Check</span>
                        <h3>CTU E-Clinic</h3>
                    </div>
                </div>
                <h1>Set your permanent portal password.</h1>
                <p>Temporary passwords issued by the campus clinic desk expire after 24 hours and must be replaced before entering your workspace.</p>
            </div>
            <footer class="brand-footer">
                &copy; 2026 CTU E-Clinic &bull; Cebu Technological University &ndash; Daanbantayan
            </footer>
        </aside>

        <main class="auth-form-pane">
            <div class="login-wrapper">
                <section class="login-container">
                    <h1>Change temporary password</h1>
                    <p id="changePasswordStatus" class="form-sub" role="status" aria-live="polite">
                        <?php if ($resetExpired): ?>
                            Your temporary password has expired. Contact the clinic to request another reset.
                        <?php else: ?>
                            Choose a new password to continue to the clinic portal.
                        <?php endif; ?>
                    </p>
                    <form id="changePasswordForm"<?= $resetExpired ? ' hidden' : '' ?>>
                        <div class="input-group">
                            <label for="newPassword"><i class="fas fa-key" aria-hidden="true"></i> New password</label>
                            <div class="input-wrapper">
                                <i class="fas fa-lock input-icon" aria-hidden="true"></i>
                                <input id="newPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="Choose a new password" required>
                            </div>
                            <div class="password-guidance" id="newPasswordGuidance" aria-live="polite">
                                <span data-password-count>0 / 8 characters (minimum 8)</span>
                                <span class="password-strength-label" data-password-strength>Enter a password</span>
                                <div class="password-strength-meter" role="meter" aria-label="New password strength" aria-valuemin="0" aria-valuemax="4" aria-valuenow="0">
                                    <span></span>
                                </div>
                            </div>
                        </div>
                        <div class="input-group">
                            <label for="confirmPassword"><i class="fas fa-check-circle" aria-hidden="true"></i> Confirm new password</label>
                            <div class="input-wrapper">
                                <i class="fas fa-lock input-icon" aria-hidden="true"></i>
                                <input id="confirmPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="Confirm your new password" required>
                            </div>
                            <span class="password-match" id="confirmPasswordMatch" role="status" aria-live="polite">Re-enter your new password to confirm it.</span>
                        </div>
                        <button type="submit">Update password</button>
                    </form>
                    <button type="button" id="signOutButton">Sign out</button>
                </section>
            </div>
        </main>
    </div>
    <script src="password-ui.js?v=student-signup-1"></script>
    <script>
        if (typeof window.bindPasswordStrength === 'function') {
            window.bindPasswordStrength('newPassword', 'newPasswordGuidance');
            window.bindPasswordMatch('newPassword', 'confirmPassword', 'confirmPasswordMatch');
        }

        const changePasswordForm = document.getElementById('changePasswordForm');
        const changePasswordStatus = document.getElementById('changePasswordStatus');
        const dashboardUrl = <?= json_encode($dashboard) ?>;

        changePasswordForm.addEventListener('submit', async event => {
            event.preventDefault();
            const newPassword = document.getElementById('newPassword').value;
            const confirmPassword = document.getElementById('confirmPassword').value;
            if (new TextEncoder().encode(newPassword).length < 8
                || new TextEncoder().encode(newPassword).length > 72) {
                changePasswordStatus.textContent = 'Password must be between 8 and 72 bytes.';
                changePasswordStatus.style.color = '#991b1b';
                return;
            }
            if (newPassword !== confirmPassword) {
                changePasswordStatus.textContent = 'Passwords do not match.';
                changePasswordStatus.style.color = '#991b1b';
                return;
            }

            try {
                const response = await fetch('api/password.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'change',
                        new_password: newPassword,
                        confirm_password: confirmPassword
                    })
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    if (result.reset_expired) {
                        changePasswordForm.hidden = true;
                    }
                    changePasswordStatus.textContent = result.message || 'Unable to update password.';
                    changePasswordStatus.style.color = '#991b1b';
                    return;
                }

                sessionStorage.removeItem('passwordChangeRequired');
                sessionStorage.removeItem('passwordChangeExpired');
                window.location.replace(dashboardUrl);
            } catch (error) {
                changePasswordStatus.textContent = 'Unable to reach the password service. Try again.';
                changePasswordStatus.style.color = '#991b1b';
            }
        });

        document.getElementById('signOutButton').addEventListener('click', async () => {
            try {
                await fetch('api/logout.php', { credentials: 'same-origin' });
            } finally {
                sessionStorage.clear();
                window.location.replace('login.html');
            }
        });
    </script>
</body>
</html>
