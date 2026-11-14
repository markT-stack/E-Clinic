<?php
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
