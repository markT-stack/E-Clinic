USE eclinic;

SET @section_column_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'students'
      AND COLUMN_NAME = 'section'
);

SET @section_migration_sql = IF(
    @section_column_exists = 0,
    'ALTER TABLE students ADD COLUMN section VARCHAR(50) NULL',
    'SELECT ''students.section already exists'' AS migration_status'
);

PREPARE section_migration FROM @section_migration_sql;
EXECUTE section_migration;
DEALLOCATE PREPARE section_migration;
