<?php
require 'config.php';
require_once __DIR__ . '/../includes/notify.php';
session_start();
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$role = requireRole(['admin', 'nurse', 'student']);
$studentId = (string) ($_SESSION['student_id'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

function isValidAppointmentDate(?string $value): bool
{
    if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function isValidAppointmentTime(?string $value): bool
{
    if ($value === null || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
        return false;
    }

    return true;
}

if ($method === 'GET') {
    if (isClinicStaffRole($role)) {
        $stmt = $pdo->query(
            "SELECT a.*, cs.name AS service_name,
                    CASE ar.status
                        WHEN 'skipped_no_email' THEN 'no_email'
                        ELSE ar.status
                    END AS reminder_status
             FROM appointments a
             LEFT JOIN clinic_services cs ON cs.id = a.service_id
             LEFT JOIN appointment_reminders ar
                ON ar.appointment_id = a.id
                AND ar.appt_date = a.`date`
                AND ar.appt_time = a.`time`
             ORDER BY a.date IS NULL DESC, a.date DESC, a.time DESC"
        );
    } else {
        $stmt = $pdo->prepare(
            "SELECT a.*, cs.name AS service_name
             FROM appointments a
             LEFT JOIN clinic_services cs ON cs.id = a.service_id
             WHERE a.student_id = ?
             ORDER BY a.created_at DESC"
        );
        $stmt->execute([$studentId]);
    }
    echo json_encode($stmt->fetchAll());
    exit;
}

if ($method === 'POST') {
    if ($role !== 'student' || $studentId === '') {
        http_response_code(403);
        echo json_encode(['error' => 'Only signed-in students can request appointments']);
        exit;
    }

    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $rawServiceId = $data['service_id'] ?? null;
    $serviceId = $rawServiceId === null || $rawServiceId === ''
        ? null
        : filter_var($rawServiceId, FILTER_VALIDATE_INT);
    $needsGuidance = filter_var($data['needs_guidance'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $concern = isset($data['concern']) && is_string($data['concern']) ? trim($data['concern']) : '';

    if ($serviceId === false || ($serviceId !== null && $serviceId < 1)
        || ($serviceId === null && !$needsGuidance) || ($serviceId !== null && $needsGuidance)
        || strlen($concern) > 4000) {
        http_response_code(400);
        echo json_encode(['error' => 'Choose an available service and enter valid notes']);
        exit;
    }

    if ($serviceId !== null) {
        $serviceStmt = $pdo->prepare(
            "SELECT id
             FROM clinic_services
             WHERE id = ? AND is_published = 1
               AND (
                    availability_type = 'always'
                    OR (available_from <= CURDATE() AND available_until >= CURDATE())
               )"
        );
        $serviceStmt->execute([$serviceId]);
        if (!$serviceStmt->fetch()) {
            http_response_code(400);
            echo json_encode(['error' => 'That service is not currently available']);
            exit;
        }
    }

    $studentStmt = $pdo->prepare('SELECT name FROM students WHERE student_id = ?');
    $studentStmt->execute([$studentId]);
    $studentName = $studentStmt->fetchColumn();
    if ($studentName === false) {
        http_response_code(403);
        echo json_encode(['error' => 'Student record not found']);
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO appointments (student_id, name, service_id, concern, status)
             VALUES (?, ?, ?, ?, 'Pending')"
        );
        $stmt->execute([$studentId, $studentName, $serviceId, $concern]);
        echo json_encode(['success' => true, 'id' => (int) $pdo->lastInsertId()]);
    } catch (PDOException $error) {
        error_log('Appointment request error: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to save appointment request']);
    }
    exit;
}

if ($method === 'PUT') {
    if (!isClinicStaffRole($role)) {
        http_response_code(403);
        echo json_encode(['error' => 'Only clinic staff can schedule appointment requests']);
        exit;
    }

    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
    $status = isset($data['status']) && is_string($data['status']) ? $data['status'] : '';
    $adminNotes = isset($data['admin_notes']) && is_string($data['admin_notes'])
        ? trim($data['admin_notes'])
        : '';

    if ($id === false || $id === null || $id < 1 || !in_array($status, ['Approved', 'Rejected'], true)
        || strlen($adminNotes) > 2000) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid appointment ID and decision are required']);
        exit;
    }

    $appointmentStmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ?');
    $appointmentStmt->execute([$id]);
    $appointment = $appointmentStmt->fetch();
    if (!$appointment) {
        http_response_code(404);
        echo json_encode(['error' => 'Appointment request not found']);
        exit;
    }

    $date = isset($data['date']) && is_string($data['date']) ? $data['date'] : $appointment['date'];
    $time = isset($data['time']) && is_string($data['time']) ? $data['time'] : $appointment['time'];
    $serviceId = isset($data['service_id'])
        ? filter_var($data['service_id'], FILTER_VALIDATE_INT)
        : ($appointment['service_id'] === null ? null : (int) $appointment['service_id']);
    $concern = isset($data['concern']) && is_string($data['concern'])
        ? trim($data['concern'])
        : (string) ($appointment['concern'] ?? '');

    if (strlen($concern) > 4000) {
        http_response_code(400);
        echo json_encode(['error' => 'Appointment notes are too long']);
        exit;
    }
    if ($serviceId === false || ($serviceId !== null && $serviceId < 1)) {
        http_response_code(400);
        echo json_encode(['error' => 'Choose a valid service']);
        exit;
    }

    if ($status === 'Approved') {
        if (!isValidAppointmentDate($date) || $date < date('Y-m-d')
            || !isValidAppointmentTime($time)) {
            http_response_code(400);
            echo json_encode(['error' => 'Choose a valid appointment date and time']);
            exit;
        }
        if ($serviceId === null) {
            http_response_code(400);
            echo json_encode(['error' => 'Choose the service before scheduling this appointment']);
            exit;
        }

        try {
            $pdo->beginTransaction();
            $service = null;
            if ($serviceId !== null) {
                $serviceStmt = $pdo->prepare(
                    'SELECT id, availability_type, available_from, available_until, max_per_day
                     FROM clinic_services WHERE id = ? FOR UPDATE'
                );
                $serviceStmt->execute([$serviceId]);
                $service = $serviceStmt->fetch();
                if (!$service) {
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode(['error' => 'Selected service no longer exists']);
                    exit;
                }

                if ($service['availability_type'] === 'date_range'
                    && ($date < $service['available_from'] || $date > $service['available_until'])) {
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode(['error' => 'Appointment date must be within the service availability period']);
                    exit;
                }

                if ($service['max_per_day'] !== null) {
                    $capacityStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM appointments
                         WHERE service_id = ? AND `date` = ? AND status = 'Approved' AND id <> ?"
                    );
                    $capacityStmt->execute([$serviceId, $date, $id]);
                    if ((int) $capacityStmt->fetchColumn() >= (int) $service['max_per_day']) {
                        $pdo->rollBack();
                        http_response_code(409);
                        echo json_encode(['error' => 'The service has reached its daily appointment capacity']);
                        exit;
                    }
                }
            }

            $update = $pdo->prepare(
                'UPDATE appointments
                 SET service_id = ?, `date` = ?, `time` = ?, concern = ?, status = ?, admin_notes = ?
                 WHERE id = ?'
            );
            $update->execute([$serviceId, $date, $time, $concern, $status, $adminNotes, $id]);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Appointment scheduling error: ' . $error->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Unable to schedule appointment']);
            exit;
        }
    } else {
        $update = $pdo->prepare(
            'UPDATE appointments
             SET service_id = ?, concern = ?, status = ?, admin_notes = ?
             WHERE id = ?'
        );
        $update->execute([$serviceId, $concern, $status, $adminNotes, $id]);
    }

    $studentName = 'Student';
    $studentEmail = '';
    try {
        $studentStmt = $pdo->prepare(
            'SELECT s.name, sp.email_address
             FROM students s
             LEFT JOIN student_profiles sp ON sp.student_id = s.student_id
             WHERE s.student_id = ?'
        );
        $studentStmt->execute([$appointment['student_id']]);
        $student = $studentStmt->fetch();
        if ($student) {
            $studentName = (string) $student['name'];
            $studentEmail = (string) ($student['email_address'] ?? '');
        }
    } catch (PDOException $error) {
        error_log('Appointment notification contact lookup failed: ' . $error->getMessage());
    }

    $escapedName = htmlspecialchars($studentName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($status === 'Approved') {
        $escapedDate = htmlspecialchars(date('F j, Y', strtotime((string) $date)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedTime = htmlspecialchars(date('g:i A', strtotime((string) $time)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $subject = 'Appointment Confirmed';
        $body = '<p>Hello ' . $escapedName . ',</p>'
            . '<p>Your clinic appointment has been scheduled.</p>'
            . '<p>Date: <strong>' . $escapedDate . '</strong><br>'
            . 'Time: <strong>' . $escapedTime . '</strong></p>'
            . '<p>Sign in to the CTU E-Clinic dashboard for details.</p>';
        $notificationType = 'appointment_approved';
    } else {
        $rejectionReason = trim($adminNotes) !== '' ? $adminNotes : 'No reason was provided.';
        $escapedReason = nl2br(htmlspecialchars($rejectionReason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $subject = 'Appointment Update';
        $body = '<p>Hello ' . $escapedName . ',</p>'
            . '<p>Your appointment request was rejected.</p>'
            . '<p>Reason: ' . $escapedReason . '</p>'
            . '<p>Sign in to the CTU E-Clinic dashboard for details.</p>';
        $notificationType = 'appointment_rejected';
    }

    $notificationSent = sendNotification(
        $pdo,
        (string) $appointment['student_id'],
        $studentEmail,
        $subject,
        $body,
        $notificationType
    );
    echo json_encode(['success' => true, 'notification_sent' => $notificationSent]);
    exit;
}

if ($method === 'DELETE') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid appointment ID is required']);
        exit;
    }

    $stmt = $pdo->prepare('SELECT student_id, status FROM appointments WHERE id = ?');
    $stmt->execute([$id]);
    $appointment = $stmt->fetch();
    if (!$appointment) {
        http_response_code(404);
        echo json_encode(['error' => 'Appointment request not found']);
        exit;
    }

    if (!isClinicStaffRole($role)
        && ((string) $appointment['student_id'] !== $studentId || $appointment['status'] !== 'Pending')) {
        http_response_code(403);
        echo json_encode(['error' => 'Students can only withdraw their own pending requests']);
        exit;
    }

    $delete = $pdo->prepare('DELETE FROM appointments WHERE id = ?');
    $delete->execute([$id]);
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(405);
header('Allow: GET, POST, PUT, DELETE');
echo json_encode(['error' => 'Method not allowed']);
