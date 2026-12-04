<?php

namespace Tests\Feature;

use App\Exceptions\AcademicCatalogException;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ExperimentalMarkFixture;
use Tests\TestCase;

final class ExperimentalMarkResetTest extends TestCase
{
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        ExperimentalMarkFixture::initialize();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function prepared(): array
    {
        $service = app(ExperimentalMarkReset::class);
        $actor = User::find(1);
        $review = $service->preview($actor, str_repeat('a', 64));
        $path = sys_get_temp_dir().'/codex-experimental-mark-review-'.Str::uuid().'.json';
        $this->files[] = $path;
        CompletionFiles::write($path, $review);
        // Exercise the real persisted-artifact boundary, including sorted associative keys.
        $review = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid();

        return [$service, $actor, $review, $path, $id];
    }

    private function apply(array $p): array
    {
        [$s, $a, $r, $path, $id] = $p;

        return $s->reset($a, $r, CompletionData::hash($r), $r['expected_revision'], $id, $path, hash_file('sha256', $path));
    }

    public function test_private_preview_is_read_only_and_contains_the_exact_before_image(): void
    {
        [$s, $a, $r] = $this->prepared();
        $this->assertSame([], $r['blockers']);
        $this->assertSame('REVIEW_REQUIRED', $r['status']);
        $this->assertSame('0.00', $r['backup']['student_grade_components'][0]['mark']);
        $this->assertSame('2024-01-07 12:00:00', $r['backup']['student_course_results'][0]['result_announced_at']);
        $this->assertSame(0, DB::table('user_activity_logs')->count());
        $this->assertSame($r, $s->preview($a, str_repeat('a', 64)));
    }

    public function test_reset_clears_zero_and_cached_outcome_retains_foreign_key_audit_and_returns_approvals(): void
    {
        $p = $this->prepared();
        [$s, $a, $r, , $id] = $p;
        $oldAudit = (array) DB::table('grade_audit_logs')->first();
        $oldApproval = (array) DB::table('grade_approvals')->first();
        $oldRegistration = (array) DB::table('student_course_registrations')->first();
        $result = $this->apply($p);
        $this->assertSame('EXPERIMENTAL_MARKS_CLEARED', $result['status']);
        $this->assertSame(0, DB::table('student_course_results')->count());
        $this->assertSame(1, DB::table('student_grade_components')->count());
        $this->assertNull(DB::table('student_grade_components')->value('mark'));
        $this->assertNull(DB::table('student_course_registrations')->value('result_status_id'));
        $current = (array) DB::table('student_course_registrations')->first();
        foreach (['registration_status_id', 'registration_date', 'academic_plan_version_id', 'plan_program_course_id', 'student_id', 'course_offering_id'] as $field) {
            $this->assertSame($oldRegistration[$field], $current[$field]);
        }
        $this->assertSame($oldAudit, (array) DB::table('grade_audit_logs')->where('grade_audit_log_id', 1)->first());
        $currentApproval = (array) DB::table('grade_approvals')->where('grade_approval_id', 1)->first();
        foreach (['grade_approval_id', 'course_offering_id', 'submitted_by_user_id', 'submitted_at', 'created_at'] as $field) {
            $this->assertSame($oldApproval[$field], $currentApproval[$field]);
        }
        $this->assertSame(1, DB::table('grade_approvals')->count());
        $this->assertSame(2, DB::table('grade_audit_logs')->count());
        $this->assertSame(2, DB::table('grade_approvals')->orderByDesc('grade_approval_id')->value('approval_status_id'));
        $this->assertSame('returned', DB::table('grade_part_approvals')->value('status'));
        $this->assertSame('experimental_reset', DB::table('grade_part_approval_events')->value('action'));
        $this->assertSame(1, DB::table('grade_components')->count());
        $this->assertSame('VERIFIED', $s->verify($a, $id)['status']);
        $logs = DB::table('user_activity_logs')->count();
        DB::table('academic_catalog_control')->increment('revision');
        $this->assertSame($result, $this->apply($p));
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame($result, $s->status($a, $id));
    }

    public function test_changed_review_or_current_data_does_not_clear_any_mark(): void
    {
        $p = $this->prepared();
        DB::table('student_grade_components')->update(['mark' => '18.00']);
        $this->expectException(AcademicCatalogException::class);
        try {
            $this->apply($p);
        } finally {
            $this->assertSame('18.00', DB::table('student_grade_components')->value('mark'));
            $this->assertSame(1, DB::table('student_course_results')->count());
            $this->assertSame(0, DB::table('user_activity_logs')->count());
        }
    }

    public function test_missing_or_changed_backup_is_rejected_before_writing(): void
    {
        $p = $this->prepared();
        file_put_contents($p[3], "{}\n");
        $this->expectException(AcademicCatalogException::class);
        try {
            $this->apply($p);
        } finally {
            $this->assertSame(1, DB::table('student_course_results')->count());
            $this->assertSame(0, DB::table('user_activity_logs')->count());
        }
    }

    public function test_failure_rolls_back_results_marks_cached_status_approvals_and_receipts(): void
    {
        $p = $this->prepared();
        DB::unprepared("CREATE TRIGGER reject_reset BEFORE DELETE ON student_course_results BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
        $this->expectException(QueryException::class);
        try {
            $this->apply($p);
        } finally {
            $this->assertSame('0.00', DB::table('student_grade_components')->value('mark'));
            $this->assertSame(1, DB::table('grade_audit_logs')->count());
            $this->assertSame(1, DB::table('student_course_registrations')->value('result_status_id'));
            $this->assertSame(1, DB::table('grade_approvals')->count());
            $this->assertSame(0, DB::table('user_activity_logs')->count());
        }
    }

    public function test_protected_history_and_unrecognized_result_foreign_keys_block_without_disabling_guards(): void
    {
        Schema::create('synthetic_result_reference', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('result_id');
            $t->foreign('result_id')->references('student_course_result_id')->on('student_course_results');
        });
        DB::table('synthetic_result_reference')->insert(['result_id' => 1]);
        DB::table('student_course_incomplete_cases')->insert(['incomplete_case_id' => 1]);
        $r = app(ExperimentalMarkReset::class)->preview(User::find(1), str_repeat('a', 64));
        $this->assertSame('BLOCKED', $r['status']);
        $this->assertContains('protected_academic_evidence:student_course_incomplete_cases', $r['blockers']);
        $this->assertContains('result_reference:synthetic_result_reference:result_id', $r['blockers']);
        $this->assertSame(1, DB::table('student_course_results')->count());
        $this->assertSame(0, DB::table('user_activity_logs')->count());
    }

    public function test_saved_uuid_cannot_be_reused_for_another_review(): void
    {
        $p = $this->prepared();
        $this->apply($p);
        $new = $this->prepared();
        $new[4] = $p[4];
        $this->expectException(AcademicCatalogException::class);
        $this->apply($new);
    }

    public function test_actual_command_requires_confirmation_and_fresh_private_output(): void
    {
        [$s, $a, $r, $path, $id] = $this->prepared();
        $output = sys_get_temp_dir().'/codex-reset-output-'.Str::uuid().'.json';
        $this->files[] = $output;
        $arguments = ['action' => 'reset', '--actor' => '1', '--review' => $path, '--review-sha256' => hash_file('sha256', $path),
            '--review-hash' => CompletionData::hash($r), '--expected-revision' => $r['expected_revision'], '--operation-id' => $id,
            '--output' => $output];
        $this->artisan('transcript-replacement:marks', $arguments)->assertExitCode(1);
        $this->assertFileDoesNotExist($output);
        $this->artisan('transcript-replacement:marks', $arguments + ['--confirm' => 'clear-all-experimental-marks'])->assertExitCode(0);
        $this->assertFileExists($output);
        $this->assertSame('VERIFIED', $s->verify($a, $id)['status']);
    }

    public function test_office_user_and_inactive_super_admin_are_rejected(): void
    {
        DB::table('roles')->update(['role_code' => 'exam_officer']);
        $this->expectException(HttpException::class);
        app(ExperimentalMarkReset::class)->preview(User::find(1), str_repeat('a', 64));
    }

    public function test_missing_import_schema_blocks_reset_before_experimental_marks_are_cleared(): void
    {
        Schema::drop('historical_exam_outcomes');
        $p = $this->prepared();
        $this->assertContains('historical_source_import_schema_not_ready', $p[2]['blockers']);
        $this->expectException(AcademicCatalogException::class);
        try {
            $this->apply($p);
        } finally {
            $this->assertSame(1, DB::table('student_course_results')->count());
            $this->assertSame(0, DB::table('user_activity_logs')->count());
        }
    }
}
