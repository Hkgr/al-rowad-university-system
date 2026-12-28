CREATE TABLE historical_result_publications (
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
    operation_id CHAR(36) NOT NULL,
    import_operation_id CHAR(36) NOT NULL,
    actor_user_id INT NOT NULL,
    review_hash CHAR(64) NOT NULL,
    published_at_utc DATETIME NOT NULL,
    CHECK (credit_hours > 0 AND final_mark BETWEEN 0 AND 100)
) ENGINE=InnoDB;

CREATE INDEX hrp_operation ON historical_result_publications(operation_id);
CREATE INDEX hrp_offering ON historical_result_publications(course_offering_id);

CREATE TRIGGER sc_hrp_insert BEFORE INSERT ON historical_result_publications
FOR EACH ROW CALL sc_catalog_touch();
CREATE TRIGGER sc_hrp_update BEFORE UPDATE ON historical_result_publications
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='historical_publication_immutable';
CREATE TRIGGER sc_hrp_delete BEFORE DELETE ON historical_result_publications
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='historical_publication_immutable';
