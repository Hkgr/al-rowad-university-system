<?php

namespace Tests\Support;

use App\Support\HistoricalExamSchema;
use App\Support\IncompleteOutcomeGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** New marked synthetic database only. Installs the existing real lifecycle/evidence packages. */
final class SharedMarkMariaFixture
{
    public static function initialize(): void
    {
        ExperimentalMarkFixture::initialize();
        if (DB::getDriverName() !== 'mysql' || ! preg_match('/^codex_shared_catalogue_marks_[a-z0-9_]+$/D', DB::getDatabaseName())) {
            throw new \RuntimeException('Fresh isolated MariaDB fixture required.');
        }
        // Remove ONLY empty reduced test stubs, before installing their real package definitions.
        foreach (['student_course_incomplete_cases', 'historical_exam_outcomes', 'registration_credit_evidence', 'plan_course_credit_evidence'] as $table) {
            if (DB::table($table)->exists()) {
                throw new \RuntimeException('Refusing to replace a populated synthetic stub.');
            }
            Schema::drop($table);
        }
        Schema::table('students', function (Blueprint $t) {
            $t->integer('academic_program_id')->nullable();
            $t->integer('current_academic_level_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->date('enrollment_date')->nullable();
            $t->softDeletes();
        });
        Schema::table('student_course_registrations', function (Blueprint $t) {
            $t->integer('registered_by_user_id')->nullable();
            $t->integer('advisor_user_id')->nullable();
            $t->string('notes')->nullable();
        });
        Schema::table('course_offerings', function (Blueprint $t) {
            foreach (['course_id', 'academic_year_id', 'semester_id', 'department_id', 'academic_program_id', 'faculty_member_id'] as $f) {
                $t->integer($f)->nullable();
            }
            $t->string('status')->default('closed');
            $t->integer('capacity')->default(0);
            $t->integer('available_seats')->default(0);
            $t->timestamps();
        });
        Schema::table('student_course_results', function (Blueprint $t) {
            $t->decimal('theoretical_total', 5, 2)->nullable();
            $t->decimal('practical_total', 5, 2)->nullable();
            $t->decimal('coursework_total', 5, 2)->default(0);
            $t->boolean('is_deprived')->default(false);
            $t->dateTime('calculated_at')->nullable();
            $t->integer('calculated_by_user_id')->nullable();
        });
        Schema::table('grade_components', function (Blueprint $t) {
            $t->integer('course_offering_id')->default(1);
            $t->string('component_name')->default('الامتحان النهائي');
            $t->string('component_type')->default('theoretical');
            $t->decimal('max_mark', 5, 2)->default(60);
            $t->boolean('is_required')->default(true);
            $t->string('status')->default('active');
        });
        Schema::table('semesters', fn (Blueprint $t) => $t->string('semester_name')->default('الفصل الأول'));
        foreach (['academic_years' => 'academic_year_id', 'registration_statuses' => 'registration_status_id',
            'academic_plan_versions' => 'academic_plan_version_id', 'academic_plan_events' => 'academic_plan_event_id',
            'student_academic_plan_assignments' => 'student_academic_plan_assignment_id', 'grading_policies' => 'grading_policy_id'] as $name => $id) {
            Schema::create($name, function (Blueprint $t) use ($name, $id) {
                $name === 'academic_plan_events' ? $t->bigIncrements($id) : $t->increments($id);
                if ($name === 'academic_years') {
                    $t->string('year_name');
                    $t->boolean('is_current')->default(false);
                } elseif ($name === 'registration_statuses') {
                    $t->string('status_code');
                    $t->boolean('is_active')->default(true);
                } elseif ($name === 'student_academic_plan_assignments') {
                    foreach (['student_id', 'academic_program_id', 'academic_plan_version_id', 'current_slot'] as $f) {
                        $t->integer($f);
                    }
                } elseif ($name === 'grading_policies') {
                    foreach (['theoretical_max_mark' => 60, 'practical_max_mark' => 40, 'minimum_theoretical_mark' => 15, 'minimum_practical_mark' => 10, 'minimum_final_mark' => 50] as $f => $v) {
                        $t->decimal($f, 5, 2)->default($v);
                    }
                    $t->boolean('is_active')->default(true);
                    $t->boolean('is_default')->default(true);
                } elseif ($name === 'academic_plan_events') {
                    $t->string('action')->nullable();
                    $t->longText('context')->nullable();
                }
            });
        }
        foreach (['users' => 'user_id', 'students' => 'student_id', 'courses' => 'course_id', 'academic_programs' => 'academic_program_id',
            'academic_years' => 'academic_year_id', 'semesters' => 'semester_id', 'course_offerings' => 'course_offering_id',
            'student_course_registrations' => 'student_course_registration_id', 'program_courses' => 'program_course_id',
            'student_course_results' => 'student_course_result_id'] as $table => $pk) {
            DB::statement("ALTER TABLE $table MODIFY $pk INT NOT NULL AUTO_INCREMENT");
        }
        DB::statement('ALTER TABLE academic_plan_events MODIFY academic_plan_event_id BIGINT NOT NULL AUTO_INCREMENT');
        DB::statement('ALTER TABLE student_course_results MODIFY final_mark DECIMAL(5,2) NULL');
        DB::statement('ALTER TABLE student_grade_components MODIFY mark DECIMAL(5,2) NULL');
        DB::table('academic_years')->insert([['academic_year_id' => 1, 'year_name' => '2025-2026'], ['academic_year_id' => 2, 'year_name' => '2024-2025']]);
        DB::table('registration_statuses')->insert([['registration_status_id' => 1, 'status_code' => 'registered'], ['registration_status_id' => 4, 'status_code' => 'completed']]);
        DB::table('students')->update(['academic_program_id' => 1, 'current_academic_level_id' => 1, 'first_name' => 'Synthetic', 'last_name' => 'Student', 'enrollment_date' => '2023-12-01']);
        DB::table('course_offerings')->update(['course_id' => 413, 'academic_year_id' => 1, 'semester_id' => 1, 'department_id' => 1, 'academic_program_id' => 1]);
        DB::table('grading_policies')->insert(['grading_policy_id' => 1]);
        foreach (['supplementary_exam_materializations' => ['supplementary_exam_materialization_id', ['student_course_registration_id']],
            'supplementary_exam_registrations' => ['supplementary_exam_registration_id', ['student_course_registration_id', 'supplementary_exam_offering_id', 'current_slot']],
            'supplementary_exam_offerings' => ['supplementary_exam_offering_id', ['supplementary_exam_period_id']],
            'supplementary_exam_periods' => ['supplementary_exam_period_id', []]] as $table => [$id, $fields]) {
            Schema::create($table, function (Blueprint $t) use ($id, $fields) {
                $t->increments($id);
                foreach ($fields as $field) {
                    $t->integer($field)->nullable();
                }
                $t->string('status')->nullable();
            });
        }
        foreach (['deprived', 'incomplete', 'pending_approval', 'unknown'] as $code) {
            DB::table('result_statuses')->insert(['status_code' => $code, 'is_active' => true]);
        }
        Schema::table('student_course_registrations', fn (Blueprint $t) => $t->unique(['student_id', 'course_offering_id'], 'uq_fixture_student_offering'));
        Schema::table('student_course_results', fn (Blueprint $t) => $t->unique('student_course_registration_id', 'uq_fixture_result_registration'));
        SharedCatalogueFixture::installMariaProtections();
        foreach (['course-result-symbols-phase1', 'historical-exam-approved-reconciliation'] as $package) {
            foreach (['00_preflight.sql', '01_apply.sql', '02_verify.sql'] as $file) {
                SharedCatalogueFixture::executePackage(file_get_contents(database_path('sql/'.$package.'/'.$file)));
            }
        }
        IncompleteOutcomeGuard::assertReady();
        HistoricalExamSchema::requireReady();
    }
}
