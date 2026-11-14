<?php
require 'config.php'; // sets session cookie options
require_once __DIR__ . '/query_messages_helper.php';
session_start();
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$role   = $_SESSION['role'];

switch ($method) {
    case 'GET':
        $student_id = $_GET['student_id'] ?? null;
        if ($role !== 'admin' && $student_id !== $_SESSION['student_id']) {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }
        if ($student_id) {
            $stmt = $pdo->prepare("SELECT * FROM queries WHERE student_id = ? ORDER BY submitted_at DESC");
            $stmt->execute([$student_id]);
        } else {
            if ($role !== 'admin') {
                http_response_code(403);
                echo json_encode(['error' => 'Unauthorized']);
                exit;
            }
            $stmt = $pdo->query("SELECT * FROM queries ORDER BY submitted_at DESC");
        }
        echo json_encode($stmt->fetchAll());
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        $data = is_array($data) ? $data : [];
        $requestedStudentId = isset($data['student_id']) && is_string($data['student_id'])
            ? trim($data['student_id'])
            : '';
        $type = isset($data['type']) && is_string($data['type'])
            ? trim($data['type'])
            : '';
        $message = isset($data['message']) && is_string($data['message'])
            ? trim($data['message'])
            : '';

        if (!$requestedStudentId || !$type || !$message) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing required fields']);
            exit;
        }

        if ($role !== 'admin' && $role !== 'student') {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }

        $student_id = $role === 'student' ? (string) ($_SESSION['student_id'] ?? '') : $requestedStudentId;
        if ($student_id === '' || ($role === 'student' && $requestedStudentId !== $student_id)) {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }

        $studentStmt = $pdo->prepare("SELECT name FROM students WHERE student_id = ?");
        $studentStmt->execute([$student_id]);
        $student = $studentStmt->fetch();
        if (!$student) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Student record not found']);
            exit;
        }

        $student_name = $student['name'];
        $sender_name = $role === 'admin' ? 'Clinic Staff' : $student_name;

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "INSERT INTO queries (student_id, student_name, type, message) VALUES (?, ?, ?, ?)"
            );
            $stmt->execute([$student_id, $student_name, $type, $message]);
            $queryId = $pdo->lastInsertId();

            $messageStmt = $pdo->prepare(
                "INSERT INTO query_messages (query_id, sender_role, sender_name, message, legacy_key)
                 VALUES (?, ?, ?, ?, 'question')"
            );
            $messageStmt->execute([$queryId, $role, $sender_name, $message]);
            $pdo->commit();
            echo json_encode(['success' => true, 'id' => $queryId]);
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Query submission failed: ' . $error->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to submit query']);
        }
        break;

    case 'PUT':
        if ($role !== 'admin') {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }

        $data     = json_decode(file_get_contents('php://input'), true);
        $data     = is_array($data) ? $data : [];
        $id       = $data['id']       ?? '';
        $status   = $data['status']   ?? '';
        $response = $data['response'] ?? '';

        $queryId = filter_var($id, FILTER_VALIDATE_INT);
        if (!$queryId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Query ID required']);
            exit;
        }

        if ($status === 'Resolved') {
            try {
                $pdo->beginTransaction();
                $queryStmt = $pdo->prepare("SELECT * FROM queries WHERE id = ? FOR UPDATE");
                $queryStmt->execute([$queryId]);
                $query = $queryStmt->fetch();
                if (!$query) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Query not found']);
                    exit;
                }
                addLegacyQueryMessages($pdo, $query);

                if (trim((string) $response) !== '') {
                    $messageStmt = $pdo->prepare(
                        "INSERT INTO query_messages (query_id, sender_role, sender_name, message)
                         VALUES (?, 'admin', 'Clinic Staff', ?)"
                    );
                    $messageStmt->execute([$queryId, trim((string) $response)]);
                }

                $stmt = $pdo->prepare(
                    "UPDATE queries SET status = ?, response = ?, resolved_at = NOW() WHERE id = ?"
                );
                $stmt->execute([$status, $response, $queryId]);
                $pdo->commit();
            } catch (PDOException $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Query resolution failed: ' . $error->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to resolve query']);
                exit;
            }
        } else {
            $stmt = $pdo->prepare("UPDATE queries SET response = ? WHERE id = ?");
            $stmt->execute([$response, $queryId]);
        }
        echo json_encode(['success' => true]);
        break;

    case 'DELETE':
        if ($role !== 'admin') {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }

        $id = $_GET['id'] ?? '';
        if (!$id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Query ID required']);
            exit;
        }

        $stmt = $pdo->prepare("DELETE FROM queries WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Invalid method']);
        break;
}
?>
