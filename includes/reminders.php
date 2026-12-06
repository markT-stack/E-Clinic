<?php
require_once __DIR__ . '/notify.php';

const APPOINTMENT_REMINDER_TIMEZONE = 'Asia/Manila';
const APPOINTMENT_REMINDER_MYSQL_TIMEZONE = '+08:00';
const APPOINTMENT_REMINDER_LOCK_NAME = 'clinic_reminders';

function loadAppointmentReminderLocalConfig(): array
{
    $configPath = __DIR__ . '/../config/reminders.php';
    if (!is_file($configPath)) {
        return [];
    }

    $config = require $configPath;
    if (!is_array($config)) {
        throw new RuntimeException('Reminder configuration must return an array.');
    }

    return $config;
}

function getAppointmentReminderSetting(string $name, $default, array $localConfig)
{
    $environmentValue = getenv($name);
    if ($environmentValue !== false && $environmentValue !== '') {
        return $environmentValue;
    }

    return array_key_exists($name, $localConfig) ? $localConfig[$name] : $default;
}

function buildAppointmentReminderConfig(array $localConfig): array
{
    $integerSetting = function (string $name, int $default, int $minimum, int $maximum) use ($localConfig): int {
        $rawValue = getAppointmentReminderSetting($name, $default, $localConfig);
        $value = filter_var($rawValue, FILTER_VALIDATE_INT);
        if ($value === false || $value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException('Invalid ' . $name . ' configuration.');
        }

        return (int) $value;
    };

    $appBaseUrl = rtrim(
        trim((string) getAppointmentReminderSetting(
            'APP_BASE_URL',
            'http://localhost/CTU-E-Clinic-System',
            $localConfig
        )),
        '/'
    );
    $urlParts = parse_url($appBaseUrl);
    if ($urlParts === false
        || !isset($urlParts['scheme'], $urlParts['host'])
        || !in_array(strtolower($urlParts['scheme']), ['http', 'https'], true)
        || isset($urlParts['query'])
        || isset($urlParts['fragment'])) {
        throw new InvalidArgumentException('APP_BASE_URL must be an absolute HTTP or HTTPS URL without a query or fragment.');
    }

    return [
        'send_hour' => $integerSetting('REMINDER_SEND_HOUR', 17, 0, 23),
        'batch_limit' => $integerSetting('REMINDER_BATCH_LIMIT', 50, 1, 1000),
        'max_attempts' => $integerSetting('REMINDER_MAX_ATTEMPTS', 3, 1, 255),
        'cron_token' => (string) getAppointmentReminderSetting('REMINDER_CRON_TOKEN', '', $localConfig),
        'app_base_url' => $appBaseUrl,
    ];
}

function isAppointmentReminderEligible(
    ?string $date,
    ?string $time,
    DateTimeImmutable $now,
    int $sendHour
): bool {
    if ($date === null || $time === null) {
        return false;
    }

    $scheduled = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $date . ' ' . $time,
        $now->getTimezone()
    );
    $parseErrors = DateTimeImmutable::getLastErrors();
    if ($scheduled === false
        || ($parseErrors !== false
            && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))
        || $scheduled->format('Y-m-d H:i:s') !== $date . ' ' . $time
        || $scheduled <= $now) {
        return false;
    }

    $today = $now->format('Y-m-d');
    if ($date === $today) {
        return true;
    }

    return $date === $now->modify('+1 day')->format('Y-m-d')
        && (int) $now->format('G') >= $sendHour;
}

function getAppointmentReminderCandidates(
    PDO $pdo,
    DateTimeImmutable $now,
    array $config
): array {
    $dates = [$now->format('Y-m-d')];
    if ((int) $now->format('G') >= $config['send_hour']) {
        $dates[] = $now->modify('+1 day')->format('Y-m-d');
    }

    $datePlaceholders = implode(', ', array_fill(0, count($dates), '?'));
    $sql = "SELECT a.id AS appointment_id,
                   a.student_id,
                   a.`date` AS appt_date,
                   a.`time` AS appt_time,
                   COALESCE(s.name, a.name) AS student_name,
                   sp.email_address,
                   cs.name AS service_name
            FROM appointments a
            INNER JOIN students s ON s.student_id = a.student_id
            LEFT JOIN student_profiles sp ON sp.student_id = a.student_id
            LEFT JOIN clinic_services cs ON cs.id = a.service_id
            LEFT JOIN appointment_reminders ar
                ON ar.appointment_id = a.id
                AND ar.appt_date = a.`date`
                AND ar.appt_time = a.`time`
            WHERE a.status = 'Approved'
              AND a.`date` IS NOT NULL
              AND a.`time` IS NOT NULL
              AND a.`date` IN (" . $datePlaceholders . ")
              AND TIMESTAMP(a.`date`, a.`time`) > ?
              AND (
                    ar.id IS NULL
                    OR (ar.status = 'failed' AND ar.attempts < ?)
              )
            ORDER BY a.`date` ASC, a.`time` ASC, a.id ASC
            LIMIT ?";

    $statement = $pdo->prepare($sql);
    $parameter = 1;
    foreach ($dates as $date) {
        $statement->bindValue($parameter++, $date, PDO::PARAM_STR);
    }
    $statement->bindValue($parameter++, $now->format('Y-m-d H:i:s'), PDO::PARAM_STR);
    $statement->bindValue($parameter++, $config['max_attempts'], PDO::PARAM_INT);
    $statement->bindValue($parameter, $config['batch_limit'], PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function getAppointmentReminderClinicInfo(): array
{
    $clinicInfo = require __DIR__ . '/../api/clinic_info.php';
    if (!is_array($clinicInfo)) {
        throw new RuntimeException('Clinic information must return an array.');
    }

    return $clinicInfo;
}

function getAppointmentReminderInfoValue(array $clinicInfo, string $key): string
{
    $value = trim((string) ($clinicInfo[$key] ?? ''));
    if ($value === '' || stripos($value, 'TODO:') === 0) {
        return '';
    }

    return $value;
}

function buildAppointmentReminderEmail(
    array $appointment,
    DateTimeImmutable $scheduled,
    DateTimeImmutable $now,
    array $clinicInfo,
    string $appBaseUrl
): array {
    $studentName = trim((string) ($appointment['student_name'] ?? ''));
    if ($studentName === '') {
        $studentName = 'Student';
    }

    $serviceName = trim((string) ($appointment['service_name'] ?? ''));
    if ($serviceName === '') {
        $serviceName = 'clinic service';
    }

    $dayWord = $scheduled->format('Y-m-d') === $now->format('Y-m-d') ? 'today' : 'tomorrow';
    $dateText = $scheduled->format('F j, Y');
    $timeText = $scheduled->format('g:i A');
    $escape = function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    $clinicDetails = '';
    $hours = getAppointmentReminderInfoValue($clinicInfo, 'hours');
    $location = getAppointmentReminderInfoValue($clinicInfo, 'location');
    if ($hours !== '') {
        $clinicDetails .= 'Clinic hours: ' . $escape($hours) . '<br>';
    }
    if ($location !== '') {
        $clinicDetails .= 'Location: ' . $escape($location) . '<br>';
    }

    $dashboardUrl = $escape($appBaseUrl . '/login.html');
    $subject = 'Reminder: Your clinic appointment ' . $dayWord . ' at ' . $timeText;
    $body = '<p>Hello ' . $escape($studentName) . ',</p>'
        . '<p>This is a reminder of your clinic appointment ' . $dayWord . '.</p>'
        . '<p>Date: <strong>' . $escape($dateText) . '</strong><br>'
        . 'Time: <strong>' . $escape($timeText) . '</strong><br>'
        . 'Service: <strong>' . $escape($serviceName) . '</strong></p>';
    if ($clinicDetails !== '') {
        $body .= '<p>' . $clinicDetails . '</p>';
    }
    $body .= '<p>Please bring your student ID.</p>'
        . '<p>Open the <a href="' . $dashboardUrl . '">CTU E-Clinic dashboard</a> if you need to cancel or ask questions.</p>'
        . '<p>This is an automated message. Please do not reply.</p>';

    return [$subject, $body];
}

function processAppointmentReminder(
    PDO $pdo,
    array $appointment,
    array $config,
    array $clinicInfo
): string {
    $appointmentId = (int) $appointment['appointment_id'];
    $studentId = (string) $appointment['student_id'];
    $date = (string) $appointment['appt_date'];
    $time = (string) $appointment['appt_time'];
    $timezone = new DateTimeZone(APPOINTMENT_REMINDER_TIMEZONE);

    $pdo->beginTransaction();
    try {
        $appointmentStatement = $pdo->prepare(
            'SELECT status, `date`, `time` FROM appointments WHERE id = ? FOR UPDATE'
        );
        $appointmentStatement->execute([$appointmentId]);
        $currentAppointment = $appointmentStatement->fetch();
        if (!$currentAppointment
            || $currentAppointment['status'] !== 'Approved'
            || (string) $currentAppointment['date'] !== $date
            || (string) $currentAppointment['time'] !== $time) {
            $pdo->commit();
            return 'not_eligible';
        }

        $reminderStatement = $pdo->prepare(
            'SELECT status, attempts
             FROM appointment_reminders
             WHERE appointment_id = ? AND appt_date = ? AND appt_time = ?
             FOR UPDATE'
        );
        $reminderStatement->execute([$appointmentId, $date, $time]);
        $existingReminder = $reminderStatement->fetch();
        if ($existingReminder
            && ($existingReminder['status'] !== 'failed'
                || (int) $existingReminder['attempts'] >= $config['max_attempts'])) {
            $pdo->commit();
            return 'not_eligible';
        }

        $now = new DateTimeImmutable('now', $timezone);
        if (!isAppointmentReminderEligible($date, $time, $now, $config['send_hour'])) {
            $pdo->commit();
            return 'not_eligible';
        }

        $email = trim((string) ($appointment['email_address'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skipStatement = $pdo->prepare(
                "INSERT INTO appointment_reminders
                    (appointment_id, student_id, appt_date, appt_time, status, attempts, last_error)
                 VALUES (?, ?, ?, ?, 'skipped_no_email', 0, 'no_email')
                 ON DUPLICATE KEY UPDATE
                    student_id = VALUES(student_id),
                    status = 'skipped_no_email',
                    last_error = 'no_email',
                    sent_at = NULL"
            );
            $skipStatement->execute([$appointmentId, $studentId, $date, $time]);
            $pdo->commit();
            return 'skipped';
        }

        $attemptStatement = $pdo->prepare(
            "INSERT INTO appointment_reminders
                (appointment_id, student_id, appt_date, appt_time, status, attempts)
             VALUES (?, ?, ?, ?, 'failed', 1)
             ON DUPLICATE KEY UPDATE
                student_id = VALUES(student_id),
                status = 'failed',
                attempts = attempts + 1,
                last_error = NULL,
                sent_at = NULL"
        );
        $attemptStatement->execute([$appointmentId, $studentId, $date, $time]);

        $scheduled = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $date . ' ' . $time,
            $timezone
        );
        if ($scheduled === false) {
            throw new RuntimeException('Appointment schedule could not be parsed.');
        }

        list($subject, $body) = buildAppointmentReminderEmail(
            $appointment,
            $scheduled,
            $now,
            $clinicInfo,
            $config['app_base_url']
        );
        $sent = sendNotification(
            $pdo,
            $studentId,
            $email,
            $subject,
            $body,
            'appointment_reminder'
        );

        if ($sent) {
            $statusStatement = $pdo->prepare(
                "UPDATE appointment_reminders
                 SET status = 'sent', last_error = NULL, sent_at = ?
                 WHERE appointment_id = ? AND appt_date = ? AND appt_time = ?"
            );
            $statusStatement->execute([
                $now->format('Y-m-d H:i:s'),
                $appointmentId,
                $date,
                $time,
            ]);
        } else {
            $statusStatement = $pdo->prepare(
                "UPDATE appointment_reminders
                 SET status = 'failed', last_error = 'smtp_error', sent_at = NULL
                 WHERE appointment_id = ? AND appt_date = ? AND appt_time = ?"
            );
            $statusStatement->execute([$appointmentId, $date, $time]);
        }

        $pdo->commit();
        if (!$sent) {
            error_log(
                'Appointment reminder delivery failed for appointment_id='
                . $appointmentId . ' student_id=' . $studentId . '.'
            );
        }

        return $sent ? 'sent' : 'failed';
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function runAppointmentReminders(
    PDO $pdo,
    array $config,
    DateTimeImmutable $now,
    bool $dryRun = false
): array {
    $summary = [
        'eligible' => 0,
        'sent' => 0,
        'failed' => 0,
        'skipped' => 0,
        'dry_run' => $dryRun,
        'already_running' => false,
        'preview' => [],
    ];

    $lockStatement = $pdo->query(
        "SELECT GET_LOCK('" . APPOINTMENT_REMINDER_LOCK_NAME . "', 0)"
    );
    $lockResult = (string) $lockStatement->fetchColumn();
    if ($lockResult === '0') {
        $summary['already_running'] = true;
        return $summary;
    }
    if ($lockResult !== '1') {
        throw new RuntimeException('Unable to acquire the appointment reminder lock.');
    }

    try {
        $appointments = getAppointmentReminderCandidates($pdo, $now, $config);
        $summary['eligible'] = count($appointments);

        if ($dryRun) {
            foreach ($appointments as $appointment) {
                $email = trim((string) ($appointment['email_address'] ?? ''));
                $summary['preview'][] = [
                    'action' => filter_var($email, FILTER_VALIDATE_EMAIL) ? 'would_send' : 'would_skip_no_email',
                    'appointment_id' => (int) $appointment['appointment_id'],
                    'date' => (string) $appointment['appt_date'],
                    'time' => (string) $appointment['appt_time'],
                    'service' => (string) ($appointment['service_name'] ?? ''),
                ];
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $summary['skipped']++;
                }
            }

            return $summary;
        }

        $clinicInfo = getAppointmentReminderClinicInfo();
        foreach ($appointments as $appointment) {
            try {
                $result = processAppointmentReminder($pdo, $appointment, $config, $clinicInfo);
                if (isset($summary[$result])) {
                    $summary[$result]++;
                }
            } catch (Throwable $error) {
                $summary['failed']++;
                error_log(
                    'Appointment reminder processing error for appointment_id='
                    . (int) $appointment['appointment_id']
                    . ' student_id=' . (string) $appointment['student_id'] . '.'
                );
            }
        }

        return $summary;
    } finally {
        try {
            $releaseStatement = $pdo->query(
                "SELECT RELEASE_LOCK('" . APPOINTMENT_REMINDER_LOCK_NAME . "')"
            );
            if ((string) $releaseStatement->fetchColumn() !== '1') {
                error_log('Appointment reminder lock release did not succeed.');
            }
        } catch (Throwable $error) {
            error_log('Appointment reminder lock release failed.');
        }
    }
}
