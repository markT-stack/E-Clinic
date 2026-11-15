<?php
function requireRole(array $allowedRoles): string
{
    $role = $_SESSION['role'] ?? '';
    if (!isset($_SESSION['user_id']) || !in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    return $role;
}

function isClinicStaffRole(string $role): bool
{
    return in_array($role, ['admin', 'nurse'], true);
}

function requirePasswordChangeComplete(PDO $pdo): void
{
    if (!isset($_SESSION['user_id'])) {
        return;
    }

    $stmt = $pdo->prepare("SELECT must_change_password FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    if ((int) $stmt->fetchColumn() === 1) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Password update required',
            'must_change_password' => true
        ]);
        exit;
    }
}
?>
