<?php
require 'config.php'; // sets session cookie options
session_start();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];

if (!isset($data['username']) || !is_string($data['username'])
    || !isset($data['password']) || !is_string($data['password']) || $data['password'] === '') {
    echo json_encode(['success' => false, 'message' => 'Missing credentials']);
    exit;
}

$username = trim($data['username']);
$password = $data['password'];
if ($username === '') {
    echo json_encode(['success' => false, 'message' => 'Missing credentials']);
    exit;
}

$stmt = $pdo->prepare(
    "SELECT id, username, password, role, student_id, must_change_password,
            CASE
                WHEN password_reset_expires_at IS NOT NULL AND password_reset_expires_at > NOW()
                THEN 1 ELSE 0
            END AS reset_valid
     FROM users
     WHERE username = ? OR (role = 'student' AND student_id = ?)"
);
$stmt->execute([$username, $username]);
$candidates = $stmt->fetchAll();
$matchingUsers = [];
foreach ($candidates as $candidate) {
    if (password_verify($password, $candidate['password'])) {
        $matchingUsers[] = $candidate;
    }
}
$user = count($matchingUsers) === 1 ? $matchingUsers[0] : null;

if ($user) {
    if ((int) $user['must_change_password'] === 1 && (int) $user['reset_valid'] !== 1) {
        echo json_encode([
            'success' => false,
            'reset_expired' => true,
            'message' => 'This temporary password has expired. Visit the clinic to request another reset.'
        ]);
        exit;
    }

    session_regenerate_id(true);
    $_SESSION['user_id']    = $user['id'];
    $_SESSION['role']       = $user['role'];
    $_SESSION['student_id'] = $user['student_id'];
    $_SESSION['must_change_password'] = (int) $user['must_change_password'] === 1;
    echo json_encode([
        'success'    => true,
        'username'   => $user['username'],
        'role'       => $user['role'],
        'student_id' => $user['student_id'],
        'must_change_password' => (int) $user['must_change_password'] === 1
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid credentials']);
}
?>
