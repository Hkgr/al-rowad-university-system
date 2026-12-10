<?php

namespace Tests\Feature;

use App\Exceptions\AcademicCatalogException;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkStudentHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\StudentCompletionFixture;
use Tests\TestCase;

final class SharedMarkStudentHoldTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StudentCompletionFixture::initialize();
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'super_admin']);
    }

    private function authority(): array
    {
        return ['contract' => SharedMarkAuthority::CONTRACT, 'students' => ['S1' => ['student_id' => 1, 'academic_program_id' => 1]],
            'held_students' => ['S1' => ['proposed_status_code' => 'frozen', 'reason' => 'Explicit synthetic administrative decision']]];
    }

    public function test_explicit_freeze_preserves_programme_marks_and_history_and_replays_original_uuid(): void
    {
        $service = app(SharedMarkStudentHold::class);
        $actor = User::findOrFail(1);
        $before = DB::table('student_course_results')->get()->toJson();
        $logs = DB::table('user_activity_logs')->count();
        $r = $service->preview($actor, $this->authority());
        $this->assertSame('REVIEW_REQUIRED', $r['status']);
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $id = (string) Str::uuid();
        $result = $service->apply($actor, $r, CompletionData::hash($r), $r['expected_revision'], $id);
        $this->assertSame('STUDENTS_FROZEN', $result['status']);
        $this->assertSame(17, DB::table('students')->where('student_id', 1)->value('student_status_id'));
        $this->assertSame(1, DB::table('students')->where('student_id', 1)->value('academic_program_id'));
        $this->assertSame($before, DB::table('student_course_results')->get()->toJson());
        $afterLogs = DB::table('user_activity_logs')->count();
        $this->assertSame($result, $service->apply($actor, $r, CompletionData::hash($r), $r['expected_revision'], $id));
        $this->assertSame($afterLogs, DB::table('user_activity_logs')->count());
        $this->assertSame('VERIFIED', $service->verify($actor, $id)['status']);
    }

    public function test_open_unsettled_registration_cannot_be_bypassed_by_administrative_decision(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'open']);
        DB::table('student_course_results')->delete();
        DB::table('student_course_registrations')->where('student_course_registration_id', 1)->update(['registration_status_id' => 2]);
        $service = app(SharedMarkStudentHold::class);
        $actor = User::findOrFail(1);
        $r = $service->preview($actor, $this->authority());
        $this->assertSame('BLOCKED', $r['status']);
        $this->assertNotEmpty($r['students'][0]['registrations']);
        try {
            $service->apply($actor, $r, CompletionData::hash($r), $r['expected_revision'], (string) Str::uuid());
            $this->fail('Blocked registration must not be bypassed.');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('shared_student_hold_review_invalid', $e->errorCode);
        }
        $this->assertSame(1, DB::table('students')->where('student_id', 1)->value('student_status_id'));
        $this->assertSame(2, DB::table('student_course_registrations')->where('student_course_registration_id', 1)->value('registration_status_id'));
    }

    public function test_non_root_cannot_turn_a_source_hold_into_a_status_mutation(): void
    {
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'student_affairs']);
        $this->expectException(HttpException::class);
        app(SharedMarkStudentHold::class)->preview(User::findOrFail(1), $this->authority());
    }

    public function test_registration_change_after_review_rejects_the_status_write_without_changing_history(): void
    {
        $service = app(SharedMarkStudentHold::class);
        $actor = User::findOrFail(1);
        $r = $service->preview($actor, $this->authority());
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'open']);
        DB::table('student_course_results')->delete();
        DB::table('student_course_registrations')->where('student_course_registration_id', 1)->update(['registration_status_id' => 2]);
        $before = DB::table('student_course_registrations')->get()->toJson();
        $logs = DB::table('user_activity_logs')->count();
        try {
            $service->apply($actor, $r, CompletionData::hash($r), $r['expected_revision'], (string) Str::uuid());
            $this->fail('A reviewed freeze must not bypass a newly ongoing registration.');
        } catch (AcademicCatalogException $e) {
            $this->assertContains($e->errorCode, ['shared_student_hold_stale', 'shared_student_hold_review_changed']);
        }
        $this->assertSame(1, DB::table('students')->where('student_id', 1)->value('student_status_id'));
        $this->assertSame($before, DB::table('student_course_registrations')->get()->toJson());
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
    }
}
