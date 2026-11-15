USE eclinic;

-- Run once on an existing eclinic database after the base schema and query_messages migration.
ALTER TABLE users
    MODIFY role ENUM('admin', 'nurse', 'student') NOT NULL;

ALTER TABLE query_messages
    MODIFY sender_role ENUM('admin', 'nurse', 'student') NOT NULL;

CREATE TABLE clinic_services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    availability_type ENUM('always', 'date_range') NOT NULL DEFAULT 'always',
    available_from DATE NULL,
    available_until DATE NULL,
    max_per_day INT UNSIGNED NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 0,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_clinic_services_public (is_published, available_from, available_until),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

ALTER TABLE appointments
    MODIFY `date` DATE NULL,
    MODIFY `time` TIME NULL,
    ADD COLUMN service_id INT NULL AFTER `time`,
    ADD INDEX idx_appointments_service_schedule (service_id, `date`, status),
    ADD CONSTRAINT fk_appointments_clinic_service
        FOREIGN KEY (service_id) REFERENCES clinic_services(id) ON DELETE SET NULL;
