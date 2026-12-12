<?php

/** Fresh, marked synthetic MariaDB only: 28 whole attempts, 12 students, 21 offerings. */
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Services\TranscriptReplacement\SharedMarkSupplement;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use App\Support\HistoricalOutcomeGuard;
use App\Support\SharedExaminationOutcome;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

$start = microtime(true);
SharedMarkMariaFixture::initialize();
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    } $checks[] = $label;
};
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
for ($i = 0; $i < 12; $i++) {
    DB::table('students')->insert(['student_id' => $i + 2, 'student_number' => 'SYN-SUP-'.($i + 1), 'academic_program_id' => 1,
        'current_academic_level_id' => 1, 'first_name' => 'Synthetic', 'last_name' => 'Supplement', 'enrollment_date' => '2023-12-01', 'student_status_id' => 1]);
}
$plans = [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']];
for ($i = 0; $i < 21; $i++) {
    $cid = 500 + $i;
    $code = 'SYN-SUB-'.($i + 1);
    $name = 'Synthetic subject '.($i + 1);
    DB::table('courses')->insert(['course_id' => $cid, 'course_code' => $code, 'course_name' => $name, 'credit_hours' => 3, 'theoretical_hours' => 2, 'practical_hours' => 1]);
    DB::table('course_departments')->insert(['course_id' => $cid, 'department_id' => 1, 'is_primary' => true]);
    DB::table('program_courses')->insert(['course_id' => $cid, 'academic_program_id' => 1, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
    DB::table('course_offerings')->insert(['course_offering_id' => $i + 2, 'course_id' => $cid, 'academic_program_id' => 1, 'department_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'closed']);
    $plans[$i + 3] = ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => $code, 'D' => $name, 'G' => '3'];
}
$primaryRows = [2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => '1', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
    'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'M' => null, 'N' => null, 'O' => null, 'P' => null, 'Q' => '50', 'R' => '80', 'S' => 'ناجح']];
$secondaryRows = [];
for ($i = 0; $i < 28; $i++) {
    $oid = $i % 21 + 2;
    $sid = $i % 12 + 2;
    $code = 'SYN-SUB-'.($i % 21 + 1);
    $name = 'Synthetic subject '.($i % 21 + 1);
    DB::table('student_course_registrations')->insert(['student_course_registration_id' => $i + 2, 'student_id' => $sid, 'course_offering_id' => $oid, 'registration_status_id' => 4]);
    $primaryRows[$i + 3] = ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => '1', 'F' => $code, 'H' => $name,
        'I' => 'SYN-SUP-'.($i % 12 + 1), 'K' => '-', 'L' => '-', 'M' => null, 'N' => null, 'O' => null, 'P' => null, 'Q' => '0', 'R' => 'غير متقدم', 'S' => 'غير متقدم'];
    $secondaryRows[$i + 2] = ['A' => 'RU-FIE', 'B' => 'الهندسة المعلوماتية وتقاناتها', 'C' => null, 'D' => '1', 'E' => $code, 'F' => $name, 'G' => '3',
        'H' => 'SYN-SUP-'.($i % 12 + 1), 'J' => $i === 0 ? '0' : '19', 'K' => $i === 0 ? '0' : '31', 'L' => $i === 0 ? '0' : '50',
        'M' => $i === 0 ? 'راسب' : 'ناجح شرطي', 'R' => '2025/2026'];
}
$primaryPath = $output.'/primary.xlsm';
$secondaryPath = $output.'/secondary.xlsm';
$primaryHash = TranscriptReplacementFixture::writeShared($primaryPath, $primaryRows, false, $plans);
$secondaryHash = TranscriptReplacementFixture::write($secondaryPath, $secondaryRows);
$bundle = app(SharedExamWorkbookSource::class)->prepare($primaryPath, $primaryHash);
CompletionFiles::write($output.'/primary-source.json', $bundle);
$actor = User::findOrFail(1);
$reset = app(ExperimentalMarkReset::class);
$resetReview = $reset->preview($actor, CompletionData::hash($bundle));
CompletionFiles::write($output.'/reset.json', $resetReview);
$resetId = (string) Str::uuid();
$reset->reset($actor, $resetReview, CompletionData::hash($resetReview), $resetReview['expected_revision'], $resetId, $output.'/reset.json', hash_file('sha256', $output.'/reset.json'));
$authority = app(SharedMarkAuthorityCompiler::class)->compile($bundle, app(ExamDatabase::class)->read($actor), ['contract' => SharedMarkAuthorityCompiler::DECISIONS,
    'bundle_hash' => CompletionData::hash($bundle), 'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []], str_repeat('b', 64));
$imports = app(SharedMarkImport::class);
$review = $imports->preview($actor, $bundle, $resetId, $authority);
CompletionFiles::write($output.'/original-review.json', $review);
$parent = $imports->apply($actor, $bundle, $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid(), [
    ['name' => 'source', 'path' => $output.'/primary-source.json', 'sha256' => hash_file('sha256', $output.'/primary-source.json')],
    ['name' => 'review', 'path' => $output.'/original-review.json', 'sha256' => hash_file('sha256', $output.'/original-review.json')]]);
$pub = app(SharedMarkPublication::class);
$pubReview = $pub->preview($actor, $parent['operation_id']);
$published = $pub->approve($actor, $pubReview, CompletionData::hash($pubReview), $pubReview['expected_revision'], (string) Str::uuid());
$raw = app(TranscriptWorkbookSource::class)->consumeSelectedSheets($secondaryPath, $secondaryHash, ['OutcomeofMater'], fn ($s) => iterator_to_array($s['OutcomeofMater']));
$selection = ['contract' => SharedMarkSupplementSource::SELECTION, 'source_workbook_hashes' => ['primary' => $primaryHash, 'secondary' => $secondaryHash], 'rows' => []];
$identities = ['contract' => SharedMarkSupplementSource::IDENTITIES, 'rows' => []];
$primaryByNumberAndCode = [];
foreach ($bundle['marks'] as $s) {
    $primaryByNumberAndCode[$s['student_number'].'|'.$s['course_code']] = $s;
}
for ($i = 0; $i < 28; $i++) {
    $row = $i + 2;
    $typed = [];
    foreach ($raw[$row] as $c => $v) {
        $typed[$c] = ['type' => 's', 'value' => $v['value'] ?? null, 'cached' => null];
    }
    $number = 'SYN-SUP-'.($i % 12 + 1);
    $code = 'SYN-SUB-'.($i % 21 + 1);
    $primary = $primaryByNumberAndCode[$number.'|'.$code];
    $selection['rows'][] = ['student_number' => $number, 'student_id' => $i % 12 + 2, 'academic_program_id' => 1, 'course_id' => 500 + $i % 21,
        'registration_id' => $i + 2, 'offering_id' => $i % 21 + 2, 'academic_year' => '2025-2026', 'semester_order' => 1,
        'approved_supplement' => ['row' => $row, 'source_cells' => $typed], 'primary_source_rows_preserved' => [['row' => $primary['reference']['row'], 'original_source_row_hash' => $primary['row_hash']]]];
}
for ($i = 0; $i < 12; $i++) {
    $identities['rows'][] = ['student_number' => 'SYN-SUP-'.($i + 1), 'student_id' => $i + 2, 'academic_program_id' => 1];
}
$source = app(SharedMarkSupplementSource::class)->prepare($primaryPath, $secondaryPath, $selection, $identities, $authority, $bundle);
foreach (['selection' => $selection, 'identities' => $identities, 'authority' => $authority, 'source' => $source] as $name => $value) {
    CompletionFiles::write($output.'/'.$name.'.json', $value);
}
$service = app(SharedMarkSupplement::class);
$beforeLogs = DB::table('user_activity_logs')->count();
$readWrites = [];
DB::listen(function ($q) use (&$readWrites) {
    if (preg_match('/^\s*(insert|update|delete|create|alter|drop)\b|for update/i', $q->sql)) {
        $readWrites[] = $q->sql;
    }
});
$r = $service->preview($actor, $source, $published['operation_id']);
$check($r['status'] === 'REVIEW_REQUIRED' && $r['counts']['selected'] === 28 && $r['counts']['changed_identities'] === 0, 'exact_28_whole_attempts_and_number_bound_identities');
$check($readWrites === [] && DB::table('user_activity_logs')->count() === $beforeLogs, 'preview_has_no_writes_or_locking_reads');
CompletionFiles::write($output.'/review.json', $r);
$base = ['--actor' => '1', '--primary-workbook' => $primaryPath, '--secondary-workbook' => $secondaryPath, '--primary-source' => $output.'/primary-source.json', '--primary-source-sha256' => hash_file('sha256', $output.'/primary-source.json')];
foreach (['selection', 'identities', 'authority', 'source'] as $name) {
    $base['--'.$name] = $output.'/'.$name.'.json';
    $base['--'.$name.'-sha256'] = hash_file('sha256', $base['--'.$name]);
}
$id = (string) Str::uuid();
$args = $base + ['action' => 'apply', '--review' => $output.'/review.json', '--review-sha256' => hash_file('sha256', $output.'/review.json'),
    '--review-hash' => CompletionData::hash($r), '--expected-revision' => $r['expected_revision'], '--operation-id' => $id, '--confirm' => 'append-reviewed-complete-secondary-attempts'];
CompletionFiles::write($output.'/stale-args.json', $args);
$spawn = function ($arguments, $result) use ($output) {
    $p = proc_open([PHP_BINARY, __DIR__.'/experimental_marks_mariadb.php', 'worker-supplement', $arguments, $result], [0 => ['pipe', 'r'], 1 => ['file', $output.'/'.$result.'.stdout', 'w'], 2 => ['file', $output.'/'.$result.'.stderr', 'w']], $pipes);
    if (! is_resource($p)) {
        throw new RuntimeException('Synthetic worker failed to start');
    }fclose($pipes[0]);

    return $p;
};
$other = new PDO('mysql:host=127.0.0.1;port='.$testPort.';dbname='.$database.';charset=utf8mb4', 'root', $testPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$other->beginTransaction();
$other->query('SELECT revision FROM academic_catalog_control WHERE control_id=1 FOR UPDATE')->fetch();
$worker = $spawn('stale-args.json', 'stale.json');
usleep(400000);
$other->exec('UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1');
$other->commit();
$check(proc_close($worker) !== 0 && ! file_exists($output.'/stale.json'), 'independent_catalog_writer_invalidates_waiting_review');
$check(DB::table('student_course_results')->count() === 1 && DB::table('user_activity_logs')->count() === $beforeLogs, 'stale_worker_creates_no_results_or_receipts');
$r = $service->preview($actor, $source, $published['operation_id']);
CompletionFiles::write($output.'/fresh-review.json', $r);
$args['--review'] = $output.'/fresh-review.json';
$args['--review-sha256'] = hash_file('sha256', $args['--review']);
$args['--review-hash'] = CompletionData::hash($r);
$args['--expected-revision'] = $r['expected_revision'];
$files = [['name' => 'source', 'path' => $output.'/source.json', 'sha256' => hash_file('sha256', $output.'/source.json')], ['name' => 'review', 'path' => $args['--review'], 'sha256' => $args['--review-sha256']]];
$injectFailure = true;
DB::listen(function ($query) use (&$injectFailure) {
    if ($injectFailure && str_starts_with(strtolower($query->sql), 'insert into `historical_exam_outcomes`')) {
        $injectFailure = false;
        throw new RuntimeException('synthetic_supplement_interruption');
    }
});
try {
    $service->apply($actor, $source, $r, CompletionData::hash($r), $r['expected_revision'], $id, $files);
    throw new RuntimeException('Fault not raised');
} catch (RuntimeException $e) {
    $check(str_contains($e->getMessage(), 'synthetic_supplement_interruption'), 'failure_after_real_history_insert_is_visible');
}
$check(DB::table('student_course_results')->count() === 1 && DB::table('user_activity_logs')->count() === $beforeLogs
    && app(AcademicCatalogTransaction::class)->revision() === $r['expected_revision'], 'failure_rolls_back_results_credits_receipts_and_epoch');
$injectFailure = false;
$oldResult = DB::table('student_course_results')->get()->toJson();
$oldApprovals = DB::table('grade_approvals')->get()->toJson();
$oldStudents = DB::table('students')->get()->toJson();
$operatorPackage = $output.'/operator-package';
mkdir($operatorPackage, 0700);
$operatorFiles = ['primary-workbook' => 'primary.xlsm', 'secondary-workbook' => 'secondary.xlsm', 'primary-source' => 'primary-source.json',
    'selection' => 'selection.json', 'identities' => 'identities.json', 'authority' => 'authority.json', 'source' => 'source.json'];
$operatorManifest = ['contract' => 'approved-whole-supplement.operator.v1', 'actor_id' => 1, 'selected_count' => 28, 'resolved_identity_count' => 12,
    'previous_approval_operation_id' => $published['operation_id'], 'previous_approval_result_hash' => CompletionData::hash($published), 'files' => []];
foreach ($operatorFiles as $key => $name) {
    copy($output.'/'.$name, $operatorPackage.'/'.$name);
    $operatorManifest['files'][$key] = ['file' => $name, 'sha256' => hash_file('sha256', $operatorPackage.'/'.$name)];
}
CompletionFiles::write($operatorPackage.'/manifest.json', $operatorManifest);
copy(base_path('tools/approved-mark-supplement/run-reviewed.php'), $operatorPackage.'/run-reviewed.php');
$operatorRun = function ($mode, $destination, $reviewPath = '') use ($operatorPackage, $output) {
    mkdir($destination, 0700);
    $p = proc_open([PHP_BINARY, $operatorPackage.'/run-reviewed.php', base_path(), $mode, $operatorPackage, $destination, $reviewPath],
        [0 => ['pipe', 'r'], 1 => ['file', $output.'/operator-'.$mode.'.stdout', 'w'], 2 => ['file', $output.'/operator-'.$mode.'.stderr', 'w']], $pipes);
    if (! is_resource($p)) {
        throw new RuntimeException('Operator test worker failed to start');
    }
    fclose($pipes[0]);

    return proc_close($p);
};
$operatorReview = $output.'/operator-review';
$check($operatorRun('preview', $operatorReview) === 0, 'packaged_launcher_uses_actual_read_guard_and_command_preview');
$operatorReview = realpath($operatorReview);
$operatorContext = json_decode(file_get_contents($operatorReview.'/review-context.json'), true, flags: JSON_THROW_ON_ERROR);
$check($operatorContext['review_hash'] === CompletionData::hash($r) && ! file_exists($operatorReview.'/supplement-operation.json'), 'operator_preview_matches_review_without_creating_uuid');
$operatorArgs = $operatorContext['base_arguments'] + ['action' => 'apply', '--review' => $operatorReview.'/review.json', '--review-sha256' => $operatorContext['review_file_sha256'],
    '--review-hash' => $operatorContext['review_hash'], '--expected-revision' => $operatorContext['expected_revision'], '--operation-id' => $id,
    '--confirm' => 'append-reviewed-complete-secondary-attempts'];
CompletionFiles::write($operatorReview.'/supplement-operation.json', ['operation_id' => $id, 'review_context_hash' => CompletionData::hash($operatorContext), 'arguments' => $operatorArgs]);
$check($operatorRun('apply', $output.'/operator-duplicate-apply', $operatorReview) !== 0, 'operator_apply_refuses_to_replace_a_persisted_uuid');
CompletionFiles::write($output.'/apply-args.json', $args);
$a = $spawn('apply-args.json', 'a.json');
$b = $spawn('apply-args.json', 'b.json');
$check(proc_close($a) === 0 && proc_close($b) === 0, 'two_independent_same_uuid_workers_complete');
$ra = json_decode(file_get_contents($output.'/a.json'), true, flags: JSON_THROW_ON_ERROR);
$rb = json_decode(file_get_contents($output.'/b.json'), true, flags: JSON_THROW_ON_ERROR);
$check(CompletionData::hash($ra) === CompletionData::hash($rb) && $ra['newly_imported_results'] === 28 && $ra['imported_results'] === 29, 'exact_replay_returns_saved_result_without_duplicate');
$check(DB::table('student_course_results')->count() === 29 && DB::table('registration_credit_evidence')->count() === 29, 'all_28_results_and_credit_references_present_once');
$check(DB::table('student_course_results')->where('student_course_registration_id', 1)->get()->toJson() === $oldResult
    && DB::table('grade_approvals')->get()->toJson() === $oldApprovals && DB::table('students')->get()->toJson() === $oldStudents, 'previous_result_approval_and_student_identities_unchanged');
HistoricalOutcomeGuard::assertBatch(StudentCourseRegistration::whereBetween('student_course_registration_id', [2, 29])->get());
$check($imports->verify($actor, $id)['status'] === 'VERIFIED', 'cumulative_status_and_history_verify');
$remainder = $service->remaining($actor, $id);
$check($remainder['counts']['uncovered_registrations'] === 0 && count($remainder['resolved_identity_checks']) === 12, 'actual_remainder_and_resolved_identities_are_readable');
$eligibility = SharedExaminationOutcome::eligibilitySql('r.student_course_registration_id', 'g.final_mark', 's.status_code');
$eligible = DB::table('student_course_registrations as r')->join('student_course_results as g', 'g.student_course_registration_id', '=', 'r.student_course_registration_id')
    ->join('result_statuses as s', 's.result_status_id', '=', 'g.result_status_id')->whereBetween('r.student_course_registration_id', [2, 29])->whereRaw($eligibility)->count();
$check($eligible === 28 && DB::table('grade_approvals')->whereIn('course_offering_id', range(2, 22))->count() === 0, 'all_source_outcomes_eligible_for_existing_official_filter_but_no_offering_published');
$beforeRecoveryLogs = DB::table('user_activity_logs')->count();
foreach (['status', 'verify', 'remaining', 'explicit-replay'] as $mode) {
    $check($operatorRun($mode, $output.'/operator-'.$mode, $operatorReview) === 0, 'packaged_launcher_'.$mode.'_preserves_original_operation');
}
$check(DB::table('user_activity_logs')->count() === $beforeRecoveryLogs && DB::table('student_course_results')->count() === 29, 'operator_recovery_and_exact_replay_create_no_duplicate_history');
$report = ['server_version' => DB::selectOne('SELECT VERSION() version')->version, 'php_version' => PHP_VERSION, 'synthetic_only' => true,
    'checks' => $checks, 'check_count' => count($checks), 'counts' => ['new_results' => 28, 'students' => 12, 'offerings' => 21, 'cumulative_results' => 29],
    'elapsed_seconds' => round(microtime(true) - $start, 3), 'php_peak_bytes' => memory_get_peak_usage(true),
    'limitations' => ['Synthetic installed lifecycle/evidence/catalog protections; not a university SQL import.', 'No live university state or production connection. Publication remains a separate explicit review.']];
CompletionFiles::write($output.'/verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
