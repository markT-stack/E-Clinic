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
    <link rel="stylesheet" href="login.css">
</head>
<body>
    <main class="login-wrapper">
        <section class="login-container">
            <h1>Change your temporary password</h1>
            <p id="changePasswordStatus" role="status" aria-live="polite">
                <?php if ($resetExpired): ?>
                    Your temporary password has expired. Contact the clinic to request another reset.
                <?php else: ?>
                    Choose a new password to continue to the clinic portal.
                <?php endif; ?>
            </p>
            <form id="changePasswordForm"<?= $resetExpired ? ' hidden' : '' ?>>
                <div class="input-group">
                    <label for="newPassword">New password</label>
                    <input id="newPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                </div>
                <div class="input-group">
                    <label for="confirmPassword">Confirm new password</label>
                    <input id="confirmPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                </div>
                <button type="submit">Update password</button>
            </form>
            <button type="button" id="signOutButton">Sign out</button>
        </section>
    </main>
    <script>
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
                return;
            }
            if (newPassword !== confirmPassword) {
                changePasswordStatus.textContent = 'Passwords do not match.';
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
                    return;
                }

                sessionStorage.removeItem('passwordChangeRequired');
                sessionStorage.removeItem('passwordChangeExpired');
                window.location.replace(dashboardUrl);
            } catch (error) {
                changePasswordStatus.textContent = 'Unable to reach the password service. Try again.';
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
