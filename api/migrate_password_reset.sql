USE eclinic;

ALTER TABLE users
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN password_reset_expires_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS password_reset_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_user_id INT NULL,
    student_user_id INT NULL,
    student_id VARCHAR(50) NOT NULL,
    reset_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    INDEX idx_password_reset_student (student_id, reset_at),
    FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE SET NULL
);
