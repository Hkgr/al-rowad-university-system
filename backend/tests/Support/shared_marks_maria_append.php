<?php

/** Fresh synthetic fixture only; exercises immutable persisted v3/append reviews and independent connections. */
use App\Models\Student;
use App\Models\User;
use App\Services\GradeService;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkCourseBindings;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Support\HistoricalExamSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

$start = microtime(true);
SharedMarkMariaFixture::initialize();
DB::table('students')->insert(['student_id' => 2, 'student_number' => 'SYN-SECOND', 'academic_program_id' => 1,
    'current_academic_level_id' => 1, 'first_name' => 'Synthetic', 'last_name' => 'Second', 'enrollment_date' => '2023-12-01']);
DB::table('courses')->insert(['course_id' => 414, 'course_code' => 'HIST414', 'course_name' => 'Synthetic historical subject',
    'credit_hours' => 2, 'theoretical_hours' => 1, 'practical_hours' => 1]);
DB::table('course_departments')->insert(['course_id' => 414, 'department_id' => 1, 'is_primary' => true]);
DB::table('program_courses')->insert(['course_id' => 414, 'academic_program_id' => 1, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    $checks[] = $label;
};
$workbook = $output.'/synthetic.xlsm';
$rows = [];
foreach ([2 => ['SYNTHETIC', '50', '80'], 3 => ['SYN-SECOND', '45', '75']] as $row => [$number, $exam, $total]) {
    $rows[$row] = ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
        'I' => $number, 'K' => '30', 'L' => $exam, 'Q' => $exam, 'R' => $total, 'S' => 'ناجح'];
}
$rows[3]['F'] = 'HIST414';
if ($mode === 'import-bindings-run') {
    $rows[3]['F'] = 'EXPLICIT-LEGACY414';
}
$rows[3]['H'] = 'Synthetic historical subject';
$sha = TranscriptReplacementFixture::writeShared($workbook, $rows, false,
    [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
$source = app(SharedExamWorkbookSource::class)->prepare($workbook, $sha);
CompletionFiles::write($output.'/source.json', $source);
$source = json_decode(file_get_contents($output.'/source.json'), true, flags: JSON_THROW_ON_ERROR);
$sourceSha = hash_file('sha256', $output.'/source.json');
$actor = User::findOrFail(1);
$state = app(ExamDatabase::class)->read($actor);
$decisions = ['contract' => SharedMarkAuthorityCompiler::DECISIONS, 'bundle_hash' => CompletionData::hash($source),
    'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []];
if ($mode === 'import-bindings-run') {
    $decisions['contract'] = SharedMarkAuthorityCompiler::BINDING_DECISIONS;
    $decisions['source_holds'] = [];
    $course = (array) DB::table('courses')->where('course_id', 414)->first();
    $program = (array) DB::table('academic_programs')->where('academic_program_id', 1)->first();
    $department = (array) DB::table('departments')->where('department_id', $program['department_id'])->first();
    $sourceRow = $source['marks'][1];
    $decisions['course_bindings'] = [3 => ['action' => 'REUSE_ORIGIN', 'source_reference' => $sourceRow['reference'],
        'source_row_hash' => $sourceRow['row_hash'], 'student_id' => 2, 'academic_program_id' => 1,
        'program_context' => ['academic_program_id' => 1, 'department_id' => (int) $department['department_id'], 'college_id' => (int) $department['college_id']],
        'target' => SharedMarkAuthority::course($course),
        'target_contexts' => SharedMarkCourseBindings::contexts($state, 414)]];
}
$authority = app(SharedMarkAuthorityCompiler::class)->compile($source, $state, $decisions, str_repeat('b', 64));
$check($authority['rows'][3]['course']['credit_basis'] === 'historical_snapshot'
    && $authority['rows'][3]['course']['credit_hours'] === 2, 'absent_plan_subject_uses_proven_snapshot_hours_without_adding_plan_rows');
$partial = $authority;
unset($partial['rows'][3]['course']);
$service = app(SharedMarkImport::class);
$preflight = $service->preflight($actor, $source, $partial);
$reset = app(ExperimentalMarkReset::class);
$resetReview = $reset->preview($actor, CompletionData::hash($source));
CompletionFiles::write($output.'/reset-review.json', $resetReview);
$resetId = (string) Str::uuid();
$reset->reset($actor, $resetReview, CompletionData::hash($resetReview), $resetReview['expected_revision'], $resetId,
    $output.'/reset-review.json', hash_file('sha256', $output.'/reset-review.json'), $preflight);
$r = $service->preview($actor, $source, $resetId, $partial);
CompletionFiles::write($output.'/first-review.json', $r);
$parentId = (string) Str::uuid();
$files = [['name' => 'source', 'path' => $output.'/source.json', 'sha256' => $sourceSha],
    ['name' => 'review', 'path' => $output.'/first-review.json', 'sha256' => hash_file('sha256', $output.'/first-review.json')]];
$parent = $service->apply($actor, $source, $r, CompletionData::hash($r), $r['expected_revision'], $parentId, $files);
$check($parent['imported_results'] === 1 && $parent['held_observations'] >= 1, 'first_partial_import_preserves_unresolved_source_rows');
$oldResult = (array) DB::table('student_course_results')->where('student_course_registration_id', 1)->first();
$oldOutcome = DB::table(HistoricalExamSchema::OUTCOMES)->get()->toJson();
$append = $service->appendPreview($actor, $source, $parentId, $authority);
$check($append['proposal']['counts']['already_imported'] === 1 && $append['proposal']['counts']['selected_contexts'] === 1,
    'append_revalidates_parent_and_selects_only_newly_resolved_context');
CompletionFiles::write($output.'/append-review.json', $append);
$operation = (string) Str::uuid();
$args = ['action' => 'apply', '--actor' => '1', '--source' => $output.'/source.json', '--source-hash' => $sourceSha,
    '--workbook' => $workbook, '--review' => $output.'/append-review.json', '--review-sha256' => hash_file('sha256', $output.'/append-review.json'),
    '--review-hash' => CompletionData::hash($append), '--expected-revision' => $append['expected_revision'], '--operation-id' => $operation,
    '--confirm' => 'import-reviewed-results-leave-held-rows'];
CompletionFiles::write($output.'/append-args.json', $args);
$workers = [];
foreach (['a', 'b'] as $name) {
    $pipes = [];
    $workers[] = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php',
        'worker-import', 'append-args.json', 'append-'.$name.'.json'],
        [['pipe', 'r'], ['file', $output.'/append-'.$name.'.stdout', 'w'], ['file', $output.'/append-'.$name.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource(end($workers))) {
        throw new RuntimeException('Independent process unavailable.');
    }
    fclose($pipes[0]);
}
$check(array_map(fn ($p) => proc_close($p), $workers) === [0, 0], 'two_independent_append_connections_commit_once_and_replay');
$read = fn ($name) => json_decode(file_get_contents($output.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
$a = $read('append-a.json');
$check($a === $read('append-b.json') && $a['newly_imported_results'] === 1 && $a['inherited_imported_results'] === 1,
    'same_uuid_returns_identical_full_chain_without_duplicate_actions');
$check($oldResult === (array) DB::table('student_course_results')->where('student_course_registration_id', 1)->first(), 'first_canonical_result_values_are_unchanged');
$check($oldOutcome === DB::table(HistoricalExamSchema::OUTCOMES)->orderBy('historical_outcome_id')->limit(1)->get()->toJson(), 'first_outcome_receipt_is_unchanged');
foreach (['student_course_results', HistoricalExamSchema::WORK, HistoricalExamSchema::OUTCOMES, HistoricalExamSchema::CREDITS] as $table) {
    $check(DB::table($table)->count() === 2, 'exactly_two_'.$table);
}
$check($service->verify($actor, $operation)['status'] === 'VERIFIED', 'append_status_verifies_full_inherited_and_new_chain');
$publisher = app(SharedMarkPublication::class);
$approval = $publisher->preview($actor, $operation);
$check(count($approval['eligible_offerings']) === 2 && $approval['blocked_offerings'] === [], 'full_roster_approval_sees_inherited_import_results');
$approvalId = (string) Str::uuid();
$publisher->approve($actor, $approval, CompletionData::hash($approval), $approval['expected_revision'], $approvalId);
$check($publisher->verify($actor, $approvalId)['status'] === 'VERIFIED', 'separate_approval_after_append_verifies');
$check(app(GradeService::class)->calculateGpa(Student::findOrFail(2), 1, 1)['total_included_credit_hours'] === 2,
    'official_historical_snapshot_credit_basis_contributes_verified_gpa_hours');
$check(hash_file('sha256', $output.'/source.json') === $sourceSha && hash_file('sha256', $workbook) === $sha, 'immutable_source_artifacts_unchanged');
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'synthetic_only' => true,
    'checks' => $checks, 'check_count' => count($checks), 'elapsed_seconds' => round(microtime(true) - $start, 3), 'php_peak_bytes' => memory_get_peak_usage(true)];
CompletionFiles::write($output.'/append-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
