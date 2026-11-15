<?php
function addLegacyQueryMessages(PDO $pdo, array $query): void
{
    $question = $pdo->prepare(
        "INSERT IGNORE INTO query_messages
            (query_id, sender_role, sender_name, message, created_at, legacy_key)
         VALUES (?, 'student', ?, ?, ?, 'question')"
    );
    $question->execute([
        $query['id'],
        $query['student_name'],
        $query['message'],
        $query['submitted_at']
    ]);

    $staffCount = $pdo->prepare(
        "SELECT COUNT(*) FROM query_messages WHERE query_id = ? AND sender_role IN ('admin', 'nurse')"
    );
    $staffCount->execute([$query['id']]);
    if ((int) $staffCount->fetchColumn() === 0 && trim((string) $query['response']) !== '') {
        $response = $pdo->prepare(
            "INSERT IGNORE INTO query_messages
                (query_id, sender_role, sender_name, message, created_at, legacy_key)
             VALUES (?, 'admin', 'Clinic Staff', ?, ?, 'response')"
        );
        $response->execute([
            $query['id'],
            $query['response'],
            $query['resolved_at'] ?: $query['submitted_at']
        ]);
    }
}
?>
