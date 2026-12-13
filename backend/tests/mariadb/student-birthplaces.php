<?php

/** Synthetic fixtures on the existing, verified disposable server; never import a dump. */
require __DIR__.'/CatalogEnvironment.php';

use App\Exceptions\AcademicRecordException;
use App\Services\StudentBirthplaces\BirthplaceSource;
use App\Services\StudentCompletion\CompletionData;
use App\Support\StudentBirthplace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BirthplaceFixture;
use Tests\Support\StudentDisciplineFixture as Actors;

$environment = new CatalogEnvironment;
$root = $environment->connect(true); // Verifies hostname, datadir, port and actual server version.
$c = $environment->config;
$database = $argv[1] ?? '';
$worker = ($argv[2] ?? '') === 'worker';
if (! preg_match('/^codex_student_birthplace_[a-f0-9]{16}$/D', $database)) {
    throw new RuntimeException('Fresh isolated database name required.');
}
$private = $c['directory'].'/'.$database;
foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(hash('sha256', $database, true)), 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require_once dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->useEnvironmentPath($c['directory']);
$app->loadEnvironmentFrom('no-student-birthplace-env');
$app->make(Kernel::class)->bootstrap();
$connect = function () use ($c, $database) {
    config(['database.default' => 'mysql', 'database.connections.mysql' => [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $c['port'], 'database' => $database, 'username' => 'root', 'password' => $c['root_password'],
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
    ]]);
    DB::purge('mysql');

    return DB::connection()->getPdo();
};
if ($worker) {
    $connect();
    if (DB::table('birthplace_test_marker')->value('marker') !== $database) {
        throw new RuntimeException('Missing disposable database marker.');
    }
    echo "ENTERED\n";
    flush();
    $args = json_decode(file_get_contents($private.'/race.json'), true, flags: JSON_THROW_ON_ERROR);
    $code = Artisan::call('students:birthplaces', $args);
    echo json_encode(['exit' => $code, 'output' => Artisan::output()], JSON_THROW_ON_ERROR)."\n";
    exit;
}

$checks = 0;
$check = function (bool $ok, string $message) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException($message);
    } $checks++;
};
$runSql = function (PDO $pdo, string $name): array {
    $text = file_get_contents(dirname(__DIR__, 2).'/database/manual/student-birthplace/'.$name);
    $buffer = '';
    $rows = [];
    foreach (explode("\n", $text) as $line) {
        if (str_starts_with(trim($line), '--') || trim($line) === '') {
            continue;
        }
        $buffer .= $line."\n";
        if (! str_ends_with(trim($buffer), ';')) {
            continue;
        }
        $query = $pdo->query(substr(trim($buffer), 0, -1));
        $buffer = '';
        do {
            if ($query->columnCount()) {
                array_push($rows, ...$query->fetchAll(PDO::FETCH_ASSOC));
            }
        } while ($query->nextRowset());
        $query->closeCursor();
    }

    return $rows;
};
$created = false;
try {
    $check(! $root->query('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='.$root->quote($database))->fetchColumn(), 'Refusing existing database.');
    mkdir($private, 0700);
    BirthplaceFixture::install();
    $actor = Actors::actor(scope: 'university');
    // Clone only the synthetic behavioral fixture, not user data or the application dump.
    $tables = [];
    foreach (DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $table) {
        $tables[$table->name] = ['columns' => DB::select('PRAGMA table_info(`'.$table->name.'`)'), 'rows' => DB::table($table->name)->get()->map(fn ($r) => (array) $r)->all()];
    }
    $root->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    $pdo = $connect();
    foreach ($tables as $name => $table) {
        $columns = [];
        foreach ($table['columns'] as $column) {
            if ($column->name === 'place_of_birth') {
                continue;
            } // Exercise the real manual installation.
            $type = $column->pk ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : (str_contains(strtolower($column->type), 'int') ? 'BIGINT NULL' : (in_array($column->name, ['created_at', 'updated_at'], true) ? 'DATETIME NULL' : 'TEXT NULL'));
            $columns[] = '`'.$column->name.'` '.$type;
        }
        $pdo->exec('CREATE TABLE `'.$name.'` ('.implode(',', $columns).') ENGINE=InnoDB');
        foreach ($table['rows'] as $row) {
            unset($row['place_of_birth']);
            DB::table($name)->insert($row);
        }
    }
    $pdo->exec('CREATE TABLE birthplace_test_marker(marker VARCHAR(80) NOT NULL) ENGINE=InnoDB');
    DB::table('birthplace_test_marker')->insert(['marker' => $database]);
    $check($runSql($pdo, '00_preflight.sql')[0]['birthplace_schema_status'] === 'NEEDS_APPLY', 'Missing schema was not detected.');
    $runSql($pdo, '01_apply.sql');
    $runSql($pdo, '01_apply.sql');
    $check($runSql($pdo, '02_check.sql')[0]['birthplace_schema_status'] === 'VERIFIED', 'Schema/reapplication verification failed.');
    $before = DB::table('students')->get()->toJson();
    foreach (['VARCHAR(64) NULL', 'INT NULL', "VARCHAR(255) NULL DEFAULT 'invented'"] as $type) {
        $pdo->exec('ALTER TABLE students MODIFY place_of_birth '.$type);
        try {
            $runSql($pdo, '01_apply.sql');
            throw new RuntimeException('Incompatible definition accepted.');
        } catch (PDOException $e) {
            $check(str_contains($e->getMessage(), 'student_birthplace_incompatible_column'), 'Wrong controlled schema error.');
        }
        try {
            StudentBirthplace::requireReady();
            throw new RuntimeException('Incompatible runtime schema accepted.');
        } catch (AcademicRecordException $e) {
            $check($e->status === 503, 'Runtime error status.');
        }
        $pdo->exec('ALTER TABLE students MODIFY place_of_birth VARCHAR(255) NULL DEFAULT NULL');
        $check(DB::table('students')->get()->toJson() === $before, 'Rejected installation modified student data.');
    }
    $pdo->exec('CREATE TRIGGER birthplace_test_revision AFTER UPDATE ON students FOR EACH ROW UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1');
    $sourceArgs = BirthplaceFixture::sourceArguments($private);
    $command = function (array $args) use ($check) {
        $code = Artisan::call('students:birthplaces', $args);
        $check($code === 0, Artisan::output());
    };
    $sourcePath = $private.'/source.json';
    $command(['action' => 'prepare', ...$sourceArgs, '--output' => $sourcePath]);
    $read = [...$sourceArgs, '--actor' => (string) $actor->getKey(), '--source' => $sourcePath, '--source-sha256' => hash_file('sha256', $sourcePath)];
    $reviewPath = $private.'/review.json';
    $academic = DB::table('student_course_results')->get()->toJson();
    $command(['action' => 'preview', ...$read, '--output' => $reviewPath]);
    $check(DB::table('students')->get()->toJson() === $before && DB::table('user_activity_logs')->count() === 0, 'Preview wrote data.');
    $manifest = ['contract' => 'student-birthplaces.operator.v1', 'policy' => BirthplaceSource::POLICY, 'files' => []];
    foreach (['roster', 'transcript', 'source'] as $name) {
        $manifest['files'][$name] = ['file' => basename($read['--'.$name]), 'sha256' => $read['--'.$name.'-sha256']];
    }
    file_put_contents($private.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $childEnvironment = array_merge(getenv(), ['DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => $c['root_password'], 'DB_URL' => '', 'DB_SOCKET' => '']);
    $previewProcess = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/tools/student-birthplaces/preview.php', dirname(__DIR__, 2), $private, (string) $actor->getKey(), $private.'/guarded-review.json'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $previewPipes, null, $childEnvironment);
    if (! is_resource($previewProcess)) {
        throw new RuntimeException('Cannot start guarded preview.');
    }
    $previewOutput = stream_get_contents($previewPipes[1]);
    $previewErrors = stream_get_contents($previewPipes[2]);
    foreach ($previewPipes as $pipe) {
        fclose($pipe);
    }
    $check(proc_close($previewProcess) === 0, 'Guarded launcher failed: '.$previewOutput.$previewErrors);
    $check(hash_file('sha256', $reviewPath) === hash_file('sha256', $private.'/guarded-review.json'), 'Guarded preview differs.');
    $check(DB::table('students')->get()->toJson() === $before && DB::table('user_activity_logs')->count() === 0, 'Guarded launcher wrote student data/receipts.');
    $review = json_decode(file_get_contents($reviewPath), true, flags: JSON_THROW_ON_ERROR);
    $id = (string) Str::uuid();
    $apply = ['action' => 'apply', ...$read, '--review' => $reviewPath, '--review-sha256' => hash_file('sha256', $reviewPath), '--review-hash' => CompletionData::hash($review), '--expected-revision' => '7', '--operation-id' => $id, '--confirm' => 'fill-reviewed-empty-birthplaces'];
    $command([...$apply, '--output' => $private.'/apply.json']);
    $command([...$apply, '--output' => $private.'/replay.json']);
    $check(hash_file('sha256', $private.'/apply.json') === hash_file('sha256', $private.'/replay.json'), 'Exact replay differs.');
    foreach (['status', 'verify'] as $action) {
        $command(['action' => $action, '--actor' => (string) $actor->getKey(), '--operation-id' => $id, '--output' => $private.'/'.$action.'.json']);
    }
    $check(DB::table('user_activity_logs')->count() === 2, 'Replay duplicated receipts.');
    $check(DB::table('student_course_results')->get()->toJson() === $academic, 'Official results/history changed.');
    $check(json_decode(file_get_contents($private.'/verify.json'), true)['status'] === 'VERIFIED', 'Verification failed.');

    // Two independent connections: reviewed writer waits behind the canonical epoch lock.
    DB::table('students')->where('student_id', 11)->update(['place_of_birth' => null]);
    $racePath = $private.'/race-review.json';
    $command(['action' => 'preview', ...$read, '--output' => $racePath]);
    $raceReview = json_decode(file_get_contents($racePath), true);
    $race = [...$apply, '--review' => $racePath, '--review-sha256' => hash_file('sha256', $racePath), '--review-hash' => CompletionData::hash($raceReview), '--expected-revision' => $raceReview['expected_revision'], '--operation-id' => (string) Str::uuid(), '--output' => $private.'/race-apply.json'];
    file_put_contents($private.'/race.json', json_encode($race, JSON_THROW_ON_ERROR));
    DB::beginTransaction();
    DB::table('academic_catalog_control')->where('control_id', 1)->lockForUpdate()->first();
    $process = proc_open([PHP_BINARY, __FILE__, $database, 'worker'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start independent writer.');
    }
    $check(trim(fgets($pipes[1])) === 'ENTERED', 'Worker failed to enter.');
    usleep(300000);
    $check(proc_get_status($process)['running'], 'Writer did not wait for the control lock.');
    DB::table('students')->where('student_id', 11)->update(['phone_number' => 'synthetic-concurrent-change']);
    DB::commit();
    $reply = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
    $stderr = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    } proc_close($process);
    $check($reply['exit'] === 1 && str_contains($reply['output'], 'student_birthplaces_stale'), 'Concurrent change did not invalidate reviewed write: '.$stderr);
    $check(DB::table('students')->where('student_id', 11)->value('place_of_birth') === null && DB::table('user_activity_logs')->count() === 2, 'Rejected race wrote data/receipts.');
    echo json_encode(['status' => 'PASSED', 'checks' => $checks, 'php' => PHP_VERSION, 'server' => $pdo->query('SELECT VERSION()')->fetchColumn(), 'synthetic_only' => true, 'real_data_applied' => false, 'php_peak_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR)."\n";
} finally {
    if (DB::transactionLevel()) {
        DB::rollBack();
    }
    if ($created) {
        $root->exec('DROP DATABASE `'.$database.'`');
    } // Exact freshly-created, allowlisted synthetic database only.
}
