<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** New empty isolated database only. No university SQL dump or student data. */
final class SharedCatalogueFixture
{
    public static function initialize(): void
    {
        if (! app()->environment('testing') || (DB::getDriverName() === 'mysql' && ! preg_match('/^codex_shared_catalogue_[a-z0-9_]+$/D', DB::getDatabaseName()))) {
            throw new \RuntimeException('Isolated synthetic database required.');
        }
        if (Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null) !== []) {
            throw new \RuntimeException('Refusing to overwrite an existing database.');
        }
        $tables = [
            'account_statuses' => ['account_status_id', ['status_code'], []],
            'users' => ['user_id', ['username'], ['account_status_id']],
            'roles' => ['role_id', ['role_code'], []],
            'user_roles' => ['user_role_id', [], ['user_id', 'role_id']],
            'colleges' => ['college_id', ['college_code', 'college_name'], []],
            'departments' => ['department_id', ['department_code', 'department_name'], ['college_id']],
            'academic_programs' => ['academic_program_id', ['plan_state'], ['department_id', 'default_academic_plan_version_id', 'total_credit_hours']],
            'courses' => ['course_id', ['course_code', 'course_name', 'description'], ['credit_hours', 'theoretical_hours', 'practical_hours']],
            'course_departments' => ['course_department_id', [], ['course_id', 'department_id', 'is_primary']],
            'program_courses' => ['program_course_id', [], ['academic_program_id', 'course_id', 'academic_plan_version_id', 'academic_level_id', 'recommended_semester_id']],
            'academic_requirement_groups' => ['requirement_group_id', ['requirement_scope'], ['required_credit_hours']],
            'program_course_requirement_groups' => ['program_course_requirement_group_id', [], ['program_course_id', 'requirement_group_id']],
            'academic_levels' => ['academic_level_id', [], ['level_order']], 'semesters' => ['semester_id', [], ['semester_order']],
            'user_activity_logs' => ['activity_log_id', ['module_code', 'action_code'], ['user_id']],
            'course_prerequisites' => ['course_prerequisite_id', [], ['course_id', 'prerequisite_course_id']],
            'students' => ['student_id', ['student_number'], []],
            'student_course_registrations' => ['student_course_registration_id', [], ['student_id', 'course_offering_id']],
            'student_course_results' => ['student_course_result_id', ['final_mark'], ['student_course_registration_id']],
            'student_grade_components' => ['student_grade_component_id', ['mark'], ['student_course_registration_id']],
            'grade_approvals' => ['grade_approval_id', ['approved_at'], []],
            'student_course_incomplete_cases' => ['incomplete_case_id', [], []],
            'historical_exam_outcomes' => ['historical_exam_outcome_id', [], []],
            'registration_credit_evidence' => ['registration_credit_evidence_id', [], []],
            'plan_course_credit_evidence' => ['plan_course_credit_evidence_id', [], []],
        ];
        foreach ($tables as $table => [$pk, $strings, $ints]) {
            Schema::create($table, function (Blueprint $t) use ($table, $pk, $strings, $ints) {
                $t->increments($pk);
                foreach ($strings as $s) {
                    $t->string($s)->nullable();
                }
                foreach ($ints as $i) {
                    $t->integer($i)->nullable();
                }
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                if ($table === 'courses') {
                    $t->unique('course_code');
                }
                if ($table === 'user_roles') {
                    $t->timestamp('assigned_at')->nullable();
                }
                if ($table === 'user_activity_logs') {
                    $t->text('description');
                }
            });
        }
        foreach (['academic_catalog_control', 'academic_plan_control'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->integer('control_id')->primary();
                $t->integer('schema_version');
                $t->integer('revision');
                $t->boolean('is_ready');
            });
            DB::table($table)->insert(['control_id' => 1, 'schema_version' => 1, 'revision' => 1, 'is_ready' => 1]);
        }
        DB::table('account_statuses')->insert(['account_status_id' => 1, 'status_code' => 'active']);
        DB::table('users')->insert(['user_id' => 1, 'username' => 'synthetic-root', 'account_status_id' => 1]);
        DB::table('roles')->insert(['role_id' => 1, 'role_code' => 'super_admin']);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 1]);
        DB::table('colleges')->insert(['college_id' => 1, 'college_code' => 'FIE']);
        DB::table('departments')->insert(['department_id' => 1, 'college_id' => 1, 'department_code' => 'SOFTWARE', 'department_name' => 'هندسة البرمجيات']);
        DB::table('academic_programs')->insert(['academic_program_id' => 1, 'department_id' => 1, 'plan_state' => 'legacy', 'total_credit_hours' => 4]);
        DB::table('courses')->insert(['course_id' => 413, 'course_code' => 'BR111', 'course_name' => 'برمجة (1) C++',
            'credit_hours' => 3, 'theoretical_hours' => 3, 'practical_hours' => 2]);
        DB::table('course_departments')->insert(['course_id' => 413, 'department_id' => 1]);
        DB::table('academic_levels')->insert(['academic_level_id' => 1, 'level_order' => 1]);
        DB::table('semesters')->insert(['semester_id' => 1, 'semester_order' => 1]);
        DB::table('program_courses')->insert(['program_course_id' => 1, 'academic_program_id' => 1, 'course_id' => 413,
            'academic_level_id' => 1, 'recommended_semester_id' => 1]);
        DB::table('students')->insert(['student_id' => 1, 'student_number' => 'SYNTHETIC']);
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => 1, 'student_id' => 1, 'course_offering_id' => 1]);
        DB::table('student_course_results')->insert(['student_course_registration_id' => 1, 'final_mark' => '73.00']);
        DB::table('student_grade_components')->insert(['student_course_registration_id' => 1, 'mark' => '0.00']);
        DB::table('grade_approvals')->insert(['approved_at' => '2025-01-01']);
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('CREATE TRIGGER source_course_epoch AFTER UPDATE ON courses BEGIN UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1; END');
        }
    }

    public static function installMariaProtections(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! preg_match('/^codex_shared_catalogue_[a-z0-9_]+$/D', DB::getDatabaseName())) {
            throw new \RuntimeException('MariaDB synthetic fixture only.');
        }
        // Actual epoch/readiness procedures, not SQLite lock analogues.
        foreach (['scientific-course-management' => 'sc_catalog_touch', 'academic-program-management' => 'sc_plan_touch'] as $dir => $name) {
            $sql = file_get_contents(database_path('sql/'.$dir.'/01_apply.sql'));
            preg_match('/CREATE OR REPLACE PROCEDURE '.$name.'\(\).*?\/\//s', $sql, $m);
            DB::unprepared(substr($m[0], 0, -2));
        }
        // The narrow fixture has one used/fixed origin. Real installed protective trigger bodies are used verbatim.
        DB::unprepared('CREATE FUNCTION sc_catalog_course_used(course_key INT) RETURNS TINYINT READS SQL DATA RETURN EXISTS(SELECT 1 FROM program_courses WHERE course_id=course_key)');
        DB::unprepared('CREATE FUNCTION sc_plan_fixed_course(course_key INT) RETURNS TINYINT READS SQL DATA RETURN EXISTS(SELECT 1 FROM program_courses WHERE course_id=course_key)');
        $sql = file_get_contents(database_path('sql/approved-catalog-completion/01_apply.sql'));
        foreach (['FUNCTION sc_completion_code_allowed', 'TRIGGER sc_cat_courses_u', 'TRIGGER sc_plan_course_u'] as $object) {
            preg_match('/CREATE OR REPLACE '.preg_quote($object, '/').'.*?\/\//s', $sql, $m);
            DB::unprepared(substr($m[0], 0, -2));
        }
    }

    public static function executePackage(string $sql): void
    {
        $delimiter = ';';
        $buffer = '';
        foreach (explode("\n", $sql) as $line) {
            if (preg_match('/^DELIMITER (.+)$/', $line, $m)) {
                $delimiter = $m[1];

                continue;
            }
            if (str_starts_with(trim($line), '--') || trim($line) === '') {
                continue;
            }
            $buffer .= $line."\n";
            if (str_ends_with(trim($buffer), $delimiter)) {
                $statement = DB::connection()->getPdo()->prepare(substr(rtrim($buffer), 0, -strlen($delimiter)));
                try {
                    $statement->execute();
                    do {
                        if ($statement->columnCount() > 0) {
                            $statement->fetchAll();
                        }
                    } while ($statement->nextRowset());
                } finally {
                    $statement->closeCursor();
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            throw new \RuntimeException('Incomplete SQL test statement.');
        }
    }
}
