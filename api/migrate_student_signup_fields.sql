USE eclinic;

ALTER TABLE students
    ADD COLUMN first_name VARCHAR(100) NULL,
    ADD COLUMN last_name VARCHAR(100) NULL,
    ADD COLUMN year_level TINYINT UNSIGNED NULL,
    ADD COLUMN `shift` ENUM('Day', 'Night') NULL;
