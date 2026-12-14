-- Manual and idempotent. Run after database/sql/university-timetable-schedule/01_apply.sql.
--
-- Lecture times per college and study year. The times entered so far stay as the default
-- for every college and year; a year that differs gets its own. Each lecture now keeps
-- its own start and end, so clashes are judged by real time, not by the period number.
USE `alrowad_uni_rust`;

-- study_year 0 holds courses that are not in their program's plan.
CREATE TABLE IF NOT EXISTS `alrowad_uni_rust`.`university_year_lecture_periods` (
    college_id INT NOT NULL,
    study_year TINYINT NOT NULL,
    period_number TINYINT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (college_id, study_year, period_number),
    CONSTRAINT fk_year_periods_college FOREIGN KEY (college_id) REFERENCES `alrowad_uni_rust`.`colleges` (college_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `alrowad_uni_rust`.`timetable_entries`
  ADD COLUMN IF NOT EXISTS start_time TIME NULL AFTER period_number,
  ADD COLUMN IF NOT EXISTS end_time TIME NULL AFTER start_time;

-- A year may have a period number that the default list does not have.
ALTER TABLE `alrowad_uni_rust`.`timetable_entries`
  DROP FOREIGN KEY IF EXISTS fk_timetable_entries_period;

-- Lectures already entered keep the times they were shown with.
UPDATE `alrowad_uni_rust`.`timetable_entries` e
JOIN `alrowad_uni_rust`.`university_lecture_periods` p ON p.period_number = e.period_number
SET e.start_time = p.start_time, e.end_time = p.end_time
WHERE e.start_time IS NULL;

-- Verify: without_time must be 0.
SELECT COUNT(*) AS lectures, COALESCE(SUM(start_time IS NULL), 0) AS without_time
FROM `alrowad_uni_rust`.`timetable_entries`;
