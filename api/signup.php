<?php
require 'config.php';
require_once __DIR__ . '/student_options.php';
session_start();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];

$username = isset($data['username']) && is_string($data['username']) ? trim($data['username']) : '';
$studentId = isset($data['studentId']) && is_string($data['studentId']) ? trim($data['studentId']) : '';
$firstName = isset($data['firstName']) && is_string($data['firstName']) ? trim($data['firstName']) : '';
$lastName = isset($data['lastName']) && is_string($data['lastName']) ? trim($data['lastName']) : '';
$program = isset($data['program']) && is_string($data['program']) ? $data['program'] : '';
$yearLevel = isset($data['yearLevel']) && is_string($data['yearLevel']) ? $data['yearLevel'] : '';
$section = isset($data['section']) && is_string($data['section']) ? $data['section'] : '';
$shift = isset($data['shift']) && is_string($data['shift']) ? $data['shift'] : '';
$password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';
$confirmPassword = isset($data['confirmPassword']) && is_string($data['confirmPassword'])
    ? $data['confirmPassword']
    : '';

if ($username === '' || $studentId === '' || $firstName === '' || $lastName === ''
    || $program === '' || $yearLevel === '' || $section === '' || $shift === ''
    || $password === '' || $confirmPassword === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Please complete all required fields']);
    exit;
}

if (strlen($username) > 100 || strlen($studentId) > 50
    || strlen($firstName) > 100 || strlen($lastName) > 100) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'One or more fields exceed the allowed length']);
    exit;
}

if (!in_array($program, allowedStudentPrograms(), true)
    || !in_array($yearLevel, allowedStudentYearLevels(), true)
    || !in_array($section, allowedStudentSections(), true)
    || !in_array($shift, allowedStudentShifts(), true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Choose a valid program, year level, section, and shift']);
    exit;
}

if (strlen($password) < 8 || strlen($password) > 72) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Password must be 8 to 72 bytes long']);
    exit;
}
if ($password !== $confirmPassword) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
    exit;
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if ($passwordHash === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to secure the password']);
    exit;
}

$fullName = $firstName . ' ' . $lastName;
$storedSection = $yearLevel . $section;

try {
    $pdo->beginTransaction();

    $studentStmt = $pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
    $studentStmt->execute([$studentId]);
    if (!$studentStmt->fetch()) {
        $pdo->rollBack();
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Student ID not found. Contact the clinic if your ID has not been registered.'
        ]);
        exit;
    }

    $usernameStmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $usernameStmt->execute([$username]);
    if ($usernameStmt->fetch()) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Username is already taken']);
        exit;
    }

    $accountStmt = $pdo->prepare('SELECT id FROM users WHERE student_id = ? LIMIT 1');
    $accountStmt->execute([$studentId]);
    if ($accountStmt->fetch()) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'An account is already registered for this student ID']);
        exit;
    }

    $updateStudent = $pdo->prepare(
        'UPDATE students
         SET name = ?, first_name = ?, last_name = ?, course = ?, year_level = ?, section = ?, `shift` = ?
         WHERE student_id = ?'
    );
    $updateStudent->execute([
        $fullName, $firstName, $lastName, $program, (int) $yearLevel, $storedSection, $shift, $studentId
    ]);

    $insertUser = $pdo->prepare(
        "INSERT INTO users (username, password, role, student_id) VALUES (?, ?, 'student', ?)"
    );
    $insertUser->execute([$username, $passwordHash, $studentId]);

    $pdo->commit();
    echo json_encode(['success' => true]);
} catch (PDOException $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Student signup failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to create the account. Please try again.']);
}
?>
