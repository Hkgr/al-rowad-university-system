-- Run in the selected application schema. No writes.
SELECT DATABASE() AS selected_database, VERSION() AS server_version,
CASE
WHEN DATABASE() IS NULL OR DATABASE() IN ('information_schema','mysql','performance_schema','sys') THEN 'BLOCKED_SELECT_APPLICATION_DATABASE'
WHEN EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='historical_conditional_passes') THEN 'EXISTS_RUN_02'
WHEN (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN
('academic_catalog_control','grade_approvals','student_course_registrations','student_course_results','historical_exam_outcomes','historical_exam_work_items','registration_credit_evidence','user_activity_logs','historical_result_publications')) <> 9 THEN 'BLOCKED_MISSING_DEPENDENCY'
WHEN NOT EXISTS (SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='sc_catalog_touch' AND ROUTINE_TYPE='PROCEDURE') THEN 'BLOCKED_CATALOG_PROTECTION'
WHEN EXISTS (SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('sc_hcp_insert','sc_hcp_update','sc_hcp_delete')) THEN 'BLOCKED_NAME_COLLISION'
ELSE 'READY_FOR_INSTALL' END AS result;
