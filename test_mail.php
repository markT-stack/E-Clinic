<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/notify.php';

$mailConfig = require __DIR__ . '/config/mail.php';
$recipient = $argv[1] ?? '';
if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php test_mail.php recipient@example.com\n");
    exit(2);
}

$mailer = null;
try {
    $mailer = createClinicMailer();
    $mailer->addAddress($recipient);
    $mailer->isHTML(true);
    $mailer->Subject = 'CTU E-Clinic SMTP test';
    $mailer->Body = '<p>Your CTU E-Clinic SMTP configuration is working.</p>';
    $mailer->AltBody = 'Your CTU E-Clinic SMTP configuration is working.';
    $mailer->send();
    echo "Test email sent.\n";
} catch (Throwable $error) {
    $detail = $mailer instanceof \PHPMailer\PHPMailer\PHPMailer && $mailer->ErrorInfo !== ''
        ? $mailer->ErrorInfo
        : $error->getMessage();
    foreach (['username', 'password', 'from_email'] as $key) {
        $secret = (string) ($mailConfig[$key] ?? '');
        if ($secret !== '') {
            $detail = str_replace($secret, '[redacted]', $detail);
        }
    }
    $detail = preg_replace('/[\r\n\t]+/', ' ', (string) $detail);
    fwrite(STDERR, 'Test email failed: ' . ($detail !== '' ? $detail : 'Unknown SMTP error') . "\n");
    fwrite(STDERR, "Check the SMTP host, app password, PHP OpenSSL extension, and network access.\n");
    exit(1);
}
?>
