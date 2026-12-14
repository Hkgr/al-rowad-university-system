-- Manual and idempotent. Same change as the Laravel migration
-- 2026_11_30_000000_add_contract_type_to_faculty_members.php. Run either one; running both is
-- harmless because each skips when the column already exists.
--
-- Adds the teacher's contract type, entered by the administrative VP and shown to the dean.
-- Allowed values (validated by the application): full_time = كلي, part_time = جزئي, hourly = بالساعات.
-- NULL means "not recorded yet". No existing row is changed or backfilled.
USE `alrowad_uni_rust`;

ALTER TABLE `alrowad_uni_rust`.`faculty_members`
  ADD COLUMN IF NOT EXISTS contract_type VARCHAR(20) NULL AFTER academic_rank;

-- Verify: expect one row, type varchar(20), Null YES.
SHOW COLUMNS FROM `alrowad_uni_rust`.`faculty_members` LIKE 'contract_type';
