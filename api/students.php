<?php
require 'config.php'; // sets session cookie options
session_start();
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/student_options.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query(
        "SELECT s.*, sp.contact_number, sp.email_address, sp.allergies, sp.medications, sp.medical_conditions
         FROM students s
         LEFT JOIN student_profiles sp ON s.student_id = sp.student_id"
    );
    echo json_encode($stmt->fetchAll());

} elseif ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $firstName = isset($data['firstName']) && is_string($data['firstName']) ? trim($data['firstName']) : '';
    $lastName = isset($data['lastName']) && is_string($data['lastName']) ? trim($data['lastName']) : '';
    $studentId = isset($data['idNumber']) && is_string($data['idNumber']) ? trim($data['idNumber']) : '';
    $course = isset($data['course']) && is_string($data['course']) ? $data['course'] : '';
    $yearLevel = isset($data['yearLevel']) && is_string($data['yearLevel']) ? $data['yearLevel'] : '';
    $section = isset($data['section']) && is_string($data['section']) ? $data['section'] : '';
    $shift = isset($data['shift']) && is_string($data['shift']) ? $data['shift'] : '';

    if ($firstName === '' || $lastName === '' || $studentId === '' || $course === ''
        || $yearLevel === '' || $section === '' || $shift === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Complete all student details']);
        exit;
    }
    if (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($studentId) > 50
        || !in_array($course, allowedStudentPrograms(), true)
        || !in_array($yearLevel, allowedStudentYearLevels(), true)
        || !in_array($section, allowedStudentSections(), true)
        || !in_array($shift, allowedStudentShifts(), true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter valid student details']);
        exit;
    }

    $name = $firstName . ' ' . $lastName;
    $storedSection = $yearLevel . $section;
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO students (name, first_name, last_name, student_id, course, year_level, section, `shift`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name, $firstName, $lastName, $studentId, $course, (int) $yearLevel, $storedSection, $shift
        ]);
        echo json_encode(['success' => true]);
    } catch (PDOException $error) {
        error_log('Student record creation failed: ' . $error->getMessage());
        if ($error->getCode() === '23000') {
            http_response_code(409);
            echo json_encode(['error' => 'A student with that ID already exists']);
        } else {
            http_response_code(500);
            echo json_encode(['error' => 'Unable to save the student record']);
        }
    }

} elseif ($method === 'PUT') {
    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $firstName = isset($data['firstName']) && is_string($data['firstName']) ? trim($data['firstName']) : '';
    $lastName = isset($data['lastName']) && is_string($data['lastName']) ? trim($data['lastName']) : '';
    $studentId = isset($data['idNumber']) && is_string($data['idNumber']) ? trim($data['idNumber']) : '';
    $course = isset($data['course']) && is_string($data['course']) ? $data['course'] : '';
    $yearLevel = isset($data['yearLevel']) && is_string($data['yearLevel']) ? $data['yearLevel'] : '';
    $section = isset($data['section']) && is_string($data['section']) ? $data['section'] : '';
    $shift = isset($data['shift']) && is_string($data['shift']) ? $data['shift'] : '';
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);

    if (!$id || $firstName === '' || $lastName === '' || $studentId === '' || $course === ''
        || $yearLevel === '' || $section === '' || $shift === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Complete all student details']);
        exit;
    }
    if (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($studentId) > 50
        || !in_array($course, allowedStudentPrograms(), true)
        || !in_array($yearLevel, allowedStudentYearLevels(), true)
        || !in_array($section, allowedStudentSections(), true)
        || !in_array($shift, allowedStudentShifts(), true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter valid student details']);
        exit;
    }

    $name = $firstName . ' ' . $lastName;
    $storedSection = $yearLevel . $section;
    try {
        $stmt = $pdo->prepare(
            'UPDATE students
             SET name = ?, first_name = ?, last_name = ?, student_id = ?, course = ?, year_level = ?, section = ?, `shift` = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $name, $firstName, $lastName, $studentId, $course, (int) $yearLevel,
            $storedSection, $shift, $id
        ]);
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT id FROM students WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetch()) {
                http_response_code(404);
                echo json_encode(['error' => 'Student record not found']);
                exit;
            }
        }
        echo json_encode(['success' => true]);
    } catch (PDOException $error) {
        error_log('Student record update failed: ' . $error->getMessage());
        if ($error->getCode() === '23000') {
            http_response_code(409);
            echo json_encode(['error' => 'A student with that ID already exists']);
        } else {
            http_response_code(500);
            echo json_encode(['error' => 'Unable to update the student record']);
        }
    }

} elseif ($method === 'DELETE') {
    // FIX: was using WHERE id = ? but client sends student_id string — now handles both
    $id = $_GET['id'] ?? null;
    if (!$id) {
        http_response_code(400);
        echo json_encode(['error' => 'ID required']);
        exit;
    }
    // Try numeric row id first, fall back to student_id string
    if (ctype_digit((string)$id)) {
        $stmt = $pdo->prepare("DELETE FROM students WHERE id = ?");
    } else {
        $stmt = $pdo->prepare("DELETE FROM students WHERE student_id = ?");
    }
    $stmt->execute([$id]);
    echo json_encode(['success' => true]);
}
?>
