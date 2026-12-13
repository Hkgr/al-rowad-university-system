-- Read-only verification; no NULL is replaced by a fabricated value.
SELECT DATABASE() AS selected_database, VERSION() AS server_version,
  CASE WHEN EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='students' AND COLUMN_NAME='place_of_birth' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH>=255 AND IS_NULLABLE='YES' AND CHARACTER_SET_NAME='utf8mb4' AND EXTRA='' AND (COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT='NULL')) THEN 'VERIFIED' ELSE 'BLOCKED' END AS birthplace_schema_status;
