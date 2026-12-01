<?php

namespace Tests\Feature;

use App\Exceptions\AcademicRequirementConfigurationException;
use App\Http\Resources\StudentAcademicTermResource;
use App\Models\Student;
use App\Models\StudentAcademicTerm;
use App\Models\User;
use App\Services\AcademicRequirementService;
use App\Services\AcademicProgressionService;
use App\Services\AcademicTermSnapshotService;
use App\Services\GradeService;
use App\Services\UserIdentityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ExamTranscriptFixture;
use Tests\TestCase;

final class TranscriptGpaUnificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ExamTranscriptFixture::install();
        $requirements = $this->createStub(AcademicRequirementService::class);
        $requirements->method('getStudentRequirementProgress')->willThrowException(new AcademicRequirementConfigurationException('Synthetic unavailable plan.'));
        $this->app->instance(AcademicRequirementService::class, $requirements);
        $identity = $this->createStub(UserIdentityService::class);
        $identity->method('documentGenerator')->willReturn(['display_name' => 'Synthetic examination officer']);
        $this->app->instance(UserIdentityService::class, $identity);
        Sanctum::actingAs(User::findOrFail(1));
    }

    public function test_same_period_repeat_has_one_weight_everywhere_and_keeps_history_without_writes(): void
    {
        $first = ExamTranscriptFixture::attempt(1, 1, 1, 50);
        $second = ExamTranscriptFixture::attempt(1, 1, 1, 64);
        $before = $this->history();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void { $queries[] = $query->sql; });
        $this->getJson('/api/v1/students/1/gpa?academic_year_id=1&semester_id=1')->assertOk()
            ->assertJsonPath('data.gpa', 2)->assertJsonPath('data.total_included_credit_hours', 3)
            ->assertJsonPath('data.included_courses_count', 1)->assertJsonPath('data.included_courses.0.registration_id', $second);
        $this->getJson('/api/v1/students/1/cgpa')->assertOk()->assertJsonPath('data.cgpa', 2);
        $transcript = $this->getJson('/api/v1/students/1/transcript')->assertOk();
        $transcript->assertJsonPath('data.terms.0.term_gpa', 2)->assertJsonPath('data.terms.0.included_credit_hours', 3)
            ->assertJsonCount(1, 'data.terms.0.courses')->assertJsonCount(1, 'data.terms.0.attempt_history')
            ->assertJsonPath('data.terms.0.attempt_history.0.registration_id', $first)
            ->assertJsonPath('data.summary.total_passed_credit_hours', 3)->assertJsonPath('data.summary.historical_attempts_count', 2);
        $this->getJson('/api/v1/students/1/exam-transcript')->assertOk()->assertJsonPath('data.exam_export.terms.0.term_gpa', 2)
            ->assertJsonPath('data.exam_export.terms.0.cumulative_gpa', 2);
        $grades = app(GradeService::class);
        $student = Student::findOrFail(1);
        self::assertSame(2.0, $grades->getGpaOverview($student)['years'][0]['year_gpa']);
        self::assertSame(1, count($grades->getGpaOverview($student)['years'][0]['semesters'][0]['courses']));
        self::assertSame(3, $grades->officialTermMetrics($student, 1, 1)['earned_hours']);
        self::assertSame(3, $grades->officialCumulativeMetrics($student)['earned_hours']);
        foreach ($queries as $sql) self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $sql);
        self::assertEquals($before, $this->history());
    }

    public function test_student_surfaces_use_the_same_current_policy_and_cannot_select_the_archived_method(): void
    {
        ExamTranscriptFixture::attempt(1, 1, 1, 50);
        ExamTranscriptFixture::attempt(1, 1, 1, 64);
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'student']);
        DB::table('users')->where('user_id', 1)->update(['student_id' => 1]);
        Sanctum::actingAs(User::findOrFail(1));
        $before = $this->history();
        $this->getJson('/api/v1/student/gpa-overview?student_id=999&calculation_policy=legacy')->assertOk()
            ->assertJsonPath('data.student.student_id', 1)->assertJsonPath('data.summary.cgpa', 2)
            ->assertJsonPath('data.timeline.0.term_gpa', 2);
        $this->getJson('/api/v1/student/transcript')->assertOk()->assertJsonPath('data.summary.cgpa', 2)
            ->assertJsonCount(1, 'data.terms.0.courses');
        self::assertEquals($before, $this->history());
        DB::table('role_permissions')->where('permission_id', 4)->delete();
        $this->getJson('/api/v1/student/gpa-overview')->assertForbidden();
    }

    public function test_later_improvement_does_not_move_marks_into_an_earlier_actual_term(): void
    {
        ExamTranscriptFixture::attempt(1, 1, 1, 50);
        ExamTranscriptFixture::attempt(1, 1, 2, 64);
        $before = $this->history();
        $terms = $this->getJson('/api/v1/students/1/exam-transcript')->assertOk()->json('data.exam_export.terms');
        self::assertEquals([1.5, 2.0], array_column($terms, 'term_gpa'));
        self::assertEquals([1.5, 2.0], array_column($terms, 'cumulative_gpa'));
        self::assertEquals([50, 64], array_map(fn ($term) => $term['courses'][0]['final_mark'], $terms));
        $student = Student::findOrFail(1);
        self::assertSame(2.0, app(GradeService::class)->getGpaOverview($student)['years'][0]['year_gpa']);
        self::assertSame(3, app(GradeService::class)->officialCumulativeMetrics($student)['earned_hours']);
        self::assertEquals($before, $this->history());
    }

    public function test_official_outcomes_pending_results_and_missing_marks_keep_their_boundaries(): void
    {
        ExamTranscriptFixture::attempt(1, 1, 1, 80);
        foreach ([2 => ['failed', null], 3 => ['deprived', 99], 4 => ['incomplete', 90], 5 => ['withdrawn', null], 6 => ['passed', null]] as $course => [$status, $mark]) {
            DB::table('courses')->insert(['course_id' => $course, 'course_code' => 'SYN-'.$course, 'course_name' => 'Synthetic '.$course, 'credit_hours' => 3]);
            ExamTranscriptFixture::attempt($course, 1, 1, $mark, $status);
        }
        DB::table('courses')->insert(['course_id' => 7, 'course_code' => 'SYN-7', 'course_name' => 'Returned approval', 'credit_hours' => 3]);
        $returned = ExamTranscriptFixture::attempt(7, 1, 1, 100);
        $offering = DB::table('student_course_registrations')->where('student_course_registration_id', $returned)->value('course_offering_id');
        DB::table('grade_approvals')->insert(['course_offering_id' => $offering, 'approval_status_id' => 2]);
        $before = $this->history();
        $gpa = $this->getJson('/api/v1/students/1/gpa?academic_year_id=1&semester_id=1')->assertOk();
        $gpa->assertJsonPath('data.gpa', 1)->assertJsonPath('data.total_included_credit_hours', 9);
        $this->getJson('/api/v1/students/1/cgpa')->assertOk()->assertJsonPath('data.cgpa', 1);
        $this->getJson('/api/v1/students/1/exam-transcript')->assertOk()->assertJsonPath('data.exam_export.terms.0.term_gpa', 1);
        self::assertEquals($before, $this->history());
    }

    public function test_canonical_identity_and_actual_credits_take_priority_over_a_colliding_display_code(): void
    {
        DB::table('courses')->where('course_id', 1)->update(['course_code' => 'COLLISION']);
        DB::table('courses')->insert(['course_id' => 2, 'course_code' => 'COLLISION', 'course_name' => 'Different canonical subject', 'credit_hours' => 4]);
        ExamTranscriptFixture::attempt(1, 1, 1, 50);
        ExamTranscriptFixture::attempt(2, 1, 1, 80);
        $this->getJson('/api/v1/students/1/gpa?academic_year_id=1&semester_id=1')->assertOk()
            ->assertJsonPath('data.gpa', 2.36)->assertJsonPath('data.total_included_credit_hours', 7)->assertJsonPath('data.included_courses_count', 2);
    }

    public function test_a_successful_retake_removes_the_subject_from_current_failure_counts_without_erasing_the_failure(): void
    {
        $failed = ExamTranscriptFixture::attempt(1, 1, 1, 40, 'failed');
        ExamTranscriptFixture::attempt(1, 1, 2, 64);
        $before = $this->history();
        $metrics = app(GradeService::class)->officialCumulativeMetrics(Student::findOrFail(1));
        self::assertSame(2.0, $metrics['cumulative_gpa']);
        self::assertSame(0, $metrics['failed_courses_count']);
        self::assertSame(3, $metrics['earned_hours']);
        self::assertSame(6, $metrics['attempted_hours']);
        $terms = $this->getJson('/api/v1/students/1/transcript')->assertOk()->json('data.terms');
        self::assertSame($failed, $terms[0]['courses'][0]['registration_id']);
        self::assertSame('F', $terms[0]['courses'][0]['letter_grade']);
        self::assertEquals($before, $this->history());
    }

    public function test_old_term_values_never_override_current_reads_even_without_the_incomplete_schema(): void
    {
        ExamTranscriptFixture::attempt(1, 1, 1, 50);
        ExamTranscriptFixture::attempt(1, 1, 1, 64);
        Schema::drop('student_course_incomplete_events');
        Schema::drop('student_course_incomplete_cases');
        Schema::table('student_academic_terms', function (Blueprint $table): void {
            foreach (['total_registered_hours', 'attempted_hours', 'earned_hours', 'finalized_by_user_id'] as $column) $table->integer($column)->nullable();
            $table->boolean('is_finalized');
            $table->dateTime('finalized_at')->nullable();
        });
        $id = DB::table('student_academic_terms')->insertGetId([
            'student_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'academic_level_id' => 1,
            'term_gpa' => 0.25, 'cumulative_gpa' => 0.25, 'total_registered_hours' => 99, 'attempted_hours' => 99, 'earned_hours' => 99,
            'is_finalized' => true, 'finalized_at' => '2025-12-01 10:00:00',
        ]);
        $term = StudentAcademicTerm::findOrFail($id)->load(['academicYear', 'semester', 'academicLevel', 'finalizedBy']);
        $before = $this->history();
        $resource = (new StudentAcademicTermResource($term))->resolve(Request::create('/synthetic'));
        self::assertSame(2.0, $resource['term_gpa']);
        self::assertSame(3, $resource['earned_hours']);
        $present = new \ReflectionMethod(AcademicTermSnapshotService::class, 'present');
        $shown = $present->invoke(app(AcademicTermSnapshotService::class), $term);
        self::assertSame(2.0, $shown['term_gpa']);
        self::assertTrue($shown['snapshot_is_historical']);
        $progression = new \ReflectionMethod(AcademicProgressionService::class, 'officialTermGpa');
        self::assertSame(2.0, $progression->invoke(app(AcademicProgressionService::class), Student::findOrFail(1), 1));
        self::assertEquals($before, $this->history());
    }

    private function history(): array
    {
        $snapshot = [];
        foreach (['students', 'courses', 'student_course_registrations', 'student_course_results', 'grade_components', 'grade_approvals', 'student_academic_terms'] as $table) {
            $snapshot[$table] = DB::table($table)->get()->toArray();
        }
        return $snapshot;
    }
}
