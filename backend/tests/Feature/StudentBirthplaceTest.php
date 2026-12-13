<?php

namespace Tests\Feature;

use App\Exceptions\AcademicRecordException;
use App\Models\Student;
use App\Services\StudentBirthplaces\BirthplaceReconciliation;
use App\Services\StudentBirthplaces\BirthplaceSource;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BirthplaceFixture;
use Tests\Support\StudentDisciplineFixture as Actors;
use Tests\TestCase;

class StudentBirthplaceTest extends TestCase
{
    private string $directory;

    private array $args;

    private array $source;

    protected function setUp(): void
    {
        parent::setUp();
        BirthplaceFixture::install();
        $this->directory = sys_get_temp_dir().'/student-birthplace-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->args = BirthplaceFixture::sourceArguments($this->directory);
        $this->source = app(BirthplaceSource::class)->prepare(...array_values($this->args));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function runBirthplaces(array $arguments): void
    {
        $code = Artisan::call('students:birthplaces', $arguments);
        self::assertSame(0, $code, Artisan::output());
    }

    public function test_exact_number_source_priority_fallback_example_and_private_persistence(): void
    {
        self::assertSame(['numbered_subjects' => 4, 'primary_precedence_decisions' => 1, 'source_conflicts' => 0, 'transcript_fallbacks' => 1], $this->source['counts']);
        self::assertSame('مكان أول اصطناعي', $this->source['rows'][0]['place_of_birth']);
        self::assertSame('مكان احتياطي اصطناعي', $this->source['rows'][1]['place_of_birth']);
        self::assertNotContains('R24019999', array_column($this->source['rows'], 'student_number'));
        self::assertCount(2, $this->source['excluded_rows']);
        CompletionFiles::write($this->directory.'/source.json', $this->source);
        self::assertSame(CompletionData::hash($this->source), CompletionData::hash(json_decode(file_get_contents($this->directory.'/source.json'), true)));
        self::assertNull(DB::table('students')->where('student_id', 11)->value('place_of_birth'));
    }

    public function test_primary_internal_conflict_is_not_resolved_by_a_secondary_value_or_name(): void
    {
        $path = $this->directory.'/conflicting-roster.xlsx';
        $hash = BirthplaceFixture::workbook($path, 'بيانات الطلاب', ['A3' => 'الرقم الجامعي', 'H3' => 'مكان الولادة',
            'A5' => 'R24010011', 'H5' => 'مكان أول', 'A6' => 'R24010011', 'H6' => 'مكان مختلف', 'A7' => '', 'B7' => 'طالب مماثل', 'H7' => 'لا يطابق بالاسم']);
        $source = app(BirthplaceSource::class)->prepare($path, $hash, $this->args['--transcript'], $this->args['--transcript-sha256']);
        $review = app(BirthplaceReconciliation::class)->preview(Actors::actor(scope: 'university'), $source);
        self::assertSame(1, $source['counts']['source_conflicts']);
        self::assertSame('source_conflict', $review['rows'][0]['reason']);
        self::assertNull(Student::findOrFail(11)->place_of_birth);
    }

    public function test_inactive_account_cannot_read_saved_results(): void
    {
        $actor = Actors::actor(scope: 'university');
        $service = app(BirthplaceReconciliation::class);
        $review = $service->preview($actor, $this->source);
        $id = (string) Str::uuid();
        $service->apply($actor, $this->source, $review, CompletionData::hash($review), '7', $id);
        DB::table('users')->where('user_id', $actor->getKey())->update(['account_status_id' => 2]);
        $this->expectException(HttpException::class);
        $service->status($actor, $id);
    }

    public function test_actual_student_creation_stores_the_optional_field_without_changing_existing_students(): void
    {
        $this->actingAs(Actors::actor(), 'sanctum');
        $before = DB::table('students')->where('student_id', 11)->first();
        $this->postJson('/api/v1/students', ['student_number' => 'R26010099', 'first_name' => 'طالب اصطناعي جديد', 'last_name' => 'عينة',
            'place_of_birth' => 'مكان جديد اصطناعي', 'academic_program_id' => 1, 'current_academic_level_id' => 1,
            'student_status_id' => 1, 'enrollment_date' => '2026-09-01'])->assertCreated()->assertJsonPath('data.place_of_birth', 'مكان جديد اصطناعي');
        self::assertEquals($before, DB::table('students')->where('student_id', 11)->first());
    }

    public function test_statement_prefill_can_export_the_full_field_but_document_edits_do_not_persist(): void
    {
        $this->actingAs(Actors::actor(), 'sanctum');
        $place = str_repeat('مكان اصطناعي ', 10);
        Student::findOrFail(11)->update(['place_of_birth' => $place]);
        $fields = $this->getJson('/api/v1/students/11/status-statement')->assertOk()->json('data.fields');
        self::assertSame($place, $fields['birth_place']);
        $fields['issue_number'] = 'SYN';
        $this->postJson('/api/v1/students/11/status-statement/pdf', $fields)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $fields['birth_place'] = 'تصحيح لهذه الوثيقة فقط';
        $this->postJson('/api/v1/students/11/status-statement/pdf', $fields)->assertOk();
        self::assertSame($place, Student::findOrFail(11)->place_of_birth);
    }

    public function test_real_student_http_edit_optional_clear_validation_scope_and_schema_guard(): void
    {
        $this->actingAs(Actors::actor(), 'sanctum');
        $before = DB::table('student_course_results')->get()->toJson();
        $this->putJson('/api/v1/students/11', ['place_of_birth' => 'مكان ولادة اصطناعي'])->assertOk()->assertJsonPath('data.place_of_birth', 'مكان ولادة اصطناعي');
        $this->getJson('/api/v1/students/11')->assertOk()->assertJsonPath('data.place_of_birth', 'مكان ولادة اصطناعي');
        $this->getJson('/api/v1/students/11/status-statement')->assertOk()->assertJsonPath('data.fields.birth_place', 'مكان ولادة اصطناعي');
        $this->putJson('/api/v1/students/12', ['place_of_birth' => 'ممنوع'])->assertForbidden();
        $this->putJson('/api/v1/students/11', ['place_of_birth' => str_repeat('ع', 256)])->assertUnprocessable();
        $this->putJson('/api/v1/students/11', ['place_of_birth' => null])->assertOk()->assertJsonPath('data.place_of_birth', null);
        Schema::table('students', fn (Blueprint $t) => $t->dropColumn('place_of_birth'));
        $this->putJson('/api/v1/students/11', ['place_of_birth' => 'لا يكتب', 'first_name' => 'لا يكتب'])->assertStatus(503);
        $this->putJson('/api/v1/students/11', ['mother_name' => 'تعديل مستقل'])->assertOk();
        $this->getJson('/api/v1/students/11/status-statement')->assertOk()->assertJsonPath('data.fields.birth_place', '');
        self::assertSame($before, DB::table('student_course_results')->get()->toJson());
    }

    public function test_preview_atomic_application_receipts_replay_verify_and_preservation(): void
    {
        $actor = Actors::actor(scope: 'university');
        DB::table('students')->where('student_id', 12)->update(['place_of_birth' => 'قيمة حالية محفوظة']);
        $service = app(BirthplaceReconciliation::class);
        $before = DB::table('student_course_results')->get()->toJson();
        $review = $service->preview($actor, $this->source);
        self::assertSame(['blocked' => 3, 'eligible' => 1, 'source_rows' => 4, 'unchanged' => 0], $review['counts']);
        self::assertSame(0, DB::table('user_activity_logs')->count());
        $id = (string) Str::uuid();
        $result = $service->apply($actor, $this->source, $review, CompletionData::hash($review), '7', $id);
        self::assertSame(1, $result['updated_students']);
        self::assertSame('PARTIAL_COMPLETED', $result['status']);
        self::assertSame('قيمة حالية محفوظة', Student::findOrFail(12)->place_of_birth);
        DB::table('academic_catalog_control')->update(['revision' => 8]);
        self::assertSame($result, $service->apply($actor, $this->source, $review, CompletionData::hash($review), '7', $id));
        self::assertSame($result, $service->status($actor, $id));
        self::assertSame('VERIFIED', $service->verify($actor, $id)['status']);
        self::assertSame(2, DB::table('user_activity_logs')->count());
        self::assertSame($before, DB::table('student_course_results')->get()->toJson());
        $changed = $review;
        $changed['rows'][0]['after'] = 'محتوى مختلف';
        $this->expectException(AcademicRecordException::class);
        $service->apply($actor, $this->source, $changed, CompletionData::hash($changed), '7', $id);
    }

    public function test_changed_review_and_missing_permission_cannot_write(): void
    {
        $service = app(BirthplaceReconciliation::class);
        $actor = Actors::actor(scope: 'university');
        $review = $service->preview($actor, $this->source);
        DB::table('students')->where('student_id', 11)->update(['phone_number' => 'concurrent-change']);
        try {
            $service->apply($actor, $this->source, $review, CompletionData::hash($review), '7', (string) Str::uuid());
            self::fail('Changed student must reject the reviewed operation.');
        } catch (AcademicRecordException $e) {
            self::assertSame('student_birthplaces_review_changed', $e->errorCode);
        }
        self::assertSame(0, DB::table('user_activity_logs')->count());
        self::assertNull(Student::findOrFail(11)->place_of_birth);
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum')->putJson('/api/v1/students/11', ['place_of_birth' => 'ممنوع'])->assertForbidden();
    }

    public function test_failure_after_first_student_rolls_back_all_writes_and_receipts(): void
    {
        $service = app(BirthplaceReconciliation::class);
        $actor = Actors::actor(scope: 'university');
        $review = $service->preview($actor, $this->source);
        DB::unprepared("CREATE TRIGGER reject_second_birthplace BEFORE UPDATE ON students WHEN NEW.student_id=12 BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
        try {
            $service->apply($actor, $this->source, $review, CompletionData::hash($review), '7', (string) Str::uuid());
            self::fail('Second write must fail.');
        } catch (QueryException $e) {
            self::assertStringContainsString('synthetic failure', $e->getMessage());
        }
        self::assertSame(0, DB::table('user_activity_logs')->count());
        self::assertSame(0, DB::table('students')->whereNotNull('place_of_birth')->count());
    }

    public function test_actual_command_persisted_source_review_explicit_apply_status_and_verify(): void
    {

        $actor = Actors::actor(scope: 'university');
        $source = $this->directory.'/source.json';
        $this->runBirthplaces(['action' => 'prepare', ...$this->args, '--output' => $source]);
        $args = [...$this->args, '--actor' => (string) $actor->getKey(), '--source' => $source, '--source-sha256' => hash_file('sha256', $source)];
        $path = $this->directory.'/review.json';
        $this->runBirthplaces(['action' => 'preview', ...$args, '--output' => $path]);
        $review = json_decode(file_get_contents($path), true);
        $id = (string) Str::uuid();
        $apply = ['action' => 'apply', ...$args, '--review' => $path, '--review-sha256' => hash_file('sha256', $path), '--review-hash' => CompletionData::hash($review), '--expected-revision' => '7', '--operation-id' => $id, '--confirm' => 'fill-reviewed-empty-birthplaces'];
        $this->runBirthplaces([...$apply, '--output' => $this->directory.'/apply.json']);
        $this->runBirthplaces([...$apply, '--output' => $this->directory.'/replay.json']);
        foreach (['status', 'verify'] as $action) {
            $this->runBirthplaces(['action' => $action, '--actor' => (string) $actor->getKey(), '--operation-id' => $id, '--output' => $this->directory.'/'.$action.'.json']);
        }
        self::assertSame(2, DB::table('user_activity_logs')->count());
        self::assertSame('VERIFIED', json_decode(file_get_contents($this->directory.'/verify.json'), true)['status']);
    }
}
