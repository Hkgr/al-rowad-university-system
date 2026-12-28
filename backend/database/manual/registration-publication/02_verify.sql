-- Require all three guards and the primary key. Never repair by dropping history.
SELECT DATABASE() AS selected_database, VERSION() AS server_version,
CASE WHEN
EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='historical_result_publications' AND ENGINE='InnoDB')
AND (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='historical_result_publications' AND INDEX_NAME='PRIMARY')=1
AND EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='historical_result_publications' AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='student_course_registration_id')
AND (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='historical_result_publications' AND ACTION_TIMING='BEFORE'
AND ((TRIGGER_NAME='sc_hrp_insert' AND EVENT_MANIPULATION='INSERT' AND TRIM(ACTION_STATEMENT)='CALL sc_catalog_touch()')
OR (((TRIGGER_NAME='sc_hrp_update' AND EVENT_MANIPULATION='UPDATE') OR (TRIGGER_NAME='sc_hrp_delete' AND EVENT_MANIPULATION='DELETE'))
AND TRIM(ACTION_STATEMENT)='SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT=''historical_publication_immutable''')))=3
THEN 'SCHEMA_VERIFIED' ELSE 'BLOCKED' END AS result;
