<?php

/** Included only by the explicit fresh-database MariaDB harness. */
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\GradeService;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

$start = microtime(true);
SharedMarkMariaFixture::initialize();
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    $checks[] = $label;
};
DB::unprepared('CREATE TABLE synthetic_external_result_reference (id INT PRIMARY KEY, result_id INT NULL, CONSTRAINT synthetic_result_fk FOREIGN KEY(result_id) REFERENCES student_course_results(student_course_result_id)) ENGINE=InnoDB');
DB::table('synthetic_external_result_reference')->insert(['id' => 1, 'result_id' => 1]);
$blockedReset = app(ExperimentalMarkReset::class)->preview(User::findOrFail(1), str_repeat('a', 64));
$check(in_array('result_reference:synthetic_external_result_reference:result_id', $blockedReset['blockers'], true), 'bulk_metadata_inspection_preserves_unknown_result_fk_blocker');
DB::table('synthetic_external_result_reference')->delete(); // Synthetic fixture row only; production reset never clears dependent evidence.
$schemaQueries = 0;
DB::listen(function ($q) use (&$schemaQueries) {
    if (str_contains($q->sql, 'WITH expected_columns')) {
        $schemaQueries++;
    }
});
$beforeSchema = $schemaQueries;
app(AcademicCatalogTransaction::class)->run(fn () => TransactionSchemaProof::within(function () use ($check) {
    for ($i = 0; $i < 10; $i++) {
        HistoricalExamSchema::requireReady();
        IncompleteOutcomeGuard::assertReady();
    }
    $connection = new PDO('mysql:host=127.0.0.1;port=33097;dbname='.DB::getDatabaseName().';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->exec('SET SESSION lock_wait_timeout=1');
    try {
        $connection->exec('ALTER TABLE student_course_incomplete_cases MODIFY deadline_at VARCHAR(30) NOT NULL');
        throw new RuntimeException('Schema changed while its metadata proof was held.');
    } catch (PDOException $e) {
        $check((int) $e->errorInfo[1] === 1205, 'independent_schema_change_waits_on_metadata_locks');
    }
}));
$check($schemaQueries - $beforeSchema === 2, 'ten_guard_checks_validate_each_schema_once_per_explicit_root_transaction');
DB::unprepared('CREATE OR REPLACE TRIGGER hx_history_0_u BEFORE UPDATE ON historical_exam_work_items FOR EACH ROW BEGIN DO 0; END');
$check(! HistoricalExamSchema::ready(), 'no_cached_schema_proof_survives_transaction_scope');
[$target, $operationType, $body] = HistoricalExamSchema::triggers()['hx_history_0_u'];
DB::unprepared('CREATE OR REPLACE TRIGGER hx_history_0_u BEFORE '.$operationType.' ON '.$target.' FOR EACH ROW '.$body);
$check(HistoricalExamSchema::ready(), 'exact_known_trigger_restored_without_changing_history');
$workbook = $output.'/synthetic-shared.xlsm';
$anchorTest = getenv('MARK_IMPORT_ANCHOR_TEST') === '1';
$workbookHash = TranscriptReplacementFixture::writeShared($workbook, [
    2 => ['B' => $anchorTest ? null : '2025/2026', 'E' => $anchorTest ? '5' : '3', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'Q' => '50', 'R' => '80', 'S' => 'ناجح'],
    3 => ['B' => '2024/2025', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'Q' => '50', 'R' => '80', 'S' => 'راسب'],
], false, [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
$source = app(SharedExamWorkbookSource::class)->prepare($workbook, $workbookHash);
CompletionFiles::write($output.'/source.json', $source);
$source = json_decode(file_get_contents($output.'/source.json'), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail(1);
$reset = app(ExperimentalMarkReset::class);
$authority = null;
$preflight = null;
if (getenv('MARK_IMPORT_APPROVED_AUTHORITY') === '1') {
    $authority = app(SharedMarkAuthorityCompiler::class)->compile($source, app(ExamDatabase::class)->read($actor),
        ['contract' => SharedMarkAuthorityCompiler::DECISIONS, 'bundle_hash' => CompletionData::hash($source),
            'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [],
            'missing_years' => $anchorTest ? ['2' => '2025-2026'] : [],
            'enrollment_anchor_years' => $anchorTest ? ['SYNTHETIC' => '2023-2024'] : []], str_repeat('b', 64));
    CompletionFiles::write($output.'/approved-authority.json', $authority);
    $authority = json_decode(file_get_contents($output.'/approved-authority.json'), true, flags: JSON_THROW_ON_ERROR);
    $logs = DB::table('user_activity_logs')->count();
    $preflight = app(SharedMarkImport::class)->preflight($actor, $source, $authority);
    $check($preflight['proposal']['counts']['selected_contexts'] === 2 && DB::table('user_activity_logs')->count() === $logs,
        'persisted_authority_preflight_reads_existing_marks_without_mutation');
}
$before = $reset->preview($actor, CompletionData::hash($source));
$check($before['blockers'] === [], 'actual_installed_lifecycle_and_evidence_allow_only_unowned_experimental_reset');
CompletionFiles::write($output.'/reset-review.json', $before);
$resetId = (string) Str::uuid();
$reset->reset($actor, $before, CompletionData::hash($before), $before['expected_revision'], $resetId, $output.'/reset-review.json', hash_file('sha256', $output.'/reset-review.json'), $preflight);
$check($reset->verify($actor, $resetId)['status'] === 'VERIFIED', 'reset_on_real_installed_packages');
$service = app(SharedMarkImport::class);
$reviewStart = microtime(true);
$readingPreview = true;
$rosterReadLocks = [];
DB::listen(function ($q) use (&$readingPreview, &$rosterReadLocks) {
    if ($readingPreview && str_contains($q->sql, 'student_course_registrations') && str_contains(strtolower($q->sql), 'for update')) {
        $rosterReadLocks[] = $q->sql;
    }
});
$review = $service->preview($actor, $source, $resetId, $authority);
$readingPreview = false;
$check($rosterReadLocks === [], 'actual_mariadb_preview_does_not_relock_whole_offering_rosters');
$check($review['proposal']['counts']['selected_contexts'] === 2, 'two_years_selected_including_new_historical_registration');
if ($anchorTest) {
    $anchored = array_values(array_filter($review['proposal']['intents'], fn ($i) => $i['source_reference']['row'] === 2))[0];
    $check($anchored['source_year'] === null && $anchored['context']['academic_year_id'] === 1
        && $anchored['approved_year']['enrollment_anchor_year'] === '2023-2024', 'term_five_records_third_enrollment_year_without_rewriting_source');
}
CompletionFiles::write($output.'/import-review.json', $review);
$reviewSeconds = microtime(true) - $reviewStart;
$operation = (string) Str::uuid();
$arguments = ['action' => 'apply', '--actor' => '1', '--source' => $output.'/source.json', '--source-hash' => hash_file('sha256', $output.'/source.json'),
    '--workbook' => $workbook, '--review' => $output.'/import-review.json', '--review-sha256' => hash_file('sha256', $output.'/import-review.json'),
    '--review-hash' => CompletionData::hash($review), '--expected-revision' => $review['expected_revision'], '--operation-id' => $operation,
    '--confirm' => 'import-reviewed-results-leave-held-rows'];
CompletionFiles::write($output.'/import-args.json', $arguments);
$startWorker = function (string $file) use ($output) {
    $pipes = [];
    $p = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php', 'worker-import', 'import-args.json', $file],
        [['pipe', 'r'], ['file', $output.'/'.$file.'.stdout', 'w'], ['file', $output.'/'.$file.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource($p)) {
        throw new RuntimeException('Independent process unavailable.');
    }
    fclose($pipes[0]);

    return $p;
};
$applyStart = microtime(true);
$workers = [$startWorker('import-a.json'), $startWorker('import-b.json')];
$codes = array_map(fn ($p) => proc_close($p), $workers);
$check($codes === [0, 0], 'two_independent_import_connections_one_commit_and_exact_uuid_replay');
$a = json_decode(file_get_contents($output.'/import-a.json'), true, flags: JSON_THROW_ON_ERROR);
$b = json_decode(file_get_contents($output.'/import-b.json'), true, flags: JSON_THROW_ON_ERROR);
$check($a === $b && $a['imported_results'] === 2 && $a['new_historical_registrations'] === 1, 'source_results_and_new_registration_not_duplicated');
$check(DB::table(HistoricalExamSchema::OUTCOMES)->count() === 2 && DB::table(HistoricalExamSchema::WORK)->count() === 2, 'two_append_only_outcomes_and_work_receipts');
$check(! DB::table('student_grade_components')->whereNotNull('mark')->exists() && ! DB::table('student_course_results')->whereNotNull('result_announced_at')->exists(), 'no_invented_activity_or_announcement');
$historical = StudentCourseRegistration::with('courseOffering')->where('student_course_registration_id', '<>', 1)->firstOrFail();
$check($historical->registration_status_id === 4 && $historical->courseOffering->status === 'closed' && $historical->courseOffering->academic_year_id === 2, 'new_recording_is_completed_closed_historical_year');
$check($service->verify($actor, $operation)['status'] === 'VERIFIED', 'status_verify_real_installed_evidence_and_null_marks');
$check($service->status($actor, $operation) === $a, 'recover_lost_result_without_new_operation');
foreach (StudentCourseRegistration::with('studentCourseResult', 'courseOffering')->get() as $r) {
    $check(HistoricalOutcomeGuard::preservesOutcome($r), 'source_outcome_matches_'.$r->getKey());
    $check(! app(GradeService::class)->isOfficiallyVisibleAttempt($r), 'source_not_published_'.$r->getKey());
}
$publisher = app(SharedMarkPublication::class);
$publicationReview = $publisher->preview($actor, $operation);
$check(count($publicationReview['eligible_offerings']) === 2, 'separate_approval_review_covers_complete_historical_and_existing_offerings');
$marksBeforeApproval = DB::table('student_course_results')->orderBy('student_course_result_id')->get()->toJson();
$approvalOperation = (string) Str::uuid();
$approval = $publisher->approve($actor, $publicationReview, CompletionData::hash($publicationReview), $publicationReview['expected_revision'], $approvalOperation);
$check($approval['approved_offerings'] === 2 && $marksBeforeApproval === DB::table('student_course_results')->orderBy('student_course_result_id')->get()->toJson(), 'explicit_approval_does_not_change_results_or_announcement_dates');
$check($publisher->verify($actor, $approvalOperation)['status'] === 'VERIFIED', 'separate_approval_verification');
$check(app(GradeService::class)->calculateGpa(Student::findOrFail(1), 1, 1)['gpa'] === 3.0, 'approved_source_pass_uses_recorded_aggregate_and_plan_hours');
$check(app(GradeService::class)->calculateGpa(Student::findOrFail(1), 2, 1)['gpa'] === 0.0, 'approved_source_failure_exception_is_not_recalculated_into_pass');
$sql = HistoricalOutcomeGuard::aggregateEligibilitySql('r.student_course_registration_id', 'x.final_mark', 's.status_code');
$sqlCount = DB::table('student_course_registrations as r')->join('student_course_results as x', 'x.student_course_registration_id', '=', 'r.student_course_registration_id')
    ->join('result_statuses as s', 's.result_status_id', '=', 'x.result_status_id')->whereRaw($sql)->count();
$check($sqlCount === 2, 'mysql_source_eligibility_sql_matches_php_for_both_official_source_outcomes');
$peak = [];
foreach (['a', 'b'] as $suffix) {
    $summary = json_decode(trim(file_get_contents($output.'/import-'.$suffix.'.json.stdout')), true, flags: JSON_THROW_ON_ERROR);
    $peak[] = $summary['php_peak_bytes'];
}
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION,
    'review_contract' => $review['contract'], 'approved_authority' => $authority !== null,
    'enrollment_anchor_test' => $anchorTest,
    'check_count' => count($checks), 'checks' => $checks, 'synthetic_only' => true,
    'review_seconds' => round($reviewSeconds, 3), 'apply_replay_seconds' => round(microtime(true) - $applyStart, 3),
    'elapsed_seconds' => round(microtime(true) - $start, 3), 'parent_php_peak_bytes' => memory_get_peak_usage(true), 'worker_php_peak_bytes' => $peak,
    'limits' => ['Two selected results exercise correctness and installed guards; this is not a full-size import benchmark.', 'Actual 11.4.9-MariaDB; no 10.11 claim.', 'No real source data or SQL dump imported.']];
CompletionFiles::write($output.'/import-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
