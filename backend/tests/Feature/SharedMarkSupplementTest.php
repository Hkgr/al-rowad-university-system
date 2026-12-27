<?php

namespace Tests\Feature;

use App\Exceptions\AcademicCatalogException;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Services\AcademicCatalogTransaction;
use App\Services\GradeService;
use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Services\TranscriptReplacement\SharedMarkSupplement;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use App\Support\HistoricalOutcomeGuard;
use App\Support\ReviewedSupplementaryTotal;
use App\Support\ReviewedTranscriptHistory;
use App\Support\SharedExaminationOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TranscriptReplacementFixture;

/** Real persisted source/review, canonical writer, receipts and read projections; no live data. */
final class SharedMarkSupplementTest extends SharedMarkImportTest
{
    private function fixture(): array
    {
        Schema::create('student_statuses', function (Blueprint $t) {
            $t->increments('student_status_id');
            $t->string('status_code');
        });
        DB::table('student_statuses')->insert(['student_status_id' => 1, 'status_code' => 'active']);
        Schema::table('students', fn (Blueprint $t) => $t->integer('student_status_id')->default(1));
        DB::table('courses')->insert(['course_id' => 2, 'course_code' => 'BR121', 'course_name' => 'برمجة (2) C++', 'credit_hours' => 3,
            'theoretical_hours' => 2, 'practical_hours' => 1, 'is_active' => 1]);
        DB::table('course_departments')->insert(['course_id' => 2, 'department_id' => 1]);
        DB::table('program_courses')->insert(['program_course_id' => 2, 'academic_program_id' => 1, 'course_id' => 2, 'is_active' => 1, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
        DB::table('course_offerings')->insert(['course_offering_id' => 2, 'course_id' => 2, 'academic_year_id' => 1, 'semester_id' => 1,
            'academic_program_id' => 1, 'department_id' => 1, 'status' => 'closed']);
        DB::table('student_course_registrations')->where('student_course_registration_id', 2)->update(['course_offering_id' => 2]);
        $p = $this->prepared([3 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => '3', 'F' => 'BR121', 'H' => 'برمجة (2) C++',
            'I' => 'S2', 'K' => '-', 'L' => '-', 'M' => null, 'N' => null, 'O' => null, 'P' => null, 'Q' => '0', 'R' => 'غير متقدم', 'S' => 'غير متقدم']], null,
            [3 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'C' => 'BR121', 'D' => 'برمجة (2) C++', 'G' => '3']]);
        [$p, $authority] = $this->approvedReview($p);
        $saved = $this->applyPrepared($p);
        $pub = app(SharedMarkPublication::class);
        $pubReview = $pub->preview($p[1], $saved['operation_id']);
        $published = $pub->approve($p[1], $pubReview, CompletionData::hash($pubReview), $pubReview['expected_revision'], (string) Str::uuid());
        $secondary = $this->path('-secondary.xlsm');
        $secondarySha = TranscriptReplacementFixture::write($secondary, [2 => ['A' => 'RU-FIE', 'B' => 'الهندسة المعلوماتية وتقاناتها', 'C' => null,
            'D' => '3', 'E' => 'BR121', 'F' => 'برمجة (2) C++', 'G' => '3', 'H' => 'S2', 'J' => '19', 'K' => '31', 'L' => '50',
            'M' => 'ناجح شرطي', 'R' => '2025/2026']]);
        $cells = app(TranscriptWorkbookSource::class)->consumeSelectedSheets($secondary, $secondarySha, ['OutcomeofMater'], function ($sheets) {
            foreach ($sheets['OutcomeofMater'] as $row => $values) {
                if ($row === 2) {
                    return $values;
                }
            }
            throw new \RuntimeException('Synthetic selected row absent');
        });
        $typed = [];
        foreach ($cells as $column => $cell) {
            $typed[$column] = ['type' => 's', 'value' => $cell['value'] ?? null, 'cached' => null];
        }
        $missing = array_values(array_filter($p[2]['marks'], fn ($r) => $r['reference']['row'] === 3))[0];
        $selection = ['contract' => SharedMarkSupplementSource::SELECTION, 'source_workbook_hashes' => ['primary' => $p[2]['source']['sha256'], 'secondary' => $secondarySha],
            'rows' => [['student_number' => 'S2', 'student_id' => 2, 'academic_program_id' => 1, 'course_id' => 2, 'registration_id' => 2, 'offering_id' => 2,
                'academic_year' => '2025-2026', 'semester_order' => 1, 'approved_supplement' => ['row' => 2, 'source_cells' => $typed],
                'primary_source_rows_preserved' => [['row' => 3, 'original_source_row_hash' => $missing['row_hash']]]]]];
        $identities = ['contract' => SharedMarkSupplementSource::IDENTITIES, 'rows' => [['student_number' => 'S2', 'student_id' => 2, 'academic_program_id' => 1]]];
        $source = app(SharedMarkSupplementSource::class)->prepare($p[6], $secondary, $selection, $identities, $authority, $p[2]);
        $sourcePath = $this->path('-supplement-source.json');
        CompletionFiles::write($sourcePath, $source);
        $source = json_decode(file_get_contents($sourcePath), true, flags: JSON_THROW_ON_ERROR);

        return compact('p', 'authority', 'published', 'secondary', 'secondarySha', 'selection', 'identities', 'source', 'sourcePath');
    }

    private function review(array $f): array
    {
        $r = app(SharedMarkSupplement::class)->preview($f['p'][1], $f['source'], $f['published']['operation_id']);
        $path = $this->path('-supplement-review.json');
        CompletionFiles::write($path, $r);

        return [json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR), [['name' => 'source', 'path' => $f['sourcePath'], 'sha256' => hash_file('sha256', $f['sourcePath'])],
            ['name' => 'review', 'path' => $path, 'sha256' => hash_file('sha256', $path)]]];
    }

    public function test_historical_shared_replacement_supplement_persisted_preparation_and_preview_do_not_write_or_match_names(): void
    {
        $f = $this->fixture();
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $rebuilt = app(SharedMarkSupplementSource::class)->prepare($f['p'][6], $f['secondary'], $f['selection'], $f['identities'], $f['authority'], $f['p'][2]);
        self::assertSame([], $queries);
        self::assertSame(CompletionData::hash($f['source']), CompletionData::hash($rebuilt));
        $before = DB::table('user_activity_logs')->count();
        [$review] = $this->review($f);
        self::assertSame('REVIEW_REQUIRED', $review['status']);
        self::assertSame(1, $review['counts']['selected']);
        self::assertTrue($review['resolved_identity_checks'][0]['matches_current_identity']);
        self::assertSame($before, DB::table('user_activity_logs')->count());
        foreach ($queries as $sql) {
            self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|create|alter|drop)\b|for update/i', $sql);
        }
        self::assertSame(1, DB::table('student_course_results')->count());
        $changed = $f['source'];
        $changed['resolved_identities'][0]['student_number'] = 'SYN-NOT-THE-REVIEWED-NUMBER';
        $blocked = app(SharedMarkSupplement::class)->preview($f['p'][1], $changed, $f['published']['operation_id']);
        self::assertSame('BLOCKED', $blocked['status']);
        self::assertSame(1, $blocked['counts']['changed_identities']);
        self::assertSame($before, DB::table('user_activity_logs')->count());
    }

    public function test_historical_shared_replacement_supplement_writes_once_preserves_history_and_replays_after_revision_change(): void
    {
        $f = $this->fixture();
        [$r,$files] = $this->review($f);
        $s = app(SharedMarkSupplement::class);
        $id = (string) Str::uuid();
        $before = DB::table('student_course_results')->get()->toJson();
        $approvals = DB::table('grade_approvals')->get()->toJson();
        $students = DB::table('students')->get()->toJson();
        $components = DB::table('student_grade_components')->get()->toJson();
        $out = $s->apply($f['p'][1], $f['source'], $r, CompletionData::hash($r), $r['expected_revision'], $id, $files);
        self::assertSame(1, $out['newly_imported_results']);
        self::assertSame(2, $out['imported_results']);
        self::assertSame(0, $out['official_approvals_created']);
        self::assertSame($before, DB::table('student_course_results')->where('student_course_registration_id', 1)->get()->toJson());
        self::assertSame($approvals, DB::table('grade_approvals')->get()->toJson());
        self::assertSame($students, DB::table('students')->get()->toJson());
        self::assertSame($components, DB::table('student_grade_components')->get()->toJson());
        self::assertSame(2, DB::table('student_course_registrations')->count());
        $reg = StudentCourseRegistration::findOrFail(2);
        HistoricalOutcomeGuard::preservesOutcome($reg);
        self::assertSame(19, HistoricalOutcomeGuard::aggregateSummary($reg)['coursework_mark']);
        self::assertNull(DB::table('student_course_results')->where('student_course_registration_id', 2)->value('result_announced_at'));
        self::assertSame('VERIFIED', $f['p'][0]->verify($f['p'][1], $id)['status']);
        $remaining = $s->remaining($f['p'][1], $id);
        self::assertSame(0, $remaining['counts']['uncovered_registrations']);
        $logs = DB::table('user_activity_logs')->count();
        self::assertSame($out, $s->apply($f['p'][1], $f['source'], $r, CompletionData::hash($r), $r['expected_revision'], $id, $files));
        self::assertSame($logs, DB::table('user_activity_logs')->count());
        $e = json_decode(DB::table('historical_exam_outcomes')->where('student_course_registration_id', 2)->value('after_values'), true)['shared_source_outcome'];
        self::assertSame(SharedExaminationOutcome::SUPPLEMENT_CONTRACT, $e['contract']);
        self::assertSame('ناجح شرطي', $e['source_values']['recorded_outcome_label']);
        $snapshot = HistoricalOutcomeGuard::snapshot(2);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 2)->first();
        self::assertTrue(SharedExaminationOutcome::valid($e, $snapshot, $offering));
        $changed = $e;
        $changed['secondary_supplement']['primary_evidence'][0]['values']['I']['value'] = 'OTHER-STUDENT';
        $changed['secondary_supplement']['primary_evidence'][0]['row_hash'] = CompletionData::hash($changed['secondary_supplement']['primary_evidence'][0]['values']);
        self::assertFalse(SharedExaminationOutcome::valid($changed, $snapshot, $offering));
        $sql = SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', 'g.final_mark', 's.status_code');
        self::assertSame(1, DB::table('student_course_registrations as r')->join('student_course_results as g', 'g.student_course_registration_id', '=', 'r.student_course_registration_id')
            ->join('result_statuses as s', 's.result_status_id', '=', 'g.result_status_id')->where('r.student_course_registration_id', 2)->whereRaw($sql)->count());
        $changed = $e;
        $changed['secondary_supplement']['source_cells']['O']['value'] = 'I';
        $changed['source_row_hash'] = CompletionData::hash($changed['secondary_supplement']['source_cells']);
        self::assertFalse(SharedExaminationOutcome::valid($changed, $snapshot, $offering));
        $this->expectException(AcademicCatalogException::class);
        app(SharedMarkPublication::class)->preview($f['p'][1], $id);
    }

    public function test_historical_shared_replacement_supplement_changed_identity_invalidates_parent_history_without_writes(): void
    {
        $f = $this->fixture();
        DB::table('students')->where('student_id', 2)->update(['student_number' => 'CHANGED']);
        try {
            app(SharedMarkSupplement::class)->preview($f['p'][1], $f['source'], $f['published']['operation_id']);
            self::fail('Changed identity accepted');
        } catch (AcademicCatalogException $e) {
            self::assertSame('shared_supplement_previous_publication_changed', $e->errorCode);
        }
        self::assertSame(1, DB::table('student_course_results')->count());
    }

    public function test_historical_shared_replacement_supplement_source_cannot_invent_missing_parts_or_change_approved_values(): void
    {
        $f = $this->fixture();
        $selection = $f['selection'];
        $selection['rows'][0]['approved_supplement']['source_cells']['J']['value'] = '-';
        $this->expectException(\InvalidArgumentException::class);
        app(SharedMarkSupplementSource::class)->prepare($f['p'][6], $f['secondary'], $selection, $f['identities'], $f['authority'], $f['p'][2]);
    }

    public function test_historical_shared_replacement_supplement_failure_after_outcome_insert_rolls_back_every_new_write(): void
    {
        $f = $this->fixture();
        [$r,$files] = $this->review($f);
        $before = DB::table('user_activity_logs')->count();
        $revision = $r['expected_revision'];
        $injected = false;
        DB::listen(function ($q) use (&$injected) {
            if (! $injected && str_starts_with(strtolower($q->sql), 'insert into "historical_exam_outcomes"')) {
                $injected = true;
                throw new \RuntimeException('Synthetic supplement interruption');
            }
        });
        try {
            app(SharedMarkSupplement::class)->apply($f['p'][1], $f['source'], $r, CompletionData::hash($r), $revision, (string) Str::uuid(), $files);
            self::fail('Expected interruption');
        } catch (\RuntimeException $e) {
            self::assertSame('Synthetic supplement interruption', $e->getMessage());
        }
        self::assertSame(1, DB::table('student_course_results')->count());
        self::assertSame($before, DB::table('user_activity_logs')->count());
        self::assertNull(DB::table('student_course_registrations')->where('student_course_registration_id', 2)->value('result_status_id'));
        self::assertSame($revision, app(AcademicCatalogTransaction::class)->revision());
    }

    public function test_historical_shared_replacement_supplement_actual_command_prepare_apply_status_verify_and_remaining(): void
    {
        $f = $this->fixture();
        $inputs = [];
        foreach (['selection' => $f['selection'], 'identities' => $f['identities'], 'authority' => $f['authority']] as $name => $value) {
            $file = $this->path('-'.$name.'.json');
            CompletionFiles::write($file, $value);
            $inputs['--'.$name] = $file;
            $inputs['--'.$name.'-sha256'] = hash_file('sha256', $file);
        }
        $inputs += ['--primary-workbook' => $f['p'][6], '--secondary-workbook' => $f['secondary'], '--primary-source' => $f['p'][5][0]['path'],
            '--primary-source-sha256' => $f['p'][5][0]['sha256']];
        $file = $this->path('-command-source.json');
        $before = DB::table('user_activity_logs')->count();
        self::assertSame(0, Artisan::call('transcript-replacement:supplement-marks', $inputs + ['action' => 'prepare', '--output' => $file]), Artisan::output());
        self::assertSame($before, DB::table('user_activity_logs')->count());
        $base = $inputs + ['--actor' => '1', '--source' => $file, '--source-sha256' => hash_file('sha256', $file)];
        $reviewFile = $this->path('-command-review.json');
        self::assertSame(0, Artisan::call('transcript-replacement:supplement-marks', $base + ['action' => 'preview', '--previous-approval-operation-id' => $f['published']['operation_id'], '--output' => $reviewFile]), Artisan::output());
        $r = json_decode(file_get_contents($reviewFile), true, flags: JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid();
        $args = $base + ['action' => 'apply', '--review' => $reviewFile, '--review-sha256' => hash_file('sha256', $reviewFile), '--review-hash' => CompletionData::hash($r),
            '--expected-revision' => $r['expected_revision'], '--operation-id' => $id, '--confirm' => 'append-reviewed-complete-secondary-attempts'];
        self::assertSame(0, Artisan::call('transcript-replacement:supplement-marks', $args + ['--output' => $this->path('-command-applied.json')]), Artisan::output());
        $logs = DB::table('user_activity_logs')->count();
        self::assertSame(0, Artisan::call('transcript-replacement:supplement-marks', $args + ['--output' => $this->path('-command-replay.json')]), Artisan::output());
        foreach (['status', 'verify', 'remaining'] as $action) {
            self::assertSame(0, Artisan::call('transcript-replacement:supplement-marks', ['action' => $action, '--actor' => '1', '--operation-id' => $id, '--output' => $this->path('-command-'.$action.'.json')]), Artisan::output());
        }
        self::assertSame($logs, DB::table('user_activity_logs')->count());
        self::assertSame(2, DB::table('student_course_results')->count());
    }

    public function test_historical_shared_replacement_supplement_stale_review_and_changed_uuid_content_are_controlled_conflicts(): void
    {
        $f = $this->fixture();
        [$r,$files] = $this->review($f);
        $id = (string) Str::uuid();
        $service = app(SharedMarkSupplement::class);
        $service->apply($f['p'][1], $f['source'], $r, CompletionData::hash($r), $r['expected_revision'], $id, $files);
        $changed = $r;
        $changed['unreviewed_note'] = 'different content';
        $before = DB::table('user_activity_logs')->count();
        try {
            $service->apply($f['p'][1], $f['source'], $changed, CompletionData::hash($changed), $changed['expected_revision'], $id, $files);
            self::fail('Changed UUID content accepted');
        } catch (AcademicCatalogException $e) {
            self::assertSame('shared_supplement_operation_content_changed', $e->errorCode);
        }
        try {
            $service->apply($f['p'][1], $f['source'], $r, CompletionData::hash($r), $r['expected_revision'], (string) Str::uuid(), $files);
            self::fail('Stale replacement accepted');
        } catch (AcademicCatalogException $e) {
            self::assertSame('shared_supplement_stale', $e->errorCode);
        }
        self::assertSame($before, DB::table('user_activity_logs')->count());
    }

    public function test_historical_shared_replacement_supplement_non_root_cannot_prepare_a_live_review_or_read_its_result(): void
    {
        $f = $this->fixture();
        DB::table('roles')->where('role_id', 1)->update(['role_code' => 'exam_officer']);
        $this->expectException(HttpException::class);
        app(SharedMarkSupplement::class)->preview($f['p'][1], $f['source'], $f['published']['operation_id']);
    }

    public function test_historical_shared_replacement_supplement_duplicate_period_registration_is_not_selected_arbitrarily(): void
    {
        $f = $this->fixture();
        $o = (array) DB::table('course_offerings')->where('course_offering_id', 2)->first();
        DB::table('course_offerings')->insert(array_replace($o, ['course_offering_id' => 3]));
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => 3, 'student_id' => 2, 'course_offering_id' => 3, 'registration_status_id' => 1]);
        $r = app(SharedMarkSupplement::class)->preview($f['p'][1], $f['source'], $f['published']['operation_id']);
        self::assertSame('BLOCKED', $r['status']);
        self::assertContains('registration_context_not_unique', $r['intents'][0]['blockers']);
        self::assertSame(1, DB::table('student_course_results')->count());
    }

    public static function transcriptTotals(): array
    {
        return [
            'all parts absent, passing total' => ['-', '-', '67', 'ناجح', 'passed'],
            'absent exam, explicit zero total' => ['-', null, '0', 'راسب', 'failed'],
            'explicit exam zero' => ['-', '0', '0', 'راسب', 'failed'],
            'coursework only' => ['12', '-', '12', 'راسب', 'failed'],
        ];
    }

    #[DataProvider('transcriptTotals')]
    public function test_historical_shared_replacement_reviewed_transcript_totals_preserve_nulls_and_require_a_separate_receipt(
        ?string $cw, ?string $exam, string $total, string $label, string $status
    ): void {
        $f = $this->fixture();
        [$review] = $this->review($f);
        $actor = $f['p'][1];
        $id = (string) Str::uuid();
        $row = $review['intents'][0];
        $proof = &$row['secondary_supplement'];
        $proof['contract'] = SharedExaminationOutcome::TOTAL_SOURCE;
        $proof['source_row'] = $row['source_reference']['row'];
        $proof['workbook_sha256'] = $f['secondarySha'];
        $proof['offering_id'] = 2;
        $hash = $proof['review_hash'] = CompletionData::hash([$cw, $exam, $total, $label]);
        foreach (['J' => $cw, 'K' => $exam, 'L' => $total, 'M' => $label] as $col => $part) {
            $proof['source_cells'][$col] = ['value' => $part];
        }
        $row['source_row_hash'] = CompletionData::hash($proof['source_cells']);
        $row['source_values'] = ['coursework' => $cw, 'examinations' => ['recorded_transcript' => $exam],
            'selected_examination_cache' => $exam, 'total' => $total, 'outcome' => $label, 'recorded_outcome_label' => $label];
        $row['coursework_cents'] = ExamProjection::cents($cw);
        $row['examination_cents'] = ExamProjection::cents($exam);
        $row['total_cents'] = ExamProjection::cents($total);
        $row['outcome'] = $status;
        $row['examination_evidence'] = SharedExaminationOutcome::inspectExamination($row['source_values'])['basis'];
        $batch = ['contract' => SharedExaminationOutcome::TOTAL_SOURCE, 'review_hash' => $hash, 'source_hash' => $f['secondarySha'],
            'selection_hash' => $proof['approved_selection_hash'], 'row_hashes' => [2 => CompletionData::hash($row)]];
        $writer = app(SharedMarkImport::class);
        $receipts = app(CompletionReceipts::class);
        $before = DB::table('student_grade_components')->get()->toJson();
        DB::table('grade_approvals')->insert(['course_offering_id' => 2, 'approval_status_id' => 2]);
        $approvals = DB::table('grade_approvals')->get()->toJson();
        foreach ([null, array_replace($batch, ['review_hash' => str_repeat('0', 64)])] as $wrong) {
            try {
                app(AcademicCatalogTransaction::class)->run(function () use ($writer, $receipts, $wrong, $actor, $id, $row, $hash) {
                    if ($wrong) {
                        $receipts->put($actor, 'shared_marks_start', $id, $wrong);
                    }
                    $writer->recordTranscriptTotal($actor, $row, $id, $hash);
                });
                self::fail('Unbound total accepted');
            } catch (AcademicCatalogException $e) {
                self::assertSame('shared_marks_transcript_receipt_mismatch', $e->errorCode);
            }
            self::assertNull($receipts->find('shared_marks_start', $id));
        }
        app(AcademicCatalogTransaction::class)->run(function () use ($writer, $receipts, $actor, $id, $batch, $row, $hash) {
            $receipts->put($actor, 'shared_marks_start', $id, $batch);
            $writer->recordTranscriptTotal($actor, $row, $id, $hash);
        });
        $registration = StudentCourseRegistration::findOrFail(2);
        $summary = HistoricalOutcomeGuard::aggregateSummary($registration);
        self::assertSame($row['coursework_cents'] === null ? null : (int) $cw, $summary['coursework_mark']);
        self::assertSame($row['examination_cents'] === null ? null : (int) $exam, $summary['examination_mark']);
        self::assertSame($before, DB::table('student_grade_components')->get()->toJson());
        self::assertSame($approvals, DB::table('grade_approvals')->get()->toJson());
        $snapshot = HistoricalOutcomeGuard::snapshot(2);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 2)->sole();
        $stored = json_decode(HistoricalOutcomeGuard::forRegistration($registration)->after_values, true, flags: JSON_THROW_ON_ERROR);
        $e = $stored['shared_source_outcome'];
        self::assertTrue(SharedExaminationOutcome::valid($e, $snapshot, $offering));
        self::assertSame($row['total_cents'], ExamProjection::cents($snapshot['results'][0]['final_mark']));
        self::assertNull($snapshot['results'][0]['result_announced_at']);
        $sql = SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', 'g.final_mark', 's.status_code');
        self::assertSame($status, DB::table('student_course_registrations as r')
            ->join('student_course_results as g', 'g.student_course_registration_id', '=', 'r.student_course_registration_id')
            ->join('result_statuses as s', 's.result_status_id', '=', 'g.result_status_id')
            ->where('r.student_course_registration_id', 2)->whereRaw($sql)->sole()->status_code);
        foreach (['registration_id' => 99, 'source_row' => 88, 'review_hash' => str_repeat('0', 64),
            'offering_id' => 1, 'contract' => SharedMarkSupplementSource::CONTRACT] as $field => $replacement) {
            $changed = $e;
            $changed['secondary_supplement'][$field] = $replacement;
            self::assertFalse(SharedExaminationOutcome::valid($changed, $snapshot, $offering));
        }
        foreach (['L' => null, 'K' => '101', 'J' => 'I', 'M' => 'W', 'E' => 'OTHER'] as $col => $replacement) {
            $changed = $e;
            $changed['secondary_supplement']['source_cells'][$col]['value'] = $replacement;
            $changed['source_row_hash'] = CompletionData::hash($changed['secondary_supplement']['source_cells']);
            self::assertFalse(SharedExaminationOutcome::valid($changed, $snapshot, $offering));
        }
        $e['contract'] = SharedExaminationOutcome::SUPPLEMENT_CONTRACT;
        $e['authority'] = $e['source_authority'] = SharedMarkSupplementSource::AUTHORITY;
        $e['secondary_supplement']['contract'] = SharedMarkSupplementSource::CONTRACT;
        self::assertFalse(SharedExaminationOutcome::valid($e, $snapshot, $offering));
    }

    public function test_historical_shared_replacement_reviewed_equivalence_is_a_numeric_pass_only_after_approval_and_never_a_split_exam(): void
    {
        $f = $this->fixture();
        [$review] = $this->review($f);
        $actor = $f['p'][1];
        $id = (string) Str::uuid();
        $row = $review['intents'][0];
        $proof = &$row['secondary_supplement'];
        $proof['contract'] = SharedExaminationOutcome::EQUIVALENCE_SOURCE;
        $proof['source_row'] = $row['source_reference']['row'];
        $proof['workbook_sha256'] = $f['secondarySha'];
        $proof['offering_id'] = 2;
        $proof['academic_program_id'] = 1;
        $proof['approved_course'] = $f['authority']['rows'][3]['course'];
        $hash = $proof['review_hash'] = CompletionData::hash(['explicit equivalence']);
        // The authorized plan row, not a global code substitution, identifies the target.
        $plan = ['C' => ['value' => 'OLD121'], 'G' => ['value' => '3']];
        $proof['plan_evidence'] = ['values' => $plan, 'row_hash' => CompletionData::hash($plan),
            'reference' => $row['target']['plan_references'][0]];
        foreach (['E' => 'OLD121', 'J' => 'معادلة', 'K' => '59', 'L' => '59', 'M' => 'ناجح شرطي', 'O' => 'معادلة', 'P' => '1'] as $col => $part) {
            $proof['source_cells'][$col] = ['value' => $part];
        }
        foreach (['F' => 'OLD121', 'K' => 'معادلة', 'L' => '59', 'Q' => '59', 'R' => '59', 'S' => 'ناجح'] as $col => $part) {
            $proof['primary_evidence'][0]['values'][$col] = ['value' => $part];
        }
        $proof['primary_evidence'][0]['row_hash'] = CompletionData::hash($proof['primary_evidence'][0]['values']);
        $row['source_row_hash'] = CompletionData::hash($proof['source_cells']);
        $row['source_values'] = ['coursework' => null, 'examinations' => [], 'selected_examination_cache' => null,
            'total' => '59', 'outcome' => 'ناجح', 'recorded_outcome_label' => 'ناجح شرطي'];
        $row['coursework_cents'] = $row['examination_cents'] = null;
        $row['total_cents'] = 5900;
        $row['examination_evidence'] = SharedExaminationOutcome::inspectExamination($row['source_values'])['basis'];
        unset($proof);
        $batch = ['contract' => SharedExaminationOutcome::EQUIVALENCE_SOURCE, 'review_hash' => $hash, 'source_hash' => $f['secondarySha'],
            'selection_hash' => $row['secondary_supplement']['approved_selection_hash'], 'row_hashes' => [2 => CompletionData::hash($row)]];
        $writer = app(SharedMarkImport::class);
        $receipts = app(CompletionReceipts::class);
        $catalog = app(AcademicCatalogTransaction::class);
        DB::table('grade_approvals')->insert(['course_offering_id' => 2, 'approval_status_id' => 2]);
        $before = DB::table('student_grade_components')->get()->toJson();
        $history = DB::table('historical_exam_outcomes')->get()->toJson();
        $write = function ($method, $pin, $intent) use ($catalog, $writer, $receipts, $actor, $id, $hash) {
            $catalog->run(function () use ($method, $pin, $intent, $writer, $receipts, $actor, $id, $hash) {
                $receipts->put($actor, 'shared_marks_start', $id, $pin);
                $writer->$method($actor, $intent, $id, $hash);
            });
        };
        $wrong = $row;
        $wrong['examination_cents'] = 5900;
        $wrongPin = array_replace($batch, ['row_hashes' => [2 => CompletionData::hash($wrong)]]);
        foreach ([
            ['recordTranscriptTotal', $batch, $row, 'transcript_review_required'],
            ['recordEquivalence', array_replace($batch, ['contract' => SharedExaminationOutcome::TOTAL_SOURCE]), $row, 'transcript_receipt_mismatch'],
            ['recordEquivalence', $batch, $wrong, 'transcript_receipt_mismatch'],
            ['recordEquivalence', $wrongPin, $wrong, 'equivalence_evidence_invalid'],
        ] as [$method, $pin, $intent, $reason]) {
            try {
                $write($method, $pin, $intent);
                self::fail('Unreviewed equivalence accepted');
            } catch (AcademicCatalogException $exception) {
                self::assertSame('shared_marks_'.$reason, $exception->errorCode);
            }
            self::assertNull($receipts->find('shared_marks_start', $id));
            self::assertSame($history, DB::table('historical_exam_outcomes')->get()->toJson());
        }

        $write('recordEquivalence', $batch, $row);
        $registration = StudentCourseRegistration::findOrFail(2);
        $snapshot = HistoricalOutcomeGuard::snapshot(2);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 2)->sole();
        $stored = json_decode(HistoricalOutcomeGuard::forRegistration($registration)->after_values, true, flags: JSON_THROW_ON_ERROR);
        $e = $stored['shared_source_outcome'];
        self::assertTrue(SharedExaminationOutcome::valid($e, $snapshot, $offering));
        self::assertSame($before, DB::table('student_grade_components')->get()->toJson());
        self::assertSame(2, DB::table('student_course_registrations')->count());
        self::assertNull($snapshot['results'][0]['result_announced_at']);
        self::assertSame(2, DB::table('grade_approvals')->where('course_offering_id', 2)->value('approval_status_id'));
        $sql = SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', 'g.final_mark', 's.status_code');
        $eligible = DB::table('student_course_registrations as r')
            ->join('student_course_results as g', 'g.student_course_registration_id', '=', 'r.student_course_registration_id')
            ->join('result_statuses as s', 's.result_status_id', '=', 'g.result_status_id')
            ->where('r.student_course_registration_id', 2)->whereRaw($sql);
        self::assertSame('passed', $eligible->sole()->status_code);
        $grades = app(GradeService::class);
        $student = Student::findOrFail(2);
        self::assertSame([], $grades->getTranscript($student)['terms']);
        self::assertSame(0, $grades->calculateGpa($student, 1, 1)['total_included_credit_hours']);
        DB::table('grade_approvals')->where('course_offering_id', 2)->update(['approval_status_id' => DB::table('approval_statuses')->where('status_code', 'approved')->value('approval_status_id')]);
        $transcript = $grades->getTranscript($student);
        $course = $transcript['terms'][0]['courses'][0];
        self::assertSame(3, $transcript['summary']['total_passed_credit_hours']);
        self::assertSame(1.75, $grades->calculateGpa($student, 1, 1)['gpa']);
        self::assertSame(59.0, $course['final_mark']);
        self::assertSame('D+', $course['letter_grade']);
        self::assertSame(1.75, $course['grade_points']);
        self::assertSame(['kind' => SharedExaminationOutcome::EQUIVALENCE, 'coursework_mark' => null, 'coursework_max' => null,
            'examination_mark' => null, 'examination_max' => null], $course['assessment_summary']);
        foreach (['J' => '-', 'O' => '', 'K' => '58', 'G' => '4', 'M' => 'راسب', 'H' => 'OTHER', 'E' => 'OTHER'] as $key => $value) {
            $bad = $e;
            $bad['secondary_supplement']['source_cells'][$key]['value'] = $value;
            $bad['source_row_hash'] = CompletionData::hash($bad['secondary_supplement']['source_cells']);
            self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        }
        foreach (['K' => '-', 'R' => '60', 'Q' => '60', 'F' => 'OTHER', 'I' => 'OTHER'] as $key => $value) {
            $bad = $e;
            $bad['secondary_supplement']['primary_evidence'][0]['values'][$key]['value'] = $value;
            $bad['secondary_supplement']['primary_evidence'][0]['row_hash'] = CompletionData::hash($bad['secondary_supplement']['primary_evidence'][0]['values']);
            self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        }
        $bad = $e;
        $bad['secondary_supplement']['approved_course']['course_id'] = 99;
        self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        $bad = $e;
        $bad['secondary_supplement']['primary_evidence'][] = $e['secondary_supplement']['primary_evidence'][0];
        self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        $changed = $snapshot;
        $changed['applicable_credit_evidence']['credit_hours'] = 4;
        self::assertFalse(SharedExaminationOutcome::valid($e, $changed, $offering));
        self::assertFalse((clone $eligible)->whereRaw(SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', '(g.final_mark + 1)', 's.status_code'))->exists());
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('historical_exam_evidence_append_only');
        DB::table('registration_credit_evidence')->where('student_course_registration_id', 2)->update(['credit_hours' => 4]);
    }

    public function test_historical_shared_replacement_inactive_history_preserves_dash_and_explicit_zero(): void
    {
        $this->recordHistory('deceased', '0', '-', '0', 'راسب');
    }

    public function test_historical_shared_replacement_inactive_history_keeps_conditional_pass_and_credits(): void
    {
        $this->recordHistory('frozen', '19', '31', '50', 'ناجح شرطي');
    }

    public function test_historical_shared_replacement_inactive_history_distinguishes_numeric_exam_zero(): void
    {
        $this->recordHistory('dismissed', '20', '0', '20', 'راسب');
    }

    private function recordHistory(string $state, string $cw, string $exam, string $total, string $label): void
    {
        $f = $this->fixture();
        [$review] = $this->review($f);
        $actor = $f['p'][1];
        $id = (string) Str::uuid();
        $row = $review['intents'][0];
        $c = $row['context'];
        $course = $f['authority']['rows'][3]['course'];
        foreach (['students' => ['enrollment_date'], 'academic_years' => ['start_date', 'end_date']] as $table => $columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->date($column)->nullable());
                }
            }
        }
        DB::table('academic_years')->where('academic_year_id', 1)->update(['start_date' => '2025-09-01', 'end_date' => '2026-08-31']);
        DB::table('student_statuses')->insert(['student_status_id' => 27, 'status_code' => $state]);
        DB::table('students')->where('student_id', 2)->update(['student_status_id' => 27, 'enrollment_date' => '2025-12-01']);
        DB::table('student_course_registrations')->where('student_course_registration_id', 2)->update(['registration_status_id' => 4]);
        DB::table('grade_approvals')->insert(['course_offering_id' => 2, 'approval_status_id' => 2]);
        $plan = ['C' => ['value' => 'OLD121'], 'G' => ['value' => '3']];
        $cells = $row['secondary_supplement']['source_cells'];
        foreach (['D' => '1', 'E' => 'OLD121', 'J' => $cw, 'K' => $exam, 'L' => $total, 'M' => $label] as $col => $part) {
            $cells[$col] = ['value' => $part];
        }
        $planRow = $course['plan_references'][0]['row'];
        $hash = CompletionData::hash(['separate reviewed history', $state, $cells]);
        $binding = CompletionData::hash(['context' => $c, 'course_offering_id' => 2, 'registration_status' => 'completed',
            'student_status' => $state, 'course' => $course['expected']]);
        $proof = $c + ['contract' => ReviewedTranscriptHistory::SOURCE, 'decision' => ReviewedTranscriptHistory::AUTHORITY,
            'preserve_status' => true, 'student_status' => $state, 'registration_status' => 'completed',
            'student_number' => 'S2', 'offering_id' => 2, 'enrollment_date' => '2025-12-01', 'semester_order' => 1,
            'existing_attempt_evidence_hash' => $binding, 'year' => '2025-2026', 'review_hash' => $hash,
            'source_row' => 2, 'source_code' => 'OLD121', 'workbook_sha256' => $f['secondarySha'],
            'approved_course' => $course, 'primary_source_sha256' => $row['target']['credit_source_sha256'],
            'primary_authority_hash' => CompletionData::hash($f['authority']), 'approved_selection_hash' => CompletionData::hash($review),
            'attempts' => [2 => ['cells' => $cells, 'row_hash' => CompletionData::hash($cells)]],
            'plan_evidence' => [$planRow => ['cells' => $plan, 'row_hash' => CompletionData::hash($plan)]]];
        $intent = ReviewedTranscriptHistory::intent($c, $proof);
        $pin = ['contract' => ReviewedTranscriptHistory::SOURCE, 'review_hash' => $hash, 'source_hash' => $f['secondarySha'],
            'selection_hash' => $proof['approved_selection_hash'], 'row_hashes' => [2 => CompletionData::hash($intent)],
            'reviewed_attempts' => [2 => $binding], 'operator_decision' => ReviewedTranscriptHistory::AUTHORITY, 'preserve_status' => true];
        $writer = app(SharedMarkImport::class);
        $receipts = app(CompletionReceipts::class);
        $write = function ($method, $batch, $item) use ($writer, $receipts, $actor, $id, $hash) {
            app(AcademicCatalogTransaction::class)->run(function () use ($method, $batch, $item, $writer, $receipts, $actor, $id, $hash) {
                $receipts->put($actor, 'shared_marks_start', $id, $batch);
                $writer->$method($actor, $item, $id, $hash);
            });
        };
        $before = DB::table('students')->get()->toJson();
        $components = DB::table('student_grade_components')->get()->toJson();
        $history = DB::table('historical_exam_outcomes')->get()->toJson();
        foreach ([
            ['recordTranscriptTotal', $pin, $intent, 'transcript_review_required'],
            ['recordHistoricalTranscript', array_replace($pin, ['preserve_status' => false]), $intent, 'historical_transcript_evidence_invalid'],
            ['recordHistoricalTranscript', $pin, array_replace($intent, ['total_cents' => 8000]), 'transcript_receipt_mismatch'],
        ] as [$method, $batch, $item, $reason]) {
            try {
                $write($method, $batch, $item);
                self::fail('Unreviewed history accepted');
            } catch (AcademicCatalogException $exception) {
                self::assertSame('shared_marks_'.$reason, $exception->errorCode);
            }
            self::assertNull($receipts->find('shared_marks_start', $id));
        }
        DB::table('students')->where('student_id', 2)->update(['student_status_id' => 1]);
        try {
            $write('recordHistoricalTranscript', $pin, $intent);
            self::fail('Status drift must block a historical write');
        } catch (AcademicCatalogException $exception) {
            self::assertSame('shared_marks_transcript_target_changed', $exception->errorCode);
        }
        DB::table('students')->where('student_id', 2)->update(['student_status_id' => 27]);
        self::assertSame($history, DB::table('historical_exam_outcomes')->get()->toJson());
        $write('recordHistoricalTranscript', $pin, $intent);
        $student = Student::findOrFail(2);
        $registration = StudentCourseRegistration::findOrFail(2);
        self::assertSame($before, DB::table('students')->get()->toJson());
        self::assertSame(4, (int) $registration->registration_status_id);
        self::assertSame($components, DB::table('student_grade_components')->get()->toJson());
        self::assertSame(2, DB::table('student_course_registrations')->count());
        $snapshot = HistoricalOutcomeGuard::snapshot(2);
        self::assertNull($snapshot['results'][0]['result_announced_at']);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 2)->sole();
        $stored = json_decode(HistoricalOutcomeGuard::forRegistration($registration)->after_values, true, flags: JSON_THROW_ON_ERROR);
        $e = $stored['shared_source_outcome'];
        self::assertTrue(SharedExaminationOutcome::valid($e, $snapshot, $offering));
        foreach (['student_status' => $state === 'deceased' ? 'frozen' : 'deceased', 'registration_id' => 3,
            'course_id' => -1, 'existing_attempt_evidence_hash' => str_repeat('e', 64), 'enrollment_date' => null, 'source_code' => 'BAD', 'year' => '2026-2027',
            'preserve_status' => false, 'decision' => 'ordinary'] as $field => $changed) {
            $bad = $e;
            $bad['secondary_supplement'][$field] = $changed;
            self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        }
        $bad = $e;
        $bad['secondary_supplement']['attempts'][3] = $proof['attempts'][2];
        self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        $bad = $e;
        $bad['examination_cents'] = $exam === '-' ? 0 : null;
        self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        $grades = app(GradeService::class);
        self::assertSame([], $grades->getTranscript($student)['terms']);
        self::assertSame(0, $grades->calculateGpa($student, 1, 1)['total_included_credit_hours']);
        DB::table('grade_approvals')->where('course_offering_id', 2)->update(['approval_status_id' => 1]);
        $transcript = $grades->getTranscript($student);
        $entry = $transcript['terms'][0]['courses'][0];
        self::assertSame((float) $total, $entry['final_mark']);
        self::assertSame($exam === '-' ? null : (int) $exam, $entry['assessment_summary']['examination_mark']);
        self::assertSame($label === 'راسب' ? 0 : 3, $transcript['summary']['total_passed_credit_hours']);
        self::assertSame(3, $grades->calculateGpa($student, 1, 1)['total_included_credit_hours']);
        self::assertStringNotContainsString('student_status', json_encode($entry));
        self::assertStringNotContainsString('secondary_supplement', json_encode($entry));
    }

    public static function supplementaryCases(): array
    {
        return [['12', '38', 'راسب'], ['32', '45', 'راسب'], ['16', '58', 'ناجح شرطي']];
    }

    #[DataProvider('supplementaryCases')]
    public function test_historical_shared_replacement_reviewed_supplementary_total_retains_the_ordinary_exam_without_inventing_coursework(
        string $ordinary, string $total, string $label
    ): void {
        $f = $this->fixture();
        [$review] = $this->review($f);
        $actor = $f['p'][1];
        $id = (string) Str::uuid();
        $row = $review['intents'][0];
        $c = $row['context'];
        $course = $f['authority']['rows'][3]['course'];
        $cells = $row['secondary_supplement']['source_cells'];
        $primary = $row['secondary_supplement']['primary_evidence'][0];
        $code = $course['expected']['course_code'];
        foreach (['E' => $code, 'J' => '-', 'K' => $ordinary, 'L' => $total, 'M' => $label,
            'O' => 'T', 'P' => '1', 'Q' => 'تكميلي'] as $col => $part) {
            $cells[$col] = ['value' => $part];
        }
        foreach (['F' => $code, 'G' => '3', 'L' => $ordinary, 'M' => $total, 'Q' => $total,
            'R' => 'غير متقدم ', 'S' => 'ناجح'] as $col => $part) {
            $primary['values'][$col] = ['value' => $part];
        }
        $primary['row_hash'] = CompletionData::hash($primary['values']);
        $plan = ['C' => ['value' => $code], 'G' => ['value' => '3']];
        $hash = CompletionData::hash(['separate supplementary review', $cells, $primary]);
        $binding = CompletionData::hash(['context' => $c, 'course_offering_id' => 2, 'registration_status' => 'registered',
            'student_status' => 'active', 'course' => $course['expected']]);
        $proof = $c + ['contract' => ReviewedSupplementaryTotal::SOURCE, 'decision' => ReviewedSupplementaryTotal::AUTHORITY,
            'student_status' => 'active', 'registration_status' => 'registered', 'student_number' => 'S2',
            'offering_id' => 2, 'semester_order' => 1, 'existing_attempt_evidence_hash' => $binding, 'year' => '2025-2026',
            'review_hash' => $hash, 'source_row' => 2, 'workbook_sha256' => $f['secondarySha'],
            'approved_course' => $course, 'primary_source_sha256' => $row['target']['credit_source_sha256'],
            'primary_authority_hash' => CompletionData::hash($f['authority']), 'approved_selection_hash' => CompletionData::hash($review),
            'source_cells' => $cells, 'primary_evidence' => $primary,
            'plan_evidence' => ['values' => $plan, 'row_hash' => CompletionData::hash($plan), 'reference' => $course['plan_references'][0]]];
        $intent = ReviewedSupplementaryTotal::intent($c, $proof);
        $pin = ['contract' => ReviewedSupplementaryTotal::SOURCE, 'review_hash' => $hash, 'source_hash' => $f['secondarySha'],
            'selection_hash' => $proof['approved_selection_hash'], 'row_hashes' => [2 => CompletionData::hash($intent)],
            'primary_source_hash' => $proof['primary_source_sha256'], 'primary_authority_hash' => $proof['primary_authority_hash'],
            'reviewed_attempts' => [2 => $binding], 'operator_decision' => ReviewedSupplementaryTotal::AUTHORITY];
        $writer = app(SharedMarkImport::class);
        $receipts = app(CompletionReceipts::class);
        $write = function ($method, $batch, $item) use ($writer, $receipts, $actor, $id, $hash) {
            app(AcademicCatalogTransaction::class)->run(function () use ($method, $batch, $item, $writer, $receipts, $actor, $id, $hash) {
                $receipts->put($actor, 'shared_marks_start', $id, $batch);
                $writer->$method($actor, $item, $id, $hash);
            });
        };
        DB::table('grade_approvals')->insert(['course_offering_id' => 2, 'approval_status_id' => 2]);
        $components = DB::table('student_grade_components')->get()->toJson();
        $students = DB::table('students')->get()->toJson();
        $method = 'recordSupplementaryTranscript';
        foreach ([
            ['recordTranscriptTotal', $pin, $intent, 'transcript_review_required'],
            [$method, array_replace($pin, ['operator_decision' => 'ordinary']), $intent, 'supplementary_transcript_evidence_invalid'],
            [$method, $pin, array_replace($intent, ['total_cents' => 8000]), 'transcript_receipt_mismatch'],
            [$method, array_replace($pin, ['reviewed_attempts' => []]), $intent, 'supplementary_transcript_evidence_invalid'],
        ] as [$path, $batch, $item, $reason]) {
            try {
                $write($path, $batch, $item);
                self::fail('Unreviewed source accepted');
            } catch (AcademicCatalogException $exception) {
                self::assertSame('shared_marks_'.$reason, $exception->errorCode);
            }
            self::assertNull($receipts->find('shared_marks_start', $id));
        }
        foreach (['I' => 'S1', 'K' => '0', 'L' => '10', 'M' => '40', 'N' => '61', 'Q' => '40',
            'R' => '43', 'E' => '1', 'F' => 'OTHER', 'G' => '4'] as $col => $value) {
            $bad = $proof;
            $bad['primary_evidence']['values'][$col]['value'] = $value;
            $bad['primary_evidence']['row_hash'] = CompletionData::hash($bad['primary_evidence']['values']);
            $e = SharedExaminationOutcome::evidence(ReviewedSupplementaryTotal::intent($c, $bad), $pin['selection_hash'], $hash, 1);
            self::assertFalse(ReviewedSupplementaryTotal::valid($e), $col);
        }
        DB::table('student_statuses')->insert(['student_status_id' => 28, 'status_code' => 'frozen']);
        foreach ([
            ['students', 'student_id', 'student_status_id', 28, 'transcript_target_changed'],
            ['student_course_registrations', 'student_course_registration_id', 'registration_status_id', 4, 'transcript_target_changed'],
            ['grade_approvals', 'course_offering_id', 'approval_status_id', 1, 'transcript_approval_changed'],
        ] as [$table, $key, $field, $change, $reason]) {
            $query = DB::table($table)->where($key, 2);
            $previous = $query->value($field);
            $query->update([$field => $change]);
            try {
                $write($method, $pin, $intent);
                self::fail('Context changed after review');
            } catch (AcademicCatalogException $exception) {
                self::assertSame('shared_marks_'.$reason, $exception->errorCode);
            } finally {
                $query->update([$field => $previous]);
            }
            self::assertNull($receipts->find('shared_marks_start', $id));
            self::assertFalse(DB::table('student_course_results')->where('student_course_registration_id', 2)->exists());
        }
        $write($method, $pin, $intent);
        $student = Student::findOrFail(2);
        $registration = StudentCourseRegistration::findOrFail(2);
        self::assertSame($students, DB::table('students')->get()->toJson());
        self::assertSame($components, DB::table('student_grade_components')->get()->toJson());
        self::assertSame(2, DB::table('student_course_registrations')->count());
        $snapshot = HistoricalOutcomeGuard::snapshot(2);
        self::assertNull($snapshot['results'][0]['result_announced_at']);
        $offering = (array) DB::table('course_offerings')->where('course_offering_id', 2)->sole();
        $stored = json_decode(HistoricalOutcomeGuard::forRegistration($registration)->after_values, true, flags: JSON_THROW_ON_ERROR);
        $e = $stored['shared_source_outcome'];
        self::assertTrue(SharedExaminationOutcome::valid($e, $snapshot, $offering));
        foreach (['registration_id' => 1, 'student_id' => 1, 'year' => '2026-2027', 'offering_id' => 1,
            'student_status' => 'dismissed', 'review_hash' => str_repeat('b', 64)] as $field => $value) {
            $bad = $e;
            $bad['secondary_supplement'][$field] = $value;
            self::assertFalse(SharedExaminationOutcome::valid($bad, $snapshot, $offering));
        }
        $sql = SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', 'g.final_mark', 's.status_code');
        $eligible = DB::table('student_course_registrations as r')
            ->join('student_course_results as g', 'g.student_course_registration_id', '=', 'r.student_course_registration_id')
            ->join('result_statuses as s', 's.result_status_id', '=', 'g.result_status_id')
            ->where('r.student_course_registration_id', 2)->whereRaw($sql);
        self::assertSame($label === 'راسب' ? 'failed' : 'passed', $eligible->sole()->status_code);
        $grades = app(GradeService::class);
        self::assertSame([], $grades->getTranscript($student)['terms']);
        self::assertSame(0, $grades->calculateGpa($student, 1, 1)['total_included_credit_hours']);
        DB::table('grade_approvals')->where('course_offering_id', 2)->update(['approval_status_id' => 1]);
        $transcript = $grades->getTranscript($student);
        $entry = $transcript['terms'][0]['courses'][0];
        self::assertSame((float) $total, $entry['final_mark']);
        self::assertSame((int) $ordinary, $entry['assessment_summary']['examination_mark']);
        self::assertNull($entry['assessment_summary']['coursework_mark']);
        self::assertSame($label === 'راسب' ? 0 : 3, $transcript['summary']['total_passed_credit_hours']);
        self::assertSame(3, $grades->calculateGpa($student, 1, 1)['total_included_credit_hours']);
        self::assertStringNotContainsString('secondary_supplement', json_encode($entry));
        $bad = $stored;
        $bad['shared_source_outcome']['secondary_supplement']['source_cells']['Q']['value'] = '';
        // Exercise the SQL gate on a corrupt read projection without touching append-only evidence.
        $corrupt = str_replace('hso.after_values',
            "json_set(hso.after_values, '$.shared_source_outcome.secondary_supplement.source_cells.Q.value', '')", $sql);
        self::assertFalse((clone $eligible)->whereRaw($corrupt)->exists());
        self::assertFalse(SharedExaminationOutcome::valid($bad['shared_source_outcome'], $snapshot, $offering));
    }
}
