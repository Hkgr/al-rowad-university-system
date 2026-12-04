<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Services\CatalogCompletion\ApprovedCatalogCodeCorrection;
use Illuminate\Support\Facades\DB;

/** A durable, connection-bound, credit-only permit. Ordinary writers remain locked. */
final class SharedCatalogueProtection
{
    public function assertReady(): void
    {
        $this->assertFunctionReady();
        (new ApprovedCatalogCodeCorrection)->assertReady();
        foreach ($this->triggers() as $name => $body) {
            $actual = DB::selectOne('SELECT action_statement body FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name=?', [$name]);
            if (! $actual || self::normalize($actual->body) !== self::normalize($body)) {
                $this->unavailable();
            }
        }
    }

    public function assertFunctionReady(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->unavailable();
        }
        $actual = DB::selectOne("SELECT routine_definition body,data_type type FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_shared_credit_allowed' AND routine_type='FUNCTION'");
        if (! $actual || $actual->type !== 'tinyint' || self::normalize($actual->body) !== self::normalize($this->functionBody())) {
            $this->unavailable();
        }
        $parameters = DB::select("SELECT ordinal_position position,parameter_name name,data_type type,character_maximum_length capacity FROM information_schema.parameters WHERE specific_schema=DATABASE() AND specific_name='sc_shared_credit_allowed' ORDER BY ordinal_position");
        $expected = [[0, null, 'tinyint', null], [1, 'course_key', 'int', null], [2, 'code_value', 'varchar', 50], [3, 'old_credit', 'int', null], [4, 'new_credit', 'int', null]];
        if (count($parameters) !== count($expected)) {
            $this->unavailable();
        }
        foreach ($parameters as $i => $p) {
            if ([(int) $p->position, $p->name, $p->type, $p->capacity === null ? null : (int) $p->capacity] !== $expected[$i]) {
                $this->unavailable();
            }
        }
    }

    public function triggers(): array
    {
        $sql = file_get_contents(database_path('sql/approved-catalog-completion/01_apply.sql'));
        $bodies = [];
        foreach (['sc_cat_courses_u', 'sc_plan_course_u'] as $name) {
            preg_match('/CREATE OR REPLACE TRIGGER '.$name.' BEFORE UPDATE ON courses FOR EACH ROW\s*(.*?)\/\//s', $sql, $m);
            // Preserve the installed D05 code-correction branch byte-for-byte, adding only credit authorization.
            $allowed = '((NEW.course_code<=>OLD.course_code) AND (NEW.course_name<=>OLD.course_name) AND (NEW.theoretical_hours<=>OLD.theoretical_hours) AND (NEW.practical_hours<=>OLD.practical_hours) AND (NEW.is_active<=>OLD.is_active) AND (NEW.description<=>OLD.description) AND sc_shared_credit_allowed(OLD.course_id,OLD.course_code,OLD.credit_hours,NEW.credit_hours))';
            $bodies[$name] = str_replace(" THEN SIGNAL SQLSTATE '45000'", ' AND NOT '.$allowed." THEN SIGNAL SQLSTATE '45000'", trim($m[1]));
        }

        return $bodies;
    }

    public function functionBody(): string
    {
        return <<<'SQL'
BEGIN
  DECLARE permit LONGTEXT DEFAULT NULL;
  DECLARE started LONGTEXT DEFAULT NULL;
  DECLARE actor_key INT DEFAULT NULL;
  SELECT description,user_id INTO permit,actor_key FROM user_activity_logs
    WHERE activity_log_id=@shared_catalogue_credit_permit AND action_code='shared_catalogue.credit_permit';
  IF permit IS NULL OR @@in_transaction=0 THEN RETURN 0; END IF;
  SELECT description INTO started FROM user_activity_logs
    WHERE activity_log_id=JSON_EXTRACT(permit,'$.start_log_id') AND user_id=actor_key AND action_code='shared_catalogue.started';
  IF started IS NULL THEN RETURN 0; END IF;
  IF COALESCE(JSON_UNQUOTE(JSON_EXTRACT(started,'$.authority'))='shared-exam-plan-credits-all-years.2026-12-04.v1'
    AND JSON_UNQUOTE(JSON_EXTRACT(started,'$.profile'))='source-plan-resolution.2026-12-04.v4'
    AND JSON_EXTRACT(permit,'$.connection_id')=CONNECTION_ID()
    AND JSON_UNQUOTE(JSON_EXTRACT(permit,'$.operation_id'))=JSON_UNQUOTE(JSON_EXTRACT(started,'$.operation_id'))
    AND JSON_UNQUOTE(JSON_EXTRACT(permit,'$.review_hash'))=JSON_UNQUOTE(JSON_EXTRACT(started,'$.review_hash'))
    AND JSON_UNQUOTE(JSON_EXTRACT(permit,'$.bundle_hash'))=JSON_UNQUOTE(JSON_EXTRACT(started,'$.bundle_hash'))
    AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(started,'$.bundle_hash')))=64
    AND CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(started,'$.review_hash')))=64
    AND JSON_EXTRACT(permit,'$.course_id')=course_key
    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(permit,'$.course_code'))=BINARY code_value
    AND JSON_EXTRACT(permit,'$.before_credit')=old_credit
    AND JSON_EXTRACT(permit,'$.after_credit')=new_credit
    AND new_credit BETWEEN 1 AND 30 AND new_credit<>old_credit,0)=0 THEN RETURN 0; END IF;
  IF EXISTS(SELECT 1 FROM user_activity_logs WHERE action_code='shared_catalogue.credit_applied'
    AND JSON_EXTRACT(description,'$.permit_log_id')=@shared_catalogue_credit_permit) THEN RETURN 0; END IF;
  IF EXISTS(SELECT 1 FROM user_activity_logs WHERE action_code='shared_catalogue.result'
    AND JSON_UNQUOTE(JSON_EXTRACT(description,'$.operation_id'))=JSON_UNQUOTE(JSON_EXTRACT(permit,'$.operation_id'))) THEN RETURN 0; END IF;
  RETURN 1;
END
SQL;
    }

    /** Deterministic phpMyAdmin scripts. Generating them never connects to a database. */
    public function scripts(): array
    {
        $quote = fn ($v) => "'".str_replace("'", "''", self::normalize($v))."'";
        $old = file_get_contents(database_path('sql/approved-catalog-completion/01_apply.sql'));
        $checks = [];
        foreach ($this->triggers() as $name => $body) {
            preg_match('/CREATE OR REPLACE TRIGGER '.$name.' BEFORE UPDATE ON courses FOR EACH ROW\s*(.*?)\/\//s', $old, $m);
            $checks[] = "  IF NOT EXISTS(SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='$name' AND event_object_table='courses' AND event_manipulation='UPDATE' AND action_timing='BEFORE' AND REGEXP_REPLACE(TRIM(action_statement),'[[:space:]]+',' ') IN (".$quote($m[1]).','.$quote($body).")) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_unknown_trigger'; END IF;";
        }
        preg_match('/CREATE OR REPLACE FUNCTION sc_completion_code_allowed\(.*?READS SQL DATA\s*(.*?)\/\//s', $old, $m);
        $checks[] = "  IF NOT EXISTS(SELECT 1 FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_completion_code_allowed' AND routine_type='FUNCTION' AND data_type='tinyint' AND REGEXP_REPLACE(TRIM(routine_definition),'[[:space:]]+',' ')=".$quote($m[1]).") THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_install_known_D05_first'; END IF;";
        $checks[] = "  IF (SELECT COUNT(*) FROM information_schema.parameters WHERE specific_schema=DATABASE() AND specific_name='sc_completion_code_allowed')<>4 OR (SELECT COUNT(*) FROM information_schema.parameters WHERE specific_schema=DATABASE() AND specific_name='sc_completion_code_allowed' AND ((ordinal_position=0 AND data_type='tinyint') OR (ordinal_position=1 AND parameter_mode='IN' AND parameter_name='course_key' AND data_type='int') OR (ordinal_position=2 AND parameter_mode='IN' AND parameter_name='previous_code' AND data_type='varchar' AND character_maximum_length=50) OR (ordinal_position=3 AND parameter_mode='IN' AND parameter_name='next_code' AND data_type='varchar' AND character_maximum_length=50)))<>4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_unknown_D05_parameters'; END IF;";
        $checks[] = "  IF EXISTS(SELECT 1 FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_shared_credit_allowed') AND NOT EXISTS(SELECT 1 FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_shared_credit_allowed' AND routine_type='FUNCTION' AND data_type='tinyint' AND REGEXP_REPLACE(TRIM(routine_definition),'[[:space:]]+',' ')=".$quote($this->functionBody()).") THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_unknown_function'; END IF;";
        $checks[] = "  IF EXISTS(SELECT 1 FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_shared_credit_allowed') AND ((SELECT COUNT(*) FROM information_schema.parameters WHERE specific_schema=DATABASE() AND specific_name='sc_shared_credit_allowed')<>5 OR (SELECT COUNT(*) FROM information_schema.parameters WHERE specific_schema=DATABASE() AND specific_name='sc_shared_credit_allowed' AND ((ordinal_position=0 AND data_type='tinyint') OR (ordinal_position=1 AND parameter_name='course_key' AND data_type='int' AND parameter_mode='IN') OR (ordinal_position=2 AND parameter_name='code_value' AND data_type='varchar' AND character_maximum_length=50 AND parameter_mode='IN') OR (ordinal_position=3 AND parameter_name='old_credit' AND data_type='int' AND parameter_mode='IN') OR (ordinal_position=4 AND parameter_name='new_credit' AND data_type='int' AND parameter_mode='IN')))<>5) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_unknown_parameters'; END IF;";
        $header = "-- Maintenance only. No data application. Select the intended database first.\n-- Requires the existing catalogue, plan and approved D05 protection packages.\nDELIMITER //\n";
        $guard = "CREATE OR REPLACE PROCEDURE sc_shared_catalogue_install_guard()\nBEGIN\n  IF NOT EXISTS(SELECT 1 FROM academic_catalog_control WHERE control_id=1 AND schema_version=1 AND is_ready=1) OR NOT EXISTS(SELECT 1 FROM academic_plan_control WHERE control_id=1 AND schema_version=1 AND is_ready=1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_schema_not_ready'; END IF;\n".implode("\n", $checks)."\nEND//\nCALL sc_shared_catalogue_install_guard()//\nDROP PROCEDURE sc_shared_catalogue_install_guard//\n";
        $install = 'CREATE OR REPLACE FUNCTION sc_shared_credit_allowed(course_key INT,code_value VARCHAR(50),old_credit INT,new_credit INT) RETURNS TINYINT READS SQL DATA'."\n".$this->functionBody()."//\n";
        foreach ($this->triggers() as $name => $body) {
            $install .= "CREATE OR REPLACE TRIGGER $name BEFORE UPDATE ON courses FOR EACH ROW\n$body//\n";
        }
        $verify = $guard;
        foreach ($this->triggers() as $name => $body) {
            $verify .= "CREATE OR REPLACE PROCEDURE sc_shared_catalogue_verify_guard()\nBEGIN\n  IF NOT EXISTS(SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='$name' AND REGEXP_REPLACE(TRIM(action_statement),'[[:space:]]+',' ')=".$quote($body).") OR NOT EXISTS(SELECT 1 FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='sc_shared_credit_allowed') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_not_installed'; END IF;\nEND//\nCALL sc_shared_catalogue_verify_guard()//\nDROP PROCEDURE sc_shared_catalogue_verify_guard//\n";
        }

        return ['00_preflight.sql' => $header.$guard."DELIMITER ;\nSELECT 'PREFLIGHT_OK' result;\n",
            '01_apply.sql' => $header.$guard.$install."DELIMITER ;\nSELECT 'PROTECTION_INSTALLED_NO_DATA_APPLIED' result;\n",
            '02_verify.sql' => $header.$verify."DELIMITER ;\nSELECT 'PROTECTION_VERIFIED' result;\n",
            '03_rollback.sql' => $header."CREATE OR REPLACE PROCEDURE sc_shared_catalogue_rollback_guard()\nBEGIN\n  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='shared_catalogue_rollback_refused_preserve_history';\nEND//\nCALL sc_shared_catalogue_rollback_guard()//\nDELIMITER ;\n"];
    }

    public static function normalize(string $sql): string
    {
        return preg_replace('/\s+/', ' ', trim($sql));
    }

    private function unavailable(): never
    {
        throw new AcademicCatalogException('Install and verify the dedicated source-credit protection package before reviewing/applying credits.', 'shared_catalogue_protection_not_ready', 503);
    }
}
