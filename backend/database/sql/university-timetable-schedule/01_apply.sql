-- Manual and idempotent. Run after database/sql/university-timetable-rooms/01_apply.sql.
--
-- Weekly timetables, phase 2: the numbered lecture periods (محاضرة 1, 2, ...) and the
-- lectures that مدير الشؤون الإدارية places in them. No period times are preset: they are
-- entered from the screen. No new role or permission (timetable.manage from phase 1).
-- Once these tables exist, the dean can no longer save course timetables.
USE `alrowad_uni_rust`;

CREATE TABLE IF NOT EXISTS `alrowad_uni_rust`.`university_lecture_periods` (
    period_number TINYINT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (period_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The term of a lecture is the term of its course offering. day_of_week is ISO
-- (1 = Monday ... 7 = Sunday); the university works Tuesday (2) to Saturday (6).
CREATE TABLE IF NOT EXISTS `alrowad_uni_rust`.`timetable_entries` (
    timetable_entry_id INT NOT NULL AUTO_INCREMENT,
    course_offering_id INT NOT NULL,
    component_type VARCHAR(16) NOT NULL,
    day_of_week TINYINT NOT NULL,
    period_number TINYINT NOT NULL,
    room_id INT NOT NULL,
    faculty_member_id INT NULL,
    group_label VARCHAR(50) NULL,
    created_by_user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (timetable_entry_id),
    KEY idx_timetable_entries_time (day_of_week, period_number),
    KEY idx_timetable_entries_offering (course_offering_id),
    CONSTRAINT fk_timetable_entries_offering FOREIGN KEY (course_offering_id) REFERENCES `alrowad_uni_rust`.`course_offerings` (course_offering_id),
    CONSTRAINT fk_timetable_entries_room FOREIGN KEY (room_id) REFERENCES `alrowad_uni_rust`.`university_rooms` (room_id),
    CONSTRAINT fk_timetable_entries_faculty FOREIGN KEY (faculty_member_id) REFERENCES `alrowad_uni_rust`.`faculty_members` (faculty_member_id),
    CONSTRAINT fk_timetable_entries_period FOREIGN KEY (period_number) REFERENCES `alrowad_uni_rust`.`university_lecture_periods` (period_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verify: both tables exist and are empty on a first run (0 and 0).
SELECT
    (SELECT COUNT(*) FROM `alrowad_uni_rust`.`university_lecture_periods`) AS periods,
    (SELECT COUNT(*) FROM `alrowad_uni_rust`.`timetable_entries`) AS lectures;
