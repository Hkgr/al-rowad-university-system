<?php

/** Full-size synthetic source, never a university dump or workbook. Explicit fresh-database harness only. */
use App\Models\User;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Support\HistoricalExamSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

$n = (int) (getenv('MARK_IMPORT_SCALE') ?: '14189');
if ($n < 5 || $n > 14189) {
    throw new RuntimeException('An explicit synthetic scale between 5 and 14189 is required.');
}
$start = microtime(true);
SharedMarkMariaFixture::initialize();
DB::table('semesters')->insert(['semester_id' => 2, 'semester_order' => 2, 'semester_name' => 'الفصل الثاني']);
$studentCount = min(900, $n);
$courseCount = 16;
$newRegistrationCount = min(5100, $n - 1);
$reusedCount = $n - $newRegistrationCount;
$plans = [];
$courseNames = [413 => 'برمجة (1) C++'];
$courseCodes = [413 => 'BR111'];
foreach (range(414, 412 + $courseCount) as $id) {
    $code = 'SYN-C-'.$id;
    $name = 'Synthetic course '.$id;
    DB::table('courses')->insert(['course_id' => $id, 'course_code' => $code, 'course_name' => $name, 'credit_hours' => 3, 'theoretical_hours' => 2, 'practical_hours' => 1]);
    DB::table('course_departments')->insert(['course_id' => $id, 'department_id' => 1, 'is_primary' => true]);
    DB::table('program_courses')->insert(['course_id' => $id, 'academic_program_id' => 1, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
    $courseNames[$id] = $name;
    $courseCodes[$id] = $code;
}
foreach ($courseNames as $id => $name) {
    $plans[$id - 411] = ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => $courseCodes[$id], 'D' => $name, 'E' => '-', 'G' => '3'];
}
foreach (array_chunk(range(2, $studentCount), 400) as $ids) {
    DB::table('students')->insert(array_map(fn ($i) => ['student_id' => $i, 'student_number' => 'SYN-'.$i, 'first_name' => 'Synthetic', 'last_name' => 'Person '.$i,
        'academic_program_id' => 1, 'current_academic_level_id' => 1, 'enrollment_date' => '2023-12-01'], $ids));
}
$context = static function (int $i) use ($studentCount): array {
    $student = ($i - 1) % $studentCount + 1;
    $cycle = intdiv($i - 1, $studentCount);

    return ['student' => $student, 'course' => 413 + ($cycle % 8) * 2 + ($student - 1) % 2,
        'year' => intdiv($cycle, 8) % 2 === 0 ? 2025 : 2024, 'semester' => intdiv($student - 1, 2) % 2 + 1];
};
$offeringIds = ['413:2025:1' => 1];
$registrations = [];
for ($i = 2; $i <= $reusedCount; $i++) {
    $c = $context($i);
    $key = $c['course'].':'.$c['year'].':'.$c['semester'];
    if (! isset($offeringIds[$key])) {
        $offeringIds[$key] = DB::table('course_offerings')->insertGetId(['course_id' => $c['course'], 'academic_program_id' => 1,
            'department_id' => 1, 'academic_year_id' => $c['year'] === 2025 ? 1 : 2, 'semester_id' => $c['semester'], 'status' => 'closed'], 'course_offering_id');
    }
    $registrations[] = ['student_course_registration_id' => $i, 'student_id' => $c['student'], 'course_offering_id' => $offeringIds[$key],
        'registration_status_id' => 1, 'registration_date' => '2025-01-03'];
}
foreach (array_chunk($registrations, 400) as $chunk) {
    DB::table('student_course_registrations')->insert($chunk);
}
unset($registrations);
$sourceRows = [];
for ($i = 1; $i <= $n; $i++) {
    $c = $context($i);
    ['course' => $course, 'year' => $year, 'semester' => $semester, 'student' => $student] = $c;
    $exam = $i % 61;
    $total = 30 + $exam;
    $sourceRows[$i + 1] = ['B' => $year.'/'.($year + 1), 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => (string) (($year === 2025 ? 4 : 2) + $semester),
        'F' => $courseCodes[$course], 'G' => '9', 'H' => $courseNames[$course], 'I' => $student === 1 ? 'SYNTHETIC' : 'SYN-'.$student,
        'J' => 'Synthetic person '.$i, 'K' => '30', 'L' => (string) $exam, 'M' => null, 'N' => null, 'O' => null, 'P' => null,
        'Q' => (string) $exam, 'R' => (string) $total, 'S' => $total >= 50 ? 'ناجح' : 'راسب'];
}
$hash = TranscriptReplacementFixture::writeShared($output.'/scale.xlsm', $sourceRows, false, $plans);
unset($sourceRows);
$phases = [];
$queries = 0;
$databaseMilliseconds = 0.0;
$schemaQueries = 0;
$uncommitted = 0;
$interruptAt = 0;
DB::listen(function ($q) use (&$queries, &$databaseMilliseconds, &$schemaQueries, &$uncommitted, &$interruptAt, $output, $start) {
    $queries++;
    $databaseMilliseconds += $q->time;
    if (str_contains($q->sql, 'WITH expected_columns')) {
        $schemaQueries++;
    }
    if (str_starts_with(strtolower($q->sql), 'insert into `historical_exam_outcomes`')) {
        $uncommitted++;
        if ($interruptAt > 0 && $uncommitted === $interruptAt) {
            $interruptAt = 0;
            throw new RuntimeException('SYNTHETIC_INTERRUPTION_BEFORE_COMMIT');
        }
        if ($uncommitted % 500 === 0) {
            file_put_contents($output.'/progress.ndjson', CompletionData::json(['stage' => 'UNCOMMITTED_IMPORT_PROGRESS', 'rows' => $uncommitted,
                'elapsed_seconds' => round(microtime(true) - $start, 3), 'queries' => $queries, 'schema_validations' => $schemaQueries,
                'php_peak_bytes' => memory_get_peak_usage(true)])."\n", FILE_APPEND);
        }
    }
});
$phase = function (string $name, callable $work) use (&$phases, &$queries, &$databaseMilliseconds, &$schemaQueries, $output) {
    $q = $queries;
    $databaseTime = $databaseMilliseconds;
    $schema = $schemaQueries;
    $t = microtime(true);
    $result = $work();
    $phases[$name] = ['seconds' => round(microtime(true) - $t, 3), 'queries' => $queries - $q, 'schema_validations' => $schemaQueries - $schema,
        'database_milliseconds' => round($databaseMilliseconds - $databaseTime, 3),
        'php_peak_bytes' => memory_get_peak_usage(true)];
    file_put_contents($output.'/progress.ndjson', CompletionData::json(['completed_phase' => $name] + $phases[$name])."\n", FILE_APPEND);

    return $result;
};
$bundle = $phase('prepare', fn () => app(SharedExamWorkbookSource::class)->prepare($output.'/scale.xlsm', $hash));
CompletionFiles::write($output.'/scale-source.json', $bundle);
$bundle = json_decode(file_get_contents($output.'/scale-source.json'), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail(1);
$reset = app(ExperimentalMarkReset::class);
$authority = null;
$preflight = null;
if (getenv('MARK_IMPORT_APPROVED_AUTHORITY') === '1') {
    $authority = $phase('compile_approved_authority', fn () => app(SharedMarkAuthorityCompiler::class)->compile($bundle,
        app(ExamDatabase::class)->read($actor), ['contract' => SharedMarkAuthorityCompiler::DECISIONS,
            'bundle_hash' => CompletionData::hash($bundle), 'plan_is_authoritative' => true,
            'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []], str_repeat('b', 64)));
    CompletionFiles::write($output.'/approved-authority.json', $authority);
    $authority = json_decode(file_get_contents($output.'/approved-authority.json'), true, flags: JSON_THROW_ON_ERROR);
    $preflight = $phase('preflight_before_reset', fn () => app(SharedMarkImport::class)->preflight($actor, $bundle, $authority));
    CompletionFiles::write($output.'/preflight-before-reset.json', $preflight);
    if ($preflight['proposal']['counts']['selected_contexts'] !== $n) {
        throw new RuntimeException('Approved preflight did not select the synthetic source.');
    }
}
$r = $phase('reset_preview', fn () => $reset->preview($actor, CompletionData::hash($bundle)));
CompletionFiles::write($output.'/scale-reset-review.json', $r);
$resetId = (string) Str::uuid();
CompletionFiles::write($output.'/scale-reset-operation.json', ['operation_id' => $resetId, 'review_hash' => CompletionData::hash($r), 'expected_revision' => $r['expected_revision']]);
$phase('reset', fn () => $reset->reset($actor, $r, CompletionData::hash($r), $r['expected_revision'], $resetId, $output.'/scale-reset-review.json', hash_file('sha256', $output.'/scale-reset-review.json'), $preflight));
$service = app(SharedMarkImport::class);
$review = $phase('import_preview', fn () => $service->preview($actor, $bundle, $resetId, $authority));
if ($review['proposal']['counts']['selected_contexts'] !== $n || $review['proposal']['counts']['held_observations'] !== 0) {
    throw new RuntimeException('Synthetic scale is not wholly selected: '.CompletionData::json($review['proposal']['counts']));
}
CompletionFiles::write($output.'/scale-import-review.json', $review);
$review = json_decode(file_get_contents($output.'/scale-import-review.json'), true, flags: JSON_THROW_ON_ERROR);
$id = (string) Str::uuid();
CompletionFiles::write($output.'/scale-import-operation.json', ['operation_id' => $id, 'review_hash' => CompletionData::hash($review), 'expected_revision' => $review['expected_revision']]);
$files = [['name' => 'source', 'path' => $output.'/scale-source.json', 'sha256' => hash_file('sha256', $output.'/scale-source.json')],
    ['name' => 'review', 'path' => $output.'/scale-import-review.json', 'sha256' => hash_file('sha256', $output.'/scale-import-review.json')]];
$apply = fn () => $service->apply($actor, $bundle, $review, CompletionData::hash($review), $review['expected_revision'], $id, $files);
$interruptAt = min(100, $n - 1);
$revisionBeforeInterruption = DB::table('academic_catalog_control')->where('control_id', 1)->value('revision');
$logsBeforeInterruption = DB::table('user_activity_logs')->count();
$phase('interrupted_import', function () use ($apply, $revisionBeforeInterruption, $logsBeforeInterruption) {
    try {
        $apply();
        throw new RuntimeException('Expected synthetic interruption.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'SYNTHETIC_INTERRUPTION_BEFORE_COMMIT') {
            throw $e;
        }
    }
    if (DB::table(HistoricalExamSchema::OUTCOMES)->count() !== 0 || DB::table(HistoricalExamSchema::WORK)->count() !== 0
        || DB::table(HistoricalExamSchema::CREDITS)->count() !== 0 || DB::table('student_course_results')->count() !== 0
        || DB::table('academic_catalog_control')->where('control_id', 1)->value('revision') !== $revisionBeforeInterruption
        || DB::table('user_activity_logs')->count() !== $logsBeforeInterruption) {
        throw new RuntimeException('Interrupted atomic import left writes, receipts or a changed revision.');
    }
});
$uncommitted = 0;
$result = $phase('import', $apply);
if ($result['imported_results'] !== $n || $result['new_historical_registrations'] !== $newRegistrationCount) {
    throw new RuntimeException('Full-scale source import was incomplete.');
}
$status = $phase('status', fn () => $service->status($actor, $id));
$verify = $phase('verify_import', fn () => $service->verify($actor, $id));
$replay = $phase('exact_replay', $apply);
if ($result !== $status || $result !== $replay || $verify['status'] !== 'VERIFIED') {
    throw new RuntimeException('Full-scale recovery/verification differs.');
}
$publisher = app(SharedMarkPublication::class);
$publication = $phase('approval_preview', fn () => $publisher->preview($actor, $id));
$approvalId = (string) Str::uuid();
CompletionFiles::write($output.'/scale-approval-operation.json', ['operation_id' => $approvalId, 'review_hash' => CompletionData::hash($publication), 'expected_revision' => $publication['expected_revision']]);
$approved = $phase('explicit_approval', fn () => $publisher->approve($actor, $publication, CompletionData::hash($publication), $publication['expected_revision'], $approvalId));
$final = $phase('verify_approval', fn () => $publisher->verify($actor, $approvalId));
if ($final['status'] !== 'VERIFIED' || $approved['blocked_offerings'] !== []) {
    throw new RuntimeException('Full-scale explicit approval verification differs.');
}
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'synthetic_only' => true,
    'observations' => $n, 'imported_results' => $result['imported_results'], 'new_historical_registrations' => $result['new_historical_registrations'],
    'students' => $studentCount, 'courses' => $courseCount, 'offering_contexts' => DB::table('course_offerings')->count(), 'calendar_years' => 2, 'semesters_per_year' => 2,
    'source_bytes' => filesize($output.'/scale-source.json'), 'review_bytes' => filesize($output.'/scale-import-review.json'), 'phases' => $phases,
    'review_contract' => $review['contract'], 'approved_authority' => $authority !== null,
    'interruption' => ['uncommitted_actions' => min(100, $n - 1), 'fully_rolled_back' => true, 'same_persisted_uuid_and_original_review_reused' => true],
    'approved_offerings' => $approved['approved_offerings'], 'elapsed_seconds' => round(microtime(true) - $start, 3),
    'php_peak_bytes' => memory_get_peak_usage(true), 'memory_limit' => ini_get('memory_limit'),
    'limits' => ['Synthetic legacy-plan context with installed real I/historical packages.', 'No real source applied. Throughput on a production server is not established.', '11.4.9 is not proof of 10.11 compatibility.']];
CompletionFiles::write($output.'/scale-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
