<?php

/** Recover the SAME persisted synthetic scale operation through actual console commands. No fresh database or replacement import UUID. */
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Support\HistoricalExamSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$start = microtime(true);
$original = realpath(getenv('MARK_IMPORT_SCALE_ORIGINAL') ?: '');
if (! $original || realpath($output) === $original || DB::table('students')->where('student_id', 1)->value('student_number') !== 'SYNTHETIC') {
    throw new RuntimeException('An existing wholly synthetic scale fixture and a fresh separate recovery directory are required.');
}
$read = static fn ($path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$op = $read($original.'/scale-import-operation.json');
$reset = $read($original.'/scale-reset-operation.json');
$actor = User::findOrFail(1);
$metrics = [];
$command = function (string $worker, string $name, array $args) use ($output, $read, &$metrics): array {
    CompletionFiles::write($output.'/'.$name.'.args.json', $args);
    $pipes = [];
    $p = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php', $worker, $name.'.args.json', $name.'.json'],
        [['pipe', 'r'], ['file', $output.'/'.$name.'.stdout', 'w'], ['file', $output.'/'.$name.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource($p)) {
        throw new RuntimeException('Could not launch the isolated actual-command worker.');
    }
    fclose($pipes[0]);
    $code = proc_close($p);
    $metrics[$name] = $read($output.'/'.$name.'.json.metrics.json') + ['exit_code' => $code];
    file_put_contents($output.'/recovery-progress.ndjson', CompletionData::json(['completed_command' => $name] + $metrics[$name])."\n", FILE_APPEND);

    return ['code' => $code, 'result' => is_file($output.'/'.$name.'.json') ? $read($output.'/'.$name.'.json') : null,
        'stdout' => file_get_contents($output.'/'.$name.'.stdout')];
};
$status = $command('worker-import', 'initial-status', ['action' => 'status', '--actor' => '1', '--operation-id' => $op['operation_id']]);
if ($status['code'] !== 0) {
    if (! str_contains($status['stdout'], 'shared_marks_result_not_found')
        || (string) DB::table('academic_catalog_control')->where('control_id', 1)->value('revision') !== $op['expected_revision']
        || app(ExperimentalMarkReset::class)->verify($actor, $reset['operation_id'])['status'] !== 'VERIFIED') {
        throw new RuntimeException('Recovery blocked: inspect status, reset proof and the ORIGINAL revision. No override or replacement UUID.');
    }
}
$args = ['action' => 'apply', '--actor' => '1', '--source' => $original.'/scale-source.json',
    '--source-hash' => hash_file('sha256', $original.'/scale-source.json'), '--workbook' => $original.'/scale.xlsm',
    '--review' => $original.'/scale-import-review.json', '--review-sha256' => hash_file('sha256', $original.'/scale-import-review.json'),
    '--review-hash' => $op['review_hash'], '--expected-revision' => $op['expected_revision'], '--operation-id' => $op['operation_id'],
    '--confirm' => 'import-reviewed-results-leave-held-rows'];
$apply = $command('worker-import', 'explicit-original-apply', $args);
if ($apply['code'] !== 0 || $apply['result']['imported_results'] !== 14189 || $apply['result']['new_historical_registrations'] !== 5100) {
    throw new RuntimeException('Original apply did not complete as expected. Preserve files, original UUID and stderr; no automatic retry.');
}
$result = $apply['result'];
$status = $command('worker-import', 'completed-status', ['action' => 'status', '--actor' => '1', '--operation-id' => $op['operation_id']]);
$verify = $command('worker-import', 'import-verify', ['action' => 'verify', '--actor' => '1', '--operation-id' => $op['operation_id']]);
$counts = static fn () => collect(['student_course_results', 'student_course_registrations', HistoricalExamSchema::WORK,
    HistoricalExamSchema::CREDITS, HistoricalExamSchema::OUTCOMES, 'user_activity_logs'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
$beforeReplay = $counts();
$replay = $command('worker-import', 'exact-original-replay', $args);
if ($status['code'] !== 0 || $verify['code'] !== 0 || $replay['code'] !== 0 || $verify['result']['status'] !== 'VERIFIED'
    || $status['result'] !== $result || $replay['result'] !== $result || $beforeReplay !== $counts()) {
    throw new RuntimeException('Status, verification or exact replay differs or added records/audit.');
}
$pub = $command('worker-import', 'approval-review', ['action' => 'approval-preview', '--actor' => '1', '--import-operation-id' => $op['operation_id']]);
if ($pub['code'] !== 0 || $pub['result']['blocked_offerings'] !== []) {
    throw new RuntimeException('Synthetic explicit approval is blocked.');
}
$approvalId = (string) Str::uuid();
CompletionFiles::write($output.'/approval-operation.json', ['operation_id' => $approvalId, 'review_hash' => CompletionData::hash($pub['result']),
    'expected_revision' => $pub['result']['expected_revision'], 'purpose' => 'separate explicit SYNTHETIC approval, never a replacement import operation']);
$marksBeforeApproval = DB::table('student_course_results')->orderBy('student_course_result_id')->get()->map(fn ($r) => CompletionData::hash((array) $r))->all();
$approve = $command('worker-import', 'explicit-approval', ['action' => 'approve', '--actor' => '1',
    '--review' => $output.'/approval-review.json', '--review-sha256' => hash_file('sha256', $output.'/approval-review.json'),
    '--review-hash' => CompletionData::hash($pub['result']), '--expected-revision' => $pub['result']['expected_revision'],
    '--operation-id' => $approvalId, '--confirm' => 'approve-reviewed-source-offerings-only']);
$final = $command('worker-import', 'approval-verify', ['action' => 'verify-approval', '--actor' => '1', '--operation-id' => $approvalId]);
if ($approve['code'] !== 0 || $final['code'] !== 0 || $final['result']['status'] !== 'VERIFIED'
    || $marksBeforeApproval !== DB::table('student_course_results')->orderBy('student_course_result_id')->get()->map(fn ($r) => CompletionData::hash((array) $r))->all()) {
    throw new RuntimeException('Explicit approval changed source results or did not verify.');
}
if (DB::table('student_grade_components')->whereNotNull('mark')->exists() || DB::table('student_course_results')->whereNotNull('result_announced_at')->exists()) {
    throw new RuntimeException('An activity mark or announcement was invented.');
}
CompletionFiles::write($output.'/recovery-verification.json', ['status' => 'PASS', 'synthetic_only' => true,
    'server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'original_import_uuid_reused' => true,
    'original_expected_revision' => $op['expected_revision'], 'original_review_hash_preserved' => true,
    'observations' => 14189, 'new_historical_registrations' => 5100, 'students' => DB::table('students')->count(),
    'courses' => DB::table('courses')->count(), 'offerings' => DB::table('course_offerings')->count(),
    'final_counts' => $counts(), 'approved_offerings' => $approve['result']['approved_offerings'],
    'source_bytes' => filesize($original.'/scale-source.json'), 'review_bytes' => filesize($original.'/scale-import-review.json'),
    'commands' => $metrics, 'elapsed_seconds' => round(microtime(true) - $start, 3), 'parent_php_peak_bytes' => memory_get_peak_usage(true),
    'peak_worker_php_bytes' => max(array_column($metrics, 'php_peak_bytes')),
    'limits' => ['Existing synthetic database resumed; no university dump imported.', 'No MariaDB 10.11 claim.', 'No production or real source apply.', 'Prior attached session ended before commit; its exact termination cause is not established.']]);
echo 'SYNTHETIC_RECOVERY_VERIFIED'.PHP_EOL;
