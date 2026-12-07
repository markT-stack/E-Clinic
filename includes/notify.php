<?php
require_once __DIR__ . '/../api/Exception.php';
require_once __DIR__ . '/../api/PHPMailer.php';
require_once __DIR__ . '/../api/SMTP.php';

function createClinicMailer(): \PHPMailer\PHPMailer\PHPMailer
{
    $config = [];
    $configPath = __DIR__ . '/../config/mail.php';
    if (is_file($configPath)) {
        $fileConfig = require $configPath;
        if (is_array($fileConfig)) {
            $config = $fileConfig;
        }
    }

    $host = getenv('SMTP_HOST') ?: ($config['host'] ?? '');
    $username = getenv('SMTP_USERNAME') ?: ($config['username'] ?? '');
    $password = getenv('SMTP_PASSWORD') ?: ($config['password'] ?? '');
    $port = (int) (getenv('SMTP_PORT') ?: ($config['port'] ?? 587));
    $fromEmail = getenv('SMTP_FROM_EMAIL') ?: ($config['from_email'] ?? '');
    $fromName = getenv('SMTP_FROM_NAME') ?: ($config['from_name'] ?? 'CTU E-Clinic');

    if ($username === '' || $password === ''
        || $username === 'your-address@gmail.com'
        || $password === 'your-google-app-password'
        || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('SMTP credentials are missing or incomplete.');
    }

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = $host !== '' ? $host : 'smtp.gmail.com';
    $mailer->SMTPAuth = true;
    $mailer->Username = $username;
    $mailer->Password = $password;
    $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = $port > 0 ? $port : 587;
    $mailer->CharSet = 'UTF-8';
    // Fail fast: a blocked SMTP port must not hold the request (and Apache worker) for minutes.
    $mailer->Timeout = 8;
    $mailer->SMTPKeepAlive = false;
    $mailer->setFrom($fromEmail, $fromName);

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
