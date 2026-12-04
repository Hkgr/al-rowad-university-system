-- Maintenance only. No data application. Select the intended database first.
-- Requires the existing catalogue, plan and approved D05 protection packages.
DELIMITER //
CREATE OR REPLACE PROCEDURE sc_shared_catalogue_rollback_guard()
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_rollback_refused_preserve_history';
END//
CALL sc_shared_catalogue_rollback_guard()//
DELIMITER ;
