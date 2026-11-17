<?php
require 'config.php';
require_once __DIR__ . '/../includes/notify.php';
session_start();

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$sessionRole = $_SESSION['role'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->prepare(
        "SELECT role, must_change_password,
                CASE
                    WHEN must_change_password = 1
                         AND (password_reset_expires_at IS NULL OR password_reset_expires_at <= NOW())
                    THEN 1 ELSE 0
                END AS reset_expired
         FROM users WHERE id = ?"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || $user['role'] !== $sessionRole) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    echo json_encode([
        'must_change_password' => (int) $user['must_change_password'] === 1,
        'reset_expired' => (int) $user['reset_expired'] === 1
    ]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];
$action = isset($data['action']) && is_string($data['action']) ? $data['action'] : '';

if ($action === 'search') {
    if ($sessionRole !== 'admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $search = isset($data['query']) && is_string($data['query']) ? trim($data['query']) : '';
    if (strlen($search) < 2 || strlen($search) > 100) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter at least 2 characters to search']);
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT u.id AS user_id, u.student_id, s.name, u.username, u.must_change_password
         FROM users u
         INNER JOIN students s ON s.student_id = u.student_id
         WHERE u.role = 'student'
           AND (s.name LIKE ? OR u.student_id LIKE ?)
         ORDER BY s.name
         LIMIT 25"
    );
    $term = '%' . $search . '%';
    $stmt->execute([$term, $term]);
    echo json_encode(['success' => true, 'accounts' => $stmt->fetchAll()]);
    exit;
}

if ($action === 'reset') {
    if ($sessionRole !== 'admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $userId = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid student account required']);
        exit;
    }

    $accountStmt = $pdo->prepare(
        "SELECT u.id, u.student_id, s.name, sp.email_address
         FROM users u
         LEFT JOIN students s ON s.student_id = u.student_id
         LEFT JOIN student_profiles sp ON sp.student_id = u.student_id
         WHERE u.id = ? AND u.role = 'student'"
    );
    $accountStmt->execute([$userId]);
    $account = $accountStmt->fetch();
    if (!$account || !$account['student_id']) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Student account not found']);
        exit;
    }

    try {
        $temporaryPassword = bin2hex(random_bytes(16));
    } catch (Exception $error) {
        error_log('Temporary password generation failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to generate a temporary password']);
        exit;
    }

    $passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to secure the temporary password']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare(
            "UPDATE users
             SET password = ?, must_change_password = 1,
                 password_reset_expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR)
             WHERE id = ? AND role = 'student'"
        );
        $update->execute([$passwordHash, $userId]);

        $audit = $pdo->prepare(
            "INSERT INTO password_reset_audit (admin_user_id, student_user_id, student_id, expires_at)
             SELECT ?, id, student_id, password_reset_expires_at FROM users WHERE id = ?"
        );
        $audit->execute([$_SESSION['user_id'], $userId]);
        $pdo->commit();

        $escapedName = htmlspecialchars((string) ($account['name'] ?? 'Student'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedPassword = htmlspecialchars($temporaryPassword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $notificationSent = sendNotification(
            $pdo,
            (string) $account['student_id'],
            (string) ($account['email_address'] ?? ''),
            'CTU E-Clinic temporary password',
            '<p>Hello ' . $escapedName . ',</p>'
                . '<p>Your temporary password is: <strong>' . $escapedPassword . '</strong></p>'
                . '<p>It expires in 1 hour. Sign in and change it immediately.</p>',
            'temporary_password'
        );

        echo json_encode([
            'success' => true,
            'temporary_password' => $temporaryPassword,
            'expires_in_hours' => 1,
            'notification_sent' => $notificationSent
        ]);
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Student password reset failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to reset student password']);
    }
    exit;
}

if ($action === 'change') {
    if (!in_array($sessionRole, ['admin', 'nurse', 'student'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $newPassword = isset($data['new_password']) && is_string($data['new_password'])
        ? $data['new_password']
        : '';
    $confirmPassword = isset($data['confirm_password']) && is_string($data['confirm_password'])
        ? $data['confirm_password']
        : '';
    $currentPassword = isset($data['current_password']) && is_string($data['current_password'])
        ? $data['current_password']
        : '';

    if ($newPassword === '' || strlen($newPassword) < 8 || strlen($newPassword) > 72) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Password must be 8 to 72 bytes long']);
        exit;
    }
    if ($newPassword !== $confirmPassword) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
        exit;
    }

    $userStmt = $pdo->prepare(
        "SELECT password, must_change_password,
                CASE
                    WHEN password_reset_expires_at IS NULL OR password_reset_expires_at <= NOW()
                    THEN 1 ELSE 0
                END AS reset_expired
         FROM users WHERE id = ?"
    );
    $userStmt->execute([$_SESSION['user_id']]);
    $user = $userStmt->fetch();
    if (!$user) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $mustChangePassword = (int) $user['must_change_password'] === 1;
    if ($mustChangePassword) {
        if ((int) $user['reset_expired'] === 1) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'reset_expired' => true,
                'message' => 'This temporary password has expired. Visit the clinic to request another reset.'
            ]);
            exit;
        }
    } elseif ($currentPassword === '' || !password_verify($currentPassword, $user['password'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
        exit;
    }

    if (password_verify($newPassword, $user['password'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Choose a password different from your current one']);
        exit;
    }

    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to secure the new password']);
        exit;
    }

    $update = $pdo->prepare(
        "UPDATE users
         SET password = ?, must_change_password = 0, password_reset_expires_at = NULL
         WHERE id = ?"
    );
    $update->execute([$passwordHash, $_SESSION['user_id']]);

    session_regenerate_id(true);
    $_SESSION['must_change_password'] = false;
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid password action']);
?>
