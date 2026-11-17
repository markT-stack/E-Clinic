<?php
require 'config.php';
require_once __DIR__ . '/query_messages_helper.php';
require_once __DIR__ . '/../includes/notify.php';
session_start();
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$role = requireRole(['admin', 'nurse', 'student']);

function fetchAuthorizedQuery(PDO $pdo, int $queryId, string $role, $sessionStudentId): array
{
    $stmt = $pdo->prepare("SELECT * FROM queries WHERE id = ?");
    $stmt->execute([$queryId]);
    $query = $stmt->fetch();
    if (!$query) {
        http_response_code(404);
        echo json_encode(['error' => 'Query not found']);
        exit;
    }

    if (!isClinicStaffRole($role) && (string) $query['student_id'] !== (string) $sessionStudentId) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    return $query;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $queryId = filter_var($_GET['query_id'] ?? null, FILTER_VALIDATE_INT);
    $afterId = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT);
    if ($queryId === false || $queryId === null || $queryId < 1 || $afterId === false || $afterId < 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid query_id and after_id are required']);
        exit;
    }

    $query = fetchAuthorizedQuery($pdo, $queryId, $role, $_SESSION['student_id'] ?? null);
    addLegacyQueryMessages($pdo, $query);

    $stmt = $pdo->prepare(
        "SELECT id, sender_role, sender_name, message, created_at
         FROM query_messages
         WHERE query_id = ? AND id > ?
         ORDER BY id ASC"
    );
    $stmt->execute([$queryId, $afterId]);
    echo json_encode(['messages' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    $queryId = filter_var($data['query_id'] ?? null, FILTER_VALIDATE_INT);
    $message = isset($data['message']) && is_string($data['message'])
        ? trim($data['message'])
        : '';
    $messageLength = function_exists('mb_strlen')
        ? mb_strlen($message, 'UTF-8')
        : preg_match_all('/./us', $message);

    if ($queryId === false || $queryId === null || $queryId < 1 || $message === ''
        || preg_match('//u', $message) !== 1 || $messageLength === false || $messageLength > 4000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A query ID and a message of up to 4,000 characters are required']);
        exit;
    }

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
        if (!isClinicStaffRole($role) && (string) $query['student_id'] !== (string) ($_SESSION['student_id'] ?? '')) {
            $pdo->rollBack();
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }

        addLegacyQueryMessages($pdo, $query);
        $senderName = isClinicStaffRole($role) ? 'Clinic Staff' : $query['student_name'];
        $insert = $pdo->prepare(
            "INSERT INTO query_messages (query_id, sender_role, sender_name, message)
             VALUES (?, ?, ?, ?)"
        );
        $insert->execute([$queryId, $role, $senderName, $message]);
        $messageId = $pdo->lastInsertId();

        if (isClinicStaffRole($role)) {
            $update = $pdo->prepare("UPDATE queries SET response = ? WHERE id = ?");
            $update->execute([$message, $queryId]);
        } else {
            $update = $pdo->prepare(
                "UPDATE queries SET status = 'Pending', resolved_at = NULL WHERE id = ?"
            );
            $update->execute([$queryId]);
        }

        $pdo->commit();
        $notificationSent = false;
        if (isClinicStaffRole($role)) {
            $studentEmail = '';
            try {
                $emailStmt = $pdo->prepare(
                    'SELECT email_address FROM student_profiles WHERE student_id = ?'
                );
                $emailStmt->execute([$query['student_id']]);
                $studentEmail = (string) ($emailStmt->fetchColumn() ?: '');
            } catch (PDOException $error) {
                error_log('Query reply notification contact lookup failed: ' . $error->getMessage());
            }
            $notificationSent = sendNotification(
                $pdo,
                (string) $query['student_id'],
                $studentEmail,
                'New Reply from Clinic',
                '<p>A clinic staff member replied to your query.</p>'
                    . '<p>Sign in to the CTU E-Clinic dashboard to read the reply.</p>',
                'query_reply'
            );
        }
        echo json_encode([
            'success' => true,
            'id' => $messageId,
            'notification_sent' => $notificationSent
        ]);
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Chat message send failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to send message']);
    }
    exit;
}

http_response_code(405);
header('Allow: GET, POST');
echo json_encode(['error' => 'Method not allowed']);
?>
