<?php

namespace Tests\Feature;

use App\Exceptions\AcademicCatalogException;
use App\Exceptions\GradeException;
use App\Exceptions\RegistrationException;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\StudentCourseResult;
use App\Models\User;
use App\Services\CourseOfferingContextService;
use App\Services\GradeService;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\HistoricalExams\HistoricalExamWorkService;
use App\Services\RegistrationService;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\ExperimentalRegistrationCorrection;
use App\Services\TranscriptReplacement\ExperimentalRegistrationReview;
use App\Services\TranscriptReplacement\RegistrationPublication;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkContinuationPublication;
use App\Services\TranscriptReplacement\SharedMarkCourseBindings;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\SharedExaminationOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SyntheticApprovedExamSources;
use Tests\Support\TranscriptReplacementFixture;

/** Real canonical services and inherited grading regressions. SQLite is not lock-scheduling evidence. */
class SharedMarkImportTest extends HistoricalExamCompletionTest
{
    private array $privateFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! str_starts_with($this->name(), 'test_historical_shared_replacement_')) {
            return;
        }
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'super_admin']);
        Schema::table('user_roles', fn (Blueprint $t) => $t->dateTime('assigned_at')->nullable());
        Schema::table('student_course_results', fn (Blueprint $t) => $t->dateTime('result_announced_at')->nullable());
        Schema::table('student_course_registrations', function (Blueprint $t) {
            $t->integer('academic_plan_version_id')->nullable();
            $t->integer('plan_program_course_id')->nullable();
        });
        Schema::table('academic_programs', fn (Blueprint $t) => $t->string('plan_state')->default('legacy'));
        Schema::table('departments', fn (Blueprint $t) => $t->string('department_code')->default('SOFTWARE'));
        Schema::table('courses', function (Blueprint $t) {
            $t->boolean('is_active')->default(true);
            $t->text('description')->nullable();
        });
        Schema::create('academic_plan_control', function (Blueprint $t) {
            $t->integer('control_id')->primary();
            $t->integer('schema_version');
            $t->boolean('is_ready');
        });
        DB::table('academic_plan_control')->insert(['control_id' => 1, 'schema_version' => 1, 'is_ready' => 1]);
        Schema::create('student_academic_plan_assignments', function (Blueprint $t) {
            $t->increments('student_academic_plan_assignment_id');
            $t->integer('student_id');
            $t->integer('academic_program_id');
            $t->integer('academic_plan_version_id');
            $t->integer('current_slot');
        });
        DB::table('registration_statuses')->insert(['registration_status_id' => 4, 'status_code' => 'completed']);
        DB::table('approval_statuses')->insert(['approval_status_id' => 2, 'status_code' => 'returned_for_correction', 'is_active' => 1]);
        DB::table('colleges')->update(['college_code' => 'FIE']);
        DB::table('courses')->where('course_id', 1)->update(['course_code' => 'BR111', 'course_name' => 'برمجة (1) C++']);
        DB::table('student_grade_components')->insert(['student_course_registration_id' => 1, 'grade_component_id' => 1, 'mark' => '20.00', 'grade_status' => 'approved']);
        DB::table('student_course_results')->insert(['student_course_registration_id' => 1, 'final_mark' => '50.00', 'result_status_id' => 1, 'result_announced_at' => '2025-12-01 10:00:00']);
        DB::table('student_course_registrations')->where('student_course_registration_id', 1)->update(['result_status_id' => 1]);
        DB::table('grade_approvals')->insert(['course_offering_id' => 1, 'approval_status_id' => 1]);
        SyntheticApprovedExamSources::schema();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->privateFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    protected function path(string $suffix): string
    {
        $path = sys_get_temp_dir().'/codex-shared-mark-'.Str::uuid().$suffix;
        $this->privateFiles[] = $path;

        return $path;
    }

    protected function prepared(array $replace = [], ?array $currentRows = null, array $plans = []): array
    {
        $workbook = $this->path('.xlsm');
        $rows = $replace + [
            2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S1', 'K' => '30', 'Q' => '50', 'R' => '80', 'S' => 'ناجح'],
            3 => ['D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S1'],
        ];
        foreach ($rows as &$row) {
            if (isset($row['Q']) && ! array_key_exists('L', $row)) {
                $row += ['L' => $row['Q'], 'M' => null, 'N' => null, 'O' => null, 'P' => null];
            }
        }
        unset($row);
        $hash = TranscriptReplacementFixture::writeShared($workbook, $rows, false, $plans + [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']], $currentRows);
        $bundle = app(SharedExamWorkbookSource::class)->prepare($workbook, $hash);
        $source = $this->path('-source.json');
        CompletionFiles::write($source, $bundle);
        $bundle = json_decode(file_get_contents($source), true, flags: JSON_THROW_ON_ERROR);
        $reset = app(ExperimentalMarkReset::class);
        $actor = User::findOrFail(1);
        $resetReview = $reset->preview($actor, CompletionData::hash($bundle));
        $backup = $this->path('-reset-review.json');
        CompletionFiles::write($backup, $resetReview);
        $resetId = (string) Str::uuid();
        $reset->reset($actor, $resetReview, CompletionData::hash($resetReview), $resetReview['expected_revision'], $resetId, $backup, hash_file('sha256', $backup));
        $service = app(SharedMarkImport::class);
        $review = $service->preview($actor, $bundle, $resetId);
        $path = $this->path('-import-review.json');
        CompletionFiles::write($path, $review);
        $review = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $artifacts = [['name' => 'source', 'path' => $source, 'sha256' => hash_file('sha256', $source)],
            ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)]];

        return [$service, $actor, $bundle, $review, (string) Str::uuid(), $artifacts, $workbook];
    }

    protected function applyPrepared(array $p): array
    {
        [$s, $actor, $bundle, $r, $id, $files] = $p;

        return $s->apply($actor, $bundle, $r, CompletionData::hash($r), $r['expected_revision'], $id, $files);
    }

    protected function approvedReview(array $p, array $decisions = []): array
    {
        $decisions += ['contract' => SharedMarkAuthorityCompiler::DECISIONS,
            'bundle_hash' => CompletionData::hash($p[2]), 'plan_is_authoritative' => true,
            'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []];
        $state = app(ExamDatabase::class)->read($p[1]);
        $authority = app(SharedMarkAuthorityCompiler::class)->compile($p[2], $state, $decisions, str_repeat('b', 64));
        $review = $p[0]->preview($p[1], $p[2], $p[3]['reset_operation_id'], $authority);
        $path = $this->path('-approved-review.json');
        CompletionFiles::write($path, $review);
        $p[3] = $review;
        $p[5][1] = ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)];

        return [$p, $authority];
    }

    private function registrationCorrectionFixture(string $status = 'registered', array $sourceOverrides = []): array
    {
        if (! Schema::hasTable('student_statuses')) {
            Schema::create('student_statuses', function (Blueprint $t) {
                $t->increments('student_status_id');
                $t->string('status_code');
            });
        }
        DB::table('student_statuses')->updateOrInsert(['student_status_id' => 1], ['status_code' => 'active']);
        if (! Schema::hasColumn('students', 'student_status_id')) {
            Schema::table('students', fn (Blueprint $t) => $t->integer('student_status_id')->default(1));
        }
        if (! Schema::hasColumn('registration_statuses', 'is_active')) {
            Schema::table('registration_statuses', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        }
        if (! DB::table('registration_statuses')->where('status_code', 'dropped')->exists()) {
            DB::table('registration_statuses')->insert(['status_code' => 'dropped', 'is_active' => 1]);
        }
        if (! Schema::hasColumn('student_course_registrations', 'created_at')) {
            Schema::table('student_course_registrations', fn (Blueprint $t) => $t->timestamps());
        }
        DB::table('student_course_registrations')->where('student_course_registration_id', 2)->update(['created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00', 'registration_status_id' => $status === 'completed' ? 4 : 1]);
        DB::table('courses')->insert(['course_id' => 2, 'course_code' => 'BR112', 'course_name' => 'برمجة (2) C++', 'credit_hours' => 3, 'is_active' => 1]);
        DB::table('course_departments')->insert(['course_id' => 2, 'department_id' => 1]);
        DB::table('program_courses')->insert(['program_course_id' => 2, 'academic_program_id' => 1, 'course_id' => 2, 'is_active' => 1]);
        DB::table('program_course_requirement_groups')->insert(['program_course_id' => 2, 'requirement_group_id' => 1]);
        DB::table('course_offerings')->insert(['course_offering_id' => 2, 'course_id' => 2, 'academic_program_id' => 1, 'department_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'closed']);
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => 3, 'student_id' => 1, 'course_offering_id' => 2, 'registration_status_id' => 4]);
        DB::table('student_grade_components')->insert(['student_course_registration_id' => 2, 'grade_component_id' => 1, 'mark' => null, 'grade_status' => 'approved']);
        $p = $this->prepared($sourceOverrides + [3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR112', 'H' => 'برمجة (2) C++', 'I' => 'S1', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']], []);
        [$p, $authority] = $this->approvedReview($p);
        $this->applyPrepared($p);
        $publisher = app(SharedMarkPublication::class);
        $review = $publisher->preview($p[1], $p[4]);
        $publication = (string) Str::uuid();
        $publisher->approve($p[1], $review, CompletionData::hash($review), $review['expected_revision'], $publication);
        $r = (array) DB::table('student_course_registrations')->where('student_course_registration_id', 2)->first();
        $s = (array) DB::table('students')->where('student_id', 2)->first();
        $o = (array) DB::table('course_offerings')->where('course_offering_id', 1)->first();
        $c = (array) DB::table('courses')->where('course_id', 1)->first();
        $subset = fn ($row, $keys) => array_intersect_key($row, array_flip($keys));
        $manifest = ['contract' => ExperimentalRegistrationReview::MANIFEST, 'source_hash' => CompletionData::hash($p[2]),
            'authority_hash' => CompletionData::hash($authority), 'current_enrollment_hash' => CompletionData::hash([]), 'previous_approval_operation_id' => $publication,
            'reason' => 'Synthetic approved experimental registration repair', 'registrations' => [['registration_id' => 2, 'classification' => 'STUDENT_ABSENT_FROM_SOURCE',
                'expected_registration' => $r, 'expected_student' => $subset($s, ['student_id', 'student_number', 'academic_program_id', 'student_status_id', 'deleted_at']),
                'expected_offering' => $subset($o, ['course_offering_id', 'course_id', 'department_id', 'academic_program_id', 'academic_year_id', 'semester_id']),
                'expected_course' => $subset($c, ['course_id', 'course_code', 'course_name', 'credit_hours', 'is_active'])]]];

        return [$p, $authority, $publication, $manifest];
    }

    public static function correctionStatuses(): array
    {
        return [['registered'], ['completed']];
    }

    #[DataProvider('correctionStatuses')]
    public function test_historical_shared_replacement_registration_correction_preserves_history_and_unlocks_separate_continuation(string $status): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture($status);
        $service = app(ExperimentalRegistrationCorrection::class);
        $before = [DB::table('student_course_results')->get()->toJson(), DB::table('student_grade_components')->get()->toJson(), DB::table('students')->get()->toJson(), DB::table('grade_approvals')->get()->toJson()];
        $logs = DB::table('user_activity_logs')->count();
        $review = $service->preview($p[1], $manifest, $p[2], $authority, []);
        $this->assertSame('REVIEW_REQUIRED', $review['status']);
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $id = (string) Str::uuid();
        $saved = $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $this->assertSame(1, $saved['voided_registrations']);
        $this->assertSame($before, [DB::table('student_course_results')->get()->toJson(), DB::table('student_grade_components')->get()->toJson(), DB::table('students')->get()->toJson(), DB::table('grade_approvals')->get()->toJson()]);
        $this->assertSame('VERIFIED', $service->verify($p[1], $id)['status']);
        $this->assertSame('VERIFIED', app(SharedMarkPublication::class)->verify($p[1], $publication)['status']);
        $logs = DB::table('user_activity_logs')->count();
        DB::table('academic_catalog_control')->increment('revision');
        $this->assertSame($saved, $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], $id));
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $next = app(SharedMarkContinuationPublication::class);
        $fresh = $next->preview($p[1], $publication, $id);
        $this->assertCount(1, $fresh['eligible_offerings']);
        $this->assertSame(1, $fresh['eligible_offerings'][0]['course_offering_id']);
        $nextId = (string) Str::uuid();
        $published = $next->approve($p[1], $fresh, CompletionData::hash($fresh), $fresh['expected_revision'], $nextId);
        $this->assertSame(2, $published['approved_offerings']);
        $this->assertSame(1, $published['newly_approved_offerings']);
        $this->assertSame('VERIFIED', app(SharedMarkPublication::class)->verify($p[1], $nextId)['status']);
        $this->assertSame($before[0], DB::table('student_course_results')->get()->toJson());
        $this->assertSame($before[1], DB::table('student_grade_components')->get()->toJson());
        $this->assertSame(2.88, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['gpa']);
    }

    public function test_historical_shared_replacement_registration_correction_protects_current_enrollment_and_unknown_source_marks(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $current = [['row' => 2, 'student_number' => 'S2', 'course_code' => 'BR111', 'year' => '2025-2026']];
        $manifest['current_enrollment_hash'] = CompletionData::hash($current);
        $review = app(ExperimentalRegistrationCorrection::class)->preview($p[1], $manifest, $p[2], $authority, $current);
        $this->assertSame('BLOCKED', $review['status']);
        $this->assertContains('not_a_reviewed_source_exclusion', $review['actions'][0]['blockers']);
        $this->assertSame(1, DB::table('student_course_registrations')->where('student_course_registration_id', 2)->value('registration_status_id'));
    }

    public static function protectedSourceResults(): array
    {
        return [['غير متقدم'], ['TC']];
    }

    #[DataProvider('protectedSourceResults')]
    public function test_historical_shared_replacement_registration_correction_rejects_source_absence_and_equivalence_as_cleanup(string $result): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture('registered', [4 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S2', 'K' => '', 'R' => $result, 'S' => $result]]);
        $review = app(ExperimentalRegistrationCorrection::class)->preview($p[1], $manifest, $p[2], $authority, []);
        $this->assertSame('BLOCKED', $review['status']);
        $this->assertContains('not_a_reviewed_source_exclusion', $review['actions'][0]['blockers']);
        $this->assertFalse(DB::table('student_course_results')->where('student_course_registration_id', 2)->exists());
    }

    public function test_historical_shared_replacement_registration_correction_changed_uuid_content_and_receipt_tampering_fail(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $service = app(ExperimentalRegistrationCorrection::class);
        $review = $service->preview($p[1], $manifest, $p[2], $authority, []);
        $id = (string) Str::uuid();
        $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $changed = $manifest;
        $changed['reason'] = 'Different intended correction';
        try {
            $service->apply($p[1], $changed, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], $id);
            $this->fail('UUID content changed');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('experimental_registration_operation_content_changed', $e->errorCode);
        }
        $event = DB::table('user_activity_logs')->where('action_code', 'student_completion.experimental_registration_voided')->first();
        $v = json_decode($event->description, true, flags: JSON_THROW_ON_ERROR);
        $v['value']['components_hash'] = str_repeat('0', 64);
        DB::table('user_activity_logs')->where('activity_log_id', $event->activity_log_id)->update(['description' => CompletionData::json($v)]);
        $this->assertSame('CHANGED', app(SharedMarkPublication::class)->verify($p[1], $publication)['status']);
    }

    public function test_historical_shared_replacement_registration_correction_stale_and_authorization_loss_never_write(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $service = app(ExperimentalRegistrationCorrection::class);
        $review = $service->preview($p[1], $manifest, $p[2], $authority, []);
        $id = (string) Str::uuid();
        DB::table('academic_catalog_control')->increment('revision');
        try {
            $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], $id);
            $this->fail('Stale correction wrote');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('experimental_registration_stale', $e->errorCode);
        }
        $this->assertFalse(DB::table('user_activity_logs')->where('action_code', 'student_completion.experimental_registration_result')->exists());
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'exam_officer']);
        try {
            $service->status($p[1], $id);
            $this->fail('Read without root authority');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(1, DB::table('student_course_registrations')->where('student_course_registration_id', 2)->value('registration_status_id'));
    }

    public function test_historical_shared_replacement_registration_correction_rejects_reinterpreted_source_authority(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $changed = $authority;
        $changed['preparation_note'] = 'Different intended source interpretation';
        $manifest['authority_hash'] = CompletionData::hash($changed);
        $this->expectException(AcademicCatalogException::class);
        $this->expectExceptionMessage('Experimental registration correction stopped');
        app(ExperimentalRegistrationCorrection::class)->preview($p[1], $manifest, $p[2], $changed, []);
    }

    public function test_historical_shared_replacement_registration_correction_cannot_be_reactivated_as_an_ordinary_drop(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $service = app(ExperimentalRegistrationCorrection::class);
        $review = $service->preview($p[1], $manifest, $p[2], $authority, []);
        $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid());
        $method = new \ReflectionMethod(RegistrationService::class, 'findReactivatableRegistration');
        $this->expectException(RegistrationException::class);
        $method->invoke(app(RegistrationService::class), 2, 1);
    }

    public function test_historical_shared_replacement_registration_correction_failure_rolls_back_status_and_row_receipts(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $service = app(ExperimentalRegistrationCorrection::class);
        $review = $service->preview($p[1], $manifest, $p[2], $authority, []);
        $before = DB::table('student_course_registrations')->get()->toJson();
        $logs = DB::table('user_activity_logs')->count();
        $injected = false;
        DB::listen(function ($q) use (&$injected) {
            if (! $injected && str_starts_with(strtolower($q->sql), 'insert into "user_activity_logs"')) {
                $injected = true;
                throw new \RuntimeException('Synthetic failure after registration write');
            }
        });
        try {
            $service->apply($p[1], $manifest, $p[2], $authority, [], $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid());
            $this->fail('Synthetic failure not raised');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic failure after registration write', $e->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame($before, DB::table('student_course_registrations')->get()->toJson());
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
    }

    public function test_historical_shared_replacement_registration_correction_command_uses_persisted_artifacts_and_separate_approval(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        $authorityPath = $this->path('-correction-authority.json');
        CompletionFiles::write($authorityPath, $authority);
        $manifest['source_file_sha256'] = hash_file('sha256', $p[5][0]['path']);
        $manifest['authority_file_sha256'] = hash_file('sha256', $authorityPath);
        $manifestPath = $this->path('-correction-targets.json');
        CompletionFiles::write($manifestPath, $manifest);
        $args = ['--actor' => '1', '--manifest' => $manifestPath, '--manifest-sha256' => hash_file('sha256', $manifestPath),
            '--source' => $p[5][0]['path'], '--source-sha256' => $manifest['source_file_sha256'],
            '--authority' => $authorityPath, '--authority-sha256' => $manifest['authority_file_sha256'], '--workbook' => $p[6]];
        $reviewPath = $this->path('-correction-live-review.json');
        $before = DB::table('user_activity_logs')->count();
        $this->assertSame(0, Artisan::call('transcript-replacement:experimental-registrations', $args + ['action' => 'preview', '--output' => $reviewPath]), Artisan::output());
        $this->assertSame($before, DB::table('user_activity_logs')->count());
        $review = json_decode(file_get_contents($reviewPath), true, flags: JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid();
        $apply = $args + ['action' => 'apply', '--review' => $reviewPath, '--review-sha256' => hash_file('sha256', $reviewPath),
            '--review-hash' => CompletionData::hash($review), '--expected-revision' => $review['expected_revision'], '--operation-id' => $id,
            '--confirm' => 'void-reviewed-empty-experimental-registrations'];
        $savedPath = $this->path('-correction-result.json');
        $this->assertSame(0, Artisan::call('transcript-replacement:experimental-registrations', $apply + ['--output' => $savedPath]), Artisan::output());
        $replayPath = $this->path('-correction-replay.json');
        $this->assertSame(0, Artisan::call('transcript-replacement:experimental-registrations', $apply + ['--output' => $replayPath]), Artisan::output());
        $this->assertSame(file_get_contents($savedPath), file_get_contents($replayPath));
        foreach (['status', 'verify'] as $action) {
            $this->assertSame(0, Artisan::call('transcript-replacement:experimental-registrations', ['action' => $action, '--actor' => '1', '--operation-id' => $id, '--output' => $this->path('-'.$action.'.json')]), Artisan::output());
        }
        $this->assertSame(2, DB::table('grade_approvals')->where('course_offering_id', 1)->value('approval_status_id'));
        $approvalPath = $this->path('-continuation.json');
        $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', ['action' => 'approval-preview', '--actor' => '1', '--previous-approval-operation-id' => $publication,
            '--registration-correction-operation-id' => $id, '--output' => $approvalPath]), Artisan::output());
        $next = json_decode(file_get_contents($approvalPath), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(1, $next['eligible_offerings']);
    }

    public function test_historical_shared_replacement_registration_correction_never_treats_zero_as_empty(): void
    {
        [$p, $authority, $publication, $manifest] = $this->registrationCorrectionFixture();
        DB::table('student_grade_components')->where('student_course_registration_id', 2)->update(['mark' => '0.00']);
        // A current, independently captured publication baseline still cannot authorize a populated component.
        $this->expectException(AcademicCatalogException::class);
        app(ExperimentalRegistrationCorrection::class)->preview($p[1], $manifest, $p[2], $authority, []);
    }

    public function test_historical_shared_replacement_approved_binding_cannot_replace_the_canonical_student_relationship(): void
    {
        DB::table('courses')->insert(['course_id' => 10, 'course_code' => 'EXPLICIT-HIST10', 'course_name' => 'برمجة (1) C++',
            'credit_hours' => 3, 'is_active' => 1]);
        DB::table('course_departments')->insert(['course_id' => 10, 'department_id' => 1]);
        $p = $this->prepared();
        $state = app(ExamDatabase::class)->read($p[1]);
        $source = $p[2]['marks'][0];
        $program = (array) DB::table('academic_programs')->where('academic_program_id', 1)->first();
        $dept = (array) DB::table('departments')->where('department_id', $program['department_id'])->first();
        $target = SharedMarkAuthority::course((array) DB::table('courses')->where('course_id', 10)->first());
        $decision = ['contract' => SharedMarkAuthorityCompiler::BINDING_DECISIONS, 'source_holds' => [],
            'course_bindings' => [$source['reference']['row'] => ['action' => 'REUSE_ORIGIN', 'source_reference' => $source['reference'],
                'source_row_hash' => $source['row_hash'], 'student_id' => 1, 'academic_program_id' => 1,
                'program_context' => ['academic_program_id' => 1, 'department_id' => (int) $dept['department_id'], 'college_id' => (int) $dept['college_id']],
                'target' => $target, 'target_contexts' => SharedMarkCourseBindings::contexts($state, 10)]]];
        $before = [DB::table('program_courses')->get()->toJson(), DB::table('student_course_results')->get()->toJson(), DB::table('user_activity_logs')->count()];
        [$prepared] = $this->approvedReview($p, $decision);
        $this->assertSame(10, $prepared[3]['proposal']['intents'][0]['target']['course_id']);
        $this->assertSame('HELD', $prepared[3]['proposal']['intents'][0]['selection']);
        $this->assertSame(1, $prepared[3]['proposal']['counts']['selected_contexts']); // Independent source remains available.
        $this->assertContains('manual_recording_relationship_missing', $prepared[3]['proposal']['intents'][0]['blockers']);
        $this->assertSame($before, [DB::table('program_courses')->get()->toJson(), DB::table('student_course_results')->get()->toJson(), DB::table('user_activity_logs')->count()]);
    }

    public function test_historical_shared_replacement_actual_commands_prepare_preflight_reset_import_and_recover(): void
    {
        if (! Schema::hasColumn('students', 'enrollment_date')) {
            Schema::table('students', fn (Blueprint $t) => $t->date('enrollment_date')->nullable());
        }
        DB::table('students')->where('student_id', 2)->update(['enrollment_date' => '2023-12-10']);
        $p = $this->prepared([3 => ['B' => null, 'E' => '5', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        $state = app(ExamDatabase::class)->read($p[1]);
        $state['student_statuses'] = [['student_status_id' => 1, 'status_code' => 'active']];
        $snapshot = $this->path('-synthetic.sql');
        $sql = '';
        foreach ($state as $table => $rows) {
            if (! is_array($rows) || $rows === [] || ! is_array($rows[0] ?? null)) {
                continue;
            }
            foreach ($rows as $row) {
                $quote = fn ($v) => $v === null ? 'NULL' : "'".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $v)."'";
                $sql .= 'INSERT INTO `'.$table.'` (`'.implode('`,`', array_keys($row)).'`) VALUES ('.implode(',', array_map($quote, array_values($row))).");\n";
            }
        }
        file_put_contents($snapshot, $sql); // Data-only parser fixture; never executed as SQL.
        $decisions = $this->path('-decisions.json');
        CompletionFiles::write($decisions, ['contract' => SharedMarkAuthorityCompiler::DECISIONS,
            'bundle_hash' => CompletionData::hash($p[2]), 'plan_is_authoritative' => true,
            'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => ['3' => '2025-2026'],
            'enrollment_anchor_years' => ['S2' => '2023-2024']]);
        $authority = $this->path('-authority.json');
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame(0, Artisan::call('transcript-replacement:prepare-mark-authority', [
            '--source' => $p[5][0]['path'], '--source-hash' => $p[5][0]['sha256'], '--snapshot' => $snapshot,
            '--snapshot-hash' => hash_file('sha256', $snapshot), '--decisions' => $decisions,
            '--decisions-hash' => hash_file('sha256', $decisions), '--output' => $authority]), Artisan::output());
        $this->assertSame(0, $queries, 'Local preparation must not connect or issue a database query.');
        DB::table('student_course_results')->insert(['student_course_registration_id' => 1, 'final_mark' => '40.00', 'result_status_id' => 1]);
        DB::table('grade_approvals')->update(['approval_status_id' => 1]);
        $base = ['--actor' => '1', '--source' => $p[5][0]['path'], '--source-hash' => $p[5][0]['sha256'], '--workbook' => $p[6]];
        $auth = ['--authority' => $authority, '--authority-hash' => hash_file('sha256', $authority)];
        $preflight = $this->path('-preflight.json');
        $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', $base + $auth + ['action' => 'preflight', '--output' => $preflight]), Artisan::output());
        $before = app(ExperimentalMarkReset::class)->preview($p[1], CompletionData::hash($p[2]));
        $backup = $this->path('-before-reset.json');
        CompletionFiles::write($backup, $before);
        $resetId = (string) Str::uuid();
        $this->assertSame(0, Artisan::call('transcript-replacement:marks', ['action' => 'reset', '--actor' => '1',
            '--review' => $backup, '--review-sha256' => hash_file('sha256', $backup), '--review-hash' => CompletionData::hash($before),
            '--expected-revision' => $before['expected_revision'], '--operation-id' => $resetId,
            '--import-preflight' => $preflight, '--import-preflight-sha256' => hash_file('sha256', $preflight),
            '--confirm' => 'clear-all-experimental-marks', '--output' => $this->path('-reset-result.json')]), Artisan::output());
        $reviewFile = $this->path('-live-review.json');
        $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', $base + $auth + [
            'action' => 'preview', '--reset-operation-id' => $resetId, '--output' => $reviewFile]), Artisan::output());
        $review = json_decode(file_get_contents($reviewFile), true, flags: JSON_THROW_ON_ERROR);
        $anchored = array_values(array_filter($review['proposal']['intents'], fn ($i) => $i['source_reference']['row'] === 3))[0];
        $this->assertSame(1, $anchored['context']['academic_year_id']);
        $this->assertNull($anchored['source_year']);
        $operation = (string) Str::uuid();
        $args = $base + ['action' => 'apply', '--review' => $reviewFile, '--review-sha256' => hash_file('sha256', $reviewFile),
            '--review-hash' => CompletionData::hash($review), '--expected-revision' => $review['expected_revision'],
            '--operation-id' => $operation, '--confirm' => 'import-reviewed-results-leave-held-rows'];
        $sourceBefore = hash_file('sha256', $p[5][0]['path']);
        $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', $args + ['--output' => $this->path('-result.json')]), Artisan::output());
        $logs = DB::table('user_activity_logs')->count();
        $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', $args + ['--output' => $this->path('-replayed-result.json')]), Artisan::output());
        foreach (['status', 'verify'] as $action) {
            $this->assertSame(0, Artisan::call('transcript-replacement:import-marks', ['action' => $action, '--actor' => '1',
                '--operation-id' => $operation, '--output' => $this->path('-'.$action.'.json')]), Artisan::output());
        }
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame($sourceBefore, hash_file('sha256', $p[5][0]['path']));
        $this->assertSame(2, DB::table('student_course_results')->count());
    }

    public function test_historical_shared_replacement_approved_ties_keep_source_attempts_and_one_official_result(): void
    {
        $rows = [2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S1', 'K' => '39', 'L' => '31', 'Q' => '31', 'R' => '70', 'S' => 'راسب'],
            3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
                'I' => 'S1', 'K' => '34', 'L' => '36', 'Q' => '36', 'R' => '70', 'S' => 'ناجح']];
        [$p] = $this->approvedReview($this->prepared($rows));
        $this->assertSame(SharedMarkImport::APPROVED_REVIEW, $p[3]['contract']);
        $result = $this->applyPrepared($p);
        $this->assertSame(1, $result['imported_results']);
        $this->assertSame(1, DB::table('student_course_results')->count());
        $outcome = json_decode(DB::table(HistoricalExamSchema::OUTCOMES)->value('after_values'), true)['shared_source_outcome'];
        $this->assertSame(SharedExaminationOutcome::REVIEWED_CONTRACT, $outcome['contract']);
        $this->assertCount(2, $outcome['source_attempts']);
        $this->assertSame('passed', $outcome['canonical_outcome']);
        $this->assertSame(3400, $outcome['coursework_cents']);
        $this->assertSame(3600, $outcome['examination_cents']);
        $this->assertSame('VERIFIED', $p[0]->verify($p[1], $p[4])['status']);
        $this->assertSame($result, $this->applyPrepared($p));
        $this->assertSame(1, DB::table(HistoricalExamSchema::OUTCOMES)->count());
        $this->assertSame(0, DB::table('student_grade_components')->whereNotNull('mark')->count());
        $snapshot = HistoricalOutcomeGuard::snapshot(1);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 1)->first();
        foreach (['outcome', 'coursework', 'reference', 'duplicate'] as $tamper) {
            $changed = $outcome;
            if ($tamper === 'outcome') {
                $changed['source_attempts'][1]['source_values']['outcome'] = 'ناجح';
            } elseif ($tamper === 'coursework') {
                $changed['source_attempts'][1]['coursework_cents'] = 100;
            } elseif ($tamper === 'reference') {
                $changed['source_attempts'][1]['source_reference']['workbook_sha256'] = str_repeat('f', 64);
            } else {
                $changed['source_attempts'][] = $changed['source_attempts'][0];
            }
            $this->assertFalse(SharedExaminationOutcome::valid($changed, $snapshot, $offering), $tamper);
        }
    }

    public function test_historical_shared_replacement_student_hold_excludes_marks_without_faking_a_status_change(): void
    {
        if (! Schema::hasTable('student_statuses')) {
            Schema::create('student_statuses', function (Blueprint $t) {
                $t->integer('student_status_id');
                $t->string('status_code');
            });
        }
        DB::table('student_statuses')->insert(['student_status_id' => 71, 'status_code' => 'active']);
        if (! Schema::hasColumn('students', 'student_status_id')) {
            Schema::table('students', fn (Blueprint $t) => $t->integer('student_status_id')->nullable());
        }
        DB::table('students')->where('student_id', 1)->update(['student_status_id' => 71]);
        $p = $this->prepared([3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        [$p] = $this->approvedReview($p, ['held_students' => ['S1' => ['proposed_status_code' => 'frozen', 'reason' => 'Synthetic approved hold']]]);
        $this->assertSame(1, $p[3]['proposal']['counts']['excluded_student_observations']);
        $this->assertSame('PENDING_SEPARATE_REVIEW', $p[3]['student_hold_status'][0]['status_action']);
        $this->assertSame('active', $p[3]['student_hold_status'][0]['current_status_code']);
        $result = $this->applyPrepared($p);
        $this->assertSame(1, $result['imported_results']);
        $this->assertSame(71, DB::table('students')->where('student_id', 1)->value('student_status_id'));
        $this->assertFalse(DB::table('student_course_results')->where('student_course_registration_id', 1)->exists());
    }

    public function test_historical_shared_replacement_append_preserves_saved_outcomes_and_never_resets_again(): void
    {
        $p = $this->prepared([3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        [$p, $authority] = $this->approvedReview($p);
        $partial = $authority;
        unset($partial['rows'][3]['course']);
        $p[3] = $p[0]->preview($p[1], $p[2], $p[3]['reset_operation_id'], $partial);
        $path = $this->path('-first-partial-review.json');
        CompletionFiles::write($path, $p[3]);
        $p[5][1] = ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)];
        $first = $this->applyPrepared($p);
        $this->assertSame(1, $first['imported_results']);
        $original = DB::table('student_course_results')->where('student_course_registration_id', 1)->first();
        $review = $p[0]->appendPreview($p[1], $p[2], $p[4], $authority);
        $this->assertSame(SharedMarkImport::APPEND_REVIEW, $review['contract']);
        $this->assertSame(1, $review['proposal']['counts']['already_imported']);
        $this->assertSame(1, $review['proposal']['counts']['selected_contexts']);
        $path = $this->path('-append-review.json');
        CompletionFiles::write($path, $review);
        $append = $p;
        $append[3] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $append[4] = (string) Str::uuid();
        $append[5][1] = ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)];
        $result = $this->applyPrepared($append);
        $this->assertSame(2, $result['imported_results']);
        $this->assertSame(1, $result['newly_imported_results']);
        $this->assertSame(1, $result['inherited_imported_results']);
        $this->assertEquals($original, DB::table('student_course_results')->where('student_course_registration_id', 1)->first());
        $this->assertSame('VERIFIED', $p[0]->verify($p[1], $append[4])['status']);
        $this->assertSame($result, $this->applyPrepared($append));
        $this->assertSame(2, DB::table(HistoricalExamSchema::OUTCOMES)->count());
        $this->assertSame(2, DB::table('student_course_results')->count());
        $publisher = app(SharedMarkPublication::class);
        $approval = $publisher->preview($p[1], $append[4]);
        $this->assertSame('REVIEW_REQUIRED', $approval['status']);
        $publisher->approve($p[1], $approval, CompletionData::hash($approval), $approval['expected_revision'], (string) Str::uuid());
        $this->assertTrue(app(GradeService::class)->isOfficiallyVisibleAttempt(StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->findOrFail(1)));
        $this->assertTrue(app(GradeService::class)->isOfficiallyVisibleAttempt(StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->findOrFail(2)));
    }

    public function test_historical_shared_replacement_preflight_is_read_only_before_clearing_and_cannot_authorize_import(): void
    {
        $p = $this->prepared();
        [$unused, $authority] = $this->approvedReview($p);
        DB::table('student_course_results')->insert(['student_course_registration_id' => 1, 'final_mark' => '40.00', 'result_status_id' => 1]);
        DB::table('grade_approvals')->update(['approval_status_id' => 1]);
        $before = DB::table('student_course_results')->get()->toJson();
        $logs = DB::table('user_activity_logs')->count();
        $preflight = $p[0]->preflight($p[1], $p[2], $authority);
        $this->assertSame(SharedMarkImport::PREFLIGHT, $preflight['contract']);
        $this->assertSame(1, $preflight['reset_counts']['results']);
        $this->assertSame(1, $preflight['proposal']['counts']['selected_contexts']);
        $this->assertSame($before, DB::table('student_course_results')->get()->toJson());
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->expectException(AcademicCatalogException::class);
        $p[0]->apply($p[1], $p[2], $preflight, CompletionData::hash($preflight), $preflight['expected_revision'], $p[4], $p[5]);
    }

    public function test_historical_shared_replacement_historical_credit_basis_and_changed_authority_are_guarded(): void
    {
        $p = $this->prepared();
        [$p, $authority] = $this->approvedReview($p);
        $row = array_key_first($authority['rows']);
        $authority['rows'][$row]['course']['credit_basis'] = 'historical_snapshot';
        $authority['rows'][$row]['course']['plan_references'] = [];
        $review = $p[0]->preview($p[1], $p[2], $p[3]['reset_operation_id'], $authority);
        $path = $this->path('-historical-credit-review.json');
        CompletionFiles::write($path, $review);
        $p[3] = $review;
        $p[5][1] = ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)];
        $result = $this->applyPrepared($p);
        $this->assertSame(1, $result['imported_results']);
        $this->assertSame('reviewed_shared_historical_snapshot', DB::table(HistoricalExamSchema::CREDITS)->value('basis'));
        $this->assertSame('VERIFIED', $p[0]->verify($p[1], $p[4])['status']);
        $p[3]['approved_authority']['rows'][$row]['course']['credit_hours'] = 9;
        $this->expectException(AcademicCatalogException::class);
        $this->applyPrepared($p);
    }

    public function test_historical_shared_replacement_import_is_separate_pending_approval_keeps_definitions_and_does_not_invent_activities(): void
    {
        $p = $this->prepared();
        [$s, $actor, $bundle, $review, $id] = $p;
        $this->assertSame(1, $review['proposal']['counts']['selected_contexts']);
        $definitions = DB::table('grade_components')->get()->toJson();
        $approvals = DB::table('grade_approvals')->get()->toJson();
        $saved = $this->applyPrepared($p);
        $this->assertSame(1, $saved['imported_results']);
        $this->assertGreaterThan(0, $saved['held_observations']);
        $this->assertSame('PARTIAL_IMPORTED_PENDING_APPROVAL', $saved['status']);
        $this->assertSame($definitions, DB::table('grade_components')->get()->toJson());
        $this->assertSame($approvals, DB::table('grade_approvals')->get()->toJson());
        $this->assertFalse(DB::table('student_grade_components')->whereNotNull('mark')->exists());
        $this->assertEquals(80, DB::table('student_course_results')->value('final_mark'));
        $this->assertNull(DB::table('student_course_results')->value('theoretical_total'));
        $this->assertNull(DB::table('student_course_results')->value('practical_total'));
        $this->assertNull(DB::table('student_course_results')->value('result_announced_at'));
        $this->assertTrue(HistoricalOutcomeGuard::preservesOutcome(StudentCourseRegistration::findOrFail(1)));
        $this->assertFalse(app(GradeService::class)->isOfficiallyVisibleAttempt(StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->findOrFail(1)));
        $this->assertSame(0, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['total_included_credit_hours']);
        $this->assertSame('VERIFIED', $s->verify($actor, $id)['status']);
        $logs = DB::table('user_activity_logs')->count();
        DB::table('academic_catalog_control')->increment('revision');
        $this->assertSame($saved, $this->applyPrepared($p));
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame($saved, $s->status($actor, $id));
        $detail = app(HistoricalExamWorkService::class)->details($actor, $saved['results'][0]['work_item_id']);
        $this->assertTrue($detail['adopted']);
        $this->assertFalse($detail['is_official']);
    }

    public function test_historical_shared_replacement_source_failure_exception_is_retained_and_ordinary_recalculation_cannot_change_it(): void
    {
        $p = $this->prepared([2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S1', 'K' => '30', 'Q' => '50', 'R' => '80', 'S' => 'راسب']]);
        $this->applyPrepared($p);
        $this->assertSame(2, DB::table('student_course_results')->value('result_status_id'));
        DB::table('grade_approvals')->insert(['course_offering_id' => 1, 'approval_status_id' => 1]); // Explicit synthetic ordinary approval; import never does this.
        $this->assertSame(0.0, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['gpa']);
        $this->assertSame(3, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['total_included_credit_hours']);
        $this->expectException(GradeException::class);
        try {
            app(GradeService::class)->calculateRegistrationResult(1, 1);
        } finally {
            $this->assertEquals(80, DB::table('student_course_results')->value('final_mark'));
            $this->assertSame(2, DB::table('student_course_results')->value('result_status_id'));
        }
    }

    public function test_historical_shared_replacement_source_pass_below_normal_minimum_retains_status_without_inventing_grade_points(): void
    {
        $p = $this->prepared([
            2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
                'I' => 'S1', 'K' => '20', 'Q' => '20', 'R' => '40', 'S' => 'ناجح'],
            3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
                'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح'],
        ]);
        $this->applyPrepared($p);
        $publisher = app(SharedMarkPublication::class);
        $r = $publisher->preview($p[1], $p[4]);
        $publisher->approve($p[1], $r, CompletionData::hash($r), $r['expected_revision'], (string) Str::uuid());
        $this->assertSame(1, DB::table('student_course_results')->where('student_course_registration_id', 1)->value('result_status_id'));
        $grade = app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1);
        $this->assertSame(0.0, $grade['gpa']);
        $this->assertSame(3, $grade['total_included_credit_hours']);
        $this->assertSame(3, app(GradeService::class)->getTranscript(Student::findOrFail(1))['summary']['total_passed_credit_hours']);
    }

    public function test_historical_shared_replacement_new_registration_is_completed_on_closed_historical_offering_and_current_registration_stays(): void
    {
        DB::table('academic_years')->insert(['academic_year_id' => 2, 'year_name' => '2024-2025', 'is_current' => false, 'is_active' => true]);
        $current = (array) DB::table('student_course_registrations')->where('student_course_registration_id', 2)->first();
        $p = $this->prepared([3 => ['B' => '2024/2025', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        $saved = $this->applyPrepared($p);
        $this->assertGreaterThan(0, $saved['new_historical_registrations']);
        $this->assertSame($current, (array) DB::table('student_course_registrations')->where('student_course_registration_id', 2)->first());
        foreach ($saved['results'] as $result) {
            if (! $result['created_registration']) {
                continue;
            }
            $r = StudentCourseRegistration::with('courseOffering')->findOrFail($result['registration_id']);
            $this->assertSame(4, $r->registration_status_id);
            $this->assertSame(now()->toDateString(), $r->registration_date->toDateString());
            $this->assertSame('closed', $r->courseOffering->status);
            $this->assertSame(2, $r->courseOffering->academic_year_id);
        }
    }

    public function test_historical_shared_replacement_stale_or_failed_write_rolls_back_every_new_result_credit_outcome_and_receipt(): void
    {
        $p = $this->prepared();
        DB::unprepared("CREATE TRIGGER reject_source_credit BEFORE INSERT ON registration_credit_evidence BEGIN SELECT RAISE(ABORT,'synthetic source failure'); END");
        $logs = DB::table('user_activity_logs')->count();
        try {
            $this->applyPrepared($p);
            $this->fail('Expected failure');
        } catch (QueryException $e) {
            $this->assertStringContainsString('synthetic source failure', $e->getMessage());
        }
        $this->assertSame(0, DB::table('student_course_results')->count());
        $this->assertSame(0, DB::table(HistoricalExamSchema::WORK)->count());
        $this->assertSame(0, DB::table(HistoricalExamSchema::OUTCOMES)->count());
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        DB::table('academic_catalog_control')->increment('revision');
        $this->expectException(AcademicCatalogException::class);
        $this->applyPrepared($p);
    }

    public function test_historical_shared_replacement_actual_command_reconstructs_persisted_source_and_does_not_publish(): void
    {
        $p = $this->prepared();
        [$s, $actor, $bundle, $r, $id, $files, $workbook] = $p;
        $output = $this->path('-command-result.json');
        $this->artisan('transcript-replacement:import-marks', ['action' => 'apply', '--actor' => '1',
            '--source' => $files[0]['path'], '--source-hash' => $files[0]['sha256'], '--workbook' => $workbook,
            '--review' => $files[1]['path'], '--review-sha256' => $files[1]['sha256'], '--review-hash' => CompletionData::hash($r),
            '--expected-revision' => $r['expected_revision'], '--operation-id' => $id,
            '--confirm' => 'import-reviewed-results-leave-held-rows', '--output' => $output])->assertExitCode(0);
        $this->assertFileExists($output);
        $this->assertSame(0, $s->status($actor, $id)['official_approvals_created']);
    }

    public function test_historical_shared_replacement_first_live_read_is_read_only_and_refuses_missing_target_schema(): void
    {
        $p = $this->prepared();
        $args = ['mode' => 'live', '--actor' => '1', '--source' => $p[5][0]['path'], '--source-hash' => $p[5][0]['sha256'], '--workbook' => $p[6]];
        $logs = DB::table('user_activity_logs')->count();
        $out = $this->path('-first-live-read.json');
        $this->artisan('transcript-replacement:review-marks', $args + ['--output' => $out])->assertExitCode(0);
        $this->assertFileExists($out);
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame(0, DB::table('student_course_results')->count());
        Schema::drop(HistoricalExamSchema::OUTCOMES); // Synthetic empty test table, never an operator command.
        $blocked = $this->path('-blocked-live-read.json');
        $this->artisan('transcript-replacement:review-marks', $args + ['--output' => $blocked])->assertExitCode(1);
        $this->assertFileDoesNotExist($blocked);
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
    }

    public function test_historical_shared_replacement_explicit_approval_requires_all_roster_and_is_idempotent_without_rewriting_marks(): void
    {
        $p = $this->prepared([3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        $saved = $this->applyPrepared($p);
        $actor = $p[1];
        $publisher = app(SharedMarkPublication::class);
        $review = $publisher->preview($actor, $p[4]);
        $this->assertCount(1, $review['eligible_offerings']);
        $before = DB::table('student_course_results')->get()->toJson();
        $id = (string) Str::uuid();
        $approved = $publisher->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $this->assertSame('SOURCE_OFFERINGS_APPROVED', $approved['status']);
        $this->assertSame($before, DB::table('student_course_results')->get()->toJson());
        $this->assertSame(3, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['total_included_credit_hours']);
        $this->assertSame(3.0, app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['gpa']);
        $this->assertSame('VERIFIED', $publisher->verify($actor, $id)['status']);
        $logs = DB::table('user_activity_logs')->count();
        DB::table('academic_catalog_control')->increment('revision');
        $this->assertSame($approved, $publisher->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id));
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame(0, $saved['official_approvals_created']);
    }

    public function test_historical_shared_replacement_uncovered_students_prevent_offering_approval(): void
    {
        $p = $this->prepared();
        $this->applyPrepared($p);
        $publication = app(SharedMarkPublication::class)->preview($p[1], $p[4]);
        $this->assertSame('BLOCKED', $publication['status']);
        $this->assertSame([2], $publication['blocked_offerings'][0]['uncovered_registration_ids']);
        $this->assertSame(2, DB::table('grade_approvals')->value('approval_status_id'));
        $this->assertFalse(app(GradeService::class)->isOfficiallyVisibleAttempt(StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->findOrFail(1)));
    }

    public function test_historical_shared_replacement_cached_exam_zero_is_not_invented_as_an_observed_mark(): void
    {
        $p = $this->prepared([2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S1', 'K' => '6', 'L' => '-', 'M' => null, 'N' => null, 'O' => null, 'P' => null, 'Q' => '0', 'R' => '6', 'S' => 'راسب'],
            3 => ['I' => 'SYN-NOT-IN-DATABASE']]);
        $this->applyPrepared($p);
        $r = StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->findOrFail(1);
        $this->assertEquals(6, $r->studentCourseResult->final_mark);
        $this->assertTrue(HistoricalOutcomeGuard::preservesOutcome($r));
        $summary = HistoricalOutcomeGuard::aggregateSummary($r);
        $this->assertNull($summary['examination_mark']);
        $this->assertFalse(DB::table('student_grade_components')->whereNotNull('mark')->exists());
        DB::table('grade_approvals')->where('course_offering_id', 1)->update(['approval_status_id' => 1]);
        $gpa = app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1);
        $this->assertSame(0.0, $gpa['gpa']);
        $this->assertSame(3, $gpa['total_included_credit_hours']);
    }

    public function test_historical_shared_replacement_preview_uses_readable_roster_guard_without_relocking_every_registration(): void
    {
        $p = $this->prepared();
        $rosterLocks = [];
        DB::listen(function ($q) use (&$rosterLocks) {
            if (str_contains($q->sql, 'student_course_registrations') && str_contains(strtolower($q->sql), 'for update')) {
                $rosterLocks[] = $q->sql;
            }
        });
        $this->assertSame($p[3], $p[0]->preview($p[1], $p[2], $p[3]['reset_operation_id']));
        $this->assertSame([], $rosterLocks);
    }

    public function test_historical_shared_replacement_bulk_read_preserves_canonical_identity_and_does_not_write(): void
    {
        $service = app(CourseOfferingContextService::class);
        $actor = User::findOrFail(1);
        $target = ['student_id' => 1, 'course_id' => 1, 'academic_program_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'registration_id' => null];
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        DB::transaction(function () use ($service, $actor, $target) {
            $single = $service->resolveManualRecordingIdentity(Student::findOrFail(1), Course::findOrFail(1), 1, 1, $actor);
            $count = 0;
            DB::listen(function () use (&$count) {
                $count++;
            });
            $batch = $service->manualRecordingBatchForRoot($actor, array_fill(0, 100, $target));
            $this->assertSame([], $batch['errors']);
            $this->assertSame($single, $batch['contexts']['1:1:1:1']);
            $this->assertLessThan(80, $count, 'Repeated source rows must not repeat per-row authorization and relationship queries.');
        });
        $this->assertSame([], $writes);
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'exam_board']);
        $this->expectException(HttpException::class);
        DB::transaction(fn () => $service->manualRecordingBatchForRoot(User::findOrFail(1), [$target]));
    }

    private function installResultPublicationFixture(): void
    {
        $ddl = file_get_contents(database_path('manual/registration-publication/01_apply.sql'));
        DB::unprepared(str_replace(' ENGINE=InnoDB', '', explode('CREATE TRIGGER', $ddl)[0]));
        DB::unprepared('CREATE TRIGGER sc_hrp_insert BEFORE INSERT ON historical_result_publications BEGIN UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1; END');
    }

    public function test_historical_shared_replacement_registration_publication_scopes_transcript_gpa_and_replay(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'closed']);
        $p = $this->prepared();
        $this->applyPrepared($p);
        $this->installResultPublicationFixture();
        $publisher = app(RegistrationPublication::class);
        $grades = app(GradeService::class);
        $actor = $p[1];
        // A second, unrelated pending result for the very same student stays out.
        DB::table('courses')->insert(['course_id' => 2, 'course_code' => 'SYN2', 'course_name' => 'Synthetic', 'credit_hours' => 2, 'is_active' => 1]);
        DB::table('course_offerings')->insert(['course_offering_id' => 2, 'course_id' => 2, 'academic_program_id' => 1, 'department_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'closed']);
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => 3, 'student_id' => 1, 'course_offering_id' => 2, 'registration_status_id' => 4]);
        DB::table('student_course_results')->insert(['student_course_registration_id' => 3, 'final_mark' => '99.00', 'result_status_id' => 1]);
        $before = fn () => collect(['student_course_results', 'grade_approvals', 'student_course_registrations', 'student_grade_components', 'students', 'historical_exam_outcomes', 'registration_credit_evidence'])->map(fn ($table) => DB::table($table)->get()->toJson())->all();
        $snapshot = $before();
        $logs = DB::table('user_activity_logs')->count();
        $review = $publisher->preview($actor, $p[4], [1]);
        $file = $this->path('-result-review.json');
        CompletionFiles::write($file, $review);
        $review = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([1], array_column($review['selected'], 'student_course_registration_id'));
        $this->assertSame([2], array_column($review['held'], 'student_course_registration_id'));
        $this->assertSame($logs, DB::table('user_activity_logs')->count());
        $this->assertSame(0, DB::table('historical_result_publications')->count());
        $student = Student::findOrFail(1);
        $this->assertCount(0, $grades->loadOfficialVisibleAttempts($student));
        $id = (string) Str::uuid();
        $result = $publisher->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $this->assertSame($snapshot, $before());
        $this->assertSame($result, $publisher->status($actor, $id));
        $this->assertSame('VERIFIED', $publisher->verify($actor, $id)['status']);
        $this->assertSame($result, $publisher->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id));
        $this->assertSame('NO_NEW_RESULTS', $publisher->preview($actor, $p[4], [1])['status']);
        $this->assertSame([1], $grades->loadOfficialVisibleAttempts($student)->pluck('student_course_registration_id')->all());
        $this->assertCount(1, $grades->getTranscript($student)['terms'][0]['courses']);
        $this->assertSame(3.0, $grades->calculateGpa($student, 1, 1)['gpa']);
        $this->assertFalse($grades->isOfficiallyApprovedOffering(StudentCourseRegistration::findOrFail(1)->courseOffering));
        $this->assertSame(1, $grades->scopeOfficialApprovedResults(StudentCourseResult::query(), 1)->count());
        $this->assertFalse($grades->isOfficiallyVisibleAttempt(StudentCourseRegistration::findOrFail(3)));
        $this->assertSame(3, $grades->calculateCgpa($student)['total_included_credit_hours']);
        $this->assertSame(0, $grades->scopeOfficialApprovedResults(StudentCourseResult::query(), 2)->count());
        DB::table('student_course_results')->insert(['student_course_registration_id' => 2, 'final_mark' => '91.00', 'result_status_id' => 1]);
        $this->assertFalse($grades->isOfficiallyVisibleAttempt(StudentCourseRegistration::findOrFail(2)));
        $this->assertCount(0, $grades->loadOfficialVisibleAttempts(Student::findOrFail(2)));
        $this->assertCount(0, $grades->officialAcademicAttempts(Student::findOrFail(2))->get());
        $this->assertSame('VERIFIED', $publisher->verify($actor, $id)['status']);
        DB::table('student_course_results')->where('student_course_registration_id', 1)->update(['final_mark' => '81']);
        $this->assertFalse($grades->isOfficiallyVisibleAttempt(StudentCourseRegistration::findOrFail(1)));
        $this->expectException(AcademicCatalogException::class);
        $publisher->verify($actor, $id);
    }

    public function test_historical_shared_replacement_registration_publication_can_hold_one_grade_then_release_it_separately(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'closed']);
        $p = $this->prepared([3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
            'I' => 'S2', 'K' => '30', 'Q' => '45', 'R' => '75', 'S' => 'ناجح']]);
        $this->applyPrepared($p);
        $this->installResultPublicationFixture();
        $publisher = app(RegistrationPublication::class);
        $review = $publisher->preview($p[1], $p[4], [1], [2]);
        $this->assertSame('explicit_review_hold', $review['held'][0]['reason']);
        $id = (string) Str::uuid();
        $publisher->approve($p[1], $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $grades = app(GradeService::class);
        $this->assertSame([], $grades->getTranscript(Student::findOrFail(2))['terms']);
        $next = $publisher->preview($p[1], $p[4], [1]);
        $this->assertSame([1], $next['previously_published_ids']);
        $this->assertSame([2], array_column($next['selected'], 'student_course_registration_id'));
        try {
            $publisher->approve($p[1], $next, CompletionData::hash($next), $next['expected_revision'], $id);
            $this->fail('A publication UUID cannot release another result');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('registration_publication_intent_changed', $e->errorCode);
        }
        $nextId = (string) Str::uuid();
        $publisher->approve($p[1], $next, CompletionData::hash($next), $next['expected_revision'], $nextId);
        $this->assertCount(1, $grades->getTranscript(Student::findOrFail(2))['terms'][0]['courses']);
        $this->assertSame('VERIFIED', $publisher->verify($p[1], $id)['status']);
        $this->assertSame('VERIFIED', $publisher->verify($p[1], $nextId)['status']);
        $this->assertSame(2, DB::table('historical_result_publications')->count());
        DB::table('grade_approvals')->where('course_offering_id', 1)->delete();
        $this->assertFalse($grades->isOfficiallyVisibleAttempt(StudentCourseRegistration::findOrFail(1)));
    }

    public function test_historical_shared_replacement_registration_publication_refuses_tampering_and_rolls_back(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'closed']);
        $p = $this->prepared();
        $this->applyPrepared($p);
        $this->installResultPublicationFixture();
        $publisher = app(RegistrationPublication::class);
        $review = $publisher->preview($p[1], $p[4], [1]);
        $id = (string) Str::uuid();
        $changed = $review;
        $changed['held'] = [];
        $changed['selected'][0]['final_mark'] = 99;
        foreach ([[$changed, CompletionData::hash($review), 'review_invalid'], [$changed, CompletionData::hash($changed), 'review_changed']] as [$input,$hash,$reason]) {
            try {
                $publisher->approve($p[1], $input, $hash, $review['expected_revision'], $id);
                $this->fail('Changed evidence');
            } catch (AcademicCatalogException $e) {
                $this->assertSame('registration_publication_'.$reason, $e->errorCode);
            }
        }
        DB::table('academic_catalog_control')->increment('revision');
        try {
            $publisher->approve($p[1], $review, CompletionData::hash($review), $review['expected_revision'], $id);
            $this->fail('Stale revision');
        } catch (AcademicCatalogException $e) {
            $this->assertSame('registration_publication_stale', $e->errorCode);
        }
        $review = $publisher->preview($p[1], $p[4], [1]);
        DB::unprepared("CREATE TRIGGER stop_receipt BEFORE INSERT ON user_activity_logs BEGIN SELECT RAISE(ABORT,'stop receipt'); END");
        try {
            $publisher->approve($p[1], $review, CompletionData::hash($review), $review['expected_revision'], $id);
            $this->fail('Expected receipt failure');
        } catch (QueryException $e) {
            $this->assertStringContainsString('stop receipt', $e->getMessage());
        }
        $this->assertSame(0, DB::table('historical_result_publications')->count());
        $this->assertSame($review['expected_revision'], (string) DB::table('academic_catalog_control')->value('revision'));
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'student']);
        $this->expectException(HttpException::class);
        $publisher->approve($p[1], $review, CompletionData::hash($review), $review['expected_revision'], $id);
    }

    public function test_historical_shared_replacement_registration_publication_command_requires_persisted_review_and_confirmation(): void
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'closed']);
        $p = $this->prepared();
        $this->applyPrepared($p);
        $this->installResultPublicationFixture();
        $cmd = 'transcript-replacement:publish-registrations';
        $actor = ['--actor' => (string) $p[1]->getKey()];
        $file = $this->path('-private.json');
        $this->assertSame(0, Artisan::call($cmd, $actor + ['action' => 'preview', '--import-operation-id' => $p[4], '--offering' => ['1'], '--output' => $file]), Artisan::output());
        $review = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $args = $actor + ['action' => 'approve', '--review' => $file, '--review-hash' => CompletionData::hash($review),
            '--expected-revision' => $review['expected_revision'], '--operation-id' => (string) Str::uuid(), '--output' => $this->path('-approved.json')];
        $this->assertSame(1, Artisan::call($cmd, $args + ['--review-sha256' => hash_file('sha256', $file)]));
        $args['--confirm'] = 'publish-reviewed-registrations-only';
        $this->assertSame(1, Artisan::call($cmd, $args + ['--review-sha256' => str_repeat('0', 64)]));
        $this->assertSame(0, DB::table('historical_result_publications')->count());
        $this->assertSame(0, Artisan::call($cmd, $args + ['--review-sha256' => hash_file('sha256', $file)]), Artisan::output());
        foreach (['status', 'verify'] as $action) {
            $this->assertSame(0, Artisan::call($cmd, $actor + ['action' => $action, '--operation-id' => $args['--operation-id'], '--output' => $this->path('-'.$action.'.json')]), Artisan::output());
        }
        $this->assertSame(1, DB::table('historical_result_publications')->count());
    }

    private function conditionalFixture(int $mark = 55, array $overrides = [], array $other = [], bool $batch = false): array
    {
        DB::table('course_offerings')->where('course_offering_id', 1)->update(['status' => 'closed']);
        $p = $this->prepared([2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها',
            'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'S1', 'K' => '20',
            'Q' => (string) ($mark - 20), 'R' => (string) $mark, 'S' => 'راسب'],
            3 => $batch ? ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
                'I' => 'S2', 'K' => '20', 'Q' => '30', 'R' => '50', 'S' => 'راسب'] : ['I' => 'S2']]);
        $this->assertSame('REVIEW_REQUIRED', $p[3]['status'], json_encode($p[3]['proposal']['blocker_counts'] ?? []));
        $this->applyPrepared($p);
        $this->installResultPublicationFixture();
        $ddl = file_get_contents(database_path('manual/conditional-pass/01_apply.sql'));
        DB::unprepared(str_replace(' ENGINE=InnoDB', '', explode('CREATE TRIGGER', $ddl)[0]));
        DB::unprepared('CREATE TRIGGER sc_hcp_insert BEFORE INSERT ON historical_conditional_passes BEGIN UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1; END');
        $file = $this->path('.xlsm');
        $row = $overrides + ['A' => 'FIE', 'E' => 'BR111', 'F' => 'برمجة (1) (C++)', 'D' => '1',
            'G' => '3', 'H' => 'S1', 'L' => (string) $mark, 'M' => 'ناجح شرطي', 'R' => '2026/2025'];
        if ($batch) {
            $other[3] = ['H' => 'S2', 'L' => '50'] + $row;
        }
        $digest = TranscriptReplacementFixture::write($file, [2 => $row] + $other);
        $cells = app(\App\Services\TranscriptReplacement\TranscriptWorkbookSource::class)
            ->consumeSelectedSheets($file, $digest, ['OutcomeofMater'], fn ($s) => iterator_to_array($s['OutcomeofMater']));
        $events = DB::table('historical_exam_outcomes')->pluck('after_values', 'student_course_registration_id');
        $e = json_decode($events[1], true)['shared_source_outcome'];
        $links = [['row' => 2, 'row_hash' => CompletionData::hash($cells[2]), 'registration_id' => 1,
            'student_id' => 1, 'course_id' => 1, 'offering_id' => 1, 'program_id' => 1, 'primary_row' => 2,
            'primary_hash' => $e['source_row_hash'], 'course_title' => 'برمجة (1) C++']];

        if ($batch) {
            $links[] = ['row' => 3, 'row_hash' => CompletionData::hash($cells[3]), 'registration_id' => 2,
                'student_id' => 2, 'primary_row' => 3, 'primary_hash' => json_decode($events[2], true)['shared_source_outcome']['source_row_hash']] + $links[0];
        }

        return [$p[1], $p[4], $file, $digest, $links];
    }

    public function test_historical_shared_replacement_conditional_pass_preserves_a_published_failure_as_raw_evidence(): void
    {
        [$actor, $import, $file, $digest, $scope] = $this->conditionalFixture();
        $publisher = app(RegistrationPublication::class);
        $release = $publisher->preview($actor, $import, [1]);
        $grant = (string) Str::uuid();
        $publisher->approve($actor, $release, CompletionData::hash($release), $release['expected_revision'], $grant);
        $student = Student::findOrFail(1);
        $grades = app(GradeService::class);
        $read = fn () => $grades->getTranscript($student)['terms'][0]['courses'][0];
        $this->assertSame('F', $read()['letter_grade']);
        $snapshot = fn () => collect(['student_course_results', 'student_course_registrations', 'historical_exam_outcomes',
            'registration_credit_evidence', 'student_grade_components', 'historical_result_publications', 'grade_approvals'])
            ->map(fn ($table) => DB::table($table)->get()->toJson())->all();
        $before = $snapshot();
        $reviewer = app(\App\Services\TranscriptReplacement\ConditionalPassReview::class);
        $review = $reviewer->preview($actor, $import, $file, $digest, $scope);
        $this->assertSame([1 => 'individual'], $review['visibility']);
        $this->assertSame(0, DB::table('historical_conditional_passes')->count());
        $id = (string) Str::uuid();
        $apply = fn () => $reviewer->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id, $file);
        $saved = $apply();
        $this->assertSame($saved, $apply());
        $this->assertSame($saved, $reviewer->status($actor, $id));
        $this->assertSame('VERIFIED', $reviewer->verify($actor, $id)['status']);
        $this->assertSame('VERIFIED', $publisher->verify($actor, $grant)['status']);
        $this->assertSame($before, $snapshot());
        $this->assertSame(1, DB::table('historical_conditional_passes')->count());
        $course = $read();
        $this->assertSame('passed', $course['result_status']['status_code']);
        $this->assertSame('ناجح شرطي', $course['result_status']['status_name']);
        $this->assertSame('D+', $course['letter_grade']);
        $this->assertSame(55.0, $course['final_mark']);
        $this->assertSame(1.75, $course['grade_points']);
        $this->assertSame(1.75, $grades->calculateGpa($student, 1, 1)['gpa']);
        $this->assertSame(1.75, $grades->calculateCgpa($student)['cgpa']);
        $this->assertTrue($grades->isOfficiallyPassedAttempt($grades->officialAcademicAttempts($student)->first()));
    }

    public function test_historical_shared_replacement_conditional_pass_on_hold_stays_private_until_separate_release(): void
    {
        [$actor, $import, $file, $digest, $scope] = $this->conditionalFixture(50);
        $reviewer = app(\App\Services\TranscriptReplacement\ConditionalPassReview::class);
        $review = $reviewer->preview($actor, $import, $file, $digest, $scope);
        $this->assertSame([1 => 'held'], $review['visibility']);
        $reviewer->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid(), $file);
        $student = Student::findOrFail(1);
        $grades = app(GradeService::class);
        $this->assertCount(0, $grades->loadOfficialVisibleAttempts($student));
        $publisher = app(RegistrationPublication::class);
        $release = $publisher->preview($actor, $import, [1]);
        $publisher->approve($actor, $release, CompletionData::hash($release), $release['expected_revision'], (string) Str::uuid());
        $this->assertSame(1.5, $grades->calculateGpa($student, 1, 1)['gpa']);
        $this->assertCount(0, $grades->loadOfficialVisibleAttempts(Student::findOrFail(2)));
    }


    public function test_historical_shared_replacement_conditional_pass_does_not_change_an_entire_offering_or_other_failures(): void
    {
        [$actor, $import, $file, $digest, $scope] = $this->conditionalFixture();
        DB::table('grade_approvals')->update(['approval_status_id' => 1]);
        $reviewer = app(\App\Services\TranscriptReplacement\ConditionalPassReview::class);
        $review = $reviewer->preview($actor, $import, $file, $digest, $scope);
        $this->assertSame([1 => 'offering'], $review['visibility']);
        $id = (string) Str::uuid();
        $reviewer->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id, $file);
        $this->assertSame(1.75, app(GradeService::class)->calculateCgpa(Student::findOrFail(1))['cgpa']);
        $this->assertSame(0, DB::table('historical_result_publications')->count());
        DB::table('historical_conditional_passes')->update(['credit_hours' => 5]);
        $this->assertSame(0.0, app(GradeService::class)->calculateCgpa(Student::findOrFail(1))['cgpa']);
        $this->expectException(\App\Exceptions\AcademicCatalogException::class);
        $reviewer->verify($actor, $id);
    }

    public function test_historical_shared_replacement_conditional_pass_rejects_stale_review_and_rolls_back(): void
    {
        [$actor, $import, $file, $digest, $scope] = $this->conditionalFixture();
        $reviewer = app(\App\Services\TranscriptReplacement\ConditionalPassReview::class);
        $review = $reviewer->preview($actor, $import, $file, $digest, $scope);
        $id = (string) Str::uuid();
        $apply = fn () => $reviewer->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id, $file);
        DB::unprepared("CREATE TRIGGER test_stop AFTER INSERT ON historical_conditional_passes BEGIN SELECT RAISE(ABORT, 'synthetic'); END");
        try {
            $apply();
            $this->fail('Missing rollback');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('synthetic', $e->getMessage());
        }
        $this->assertSame(0, DB::table('historical_conditional_passes')->count());
        DB::table('academic_catalog_control')->increment('revision');
        $this->expectExceptionMessage('stale');
        $apply();
    }

    public function test_historical_shared_replacement_conditional_pass_rejects_wrong_number_even_when_name_and_total_match(): void
    {
        $args = $this->conditionalFixture(55, ['H' => 'S2']);
        $this->expectExceptionMessage('attempt_changed');
        app(\App\Services\TranscriptReplacement\ConditionalPassReview::class)->preview(...$args);
    }

    public function test_historical_shared_replacement_conditional_pass_rejects_different_total(): void
    {
        $args = $this->conditionalFixture(55, ['L' => '56']);
        $this->expectExceptionMessage('source_identity_changed');
        app(\App\Services\TranscriptReplacement\ConditionalPassReview::class)->preview(...$args);
    }

    public function test_historical_shared_replacement_conditional_pass_requires_explicit_source_verdict(): void
    {
        $args = $this->conditionalFixture(55, ['M' => 'راسب']);
        $this->expectException(\InvalidArgumentException::class);
        app(\App\Services\TranscriptReplacement\ConditionalPassReview::class)->preview(...$args);
    }

    public function test_historical_shared_replacement_conditional_pass_rejects_competing_total_in_same_period(): void
    {
        $args = $this->conditionalFixture(55, [], [3 => ['H' => 'S1', 'E' => 'BR111', 'L' => '55', 'R' => '2025/2026', 'M' => 'راسب']]);
        $this->expectExceptionMessage('ambiguous');
        app(\App\Services\TranscriptReplacement\ConditionalPassReview::class)->preview(...$args);
    }


    public function test_historical_shared_replacement_conditional_pass_batch_keeps_mixed_visibility_and_rejects_reuse(): void
    {
        [$actor, $import, $file, $digest, $scope] = $this->conditionalFixture(batch: true);
        $publisher = app(RegistrationPublication::class);
        $release = $publisher->preview($actor, $import, [1], [2]);
        $publisher->approve($actor, $release, CompletionData::hash($release), $release['expected_revision'], (string) Str::uuid());
        $reviewer = app(\App\Services\TranscriptReplacement\ConditionalPassReview::class);
        $review = $reviewer->preview($actor, $import, $file, $digest, $scope);
        $this->assertSame([1 => 'individual', 2 => 'held'], $review['visibility']);
        $id = (string) Str::uuid();
        $review = json_decode(CompletionData::json($review), true, flags: JSON_THROW_ON_ERROR);
        $saved = $reviewer->approve($actor, $review, CompletionData::hash($review), $review['expected_revision'], $id, $file);
        $this->assertSame(2, $saved['corrected_results']);
        $this->assertSame(2, DB::table('historical_conditional_passes')->count());
        $grades = app(GradeService::class);
        $this->assertSame(1.75, $grades->calculateCgpa(Student::findOrFail(1))['cgpa']);
        $this->assertCount(0, $grades->loadOfficialVisibleAttempts(Student::findOrFail(2)));
        $release = $publisher->preview($actor, $import, [1]);
        $this->assertSame([2], array_column($release['selected'], 'student_course_registration_id'));
        $publisher->approve($actor, $release, CompletionData::hash($release), $release['expected_revision'], (string) Str::uuid());
        $this->assertSame(1.5, $grades->calculateCgpa(Student::findOrFail(2))['cgpa']);
        $this->assertSame('VERIFIED', $reviewer->verify($actor, $id)['status']);
        $this->expectExceptionMessage('already_decided');
        $reviewer->preview($actor, $import, $file, $digest, $scope);
    }

}
