USE eclinic;

CREATE TABLE IF NOT EXISTS query_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id INT NOT NULL,
    sender_role ENUM('admin', 'student') NOT NULL,
    sender_name VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    legacy_key ENUM('question', 'response') NULL,
    UNIQUE KEY unique_legacy_message (query_id, legacy_key),
    INDEX idx_query_messages_thread (query_id, id),
    FOREIGN KEY (query_id) REFERENCES queries(id) ON DELETE CASCADE
);
