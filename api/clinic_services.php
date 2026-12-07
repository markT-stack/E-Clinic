<?php
require 'config.php';
session_start();
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$role = requireRole(['admin', 'nurse', 'student']);
$method = $_SERVER['REQUEST_METHOD'];

function isValidServiceDate(?string $value): bool
{
    if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if ($method === 'GET') {
    if (isClinicStaffRole($role)) {
        $stmt = $pdo->query(
            "SELECT id, name, description, availability_type, available_from, available_until,
                    max_per_day, is_published
             FROM clinic_services
             ORDER BY is_published DESC, name ASC"
        );
    } else {
        $stmt = $pdo->query(
            "SELECT id, name, description, availability_type, available_from, available_until,
                    max_per_day, is_published
             FROM clinic_services
             WHERE is_published = 1
               AND (
                    availability_type = 'always'
                    OR (available_from <= CURDATE() AND available_until >= CURDATE())
               )
             ORDER BY name ASC"
        );
    }
    echo json_encode($stmt->fetchAll());
    exit;
}

if (!isClinicStaffRole($role)) {
    http_response_code(403);
    echo json_encode(['error' => 'Only clinic staff can manage services']);
    exit;
}

if ($method === 'DELETE') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid service ID is required']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM clinic_services WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['error' => 'Service not found']);
            exit;
        }
    } catch (PDOException $error) {
        error_log('Clinic service deletion failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to delete clinic service']);
        exit;
    }

    echo json_encode(['success' => true]);
    exit;
}

if (!in_array($method, ['POST', 'PUT'], true)) {
    http_response_code(405);
    header('Allow: GET, POST, PUT, DELETE');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];
$id = $method === 'PUT' ? filter_var($data['id'] ?? null, FILTER_VALIDATE_INT) : null;
$name = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
$description = isset($data['description']) && is_string($data['description'])
    ? trim($data['description'])
    : '';
$availabilityType = isset($data['availability_type']) && is_string($data['availability_type'])
    ? $data['availability_type']
    : '';
$availableFrom = isset($data['available_from']) && is_string($data['available_from'])
    ? $data['available_from']
    : '';
$availableUntil = isset($data['available_until']) && is_string($data['available_until'])
    ? $data['available_until']
    : '';
$published = array_key_exists('is_published', $data)
    ? filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
    : null;
$maxPerDayInput = $data['max_per_day'] ?? null;
$maxPerDay = null;

if ($maxPerDayInput !== null && $maxPerDayInput !== '') {
    $maxPerDay = filter_var($maxPerDayInput, FILTER_VALIDATE_INT);
    if ($maxPerDay === false || $maxPerDay < 1 || $maxPerDay > 1000) {
        http_response_code(400);
        echo json_encode(['error' => 'Daily capacity must be between 1 and 1000, or left blank for unlimited']);
        exit;
    }
}

if (($method === 'PUT' && (!$id || $id < 1))
    || $name === '' || strlen($name) > 150 || strlen($description) > 4000
    || !in_array($availabilityType, ['always', 'date_range'], true)
    || $published === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter valid service details']);
    exit;
}

if ($availabilityType === 'always') {
    $availableFrom = null;
    $availableUntil = null;
} elseif (!isValidServiceDate($availableFrom) || !isValidServiceDate($availableUntil)
    || $availableFrom > $availableUntil) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid service start and end date']);
    exit;
}

if ($method === 'POST') {
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO clinic_services
                (name, description, availability_type, available_from, available_until, max_per_day, is_published, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name, $description, $availabilityType, $availableFrom, $availableUntil,
            $maxPerDay, (int) $published, $_SESSION['user_id']
        ]);
        echo json_encode(['success' => true, 'id' => (int) $pdo->lastInsertId()]);
    } catch (PDOException $error) {
        error_log('Clinic service creation failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to create clinic service']);
    }
    exit;
}

try {
    $pdo->beginTransaction();
    $serviceLock = $pdo->prepare('SELECT id FROM clinic_services WHERE id = ? FOR UPDATE');
    $serviceLock->execute([$id]);
    if (!$serviceLock->fetch()) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['error' => 'Service not found']);
        exit;
    }

    if ($availabilityType === 'date_range') {
        $outOfRange = $pdo->prepare(
            "SELECT id FROM appointments
             WHERE service_id = ? AND status = 'Approved'
               AND (`date` < ? OR `date` > ?)
             LIMIT 1"
        );
        $outOfRange->execute([$id, $availableFrom, $availableUntil]);
        if ($outOfRange->fetch()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['error' => 'Reschedule existing appointments before shortening this service period']);
            exit;
        }
    }

    if ($maxPerDay !== null) {
        $overCapacity = $pdo->prepare(
            "SELECT `date` FROM appointments
             WHERE service_id = ? AND status = 'Approved'
             GROUP BY `date`
             HAVING COUNT(*) > ?
             LIMIT 1"
        );
        $overCapacity->execute([$id, $maxPerDay]);
        if ($overCapacity->fetch()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['error' => 'Reschedule existing appointments before lowering daily capacity']);
            exit;
        }
    }

    $stmt = $pdo->prepare(
        'UPDATE clinic_services
         SET name = ?, description = ?, availability_type = ?, available_from = ?,
             available_until = ?, max_per_day = ?, is_published = ?
         WHERE id = ?'
    );
    $stmt->execute([
        $name, $description, $availabilityType, $availableFrom, $availableUntil,
        $maxPerDay, (int) $published, $id
    ]);
    $pdo->commit();
} catch (PDOException $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Clinic service update failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to update clinic service']);
    exit;
}

echo json_encode(['success' => true]);
