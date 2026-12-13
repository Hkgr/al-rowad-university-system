-- Schema only. No student value, permission, trigger or constraint is changed.
-- DDL commits implicitly on MariaDB; data reconciliation is a separate operation.
SET @student_birthplace_ddl = CASE
  WHEN NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB' AND TABLE_COLLATION LIKE 'utf8mb4%') THEN 'SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT=''student_birthplace_wrong_database_or_table'''
  WHEN NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='place_of_birth') THEN CONCAT('ALTER TABLE `', REPLACE(DATABASE(),'`','``'), '`.`students` ADD COLUMN `place_of_birth` VARCHAR(255) NULL DEFAULT NULL AFTER `date_of_birth`')
  WHEN EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='place_of_birth' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH>=255 AND IS_NULLABLE='YES' AND CHARACTER_SET_NAME='utf8mb4' AND EXTRA='' AND (COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT='NULL')) THEN 'DO 0'
  ELSE 'SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT=''student_birthplace_incompatible_column'''
END;
PREPARE student_birthplace_install FROM @student_birthplace_ddl;
EXECUTE student_birthplace_install;
DEALLOCATE PREPARE student_birthplace_install;
SET @student_birthplace_ddl = NULL;
