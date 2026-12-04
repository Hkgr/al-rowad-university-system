<?php

namespace Tests\Support;

use App\Support\HistoricalExamSchema;
use App\Support\IncompleteSchemaContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ExperimentalMarkFixture
{
    public static function initialize(): void
    {
        SharedCatalogueFixture::initialize();
        Schema::table('student_course_registrations', function (Blueprint $t) {
            $t->integer('result_status_id')->nullable();
            $t->integer('registration_status_id')->default(4);
            $t->date('registration_date')->default('2024-01-03');
            $t->integer('academic_plan_version_id')->nullable();
            $t->integer('plan_program_course_id')->nullable();
        });
        Schema::table('student_course_results', function (Blueprint $t) {
            $t->integer('result_status_id')->default(1);
            $t->timestamp('result_announced_at')->nullable();
        });
        Schema::table('student_grade_components', function (Blueprint $t) {
            $t->integer('grade_component_id')->default(1);
            $t->string('grade_status')->default('approved');
            $t->integer('entered_by_user_id')->nullable();
            $t->timestamp('entered_at')->nullable();
        });
        Schema::table('grade_approvals', function (Blueprint $t) {
            $t->integer('course_offering_id')->default(1);
            $t->integer('approval_status_id')->default(1);
            $t->integer('submitted_by_user_id')->default(1);
            $t->timestamp('submitted_at')->nullable();
            $t->integer('approved_by_user_id')->nullable();
            $t->string('approval_role')->nullable();
            $t->timestamp('approval_date')->nullable();
            $t->text('approval_notes')->nullable();
        });
        foreach (['course_offerings' => 'course_offering_id', 'grade_components' => 'grade_component_id',
            'grade_part_approvals' => 'grade_part_approval_id', 'grade_audit_logs' => 'grade_audit_log_id',
            'grade_part_approval_events' => 'grade_part_approval_event_id', 'approval_statuses' => 'approval_status_id',
            'result_statuses' => 'result_status_id'] as $name => $pk) {
            Schema::create($name, function (Blueprint $t) use ($name, $pk) {
                $t->increments($pk);
                if ($name === 'grade_audit_logs') {
                    $t->unsignedInteger('student_grade_component_id');
                    $t->foreign('student_grade_component_id')->references('student_grade_component_id')->on('student_grade_components');
                    $t->decimal('old_mark', 5, 2)->nullable();
                    $t->decimal('new_mark', 5, 2)->nullable();
                    $t->integer('changed_by_user_id');
                    $t->text('change_reason');
                    $t->timestamp('changed_at');
                } elseif ($name === 'grade_part_approvals') {
                    $t->integer('course_offering_id');
                    $t->string('component_type');
                    $t->string('status');
                    $t->integer('submission_version')->default(1);
                    $t->integer('reviewed_by_user_id')->nullable();
                    $t->timestamp('reviewed_at')->nullable();
                    $t->text('review_notes')->nullable();
                    $t->timestamps();
                } elseif ($name === 'grade_part_approval_events') {
                    $t->integer('grade_part_approval_id');
                    $t->integer('submission_version');
                    $t->string('action');
                    $t->text('old_values')->nullable();
                    $t->text('new_values');
                    $t->integer('performed_by_user_id');
                    $t->timestamp('performed_at');
                } elseif (in_array($name, ['approval_statuses', 'result_statuses'], true)) {
                    $t->string('status_code');
                    $t->boolean('is_active')->default(true);
                }
            });
        }
        DB::table('course_offerings')->insert(['course_offering_id' => 1]);
        DB::table('grade_components')->insert(['grade_component_id' => 1]);
        DB::table('result_statuses')->insert([['result_status_id' => 1, 'status_code' => 'passed'], ['result_status_id' => 2, 'status_code' => 'failed']]);
        DB::table('approval_statuses')->insert([['approval_status_id' => 1, 'status_code' => 'approved'], ['approval_status_id' => 2, 'status_code' => 'returned_for_correction']]);
        DB::table('student_course_registrations')->update(['result_status_id' => 1]);
        DB::table('student_course_results')->update(['result_announced_at' => '2024-01-07 12:00:00']);
        DB::table('grade_audit_logs')->insert(['student_grade_component_id' => 1, 'old_mark' => null, 'new_mark' => 0,
            'changed_by_user_id' => 1, 'change_reason' => 'Synthetic old audit', 'changed_at' => '2024-01-01 00:00:00']);
        DB::table('grade_part_approvals')->insert(['course_offering_id' => 1, 'component_type' => 'theoretical', 'status' => 'approved']);
        foreach (['student_course_registrations', 'student_course_results', 'student_grade_components', 'grade_approvals', 'grade_part_approvals'] as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) {
                if (DB::getDriverName() === 'sqlite') {
                    DB::unprepared('CREATE TRIGGER mark_epoch_'.$table.'_'.$op.' AFTER '.$op.' ON '.$table.' BEGIN UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1; END');
                } else {
                    DB::unprepared('CREATE TRIGGER mark_epoch_'.$table.'_'.$op.' BEFORE '.$op.' ON '.$table.' FOR EACH ROW UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1');
                }
            }
        }
        if (DB::getDriverName() === 'sqlite') {
            // SQLite readiness checks column presence only. Real definitions/triggers are tested by the isolated MariaDB fixture.
            foreach ([...HistoricalExamSchema::columns(), ...IncompleteSchemaContract::columns()] as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    Schema::create($table, fn (Blueprint $t) => $t->integer(array_key_first($columns))->nullable());
                }
                $missing = array_diff(array_keys($columns), Schema::getColumnListing($table));
                Schema::table($table, function (Blueprint $t) use ($missing) {
                    foreach ($missing as $column) {
                        $t->text($column)->nullable();
                    }
                });
            }
        }
    }
}
