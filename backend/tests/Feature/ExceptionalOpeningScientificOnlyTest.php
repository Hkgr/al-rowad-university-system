<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AdministrativeGovernanceSchema;
use Tests\TestCase;

/**
 * Exceptional opening of a course needs the scientific VP's approval only:
 * their approval opens the course, administrative decisions are refused, and
 * the one-time command settles requests that waited on the administrative
 * office. Real HTTP + SQLite; all data is synthetic.
 *
 * Offerings 1 and 3 (college 1) are closed and have no effective teacher.
 */
final class ExceptionalOpeningScientificOnlyTest extends TestCase
{
    use AdministrativeGovernanceSchema;

    private const API = '/api/v1/vice-presidency/course-offering-exceptions';

    private const SUPER = 1;
    private const VP_ADMIN = 2;
    private const VP_SCI = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdministrativeGovernanceSchema();
        $this->seedAdministrativeGovernanceFixture();
        $this->createExceptionTables();
        DB::table('course_offerings')->update(['status' => 'closed']);
        DB::table('permissions')->insert([
            ['permission_id' => 13, 'module_id' => 1, 'permission_code' => 'course_offerings.exceptional_open.review_scientific', 'permission_name' => 'x'],
            ['permission_id' => 14, 'module_id' => 1, 'permission_code' => 'course_offerings.exceptional_open.review_administrative', 'permission_name' => 'y'],
        ]);
        DB::table('role_permissions')->insert([
            ['role_id' => 4, 'permission_id' => 13],
            ['role_id' => 2, 'permission_id' => 14],
        ]);
    }

    public function test_the_scientific_approval_alone_opens_the_course(): void
    {
        $this->request(1, offeringId: 1, withAdministrativeReview: false);

        $this->actingAsUser(self::VP_SCI);
        $this->postJson(self::API.'/1/scientific/approve')->assertOk();

        self::assertSame('open', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'));
        self::assertNotNull(DB::table('course_offering_exception_requests')->where('course_offering_exception_request_id', 1)->value('materialized_at'));
        self::assertSame('approved', (string) DB::table('course_offering_exception_requests')->where('course_offering_exception_request_id', 1)->value('status'));
        self::assertSame(['scientific'], DB::table('course_offering_exception_reviews')->where('course_offering_exception_request_id', 1)->pluck('review_authority')->all());
    }

    public function test_a_scientific_return_sends_it_back_and_opens_nothing(): void
    {
        $this->request(1, offeringId: 1, withAdministrativeReview: false);

        $this->actingAsUser(self::VP_SCI);
        $this->postJson(self::API.'/1/scientific/return', ['reason' => 'يوجد مدرس متاح'])->assertOk();

        self::assertSame('returned', (string) DB::table('course_offering_exception_requests')->where('course_offering_exception_request_id', 1)->value('status'));
        self::assertSame('closed', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'));
    }

    public function test_administrative_decisions_are_refused_and_change_nothing(): void
    {
        $this->request(1, offeringId: 1, withAdministrativeReview: true);

        $this->actingAsUser(self::VP_ADMIN);
        $this->postJson(self::API.'/1/administrative/approve')
            ->assertStatus(409)->assertJsonPath('error_code', 'exceptional_opening_administrative_review_retired');
        $this->postJson(self::API.'/1/administrative/return', ['reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('error_code', 'exceptional_opening_administrative_review_retired');

        self::assertSame('pending', (string) DB::table('course_offering_exception_reviews')->where('review_authority', 'administrative')->value('status'));
        self::assertSame('closed', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'));
    }

    public function test_a_legacy_request_with_a_pending_administrative_review_opens_on_scientific_approval(): void
    {
        $this->request(1, offeringId: 1, withAdministrativeReview: true);

        $this->actingAsUser(self::VP_SCI);
        $this->postJson(self::API.'/1/scientific/approve')->assertOk();

        self::assertSame('open', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'));
        self::assertSame('pending', (string) DB::table('course_offering_exception_reviews')->where('review_authority', 'administrative')->value('status'), 'kept as history');
    }

    public function test_command_settles_requests_that_waited_on_the_administrative_office(): void
    {
        // #1: approved scientifically, only waiting on the administrative office.
        $this->request(1, offeringId: 1, withAdministrativeReview: true, scientificStatus: 'approved');
        // #2: returned by the administrative office while the scientific review is pending.
        $this->request(2, offeringId: 3, withAdministrativeReview: true, requestStatus: 'returned', administrativeStatus: 'returned');

        Artisan::call('exceptional-openings:retire-administrative-review');
        self::assertSame('closed', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'), 'a dry run writes nothing');

        self::assertSame(1, Artisan::call('exceptional-openings:retire-administrative-review', ['--apply' => true]), '--apply needs --actor');

        Artisan::call('exceptional-openings:retire-administrative-review', ['--apply' => true, '--actor' => self::SUPER]);
        self::assertSame('open', (string) DB::table('course_offerings')->where('course_offering_id', 1)->value('status'));
        self::assertSame('submitted', (string) DB::table('course_offering_exception_requests')->where('course_offering_exception_request_id', 2)->value('status'));
        self::assertSame('closed', (string) DB::table('course_offerings')->where('course_offering_id', 3)->value('status'));
        self::assertSame(2, DB::table('course_offering_exception_events')->where('event_type', 'administrative_review_retired')->count());

        // Running it again changes nothing.
        Artisan::call('exceptional-openings:retire-administrative-review', ['--apply' => true, '--actor' => self::SUPER]);
        self::assertSame(2, DB::table('course_offering_exception_events')->where('event_type', 'administrative_review_retired')->count());
    }

    private function request(int $id, int $offeringId, bool $withAdministrativeReview, string $scientificStatus = 'pending', string $requestStatus = 'submitted', string $administrativeStatus = 'pending'): void
    {
        $offering = DB::table('course_offerings')->where('course_offering_id', $offeringId)->first();
        DB::table('course_offering_exception_requests')->insert([
            'course_offering_exception_request_id' => $id, 'course_offering_id' => $offeringId,
            'requested_by_user_id' => 6, 'reason' => 'مادة إجبارية بدون مدرس', 'status' => $requestStatus,
            'submission_version' => 1, 'current_slot' => 1, 'snapshot_course_id' => $offering->course_id,
            'snapshot_academic_program_id' => $offering->academic_program_id, 'snapshot_academic_year_id' => $offering->academic_year_id,
            'snapshot_semester_id' => $offering->semester_id, 'snapshot_department_id' => $offering->department_id,
        ]);
        $reviews = [['review_authority' => 'scientific', 'status' => $scientificStatus]];
        if ($withAdministrativeReview) {
            $reviews[] = ['review_authority' => 'administrative', 'status' => $administrativeStatus];
        }
        foreach ($reviews as $review) {
            DB::table('course_offering_exception_reviews')->insert($review + [
                'course_offering_exception_request_id' => $id, 'submission_version' => 1,
                'reviewed_by_user_id' => $review['status'] === 'approved' ? self::VP_SCI : null,
                'reviewed_at' => $review['status'] === 'approved' ? now() : null,
            ]);
        }
    }

    private function createExceptionTables(): void
    {
        Schema::create('course_offering_exception_requests', function (Blueprint $t): void {
            $t->increments('course_offering_exception_request_id');
            $t->integer('course_offering_id');
            $t->integer('requested_by_user_id');
            $t->text('reason');
            $t->string('status');
            $t->integer('submission_version');
            $t->integer('current_slot')->nullable();
            $t->integer('snapshot_course_id');
            $t->integer('snapshot_academic_program_id')->nullable();
            $t->integer('snapshot_academic_year_id');
            $t->integer('snapshot_semester_id');
            $t->integer('snapshot_department_id')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->dateTime('materialized_at')->nullable();
            $t->dateTime('superseded_at')->nullable();
            $t->string('superseded_reason', 64)->nullable();
            $t->timestamps();
        });
        Schema::create('course_offering_exception_reviews', function (Blueprint $t): void {
            $t->increments('course_offering_exception_review_id');
            $t->integer('course_offering_exception_request_id');
            $t->integer('submission_version');
            $t->string('review_authority');
            $t->string('status');
            $t->integer('reviewed_by_user_id')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('course_offering_exception_events', function (Blueprint $t): void {
            $t->increments('course_offering_exception_event_id');
            $t->integer('course_offering_exception_request_id');
            $t->string('event_type', 64);
            $t->integer('actor_user_id')->nullable();
            $t->integer('submission_version')->nullable();
            $t->text('notes')->nullable();
            $t->dateTime('created_at')->useCurrent();
        });
    }

    private function actingAsUser(int $userId): void
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }
}
