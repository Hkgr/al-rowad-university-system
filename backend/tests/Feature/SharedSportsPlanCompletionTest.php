<?php

namespace Tests\Feature;

use App\Exceptions\AcademicPlanException;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlacementSchema;
use App\Services\AcademicPlanContext;
use App\Services\CatalogCompletion\ApprovedCatalogManifest;
use App\Services\CatalogCompletion\ApprovedSharedSportsPlan;
use App\Services\CatalogCompletion\CatalogCompletionPublication;
use App\Services\GradeService;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedCatalogueProtection;
use App\Services\TranscriptReplacement\SharedSportsPlanCompletion;
use App\Support\ScientificProgramAccess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SharedSportsPlanFixture;
use Tests\TestCase;

final class SharedSportsPlanCompletionTest extends TestCase
{
    private array $targets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->targets = SharedSportsPlanFixture::initialize();
    }

    private function actor(): User
    {
        return User::findOrFail(1);
    }

    private function service(): SharedSportsPlanCompletion
    {
        return app(SharedSportsPlanCompletion::class);
    }

    private function preview(): array
    {
        return $this->service()->preview($this->actor(), $this->targets);
    }

    private function apply(array $review, ?string $id = null): array
    {
        return $this->service()->apply($this->actor(), $this->targets, $review, CompletionData::hash($review), $review['expected_revision'], $id ?? (string) Str::uuid());
    }

    public function test_new_manifest_uses_source_140_hours_without_reinterpreting_the_original_141_hour_approval(): void
    {
        $m = (new ApprovedSharedSportsPlan)->data;
        self::assertSame(140, $m['requirements']['total_credit_hours']);
        self::assertCount(51, $m['source']['rows']);
        self::assertCount(3, $m['source']['choice_budgets']);
        self::assertCount(60, $m['courses']);
        self::assertCount(9, $m['preserved_elective_alternative_ids']);
        self::assertSame(141, $m['template_values']['total_credit_hours']);
        self::assertSame(50, collect($m['requirements']['groups'])->first(fn ($g) => $g['requirement_scope'] === 'department' && $g['requirement_type'] === 'mandatory')['required_credit_hours']);
        self::assertSame(2, collect($m['source']['rows'])->firstWhere('row', 270)['credit_hours']);
        self::assertSame(141, array_sum(array_column((new ApprovedCatalogManifest)->rows('Requirements', 40), 'required_credit_hours')));
    }

    public function test_fifty_student_preview_is_read_only_and_historical_registered_results_do_not_block_it(): void
    {
        $before = DB::table('academic_catalog_control')->value('revision');
        $counts = [DB::table('academic_plan_events')->count(), DB::table('user_activity_logs')->count()];
        $r = $this->preview();
        self::assertSame('REVIEW_REQUIRED', $r['status'], json_encode($r['blockers']));
        self::assertSame([], $r['blockers']);
        self::assertCount(50, $r['students']);
        self::assertSame(50, array_sum(array_column(array_column($r['students'], 'registration_readiness'), 'historical_settled_registrations')));
        self::assertSame($before, DB::table('academic_catalog_control')->value('revision'));
        self::assertSame($counts, [DB::table('academic_plan_events')->count(), DB::table('user_activity_logs')->count()]);
    }

    public function test_publication_assignment_status_verify_and_exact_replay_preserve_history_and_other_students(): void
    {
        $before = json_encode(DB::table('student_course_results')->orderBy('student_course_result_id')->get(), JSON_THROW_ON_ERROR);
        $registrations = json_encode(DB::table('student_course_registrations')->orderBy('student_course_registration_id')->get(), JSON_THROW_ON_ERROR);
        $components = json_encode(DB::table('student_grade_components')->get(), JSON_THROW_ON_ERROR);
        $parts = json_encode(DB::table('grade_part_approvals')->get(), JSON_THROW_ON_ERROR);
        $gpa = app(GradeService::class)->calculateGpa(Student::findOrFail(2000), 1, 1);
        $source = CatalogCompletionPublication::sourceFingerprint(15);
        $old = CatalogCompletionPublication::sourceFingerprint(16);
        $r = $this->preview();
        $id = (string) Str::uuid();
        $result = $this->apply($r, $id);
        self::assertSame(50, $result['assigned_students']);
        self::assertSame(140, $result['total_credit_hours']);
        foreach ($this->targets['students'] as $s) {
            self::assertSame($result['academic_plan_version_id'], AcademicPlanContext::forStudent(Student::findOrFail($s['student_id']))->versionId);
        }
        self::assertSame(16, AcademicPlanContext::forStudent(Student::findOrFail(1040))->versionId);
        self::assertSame($before, json_encode(DB::table('student_course_results')->orderBy('student_course_result_id')->get(), JSON_THROW_ON_ERROR));
        self::assertSame($registrations, json_encode(DB::table('student_course_registrations')->orderBy('student_course_registration_id')->get(), JSON_THROW_ON_ERROR));
        self::assertSame($components, json_encode(DB::table('student_grade_components')->get(), JSON_THROW_ON_ERROR));
        self::assertSame($parts, json_encode(DB::table('grade_part_approvals')->get(), JSON_THROW_ON_ERROR));
        self::assertSame($gpa, app(GradeService::class)->calculateGpa(Student::findOrFail(2000), 1, 1));
        self::assertSame($source, CatalogCompletionPublication::sourceFingerprint(15));
        self::assertSame($old, CatalogCompletionPublication::sourceFingerprint(16));
        self::assertSame('VERIFIED', $this->service()->verify($this->actor(), $this->targets, $id)['status']);
        $counts = [DB::table('academic_plan_versions')->count(), DB::table('academic_plan_events')->count(), DB::table('student_academic_plan_assignments')->count()];
        self::assertSame($result, $this->apply($r, $id));
        self::assertSame($result, $this->service()->status($this->actor(), $this->targets, $id));
        self::assertSame($counts, [DB::table('academic_plan_versions')->count(), DB::table('academic_plan_events')->count(), DB::table('student_academic_plan_assignments')->count()]);
        $different = $r;
        $different['requirements']['total_credit_hours'] = 139;
        try {
            $this->apply($different, $id);
            self::fail('Changed replay accepted');
        } catch (AcademicPlanException $e) {
            self::assertSame('shared_sports_request_mismatch', $e->errorCode);
        }
    }

    public function test_pending_work_and_changed_revision_block_without_partial_publication(): void
    {
        $review = $this->preview();
        $before = DB::table('academic_plan_versions')->count();
        DB::table('student_registration_requests')->insert(['student_id' => 2000, 'status' => 'draft']);
        self::assertSame('BLOCKED', $this->preview()['status']);
        try {
            $this->apply($review);
            self::fail('Stale review accepted');
        } catch (AcademicPlanException $e) {
            self::assertSame('shared_sports_stale', $e->errorCode);
        }
        self::assertSame($before, DB::table('academic_plan_versions')->count());
        self::assertSame(15, AcademicPlanContext::forStudent(Student::findOrFail(2000))->versionId);
    }

    public function test_failure_after_publication_rolls_back_plan_assignments_receipts_and_epoch(): void
    {
        $r = $this->preview();
        $before = [DB::table('academic_plan_versions')->count(), DB::table('academic_plan_events')->count(), DB::table('user_activity_logs')->count(), app(AcademicCatalogTransaction::class)->revision()];
        DB::listen(function ($q) {
            if (str_starts_with($q->sql, 'insert into "academic_plan_events"') && in_array('catalog_completion_published', $q->bindings, true)) {
                throw new \RuntimeException('synthetic_publication_interruption');
            }
        });
        try {
            $this->apply($r);
            self::fail('Interruption was not reached');
        } catch (\RuntimeException $e) {
            self::assertSame('synthetic_publication_interruption', $e->getMessage());
        }
        self::assertSame($before, [DB::table('academic_plan_versions')->count(), DB::table('academic_plan_events')->count(), DB::table('user_activity_logs')->count(), app(AcademicCatalogTransaction::class)->revision()]);
        self::assertSame(15, AcademicPlanContext::forStudent(Student::findOrFail(2000))->versionId);
    }

    public function test_placement_variant_changes_only_the_two_known_hashes_and_new_manifest_is_not_a_global_bypass(): void
    {
        $base = AcademicPlacementSchema::verificationSql();
        $new = AcademicPlacementSchema::verificationSql(true);
        foreach ((new SharedCatalogueProtection)->triggers() as $name => $body) {
            preg_match("/'".$name."','courses','BEFORE','UPDATE','([a-f0-9]{64})'/", $base, $m);
            $new = str_replace(hash('sha256', SharedCatalogueProtection::normalize($body)), $m[1], $new);
        }
        self::assertSame($base, $new);
        self::assertFalse(ApprovedSharedSportsPlan::acceptsCompletion(ApprovedSharedSportsPlan::SHA256, 41));
        self::assertFalse(ApprovedSharedSportsPlan::acceptsCompletion(str_repeat('0', 64), 40));
    }

    public function test_open_offering_is_a_real_blocker_while_unrelated_identity_or_scope_changes_cannot_be_ignored(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 500)->update(['status' => 'OPEN']);
        $r = $this->preview();
        self::assertSame('BLOCKED', $r['status']);
        self::assertSame(50, $r['counts']['blocking_registrations']);
        self::assertSame('offering_not_closed', array_key_first($r['students'][0]['registration_readiness']['blocking_reasons']));
        $before = DB::table('academic_plan_versions')->count();
        try {
            $this->apply($r);
            self::fail('Blocked academic work accepted');
        } catch (AcademicPlanException$e) {
            self::assertSame('shared_sports_review_changed', $e->errorCode);
        }
        self::assertSame($before, DB::table('academic_plan_versions')->count());
        $foreign = $this->targets;
        $foreign['students'][0] = ['student_id' => 1041, 'student_number' => 'SYNTHETIC-41'];
        try {
            $this->service()->preview($this->actor(), $foreign);
            self::fail('Foreign programme accepted');
        } catch (HttpException$e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_number_change_is_not_matched_by_name_and_missing_assignment_permission_denies_all_reads(): void
    {
        DB::table('students')->where('student_id', 2000)->update(['student_number' => 'SYNTHETIC-CHANGED']);
        self::assertContains('reviewed_student_context_changed:2000', $this->preview()['blockers']);
        $permission = DB::table('permissions')->where('permission_code', ScientificProgramAccess::ASSIGN)->value('permission_id');
        DB::table('role_permissions')->where('permission_id', $permission)->delete();
        try {
            $this->preview();
            self::fail('Missing assignment permission accepted');
        } catch (HttpException$e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_actual_command_persists_a_read_only_review_and_rejects_missing_apply_confirmation(): void
    {
        $directory = sys_get_temp_dir().'/sports-plan-cli-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        try {
            CompletionFiles::write($directory.'/targets.json', $this->targets);
            $before = app(AcademicCatalogTransaction::class)->revision();
            $args = ['--actor' => '1', '--targets' => $directory.'/targets.json', '--targets-hash' => hash_file('sha256', $directory.'/targets.json'), '--output' => $directory.'/review.json'];
            self::assertSame(0, Artisan::call('transcript-replacement:shared-sports-plan', $args));
            $saved = json_decode(file_get_contents($directory.'/review.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('REVIEW_REQUIRED', $saved['status']);
            self::assertSame(140, $saved['total_credit_hours']);
            self::assertSame($before, app(AcademicCatalogTransaction::class)->revision());
            self::assertSame(1, Artisan::call('transcript-replacement:shared-sports-plan', ['action' => 'apply'] + array_replace($args, ['--output' => $directory.'/not-written.json'])));
            self::assertFileDoesNotExist($directory.'/not-written.json');
            self::assertSame($before, app(AcademicCatalogTransaction::class)->revision());
            $operation = (string) Str::uuid();
            $applyArgs = ['action' => 'apply'] + array_replace($args, ['--output' => $directory.'/application.json']) + [
                '--review' => $directory.'/review.json', '--review-sha256' => hash_file('sha256', $directory.'/review.json'),
                '--review-hash' => CompletionData::hash($saved), '--expected-revision' => $saved['expected_revision'],
                '--operation-id' => $operation, '--confirm' => 'PUBLISH_APPROVED_140_HOUR_PLAN_AND_ASSIGN_REVIEWED_STUDENTS'];
            self::assertSame(0, Artisan::call('transcript-replacement:shared-sports-plan', $applyArgs), Artisan::output());
            $applied = json_decode(file_get_contents($directory.'/application.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('PLAN_ASSIGNED', $applied['status']);
            self::assertSame(50, $applied['assigned_students']);
            self::assertSame(0, Artisan::call('transcript-replacement:shared-sports-plan', array_replace($applyArgs, ['--output' => $directory.'/replay.json'])));
            self::assertSame(file_get_contents($directory.'/application.json'), file_get_contents($directory.'/replay.json'));
        } finally {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }rmdir($directory);
        }
    }
}
