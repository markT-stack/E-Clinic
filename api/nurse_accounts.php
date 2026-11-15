<?php
require 'config.php';
session_start();
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');
header('Cache-Control: no-store');

requireRole(['admin']);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query(
        "SELECT id, username FROM users WHERE role = 'nurse' ORDER BY username"
    );
    echo json_encode($stmt->fetchAll());
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $username = isset($data['username']) && is_string($data['username']) ? trim($data['username']) : '';
    $password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';

    if ($username === '' || strlen($username) > 100
        || strlen($password) < 12 || strlen($password) > 72) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter a username and a password between 12 and 72 bytes']);
        exit;
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        http_response_code(500);
        echo json_encode(['error' => 'Unable to secure the password']);
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO users (username, password, role, student_id) VALUES (?, ?, 'nurse', NULL)"
        );
        $stmt->execute([$username, $passwordHash]);
        echo json_encode(['success' => true, 'id' => (int) $pdo->lastInsertId()]);
    } catch (PDOException $error) {
        if ($error->getCode() === '23000') {
            http_response_code(409);
            echo json_encode(['error' => 'That username is already in use']);
            exit;
        }
        error_log('Nurse account creation failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to create the nurse account']);
    }
    exit;
}

if ($method === 'DELETE') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid nurse account ID is required']);
        exit;
    }

    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'nurse'");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['error' => 'Nurse account not found']);
        exit;
    }
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(405);
header('Allow: GET, POST, DELETE');
echo json_encode(['error' => 'Method not allowed']);
