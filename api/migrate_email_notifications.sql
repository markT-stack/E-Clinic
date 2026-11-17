USE eclinic;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(50) NOT NULL,
    `type` VARCHAR(100) NOT NULL,
    status ENUM('sent', 'failed') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notifications_student_created (student_id, created_at),
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);
