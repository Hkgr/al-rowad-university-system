<?php

namespace Tests\Feature;

use App\Exceptions\AcademicCatalogException;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Services\TranscriptReplacement\SharedCatalogueService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SharedCatalogueFixture;
use Tests\TestCase;

/** SQLite verifies transaction/replay behavior only; separate MariaDB evidence tests installed credit guards. */
final class SharedCatalogueServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SharedCatalogueFixture::initialize();
    }

    public function test_preview_does_not_write_and_used_credits_require_verified_sql_protection(): void
    {
        $r = app(SharedCatalogueService::class)->preview(User::find(1), SharedCatalogueProjectionTest::bundle());
        $this->assertSame('BLOCKED', $r['status']);
        $this->assertContains('shared_catalogue_protection_not_ready', $r['blockers']);
        $this->assertSame(0, DB::table('user_activity_logs')->count());
        $this->assertSame(3, DB::table('courses')->value('credit_hours'));
    }

    public function test_text_correction_is_atomic_replays_before_revision_checks_and_preserves_history(): void
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'البرمجة (1) C++', 'G' => '3']]);
        // Make an actual source-title correction, without changing credit/contact hours.
        DB::table('courses')->update(['course_name' => 'Programming (1) C++']);
        $service = app(SharedCatalogueService::class);
        $actor = User::find(1);
        $review = $service->preview($actor, $source);
        $this->assertSame([], $review['blockers']);
        $id = (string) Str::uuid();
        $apply = fn () => $service->apply($actor, $source, $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $result = $apply();
        $this->assertTrue($result['changed']);
        $this->assertSame('البرمجة (1) C++', DB::table('courses')->value('course_name'));
        $logs = DB::table('user_activity_logs')->count();
        $this->assertSame($result, $apply());
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame('73.00', DB::table('student_course_results')->value('final_mark'));
        $this->assertSame('0.00', DB::table('student_grade_components')->value('mark'));
        $this->assertSame(1, DB::table('program_courses')->count());
        $this->assertSame('VERIFIED', $service->verify($actor, $id)['status']);
        $this->assertSame($result, $service->status($actor, $id));
    }

    public function test_stale_review_and_changed_uuid_content_are_rejected_without_writes(): void
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
        $s = app(SharedCatalogueService::class);
        $actor = User::find(1);
        $review = $s->preview($actor, $source);
        DB::table('academic_catalog_control')->increment('revision');
        try {
            $s->apply($actor, $source, $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid());
            $this->fail();
        } catch (AcademicCatalogException $e) {
            $this->assertSame('academic_catalog_stale', $e->errorCode);
        }
        $this->assertSame(0, DB::table('user_activity_logs')->count());
        $review = $s->preview($actor, $source);
        $id = (string) Str::uuid();
        $r = $s->apply($actor, $source, $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $this->assertFalse($r['changed']);
        $logs = DB::table('user_activity_logs')->count();
        DB::table('academic_catalog_control')->increment('revision');
        $different = $s->preview($actor, $source);
        try {
            $s->apply($actor, $source, $different, CompletionData::hash($different), $different['expected_revision'], $id);
            $this->fail();
        } catch (AcademicCatalogException $e) {
            $this->assertSame('shared_catalogue_operation_content_changed', $e->errorCode);
        }
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
    }

    public function test_failure_rolls_back_origin_audit_and_receipt_and_does_not_disable_ordinary_guards(): void
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'NEW', 'D' => 'مادة اصطناعية', 'G' => '3']]);
        $s = app(SharedCatalogueService::class);
        $actor = User::find(1);
        $r = $s->preview($actor, $source);
        DB::unprepared("CREATE TRIGGER synthetic_owner_rejection BEFORE INSERT ON course_departments BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
        try {
            $s->apply($actor, $source, $r, CompletionData::hash($r), $r['expected_revision'], (string) Str::uuid());
            $this->fail();
        } catch (QueryException $e) {
            $this->assertStringContainsString('synthetic failure', $e->getMessage());
        }
        $this->assertSame(1, DB::table('courses')->count());
        $this->assertSame(0, DB::table('user_activity_logs')->count());
    }

    public function test_non_super_admin_and_inactive_accounts_are_rejected_without_requiring_new_permissions(): void
    {
        foreach (['vice_president_scientific', 'exam_officer', 'student'] as $role) {
            DB::table('roles')->update(['role_code' => $role]);
            try {
                app(SharedCatalogueService::class)->preview(User::find(1), SharedCatalogueProjectionTest::bundle());
                $this->fail();
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        DB::table('roles')->update(['role_code' => 'super_admin']);
        DB::table('account_statuses')->update(['status_code' => 'inactive']);
        $this->expectException(HttpException::class);
        app(SharedCatalogueService::class)->preview(User::find(1), SharedCatalogueProjectionTest::bundle());
    }

    public function test_unapplied_old_review_is_rejected_but_its_completed_receipt_remains_replayable(): void
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
        $s = app(SharedCatalogueService::class);
        $actor = User::find(1);
        $old = $s->preview($actor, $source);
        // Prior v4 review shape, persisted before the separate spelling-approval profile existed.
        unset($old['title_decisions_profile'], $old['proposal']['title_decisions_profile'], $old['proposal']['title_decisions']);
        $old = json_decode(CompletionData::json($old), true, flags: JSON_THROW_ON_ERROR);
        $before = CompletionData::hash($old);
        $id = (string) Str::uuid();
        try {
            $s->apply($actor, $source, $old, $before, $old['expected_revision'], $id);
            $this->fail('An unexecuted review cannot inherit the new approved titles.');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('shared_catalogue_review_changed', $e->errorCode);
        }
        $this->assertSame(0, DB::table('user_activity_logs')->count());
        $this->assertSame($before, CompletionData::hash($old));

        $savedResult = CompletionData::canonical(['operation_id' => $id, 'changed' => false, 'changes' => [],
            'history' => $old['history'], 'revision_before' => $old['expected_revision'],
            'revision_after' => $old['expected_revision'], 'status' => 'CATALOGUE_CORRECTED',
            'marks_imported' => false, 'memberships_replaced' => false]);
        app(CompletionReceipts::class)->put($actor, 'shared_catalogue_result', $id, [
            'intent' => ['actor_id' => 1, 'bundle_hash' => CompletionData::hash($source), 'review_hash' => $before,
                'expected_revision' => $old['expected_revision']], 'result' => $savedResult]);
        DB::table('academic_catalog_control')->increment('revision');
        $logCount = DB::table('user_activity_logs')->count();
        $this->assertSame($savedResult, $s->apply($actor, $source, $old, $before, $old['expected_revision'], $id));
        $this->assertSame($savedResult, $s->status($actor, $id));
        $this->assertSame('VERIFIED', $s->verify($actor, $id)['status']);
        $this->assertSame($logCount, DB::table('user_activity_logs')->count());
    }
}
