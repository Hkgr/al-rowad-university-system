<?php

/** Fresh synthetic database only. No university SQL dump is imported. */
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;

$database = getenv('MARK_RESET_TEST_DATABASE') ?: '';
$output = getenv('MARK_RESET_TEST_OUTPUT') ?: '';
$mode = $argv[1] ?? '';
$testPort = getenv('MARK_RESET_TEST_PORT') ?: '33097';
$testPassword = getenv('MARK_RESET_TEST_PASSWORD') ?: '';
if (! ctype_digit($testPort) || (int) $testPort < 20000 || (int) $testPort > 60000) {
    throw new RuntimeException('An isolated high MariaDB port is required.');
}
if (! preg_match('/^codex_shared_catalogue_marks_[a-z0-9_]+$/D', $database) || ! is_dir($output)) {
    throw new RuntimeException('An explicit fresh synthetic test database and output directory are required.');
}
foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $output.'/absent-config.php', 'DB_CONNECTION' => 'mysql',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => $testPort, 'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => $testPassword, 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
if ($mode === 'import-pairs-run') {
    require_once dirname(__DIR__).'/mariadb/CatalogEnvironment.php';
    $environment = new CatalogEnvironment;
    if ((int) $testPort !== $environment->config['port']) {
        throw new RuntimeException('Unexpected MariaDB test port.');
    }
    $environment->connect(true);
}
if (in_array($mode, ['run', 'import-run', 'import-scale', 'import-append-run', 'import-bindings-run', 'import-hold-run', 'import-registration-correction-run', 'import-supplement-run', 'import-pairs-run'], true)) {
    $pdo = new PDO('mysql:host=127.0.0.1;port='.$testPort.';charset=utf8mb4', 'root', $testPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $query = $pdo->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name=?');
    $query->execute([$database]);
    if ($query->fetch()) {
        throw new RuntimeException('Refusing to overwrite an existing database.');
    }
    $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
});
if (DB::getDatabaseName() !== $database || DB::getDriverName() !== 'mysql' || ! app()->environment('testing')) {
    throw new RuntimeException('Isolation failure.');
}
if (in_array($mode, ['worker', 'worker-import', 'worker-registration-correction', 'worker-supplement'], true)) {
    $arguments = json_decode(file_get_contents($output.'/'.$argv[2]), true, flags: JSON_THROW_ON_ERROR);
    $arguments['--output'] = $output.'/'.$argv[3];
    $workerStart = microtime(true);
    $workerQueries = 0;
    $workerDatabaseMs = 0.0;
    $workerRows = 0;
    $workerCompleted = false;
    DB::listen(function ($q) use (&$workerQueries, &$workerDatabaseMs, &$workerRows, $workerStart, $output) {
        $workerQueries++;
        $workerDatabaseMs += $q->time;
        if (str_starts_with(strtolower($q->sql), 'insert into `historical_exam_outcomes`') && ++$workerRows % 500 === 0) {
            file_put_contents($output.'/worker-progress.ndjson', CompletionData::json(['uncommitted_rows' => $workerRows,
                'elapsed_seconds' => round(microtime(true) - $workerStart, 3), 'queries' => $workerQueries,
                'php_peak_bytes' => memory_get_peak_usage(true)])."\n", FILE_APPEND);
        }
    });
    register_shutdown_function(function () use (&$workerQueries, &$workerDatabaseMs, &$workerRows, &$workerCompleted, $workerStart, $output, $argv) {
        $error = error_get_last();
        $fatal = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $error : null;
        CompletionFiles::write($output.'/'.$argv[3].'.metrics.json', ['completed' => $workerCompleted, 'fatal' => $fatal,
            'queries' => $workerQueries, 'database_milliseconds' => round($workerDatabaseMs, 3),
            'uncommitted_action_count_observed' => $workerRows, 'elapsed_seconds' => round(microtime(true) - $workerStart, 3),
            'php_peak_bytes' => memory_get_peak_usage(true), 'memory_limit' => ini_get('memory_limit')]);
    });
    $command = match ($mode) {
        'worker' => 'transcript-replacement:marks',
        'worker-registration-correction' => 'transcript-replacement:experimental-registrations',
        'worker-supplement' => 'transcript-replacement:supplement-marks',
        default => 'transcript-replacement:import-marks',
    };
    $code = Artisan::call($command, $arguments);
    $workerCompleted = true;
    echo Artisan::output();
    exit($code);
}
if ($mode === 'import-run') {
    require __DIR__.'/shared_marks_maria_acceptance.php';
    exit;
}
if ($mode === 'import-pairs-run') {
    require __DIR__.'/shared_registration_pairs_maria.php';
    exit;
}
if ($mode === 'import-supplement-run') {
    require __DIR__.'/shared_marks_maria_supplement.php';
    exit;
}
if ($mode === 'import-scale') {
    require __DIR__.'/shared_marks_maria_scale.php';
    exit;
}
if (in_array($mode, ['import-append-run', 'import-bindings-run'], true)) {
    require __DIR__.'/shared_marks_maria_append.php';
    exit;
}
if ($mode === 'import-hold-run') {
    require __DIR__.'/shared_marks_maria_hold.php';
    exit;
}
if ($mode === 'import-registration-correction-run') {
    require __DIR__.'/shared_registration_correction_maria.php';
    exit;
}
if ($mode === 'import-scale-check-cli') {
    require __DIR__.'/shared_marks_maria_scale_cli.php';
    exit;
}
if ($mode === 'import-scale-recover') {
    require __DIR__.'/shared_marks_maria_scale_recovery.php';
    exit;
}
if ($mode !== 'run') {
    throw new RuntimeException('Use run or worker.');
}
$start = microtime(true);
SharedMarkMariaFixture::initialize();
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    $checks[] = $label;
};
$service = app(ExperimentalMarkReset::class);
$actor = User::findOrFail(1);
$makeReview = function (string $suffix) use ($output, $service, $actor): array {
    $r = $service->preview($actor, str_repeat('a', 64));
    if ($r['blockers'] !== []) {
        throw new RuntimeException(CompletionData::json($r['blockers']));
    }
    $path = $output.'/review-'.$suffix.'.json';
    CompletionFiles::write($path, $r);
    $args = ['action' => 'reset', '--actor' => '1', '--review' => $path, '--review-sha256' => hash_file('sha256', $path),
        '--review-hash' => CompletionData::hash($r), '--expected-revision' => $r['expected_revision'],
        '--operation-id' => (string) Str::uuid(), '--confirm' => 'clear-all-experimental-marks'];
    CompletionFiles::write($output.'/args-'.$suffix.'.json', $args);

    return $args;
};
$spawn = function (string $arguments, string $result) use ($output) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __FILE__, 'worker', $arguments, $result],
        [['pipe', 'r'], ['file', $output.'/'.$result.'.stdout', 'w'], ['file', $output.'/'.$result.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource($process)) {
        throw new RuntimeException('Could not launch independent PHP connection.');
    }
    fclose($pipes[0]);

    return $process;
};
$args = $makeReview('race');
DB::beginTransaction();
DB::table('academic_catalog_control')->where('control_id', 1)->lockForUpdate()->first();
$worker = $spawn('args-race.json', 'race-result.json');
usleep(450000);
$check(proc_get_status($worker)['running'], 'second_connection_waits_for_catalogue_lock');
DB::table('student_grade_components')->where('student_grade_component_id', 1)->update(['mark' => '18.00']);
DB::commit();
$code = proc_close($worker);
$check($code !== 0 && str_contains(file_get_contents($output.'/race-result.json.stdout'), 'stale'), 'concurrent_grade_write_invalidates_review');
$check(DB::table('student_grade_components')->value('mark') === '18.00' && DB::table('user_activity_logs')->count() === 0, 'race_keeps_new_mark_and_no_receipt');

// Reproduce the supplied old-mark inventory sizes with wholly synthetic identities and values.
foreach (array_chunk(range(2, 7925), 400) as $ids) {
    DB::table('students')->insert(array_map(fn ($i) => ['student_id' => $i, 'student_number' => 'SYN-RESET-'.$i,
        'academic_program_id' => 1, 'current_academic_level_id' => 1, 'first_name' => 'Synthetic', 'last_name' => 'Reset '.$i], $ids));
    DB::table('student_course_registrations')->insert(array_map(fn ($i) => ['student_course_registration_id' => $i, 'student_id' => $i, 'course_offering_id' => 1, 'result_status_id' => 1], $ids));
}
foreach (array_chunk(range(2, 7911), 400) as $ids) {
    DB::table('student_course_results')->insert(array_map(fn ($i) => ['student_course_result_id' => $i, 'student_course_registration_id' => $i, 'final_mark' => (string) ($i % 101), 'result_status_id' => 1], $ids));
}
foreach (array_chunk(range(2, 3590), 400) as $ids) {
    DB::table('student_grade_components')->insert(array_map(fn ($i) => ['student_grade_component_id' => $i, 'student_course_registration_id' => $i, 'mark' => (string) ($i % 61)], $ids));
}
$args = $makeReview('full');
$reviewBytes = filesize($args['--review']);
$applyStart = microtime(true);
$workers = [$spawn('args-full.json', 'result-a.json'), $spawn('args-full.json', 'result-b.json')];
$codes = array_map(fn ($p) => proc_close($p), $workers);
$check($codes === [0, 0], 'two_connections_same_uuid_succeed_by_single_commit_and_replay');
$a = json_decode(file_get_contents($output.'/result-a.json'), true, flags: JSON_THROW_ON_ERROR);
$b = json_decode(file_get_contents($output.'/result-b.json'), true, flags: JSON_THROW_ON_ERROR);
$check(CompletionData::hash($a) === CompletionData::hash($b), 'replay_result_identical');
$check(DB::table('student_course_results')->count() === 0 && ! DB::table('student_grade_components')->whereNotNull('mark')->exists()
    && ! DB::table('student_course_registrations')->whereNotNull('result_status_id')->exists(), 'full_reset_empty_values');
$check(DB::table('student_course_registrations')->count() === 7925 && DB::table('student_grade_components')->count() === 3590, 'registration_and_component_identities_retained');
$check(DB::table('grade_audit_logs')->count() === 3591 && DB::table('grade_approvals')->count() === 1
    && DB::table('grade_part_approval_events')->count() === 1, 'audit_approval_and_receipt_not_duplicated');
$check($service->verify($actor, $args['--operation-id'])['status'] === 'VERIFIED', 'status_and_verify_on_real_mariadb');
$check($service->status($actor, $args['--operation-id']) === $a, 'lost_response_recovered_by_status');
$peak = [];
foreach (['a', 'b'] as $suffix) {
    $summary = json_decode(trim(file_get_contents($output.'/result-'.$suffix.'.json.stdout')), true, flags: JSON_THROW_ON_ERROR);
    $peak[] = $summary['php_peak_bytes'];
}
$check(max($peak) < 2 * 1024 ** 3, 'full_reset_under_two_gib_php_limit');
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION,
    'synthetic_only' => true, 'checks' => $checks, 'check_count' => count($checks),
    'inventory' => ['results' => 7911, 'populated_marks' => 3590, 'registrations' => 7925],
    'review_bytes' => $reviewBytes, 'worker_php_peak_bytes' => $peak, 'apply_and_replay_elapsed_seconds' => round(microtime(true) - $applyStart, 3),
    'elapsed_seconds' => round(microtime(true) - $start, 3), 'parent_php_peak_bytes' => memory_get_peak_usage(true),
    'limitations' => ['11.4.9 is not proof of 10.11 compatibility.', 'Synthetic reduced schema; university dump not imported.', 'This mode verifies reset only; import has separate acceptance and scale modes.']];
CompletionFiles::write($output.'/verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
