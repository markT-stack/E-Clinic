CREATE DATABASE IF NOT EXISTS eclinic;
USE eclinic;

CREATE TABLE students (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    student_id VARCHAR(50) UNIQUE NOT NULL,
    course VARCHAR(100),
    year_level TINYINT UNSIGNED NULL,
    section VARCHAR(50),
    `shift` ENUM('Day', 'Night') NULL
);

CREATE TABLE student_profiles (
    student_id VARCHAR(50) PRIMARY KEY,
    contact_number VARCHAR(50),
    email_address VARCHAR(255),
    allergies TEXT,
    medications TEXT,
    medical_conditions TEXT,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(50) NOT NULL,
    `type` VARCHAR(100) NOT NULL,
    status ENUM('sent', 'failed') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notifications_student_created (student_id, created_at),
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL, -- Store hashed passwords
    role ENUM('admin', 'nurse', 'student') NOT NULL,
    student_id VARCHAR(50),
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    password_reset_expires_at DATETIME NULL,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE SET NULL
);

CREATE TABLE password_reset_audit (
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

CREATE TABLE appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    date DATE NULL,
    time TIME NULL,
    service_id INT NULL,
    concern TEXT,
    status ENUM('Pending', 'Approved', 'Rejected') DEFAULT 'Pending',
    admin_notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_appointments_service_schedule (service_id, date, status),
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE,
    FOREIGN KEY (service_id) REFERENCES clinic_services(id) ON DELETE SET NULL
);

CREATE TABLE appointment_reminders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    student_id VARCHAR(50) NOT NULL,
    appt_date DATE NOT NULL,
    appt_time TIME NOT NULL,
    status ENUM('sent', 'failed', 'skipped_no_email') NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NULL,
    sent_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reminder_schedule (appointment_id, appt_date, appt_time),
    INDEX idx_appointment_reminders_status_updated (status, updated_at),
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE queries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(50) NOT NULL,
    student_name VARCHAR(255) NOT NULL,
    type VARCHAR(100) NOT NULL,
    message TEXT NOT NULL,
    status ENUM('Pending', 'Resolved') DEFAULT 'Pending',
    response TEXT,
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP NULL,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS query_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id INT NOT NULL,
    sender_role ENUM('admin', 'nurse', 'student') NOT NULL,
    sender_name VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    legacy_key ENUM('question', 'response') NULL,
    UNIQUE KEY unique_legacy_message (query_id, legacy_key),
    INDEX idx_query_messages_thread (query_id, id),
    FOREIGN KEY (query_id) REFERENCES queries(id) ON DELETE CASCADE
);

-- Insert default admin user (password: admin1232026 hashed)
INSERT INTO users (username, password, role) VALUES ('admin', '$2y$10$Li7MeQmdGV9/kVuzzVb03ua.sCG1ULxDaxKJ0bJIT/wvqJG26VWjK', 'admin');

-- Insert sample students
INSERT INTO students (name, student_id, course, section) VALUES
('Earl Jasper Moniño', '8240425', 'BSIT', '3A'),
('Mark Francis Tumlad', '8241067', 'BSIT', '3A'),
('Yuri Gulfan', '8240865', 'BSIT', '3A'),
('Reigner Pepito', '8240820', 'BSIT', '3A')
('Reinze Mahr Sinangote', '8240999', 'BSIT', '3A');