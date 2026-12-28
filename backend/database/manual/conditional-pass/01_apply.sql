CREATE TABLE historical_conditional_passes (
    student_course_registration_id INT NOT NULL PRIMARY KEY,
    student_course_result_id INT NOT NULL UNIQUE,
    student_id INT NOT NULL,
    course_offering_id INT NOT NULL,
    course_id INT NOT NULL,
    academic_year_id INT NOT NULL,
    semester_id INT NOT NULL,
    grade_approval_id INT NOT NULL,
    result_status_id INT NOT NULL,
    final_mark DECIMAL(5,2) NOT NULL,
    historical_outcome_id BIGINT NOT NULL UNIQUE,
    credit_evidence_id BIGINT NOT NULL UNIQUE,
    credit_hours INT NOT NULL,
    work_item_id CHAR(36) NOT NULL UNIQUE,
    transcript_hash CHAR(64) NOT NULL,
    transcript_row INT NOT NULL,
    transcript_row_hash CHAR(64) NOT NULL,
    source_outcome_hash CHAR(64) NOT NULL,
    operation_id CHAR(36) NOT NULL,
    import_operation_id CHAR(36) NOT NULL,
    actor_user_id INT NOT NULL,
    review_hash CHAR(64) NOT NULL,
    decided_at_utc DATETIME NOT NULL,
    UNIQUE (transcript_hash, transcript_row),
    CHECK (credit_hours > 0 AND final_mark >= 50 AND final_mark < 60 AND transcript_row > 1)
) ENGINE=InnoDB;

CREATE INDEX hcp_operation ON historical_conditional_passes(operation_id);
CREATE INDEX hcp_offering ON historical_conditional_passes(course_offering_id);

CREATE TRIGGER sc_hcp_insert BEFORE INSERT ON historical_conditional_passes
FOR EACH ROW CALL sc_catalog_touch();
CREATE TRIGGER sc_hcp_update BEFORE UPDATE ON historical_conditional_passes
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='conditional_pass_immutable';
CREATE TRIGGER sc_hcp_delete BEFORE DELETE ON historical_conditional_passes
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='conditional_pass_immutable';
