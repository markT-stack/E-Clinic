<?php
require 'config.php'; // sets session cookie options
session_start();
require_once __DIR__ . '/auth_helpers.php';
require_once __DIR__ . '/student_options.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');

$role      = requireRole(['admin', 'nurse', 'student']);
$studentId = $_SESSION['student_id'] ?? null;
$method    = $_SERVER['REQUEST_METHOD'];

// Ensure student_profiles table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS student_profiles (
        student_id VARCHAR(50) PRIMARY KEY,
        contact_number VARCHAR(50),
        email_address VARCHAR(255),
        allergies TEXT,
        medications TEXT,
        medical_conditions TEXT,
        FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
    )");
} catch (PDOException $e) {
    // Table may already exist, continue
}

if ($method === 'GET') {
    try {
        if ($role === 'admin') {
            $params = [];
            $sql = "SELECT s.*, sp.contact_number, sp.email_address, sp.allergies, sp.medications, sp.medical_conditions
                    FROM students s
                    LEFT JOIN student_profiles sp ON s.student_id = sp.student_id";

            if (!empty($_GET['student_id'])) {
                $sql .= " WHERE s.student_id = ?";
                $params[] = $_GET['student_id'];
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
            exit;
        }

        if ($role === 'nurse') {
            $requestedStudentId = isset($_GET['student_id']) && is_string($_GET['student_id'])
                ? trim($_GET['student_id'])
                : '';
            if ($requestedStudentId === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Student ID is required']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT s.*, sp.contact_number, sp.email_address, sp.allergies, sp.medications, sp.medical_conditions
                 FROM students s
                 LEFT JOIN student_profiles sp ON s.student_id = sp.student_id
                 WHERE s.student_id = ?
                   AND EXISTS (SELECT 1 FROM appointments a WHERE a.student_id = s.student_id)"
            );
            $stmt->execute([$requestedStudentId]);
            $profile = $stmt->fetch();
            if (!$profile) {
                http_response_code(404);
                echo json_encode(['error' => 'Student profile not found']);
                exit;
            }
            echo json_encode($profile);
            exit;
        }

        if (!$studentId) {
            http_response_code(400);
            echo json_encode([
                'error'   => 'No student ID linked to this account',
                'message' => 'No student ID linked to this account. Contact admin.'
            ]);
            exit;
        }

        $stmt = $pdo->prepare(
            "SELECT s.*, sp.contact_number, sp.email_address, sp.allergies, sp.medications, sp.medical_conditions
             FROM students s
             LEFT JOIN student_profiles sp ON s.student_id = sp.student_id
             WHERE s.student_id = ?"
        );
        $stmt->execute([$studentId]);
        $profile = $stmt->fetch();

        if (!$profile) {
            http_response_code(404);
            echo json_encode([
                'error'   => 'Student profile not found',
                'message' => 'Student profile not found'
            ]);
            exit;
        }

        echo json_encode($profile);
        exit;

    } catch (PDOException $e) {
        error_log("student_profile GET error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Database error', 'message' => 'Database error']);
        exit;
    }
}

if ($method === 'PUT') {
    if ($role !== 'student') {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized', 'message' => 'Unauthorized']);
        exit;
    }

    if (!$studentId) {
        http_response_code(400);
        echo json_encode([
            'error'   => 'No student ID linked to this account',
            'message' => 'No student ID linked to this account. Contact admin.'
        ]);
        exit;
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON data', 'message' => 'Invalid JSON data']);
        exit;
    }

    $firstName = isset($data['firstName']) && is_string($data['firstName']) ? trim($data['firstName']) : '';
    $lastName = isset($data['lastName']) && is_string($data['lastName']) ? trim($data['lastName']) : '';
    $program = isset($data['program']) && is_string($data['program']) ? $data['program'] : '';
    $yearLevel = isset($data['yearLevel']) && is_string($data['yearLevel']) ? $data['yearLevel'] : '';
    $section = isset($data['section']) && is_string($data['section']) ? $data['section'] : '';
    $shift = isset($data['shift']) && is_string($data['shift']) ? $data['shift'] : '';
    $contactNumber = isset($data['contactNumber']) && is_string($data['contactNumber'])
        ? trim($data['contactNumber'])
        : '';
    $emailAddress = isset($data['emailAddress']) && is_string($data['emailAddress'])
        ? trim($data['emailAddress'])
        : '';
    $allergies = isset($data['allergies']) && is_string($data['allergies'])
        ? trim($data['allergies'])
        : '';
    $medications = isset($data['medications']) && is_string($data['medications'])
        ? trim($data['medications'])
        : '';
    $medicalConditions = isset($data['medicalConditions']) && is_string($data['medicalConditions'])
        ? trim($data['medicalConditions'])
        : '';

    if ($firstName === '' || $lastName === '' || $program === '' || $yearLevel === ''
        || $section === '' || $shift === '' || $contactNumber === '' || $emailAddress === '') {
        http_response_code(400);
        echo json_encode([
            'error'   => 'Missing required profile fields',
            'message' => 'Please complete all required personal, program, and contact fields'
        ]);
        exit;
    }
    if (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($contactNumber) > 50
        || strlen($emailAddress) > 255) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid profile fields', 'message' => 'One or more fields exceed the allowed length']);
        exit;
    }
    if (!in_array($program, allowedStudentPrograms(), true)
        || !in_array($yearLevel, allowedStudentYearLevels(), true)
        || !in_array($section, allowedStudentSections(), true)
        || !in_array($shift, allowedStudentShifts(), true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid academic details', 'message' => 'Choose valid program and class options']);
        exit;
    }
    if (!filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid email address', 'message' => 'Enter a valid email address']);
        exit;
    }

    $fullName = $firstName . ' ' . $lastName;
    $storedSection = $yearLevel . $section;

    try {
        $pdo->beginTransaction();

        $pdo->prepare(
            'UPDATE students
             SET name = ?, first_name = ?, last_name = ?, course = ?, year_level = ?, section = ?, `shift` = ?
             WHERE student_id = ?'
        )->execute([
            $fullName, $firstName, $lastName, $program, (int) $yearLevel, $storedSection, $shift, $studentId
        ]);

        $stmt = $pdo->prepare('SELECT student_id FROM student_profiles WHERE student_id = ?');
        $stmt->execute([$studentId]);

        if ($stmt->fetch()) {
            $pdo->prepare(
                'UPDATE student_profiles SET contact_number = ?, email_address = ?, allergies = ?, medications = ?, medical_conditions = ? WHERE student_id = ?'
            )->execute([$contactNumber, $emailAddress, $allergies, $medications, $medicalConditions, $studentId]);
        } else {
            $pdo->prepare(
                'INSERT INTO student_profiles (student_id, contact_number, email_address, allergies, medications, medical_conditions) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$studentId, $contactNumber, $emailAddress, $allergies, $medications, $medicalConditions]);
        }

        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Profile saved successfully']);

    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("student_profile PUT error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Database error', 'message' => 'Failed to save profile']);
    }

    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
?>
