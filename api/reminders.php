<?php
require_once __DIR__ . '/../api/Exception.php';
require_once __DIR__ . '/../api/PHPMailer.php';
require_once __DIR__ . '/../api/SMTP.php';
require_once __DIR__ . '/../includes/notify.php';

define('REMINDER_TIMEZONE', 'Asia/Manila');

function reminderEnvInt($name, $default)
{
    $value = getenv($name);
    if ($value === false || $value === '' || !is_numeric($value)) {
        return $default;
    }
    $parsed = (int) $value;
    return $parsed >= 0 ? $parsed : $default;
}

function reminderBaseUrl()
{
    $base = getenv('APP_BASE_URL');
    if ($base === false || trim((string) $base) === '') {
        $base = 'http://localhost/CTU-DB%20E-Clinic';
    }
    return rtrim(trim((string) $base), '/');
}

function reminderFormatTime($time)
{
    $timestamp = strtotime('1970-01-01 ' . (string) $time);
    return $timestamp !== false ? date('g:i A', $timestamp) : (string) $time;
}

function reminderUpsert(PDO $pdo, $appointmentId, $studentId, $date, $time, $status, $attempts, $lastError, $sentAt)
{
    $stmt = $pdo->prepare(
        'INSERT INTO appointment_reminders
            (appointment_id, student_id, appt_date, appt_time, status, attempts, last_error, sent_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            student_id = VALUES(student_id),
            status = VALUES(status),
            attempts = attempts + 1,
            last_error = VALUES(last_error),
            sent_at = VALUES(sent_at)'
    );
    $stmt->execute([
        $appointmentId,
        $studentId,
        $date,
        $time,
        $status,
        $attempts,
        $lastError,
        $sentAt
    ]);
}

function reminderBuildBody($studentName, $date, $time, $serviceName, $relation)
{
    $clinicInfo = require __DIR__ . '/../api/clinic_info.php';
    $hours = trim((string) ($clinicInfo['hours'] ?? ''));
    $location = trim((string) ($clinicInfo['location'] ?? ''));

    $escapedName = htmlspecialchars($studentName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedDate = htmlspecialchars(date('F j, Y', strtotime($date)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedTime = htmlspecialchars(reminderFormatTime($time), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedService = htmlspecialchars($serviceName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedHours = htmlspecialchars($hours, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedLocation = htmlspecialchars($location, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $body = '<p>Hello ' . $escapedName . ',</p>'
        . '<p>This is a reminder that your clinic appointment is <strong>' . htmlspecialchars($relation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>.</p>'
        . '<p>Date: <strong>' . $escapedDate . '</strong><br>'
        . 'Time: <strong>' . $escapedTime . '</strong><br>'
        . 'Service: <strong>' . $escapedService . '</strong></p>';

    if ($escapedLocation !== '') {
        $body .= '<p>Location: ' . $escapedLocation . '</p>';
    }
    if ($escapedHours !== '') {
        $body .= '<p>Clinic hours: ' . $escapedHours . '</p>';
    }

    $dashboardUrl = reminderBaseUrl() . '/login.html';
    $escapedDashboardUrl = htmlspecialchars($dashboardUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body .= '<p>Please bring your student ID.</p>'
        . '<p>Open the <a href="' . $escapedDashboardUrl . '">CTU E-Clinic dashboard</a> if you need to cancel or ask questions.</p>'
        . '<p><small>This is an automated message from CTU E-Clinic.</small></p>';

    return $body;
}

function processAppointmentReminders(PDO $pdo, DateTimeImmutable $now, $dryRun)
{
    $batchLimit = reminderEnvInt('REMINDER_BATCH_LIMIT', 50);
    $maxAttempts = reminderEnvInt('REMINDER_MAX_ATTEMPTS', 3);
    $sendHour = reminderEnvInt('REMINDER_SEND_HOUR', 17);
    if ($sendHour > 23) {
        $sendHour = 17;
    }

    $tomorrow = $now->modify('+1 day')->format('Y-m-d');
    $today = $now->format('Y-m-d');
    $hour = (int) $now->format('G');
    $nowValue = $now->format('Y-m-d H:i:s');

    $sql = "SELECT a.id, a.student_id, a.name AS appointment_name, a.date, a.time, a.status,
                   s.name AS student_name, sp.email_address, cs.name AS service_name
            FROM appointments a
            LEFT JOIN students s ON s.student_id = a.student_id
            LEFT JOIN student_profiles sp ON sp.student_id = a.student_id
            LEFT JOIN clinic_services cs ON cs.id = a.service_id
            WHERE a.status = 'Approved'
              AND a.date IS NOT NULL
              AND a.time IS NOT NULL
              AND TIMESTAMP(a.date, a.time) > STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
              AND (
                    (a.date = ? AND ? >= ?)
                    OR a.date = ?
                  )
              AND NOT EXISTS (
                    SELECT 1 FROM appointment_reminders ar
                    WHERE ar.appointment_id = a.id
                      AND ar.appt_date = a.date
                      AND ar.appt_time = a.time
                      AND ar.status IN ('sent', 'skipped_no_email')
                  )
              AND NOT EXISTS (
                    SELECT 1 FROM appointment_reminders ar
                    WHERE ar.appointment_id = a.id
                      AND ar.appt_date = a.date
                      AND ar.appt_time = a.time
                      AND ar.status = 'failed'
                      AND ar.attempts >= ?
                  )
            ORDER BY TIMESTAMP(a.date, a.time) ASC
            LIMIT ?";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(1, $nowValue);
    $stmt->bindValue(2, $tomorrow);
    $stmt->bindValue(3, $hour, PDO::PARAM_INT);
    $stmt->bindValue(4, $sendHour, PDO::PARAM_INT);
    $stmt->bindValue(5, $today);
    $stmt->bindValue(6, $maxAttempts, PDO::PARAM_INT);
    $stmt->bindValue(7, $batchLimit, PDO::PARAM_INT);
    $stmt->execute();
    $appointments = $stmt->fetchAll();

    $summary = [
        'eligible' => count($appointments),
        'sent' => 0,
        'failed' => 0,
        'skipped' => 0,
        'dry_run' => $dryRun ? 1 : 0,
        'would_send' => []
    ];

    foreach ($appointments as $appointment) {
        $appointmentId = (int) $appointment['id'];
        $studentId = (string) $appointment['student_id'];
        $date = (string) $appointment['date'];
        $time = (string) $appointment['time'];

        if ($dryRun) {
            $email = trim((string) ($appointment['email_address'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $summary['skipped']++;
                continue;
            }
            $summary['would_send'][] = [
                'appointment_id' => $appointmentId,
                'date' => $date,
                'time' => $time
            ];
            continue;
        }

        try {
            $recheck = $pdo->prepare(
                "SELECT status, `date`, `time` FROM appointments WHERE id = ?"
            );
            $recheck->execute([$appointmentId]);
            $current = $recheck->fetch();
            if (!$current
                || $current['status'] !== 'Approved'
                || (string) $current['date'] !== $date
                || substr((string) $current['time'], 0, 5) !== substr($time, 0, 5)) {
                continue;
            }

            $email = trim((string) ($appointment['email_address'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                reminderUpsert($pdo, $appointmentId, $studentId, $date, $time,
                    'skipped_no_email', 1, 'no_email', null);
                $summary['skipped']++;
                continue;
            }

            $studentName = trim((string) ($appointment['student_name'] ?: $appointment['appointment_name']));
            if ($studentName === '') {
                $studentName = 'Student';
            }
            $serviceName = trim((string) ($appointment['service_name'] ?: 'Clinic service'));
            $relation = $date === $tomorrow ? 'tomorrow' : 'today';
            $subject = 'Reminder: Your clinic appointment ' . $relation . ' at ' . reminderFormatTime($time);
            $body = reminderBuildBody($studentName, $date, $time, $serviceName, $relation);

            $sent = sendNotification(
                $pdo,
                $studentId,
                $email,
                $subject,
                $body,
                'appointment_reminder'
            );

            if ($sent) {
                reminderUpsert($pdo, $appointmentId, $studentId, $date, $time,
                    'sent', 1, null, $nowValue);
                $summary['sent']++;
            } else {
                reminderUpsert($pdo, $appointmentId, $studentId, $date, $time,
                    'failed', 1, 'smtp_error', null);
                $summary['failed']++;
                error_log('Reminder SMTP failure for appointment_id=' . $appointmentId . ' student_id=' . $studentId);
            }
        } catch (Throwable $error) {
            $summary['failed']++;
            try {
                reminderUpsert($pdo, $appointmentId, $studentId, $date, $time,
                    'failed', 1, 'smtp_error', null);
            } catch (Throwable $upsertError) {
                error_log('Reminder failure row could not be updated for appointment_id=' . $appointmentId);
            }
            error_log('Reminder processing failure for appointment_id=' . $appointmentId . ' student_id=' . $studentId);
        }

        if (!$dryRun && $summary['sent'] + $summary['failed'] + $summary['skipped'] < $summary['eligible']) {
            usleep(300000);
        }
    }

    return $summary;
}
