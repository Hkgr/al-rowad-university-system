<?php

namespace Tests\Support;

use App\Models\AcademicPlanVersion;
use App\Models\AcademicProgram;
use App\Models\User;
use App\Services\AcademicPlanWorkflow;
use App\Services\CatalogCompletion\ApprovedCatalogManifest;
use App\Services\CatalogCompletion\ApprovedSharedSportsPlan;
use App\Services\CatalogCompletion\CatalogCompletionPublication;
use App\Services\ScientificPlanChangeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Incident-shaped synthetic SQLite state, not a schema installer or private snapshot import. */
final class SharedSportsPlanFixture
{
    public static function initialize(bool $historical = true): array
    {
        ApprovedCatalogFixture::initialize();
        $m = (new ApprovedSharedSportsPlan)->data;
        // Seed the current origin definitions BEFORE these subjects acquire fixed memberships.
        foreach ($m['origins'] as $c) {
            $id = $c['course_id'];
            unset($c['course_id']);
            if (DB::table('courses')->where('course_id', $id)->exists()) {
                DB::table('courses')->where('course_id', $id)->update($c);
            } else {
                DB::table('courses')->insert($c + ['course_id' => $id]);
            }
        }
        DB::table('academic_programs')->where('academic_program_id', 40)->update(['program_code' => 'RU2-ES-TS']);
        foreach ([15 => ['transitional', 147, null], 16 => ['approved', 141, 15]] as $id => $p) {
            DB::table('academic_plan_versions')->insert(['academic_plan_version_id' => $id, 'academic_program_id' => 40, 'version_number' => $id - 14,
                'label' => 'Synthetic plan '.$id, 'status' => $p[0], 'calculation_policy' => $id === 15 ? 'legacy' : 'explicit_zero_v1',
                'source_version_id' => $p[2], 'total_credit_hours' => $p[1], 'created_by_user_id' => 1, 'approved_by_user_id' => $id === 16 ? 1 : null,
                'approved_at' => $id === 16 ? now() : null, 'fixed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $groups = [];
        foreach ($m['template_values']['groups'] as $g) {
            $groups[$g['requirement_scope'].':'.$g['requirement_type']] = DB::table('academic_requirement_groups')->insertGetId($g +
                ['academic_program_id' => 40, 'academic_plan_version_id' => 16, 'group_code' => 'SYN-'.$g['requirement_scope'].'-'.$g['requirement_type']], 'requirement_group_id');
        }
        foreach ($m['template_values']['courses'] as $c) {
            $key = $c['requirement_scope'].':'.$c['course_type'];
            unset($c['requirement_scope']);
            $id = DB::table('program_courses')->insertGetId($c + ['academic_program_id' => 40, 'academic_plan_version_id' => 16], 'program_course_id');
            DB::table('program_course_requirement_groups')->insert(['program_course_id' => $id, 'requirement_group_id' => $groups[$key]]);
        }
        DB::table('academic_programs')->where('academic_program_id', 40)->update(['default_academic_plan_version_id' => 16, 'plan_state' => 'ready']);
        DB::table('student_academic_plan_assignments')->insert(['student_id' => 1040, 'academic_program_id' => 40, 'academic_plan_version_id' => 16,
            'current_slot' => 1, 'assigned_by_user_id' => 1, 'assigned_at' => now(), 'reason' => 'Synthetic student outside reviewed cohort']);
        $targets = ['contract' => 'alrowad.sports-assignment-read-review.v1', 'academic_program_id' => 40, 'from_version_id' => 15, 'to_version_id' => 16, 'students' => []];
        foreach (range(0, 49) as $i) {
            $n = 'SYNTHETIC-SPORT-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            DB::table('students')->insert(['student_id' => 2000 + $i, 'academic_program_id' => 40, 'student_number' => $n]);
            DB::table('student_academic_plan_assignments')->insert(['student_id' => 2000 + $i, 'academic_program_id' => 40, 'academic_plan_version_id' => 15,
                'current_slot' => 1, 'assigned_by_user_id' => 1, 'assigned_at' => now(), 'reason' => 'Synthetic incomplete reference']);
            $targets['students'][] = ['student_id' => 2000 + $i, 'student_number' => $n];
        }
        $actual = app(ScientificPlanChangeService::class)->values(app(AcademicPlanWorkflow::class)->versionProjection(
            User::findOrFail(1), AcademicProgram::findOrFail(40), AcademicPlanVersion::findOrFail(16)));
        DB::table('academic_plan_events')->insert(['academic_program_id' => 40, 'academic_plan_version_id' => 16, 'action' => 'catalog_completion_published',
            'actor_user_id' => 1, 'created_at' => now(), 'context' => json_encode(['manifest_hash' => ApprovedCatalogManifest::SHA256, 'source_version_id' => 15,
                'source_fingerprint' => CatalogCompletionPublication::sourceFingerprint(15), 'content_fingerprint' => hash('sha256', json_encode($actual, JSON_THROW_ON_ERROR)),
                'after' => $actual], JSON_THROW_ON_ERROR)]);
        self::lifecycleReadSchema();
        if ($historical) {
            self::history();
        }

        return $targets;
    }

    private static function lifecycleReadSchema(): void
    {
        Schema::create('student_course_incomplete_cases', function (Blueprint $t) {
            $t->increments('incomplete_case_id');
            foreach (['student_course_registration_id', 'student_course_result_id', 'student_id', 'course_id', 'academic_year_id', 'semester_id', 'granted_by_user_id', 'revision'] as $f) {
                $t->integer($f);
            }
            foreach (['reason', 'requirements', 'deadline_source', 'expiry_outcome', 'state', 'calendar_snapshot', 'outcome_snapshot'] as $f) {
                $t->text($f)->nullable();
            }
            foreach (['granted_at', 'deadline_at', 'settled_at'] as $f) {
                $t->dateTime($f)->nullable();
            }$t->timestamps();
        });
        Schema::create('student_course_incomplete_events', function (Blueprint $t) {
            $t->increments('incomplete_event_id');
            $t->integer('incomplete_case_id');
            $t->integer('revision');
            $t->integer('actor_user_id')->nullable();
            foreach (['action', 'request_id', 'request_hash', 'actor_kind', 'before_values', 'after_values', 'response_snapshot'] as $f) {
                $t->text($f)->nullable();
            }$t->dateTime('performed_at');
        });
    }

    private static function history(): void
    {
        Schema::table('student_course_results', fn (Blueprint $t) => $t->dateTime('result_announced_at')->nullable());
        if (! Schema::hasTable('student_grade_components')) {
            Schema::create('student_grade_components', function (Blueprint $t) {
                $t->increments('student_grade_component_id');
                $t->integer('student_course_registration_id');
                $t->integer('grade_component_id');
                $t->decimal('obtained_mark', 6, 3)->nullable();
            });
        }
        if (! Schema::hasTable('grade_part_approvals')) {
            Schema::create('grade_part_approvals', function (Blueprint $t) {
                $t->increments('grade_part_approval_id');
                $t->integer('course_offering_id');
                $t->string('component_type');
                $t->string('status');
                $t->dateTime('approved_at')->nullable();
            });
        }
        DB::table('course_offerings')->insert(['course_offering_id' => 500, 'course_id' => 1084, 'academic_program_id' => 40, 'department_id' => 40, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'CLOSED']);
        DB::table('grade_approvals')->insert(['grade_approval_id' => 500, 'course_offering_id' => 500, 'approval_status_id' => 1]);
        foreach (range(0, 49) as $i) {
            DB::table('student_course_registrations')->insert(['student_course_registration_id' => 500 + $i, 'student_id' => 2000 + $i,
                'course_offering_id' => 500, 'registration_status_id' => 2, 'academic_plan_version_id' => 15]);
            DB::table('student_course_results')->insert(['student_course_result_id' => 500 + $i, 'student_course_registration_id' => 500 + $i, 'result_status_id' => 1, 'final_mark' => 75, 'result_announced_at' => '2025-03-01 09:00:00']);
        }
        DB::table('student_grade_components')->insert(['student_course_registration_id' => 500, 'grade_component_id' => 500, 'obtained_mark' => 0]);
        DB::table('grade_part_approvals')->insert(['course_offering_id' => 500, 'component_type' => 'theoretical', 'status' => 'approved', 'approved_at' => '2025-02-28 12:00:00']);
    }
}
