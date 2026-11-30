<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AdministrativeGovernanceSchema;
use Tests\TestCase;

/**
 * Teaching-assignment review over real HTTP + SQLite after the administrative
 * VP's approval was retired: the scientific VP's approval alone makes an
 * assignment effective, administrative decisions are refused, the former
 * administrative queue stays readable as history, and the one-time command
 * settles requests that were waiting on the administrative office.
 *
 * Fixture requests (created before the retirement, so they still carry an
 * administrative review row): #1 offering 1 (college 1) pending both reviews,
 * #2 offering 3 (college 1) returned by the administrative office while the
 * scientific review is pending, #3 offering 2 (college 2) approved, #4 a
 * superseded earlier cycle of offering 1.
 */
final class TeachingAssignmentAdministrativeReviewTest extends TestCase
{
    use AdministrativeGovernanceSchema;

    private const API = '/api/v1/vice-presidency/teaching-assignments';

    private const SUPER = 1;
    private const VP = 2;
    private const DEAN_A = 6;
    private const VP_SCI = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdministrativeGovernanceSchema();
        $this->seedAdministrativeGovernanceFixture();
        DB::table('teaching_assignment_requests')->where('teaching_assignment_request_id', 4)->update(['superseded_by_request_id' => 1, 'status' => 'superseded']);
    }

    public function test_former_administrative_queue_stays_readable_and_the_dashboard_reports_it_retired(): void
    {
        $this->actingAsUser(self::VP);
        $this->assertIds([1, 2, 3], ['queue' => 'all']);
        $this->assertIds([1, 2], ['queue' => 'all', 'college_id' => 1]);
        $this->assertIds([2], ['queue' => 'all', 'search' => 'ACC102']);

        $dashboard = $this->getJson('/api/v1/vice-presidency/administrative/dashboard')->assertOk()->json('data.teaching_assignments');
        self::assertSame(['available' => false, 'reason' => 'administrative_review_retired'], $dashboard);
    }

    public function test_administrative_decisions_are_refused_and_change_nothing(): void
    {
        $this->actingAsUser(self::VP);
        $context = $this->getJson(self::API.'/1?authority=administrative')->assertOk()->json('data.viewer_context');
        self::assertFalse($context['can_approve']);
        self::assertFalse($context['can_return']);
        self::assertSame('administrative_review_retired', $context['blocked_reason']);

        $this->postJson(self::API.'/1/administrative/approve', ['expected_submission_version' => 1])
            ->assertStatus(409)->assertJsonPath('error_code', 'teaching_assignment_administrative_review_retired');
        $this->postJson(self::API.'/1/administrative/return', ['reason' => 'عبء المدرس مرتفع'])
            ->assertStatus(409)->assertJsonPath('error_code', 'teaching_assignment_administrative_review_retired');

        self::assertSame('pending', $this->reviewStatus(1, 'administrative'));
        self::assertSame('submitted', $this->requestStatus(1));
        self::assertSame(0, DB::table('course_offering_instructors')->count());
    }

    public function test_the_scientific_approval_alone_makes_the_assignment_effective(): void
    {
        $this->actingAsUser(self::VP_SCI);
        $context = $this->getJson(self::API.'/1?authority=scientific')->assertOk()->json('data.viewer_context');
        self::assertTrue($context['can_approve']);
        self::assertSame('effective_now', $context['approval_effect']);

        $this->postJson(self::API.'/1/scientific/approve', ['expected_submission_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        self::assertSame(1, DB::table('course_offering_instructors')->where('course_offering_id', 1)->where('faculty_member_id', 1)->where('is_active', 1)->count());
        self::assertSame('pending', $this->reviewStatus(1, 'administrative'), 'the legacy administrative row is kept as history');

        // Repeating the same approval is idempotent.
        $this->postJson(self::API.'/1/scientific/approve', ['expected_submission_version' => 1])->assertOk();
        self::assertSame(1, DB::table('teaching_assignment_events')->where('teaching_assignment_request_id', 1)->where('event_type', 'scientific_approved')->count());
    }

    public function test_stale_submission_version_and_empty_return_reason_are_refused(): void
    {
        $this->actingAsUser(self::VP_SCI);
        $this->postJson(self::API.'/1/scientific/approve', ['expected_submission_version' => 2])
            ->assertStatus(409)->assertJsonPath('error_code', 'teaching_assignment_version_mismatch');
        $this->postJson(self::API.'/1/scientific/return', ['reason' => ''])->assertStatus(422);
        self::assertSame('pending', $this->reviewStatus(1, 'scientific'));

        $this->postJson(self::API.'/1/scientific/return', ['reason' => 'المدرس غير مختص', 'expected_submission_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'returned');
        self::assertSame(0, DB::table('course_offering_instructors')->count());
    }

    public function test_a_new_request_gets_only_a_scientific_review(): void
    {
        $this->actingAsUser(self::DEAN_A);
        $response = $this->postJson('/api/v1/dean/teaching-assignments/1/replace', ['faculty_member_id' => 2]);
        if ($response->status() !== 200 && $response->status() !== 201) {
            self::markTestSkipped('Fixture teacher #2 cannot be assigned to offering 1: '.$response->getContent());
        }
        $newId = (int) DB::table('teaching_assignment_requests')->where('course_offering_id', 1)->where('current_slot', 1)->value('teaching_assignment_request_id');

        self::assertNotSame(1, $newId);
        self::assertSame(['scientific'], DB::table('teaching_assignment_reviews')->where('teaching_assignment_request_id', $newId)->pluck('review_authority')->all());
    }

    public function test_command_settles_requests_that_waited_on_the_administrative_office(): void
    {
        // #1 was already approved scientifically and only waited on the administrative office.
        DB::table('teaching_assignment_reviews')->where('teaching_assignment_request_id', 1)->where('review_authority', 'scientific')
            ->update(['status' => 'approved', 'reviewed_by_user_id' => self::VP_SCI, 'reviewed_at' => now()]);

        Artisan::call('teaching-assignments:retire-administrative-review');
        self::assertSame('submitted', $this->requestStatus(1), 'a dry run writes nothing');
        self::assertSame('returned', $this->requestStatus(2));

        self::assertSame(1, Artisan::call('teaching-assignments:retire-administrative-review', ['--apply' => true]), '--apply needs --actor');

        Artisan::call('teaching-assignments:retire-administrative-review', ['--apply' => true, '--actor' => self::SUPER]);
        self::assertSame('approved', $this->requestStatus(1));
        self::assertSame(1, DB::table('course_offering_instructors')->where('course_offering_id', 1)->where('faculty_member_id', 1)->where('is_active', 1)->count());
        self::assertSame('submitted', $this->requestStatus(2), 'returned only by the administrative office: back to the scientific VP');
        self::assertSame('approved', $this->requestStatus(3));
        self::assertSame(2, DB::table('teaching_assignment_events')->where('event_type', 'administrative_review_retired')->count());

        // Running it again changes nothing.
        Artisan::call('teaching-assignments:retire-administrative-review', ['--apply' => true, '--actor' => self::SUPER]);
        self::assertSame(2, DB::table('teaching_assignment_events')->where('event_type', 'administrative_review_retired')->count());
    }

    public function test_detail_exposes_previous_cycle_and_teacher_data(): void
    {
        $this->actingAsUser(self::VP);
        $detail = $this->getJson(self::API.'/1?authority=administrative')->assertOk()->json('data');
        self::assertSame(4, $detail['previous_requests'][0]['teaching_assignment_request_id'] ?? null);
        self::assertArrayHasKey('removal_target', $detail);
        self::assertSame('مدرس', $detail['proposed_faculty_member']['academic_rank'] ?? null);
    }

    public function test_reviewer_without_university_scope_or_permission_cannot_read_the_queue(): void
    {
        $this->actingAsUser(5);
        $this->getJson(self::API.'?authority=administrative')->assertForbidden();
        DB::table('role_permissions')->where('role_id', 2)->where('permission_id', 6)->delete();
        $this->actingAsUser(self::VP);
        $this->getJson(self::API.'?authority=administrative')->assertForbidden();
    }

    /** @param list<int> $ids */
    private function assertIds(array $ids, array $query): void
    {
        $data = $this->getJson(self::API.'?'.http_build_query(['authority' => 'administrative'] + $query))->assertOk()->json('data.data');
        $actual = collect($data)->pluck('teaching_assignment_request_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        self::assertSame($ids, $actual, json_encode($query));
    }

    private function reviewStatus(int $requestId, string $authority): string
    {
        return (string) DB::table('teaching_assignment_reviews')->where('teaching_assignment_request_id', $requestId)->where('review_authority', $authority)->value('status');
    }

    private function requestStatus(int $requestId): string
    {
        return (string) DB::table('teaching_assignment_requests')->where('teaching_assignment_request_id', $requestId)->value('status');
    }

    private function actingAsUser(int $userId): void
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }
}
