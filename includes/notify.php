<?php
require_once __DIR__ . '/../api/Exception.php';
require_once __DIR__ . '/../api/PHPMailer.php';
require_once __DIR__ . '/../api/SMTP.php';

function createClinicMailer(): \PHPMailer\PHPMailer\PHPMailer
{
    // Load local SMTP credentials and configure the shared PHPMailer client.
    $configPath = __DIR__ . '/../config/mail.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('Mail configuration is missing.');
    }

    $config = require $configPath;
    if (!is_array($config)) {
        throw new RuntimeException('Mail configuration must return an array.');
    }
    if (($config['username'] ?? '') === 'your-address@gmail.com'
        || ($config['password'] ?? '') === 'your-google-app-password'
        || !filter_var($config['from_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Replace the SMTP placeholders in config/mail.php before sending email.');
    }

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = (string) ($config['host'] ?? '');
    $mailer->SMTPAuth = true;
    $mailer->Username = (string) ($config['username'] ?? '');
    $mailer->Password = (string) ($config['password'] ?? '');
    $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = (int) ($config['port'] ?? 587);
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom(
        (string) ($config['from_email'] ?? ''),
        (string) ($config['from_name'] ?? 'CTU E-Clinic')
    );

    return $mailer;
}

function sendNotification(
    PDO $pdo,
    string $studentId,
    string $to,
    string $subject,
    string $body,
    string $type
): bool {
    $status = 'failed';

    // Keep mail failures separate from the appointment, query, or password action.
    try {
        $mailer = createClinicMailer();
        $mailer->addAddress($to);
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->AltBody = trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $mailer->send();
        $status = 'sent';
    } catch (Throwable $error) {
        error_log('Email notification failed for type ' . $type . ' and student ' . $studentId . '.');
    }

    // Persist the attempt even when SMTP delivery fails.
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (student_id, `type`, status) VALUES (?, ?, ?)'
        );
        $stmt->execute([$studentId, $type, $status]);
    } catch (Throwable $error) {
        error_log('Email notification attempt could not be logged.');
    }

    return $status === 'sent';
}
?>
