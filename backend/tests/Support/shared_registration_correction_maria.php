<?php

/** Invoked only by the explicit fresh-database MariaDB harness. Synthetic data, installed guards. */
use AlRowad\Operator\ExperimentalRegistrationPreview\ReadOnlySqlGuard;
use App\Models\User;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\ExperimentalRegistrationCorrection;
use App\Services\TranscriptReplacement\ExperimentalRegistrationReview;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkContinuationPublication;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

require_once dirname(__DIR__, 2).'/tools/experimental-registration-preview/ReadOnlySqlGuard.php';

$start = microtime(true);
SharedMarkMariaFixture::initialize();
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    } $checks[] = $label;
};
// Dedicated disposable server only; simulate production's +03 display without changing stored instants.
DB::statement("SET GLOBAL time_zone='+03:00'");
DB::statement("SET SESSION time_zone='+03:00'");
DB::table('student_course_registrations')->update(['created_at' => '2025-01-01 03:00:00', 'updated_at' => '2025-01-01 03:00:00']);
DB::statement('ALTER TABLE student_course_registrations MODIFY created_at TIMESTAMP NOT NULL, MODIFY updated_at TIMESTAMP NOT NULL');
Schema::create('student_statuses', function (Blueprint $t) {
    $t->increments('student_status_id');
    $t->string('status_code');
});
DB::table('student_statuses')->insert(['student_status_id' => 1, 'status_code' => 'active']);
Schema::table('students', fn (Blueprint $t) => $t->integer('student_status_id')->default(1));
DB::table('registration_statuses')->insert(['registration_status_id' => 2, 'status_code' => 'dropped', 'is_active' => 1]);
DB::table('students')->insert(['student_id' => 2, 'student_number' => 'SYNTHETIC2', 'academic_program_id' => 1, 'student_status_id' => 1]);
DB::table('student_course_registrations')->insert(['student_course_registration_id' => 2, 'student_id' => 2, 'course_offering_id' => 1,
    'registration_status_id' => 4, 'result_status_id' => null, 'created_at' => '2025-01-01 03:00:00', 'updated_at' => '2025-01-01 03:00:00']);
DB::table('student_grade_components')->insert(['student_course_registration_id' => 2, 'grade_component_id' => 1, 'mark' => null]);
DB::unprepared('CREATE TABLE synthetic_unknown_registration_reference (id INT PRIMARY KEY, registration_id INT, FOREIGN KEY(registration_id) REFERENCES student_course_registrations(student_course_registration_id)) ENGINE=InnoDB');
$workbook = $output.'/synthetic.xlsm';
$sha = TranscriptReplacementFixture::writeShared($workbook, [
    2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'M' => null, 'N' => null, 'P' => null, 'Q' => '50', 'R' => '80', 'S' => 'ناجح'],
    3 => ['B' => '2024/2025', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'M' => null, 'N' => null, 'P' => null, 'Q' => '50', 'R' => '80', 'S' => 'ناجح'],
], false, [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']], []);
$source = app(SharedExamWorkbookSource::class)->prepare($workbook, $sha);
CompletionFiles::write($output.'/source.json', $source);
$source = json_decode(file_get_contents($output.'/source.json'), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail(1);
$authority = app(SharedMarkAuthorityCompiler::class)->compile($source, app(ExamDatabase::class)->read($actor), ['contract' => SharedMarkAuthorityCompiler::DECISIONS,
    'bundle_hash' => CompletionData::hash($source), 'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []], str_repeat('b', 64));
CompletionFiles::write($output.'/authority.json', $authority);
$reset = app(ExperimentalMarkReset::class);
$review = $reset->preview($actor, CompletionData::hash($source));
CompletionFiles::write($output.'/reset.json', $review);
$resetId = (string) Str::uuid();
$reset->reset($actor, $review, CompletionData::hash($review), $review['expected_revision'], $resetId, $output.'/reset.json', hash_file('sha256', $output.'/reset.json'));
$imports = app(SharedMarkImport::class);
$r = $imports->preview($actor, $source, $resetId, $authority);
CompletionFiles::write($output.'/import.json', $r);
$importId = (string) Str::uuid();
$imports->apply($actor, $source, $r, CompletionData::hash($r), $r['expected_revision'], $importId, [
    ['name' => 'source', 'path' => $output.'/source.json', 'sha256' => hash_file('sha256', $output.'/source.json')],
    ['name' => 'review', 'path' => $output.'/import.json', 'sha256' => hash_file('sha256', $output.'/import.json')]]);
$publisher = app(SharedMarkPublication::class);
$r = $publisher->preview($actor, $importId);
$check(count($r['eligible_offerings']) === 1 && count($r['blocked_offerings']) === 1, 'separate_first_approval_is_partial_with_uncovered_completed_registration');
$previous = (string) Str::uuid();
$parent = $publisher->approve($actor, $r, CompletionData::hash($r), $r['expected_revision'], $previous);
$makeManifest = function () use ($previous, $source, $authority, $output) {
    $registration = (array) DB::table('student_course_registrations')->where('student_course_registration_id', 2)->first();
    // Exact UTC snapshot values. Live row displays +03, epoch comparison must prove equivalence.
    $epochs = ExperimentalRegistrationReview::timestampEpochs([2])[2];
    foreach ($epochs as $k => $v) {
        $registration[$k] = gmdate('Y-m-d H:i:s', (int) $v);
    }
    $subset = fn ($row, $fields) => array_intersect_key((array) $row, array_flip($fields));

    return ['contract' => ExperimentalRegistrationReview::MANIFEST, 'source_hash' => CompletionData::hash($source), 'authority_hash' => CompletionData::hash($authority),
        'source_file_sha256' => hash_file('sha256', $output.'/source.json'), 'authority_file_sha256' => hash_file('sha256', $output.'/authority.json'),
        'current_enrollment_hash' => CompletionData::hash([]), 'previous_approval_operation_id' => $previous, 'reason' => 'Synthetic authorized experimental-data correction',
        'registrations' => [['registration_id' => 2, 'classification' => 'STUDENT_ABSENT_FROM_SOURCE', 'expected_registration' => $registration,
            'expected_student' => $subset(DB::table('students')->where('student_id', 2)->first(), ['student_id', 'student_number', 'academic_program_id', 'student_status_id', 'deleted_at']),
            'expected_course' => $subset(DB::table('courses')->where('course_id', 413)->first(), ['course_id', 'course_code', 'course_name', 'credit_hours', 'is_active']),
            'expected_offering' => $subset(DB::table('course_offerings')->where('course_offering_id', 1)->first(), ['course_offering_id', 'course_id', 'department_id', 'academic_program_id', 'academic_year_id', 'semester_id'])]]];
};
$service = app(ExperimentalRegistrationCorrection::class);
$manifest = $makeManifest();
DB::table('synthetic_unknown_registration_reference')->insert(['id' => 1, 'registration_id' => 2]);
$r = $service->preview($actor, $manifest, $source, $authority, []);
$check(in_array('protected_reference:synthetic_unknown_registration_reference.registration_id', $r['actions'][0]['blockers'], true), 'unknown_direct_fk_blocks_empty_registration_correction');
DB::table('synthetic_unknown_registration_reference')->delete(); // Synthetic dependency only.
CompletionFiles::write($output.'/manifest.json', $manifest);
$previewPath = $output.'/preview.json';
$previewLocks = [];
$readingPreview = true;
$previewGuard = new ReadOnlySqlGuard;
$guardMode = 'old';
$oldRejection = null;
DB::connection()->beforeExecuting(function ($sql) use (&$readingPreview, &$guardMode, &$oldRejection, $previewGuard) {
    if (! $readingPreview) {
        return;
    }
    if ($guardMode === 'old') {
        $clean = preg_replace("/'(?:''|[^'])*'/s", "''", $sql);
        if (preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|CALL|ALTER|DROP|CREATE|TRUNCATE|GRANT|REVOKE|SET|GET_LOCK|RELEASE_LOCK)\b/i', $clean, $match)) {
            $oldRejection = strtoupper($match[0]);
            throw new RuntimeException('Synthetic reproduction of the r2 read-only guard rejection.');
        }
    } else {
        $previewGuard->assertRead($sql);
    }
});
DB::listen(function ($q) use (&$previewLocks, &$readingPreview) {
    if ($readingPreview && str_contains(strtolower($q->sql), 'for update')) {
        $previewLocks[] = $q->sql;
    }
});
$args = ['--actor' => '1', '--manifest' => $output.'/manifest.json', '--manifest-sha256' => hash_file('sha256', $output.'/manifest.json'), '--source' => $output.'/source.json',
    '--source-sha256' => hash_file('sha256', $output.'/source.json'), '--authority' => $output.'/authority.json', '--authority-sha256' => hash_file('sha256', $output.'/authority.json'), '--workbook' => $workbook];
$count = DB::table('user_activity_logs')->count();
$oldCode = Artisan::call('transcript-replacement:experimental-registrations', $args + ['action' => 'preview', '--output' => $output.'/old-guard-review.json']);
$check($oldCode === 1 && $oldRejection === 'REPLACE' && ! file_exists($output.'/old-guard-review.json'), 'old_guard_reproduces_replace_function_false_positive_through_actual_preview');
$check(DB::table('user_activity_logs')->count() === $count, 'old_guard_failure_has_no_receipt_or_academic_write');
$guardMode = 'new';
$previewCode = Artisan::call('transcript-replacement:experimental-registrations', $args + ['action' => 'preview', '--output' => $previewPath]);
if ($previewCode !== 0) {
    throw new RuntimeException(Artisan::output());
}
$check(true, 'persisted_preview_command_succeeds');
$readingPreview = false;
$check($previewGuard->rejections() === [], 'actual_private_guard_accepts_complete_preview_and_real_schema_introspection');
$check($previewLocks === [], 'read_only_preview_has_no_locking_reads');
$r = json_decode(file_get_contents($previewPath), true, flags: JSON_THROW_ON_ERROR);
$check($r['status'] === 'REVIEW_REQUIRED' && DB::table('user_activity_logs')->count() === $count, 'utc_timestamp_snapshot_matches_plus_three_live_without_preview_writes');
$originalId = (string) Str::uuid();
$apply = $args + ['action' => 'apply', '--review' => $previewPath, '--review-sha256' => hash_file('sha256', $previewPath), '--review-hash' => CompletionData::hash($r),
    '--expected-revision' => $r['expected_revision'], '--operation-id' => $originalId, '--confirm' => 'void-reviewed-empty-experimental-registrations'];
$spawn = function ($arguments, $result) use ($output) {
    $pipes = [];
    $p = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php', 'worker-registration-correction', $arguments, $result],
        [['pipe', 'r'], ['file', $output.'/'.$result.'.stdout', 'w'], ['file', $output.'/'.$result.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource($p)) {
        throw new RuntimeException('Independent PHP worker unavailable.');
    }
    fclose($pipes[0]);

    return $p;
};
CompletionFiles::write($output.'/stale-args.json', $apply);
$pdo = new PDO('mysql:host=127.0.0.1;port='.getenv('MARK_RESET_TEST_PORT').';dbname='.DB::getDatabaseName().';charset=utf8mb4', 'root', getenv('MARK_RESET_TEST_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->exec('UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1');
$pdo->exec("UPDATE student_course_registrations SET notes='Independent reviewed context change' WHERE student_course_registration_id=2");
$worker = $spawn('stale-args.json', 'stale.json');
usleep(400000);
$pdo->commit();
$check(proc_close($worker) === 1, 'independent_catalog_first_registration_change_blocks_old_review');
$check(! file_exists($output.'/stale.json') && DB::table('student_course_registrations')->where('student_course_registration_id', 2)->value('registration_status_id') === 4, 'stale_attempt_has_no_status_write_or_receipt');
// Restore only this synthetic competing mutation to run the independent success scenario.
DB::table('student_course_registrations')->where('student_course_registration_id', 2)->update(['notes' => $manifest['registrations'][0]['expected_registration']['notes']]);
// Explicit re-review of changed synthetic context, with a new UUID; no automatic rebase.
$manifest = $makeManifest();
CompletionFiles::write($output.'/manifest-fresh.json', $manifest);
$args['--manifest'] = $output.'/manifest-fresh.json';
$args['--manifest-sha256'] = hash_file('sha256', $args['--manifest']);
$previewPath = $output.'/preview-fresh.json';
$check(Artisan::call('transcript-replacement:experimental-registrations', $args + ['action' => 'preview', '--output' => $previewPath]) === 0, 'explicit_fresh_preview');
$r = json_decode(file_get_contents($previewPath), true, flags: JSON_THROW_ON_ERROR);
$id = (string) Str::uuid();
$apply = $args + ['action' => 'apply', '--review' => $previewPath, '--review-sha256' => hash_file('sha256', $previewPath), '--review-hash' => CompletionData::hash($r),
    '--expected-revision' => $r['expected_revision'], '--operation-id' => $id, '--confirm' => 'void-reviewed-empty-experimental-registrations'];
CompletionFiles::write($output.'/apply-args.json', $apply);
$before = [];
foreach (['students', 'student_course_results', 'student_grade_components', 'historical_exam_outcomes', 'registration_credit_evidence', 'grade_approvals', 'grade_part_approvals'] as $table) {
    $before[$table] = CompletionData::hash(DB::table($table)->get()->map(fn ($r) => (array) $r)->all());
}
$workers = [$spawn('apply-args.json', 'a.json'), $spawn('apply-args.json', 'b.json')];
$check(array_map(fn ($p) => proc_close($p), $workers) === [0, 0], 'two_independent_connections_same_uuid_one_commit_and_exact_replay');
$check(file_get_contents($output.'/a.json') === file_get_contents($output.'/b.json'), 'lost_response_recovered_exact_result_before_revision_check');
$check(DB::table('user_activity_logs')->where('action_code', 'student_completion.experimental_registration_voided')->count() === 1, 'exactly_one_audited_registration_correction');
foreach ($before as $table => $hash) {
    $check($hash === CompletionData::hash(DB::table($table)->get()->map(fn ($r) => (array) $r)->all()), 'unchanged_content_'.$table);
}
$check($service->verify($actor, $id)['status'] === 'VERIFIED' && $publisher->verify($actor, $previous)['status'] === 'VERIFIED', 'both_receipts_verify_with_exact_committed_correction_proof');
$next = app(SharedMarkContinuationPublication::class);
$r = $next->preview($actor, $previous, $id);
$check(count($r['eligible_offerings']) === 1 && $r['blocked_offerings'] === [], 'only_newly_fully_covered_offering_becomes_eligible');
$approval = (string) Str::uuid();
$result = $next->approve($actor, $r, CompletionData::hash($r), $r['expected_revision'], $approval);
$check($result['approved_offerings'] === 2 && $result['newly_approved_offerings'] === 1, 'explicit_continuation_keeps_previous_approval_and_adds_one');
$check($publisher->verify($actor, $approval)['status'] === 'VERIFIED', 'latest_cumulative_publication_verifies');
$logs = DB::table('user_activity_logs')->count();
$check($result === $next->approve($actor, $r, CompletionData::hash($r), $r['expected_revision'], $approval) && $logs === DB::table('user_activity_logs')->count(), 'continuation_replay_does_not_repeat_approval');
$check($before['student_course_results'] === CompletionData::hash(DB::table('student_course_results')->get()->map(fn ($r) => (array) $r)->all()), 'official_marks_and_announcement_dates_unchanged_after_publication');
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'synthetic_only' => true, 'checks' => $checks, 'check_count' => count($checks),
    'elapsed_seconds' => round(microtime(true) - $start, 3), 'php_peak_bytes' => memory_get_peak_usage(true), 'limits' => ['Synthetic correctness/concurrency fixture; not a full-size production rehearsal.', 'No real source data or SQL imported.']];
CompletionFiles::write($output.'/registration-correction-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
