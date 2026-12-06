<?php
require_once __DIR__ . '/../includes/reminders.php';

date_default_timezone_set(APPOINTMENT_REMINDER_TIMEZONE);

function parseAppointmentReminderArguments(array $arguments): array
{
    $dryRun = false;
    $nowValue = null;

    for ($index = 1; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--dry-run') {
            $dryRun = true;
        } elseif ($argument === '--now') {
            if (!isset($arguments[$index + 1]) || $nowValue !== null) {
                throw new InvalidArgumentException('Use --now="YYYY-MM-DD HH:MM".');
            }
            $nowValue = $arguments[++$index];
        } elseif (strpos($argument, '--now=') === 0) {
            if ($nowValue !== null) {
                throw new InvalidArgumentException('Use --now="YYYY-MM-DD HH:MM" once.');
            }
            $nowValue = substr($argument, 6);
        } else {
            throw new InvalidArgumentException('Unknown reminder command-line option.');
        }
    }

    if ($nowValue !== null && !$dryRun) {
        throw new InvalidArgumentException('--now can only be used with --dry-run.');
    }

    return [$dryRun, $nowValue];
}

function parseAppointmentReminderNow(?string $value): DateTimeImmutable
{
    $timezone = new DateTimeZone(APPOINTMENT_REMINDER_TIMEZONE);
    if ($value === null) {
        return new DateTimeImmutable('now', $timezone);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
        throw new InvalidArgumentException('Use --now="YYYY-MM-DD HH:MM".');
    }

    $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $timezone);
    $parseErrors = DateTimeImmutable::getLastErrors();
    if ($now === false
        || ($parseErrors !== false
            && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))
        || $now->format('Y-m-d H:i') !== $value) {
        throw new InvalidArgumentException('The --now value is not a valid local date and time.');
    }

    return $now;
}

function formatAppointmentReminderSummary(array $summary): string
{
    $line = sprintf(
        'eligible=%d sent=%d failed=%d skipped=%d dry-run=%d',
        $summary['eligible'],
        $summary['sent'],
        $summary['failed'],
        $summary['skipped'],
        $summary['dry_run'] ? 1 : 0
    );
    if ($summary['already_running']) {
        $line .= ' status=already_running';
    }

    return $line;
}

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
}

try {
    $localConfig = loadAppointmentReminderLocalConfig();
} catch (Throwable $error) {
    error_log('Appointment reminder configuration could not be loaded.');
    if ($isCli) {
        fwrite(STDERR, "error=configuration_unavailable\n");
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Reminder service unavailable']);
    }
    exit(1);
}

$configuredToken = (string) getAppointmentReminderSetting(
    'REMINDER_CRON_TOKEN',
    '',
    $localConfig
);
if (!$isCli) {
    $providedToken = isset($_SERVER['HTTP_X_CRON_TOKEN'])
        ? (string) $_SERVER['HTTP_X_CRON_TOKEN']
        : '';
    if ($configuredToken === ''
        || $providedToken === ''
        || !hash_equals($configuredToken, $providedToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }
}

try {
    $config = buildAppointmentReminderConfig($localConfig);
    if ($isCli) {
        list($dryRun, $nowValue) = parseAppointmentReminderArguments($_SERVER['argv'] ?? []);
        $now = parseAppointmentReminderNow($nowValue);
    } else {
        $dryRun = false;
        $now = parseAppointmentReminderNow(null);
    }

    require __DIR__ . '/config.php';
    $pdo->exec("SET time_zone = '" . APPOINTMENT_REMINDER_MYSQL_TIMEZONE . "'");

    $summary = runAppointmentReminders($pdo, $config, $now, $dryRun);
    if ($isCli) {
        foreach ($summary['preview'] as $preview) {
            $service = preg_replace('/[\r\n]+/', ' ', $preview['service']);
            fwrite(
                STDOUT,
                sprintf(
                    '%s appointment_id=%d date=%s time=%s service=%s' . PHP_EOL,
                    $preview['action'],
                    $preview['appointment_id'],
                    $preview['date'],
                    $preview['time'],
                    $service
                )
            );
        }
        fwrite(STDOUT, formatAppointmentReminderSummary($summary) . PHP_EOL);
        exit(0);
    }

    echo json_encode([
        'eligible' => $summary['eligible'],
        'sent' => $summary['sent'],
        'failed' => $summary['failed'],
        'skipped' => $summary['skipped'],
        'dry_run' => false,
        'already_running' => $summary['already_running'],
    ]);
} catch (InvalidArgumentException $error) {
    if ($isCli) {
        fwrite(STDERR, 'error=invalid_arguments ' . $error->getMessage() . PHP_EOL);
        exit(2);
    }

    error_log('Appointment reminder configuration is invalid.');
    http_response_code(500);
    echo json_encode(['error' => 'Reminder service unavailable']);
    exit(1);
} catch (Throwable $error) {
    error_log('Appointment reminder run failed (' . get_class($error) . ').');
    if ($isCli) {
        fwrite(STDERR, "error=run_failed\n");
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Reminder run failed']);
    }
    exit(1);
}
