<?php

/** Synthetic, fresh-database integration/race harness. Never imports or connects to a university database. */
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\CatalogCompletion\ApprovedCatalogCodeCorrection;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedCatalogueProtection;
use App\Services\TranscriptReplacement\SharedCatalogueService;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedCatalogueFixture;
use Tests\Support\SharedCatalogueTitleFixture;
use Tests\Support\TranscriptReplacementFixture;

$database = getenv('SHARED_CATALOGUE_TEST_DATABASE') ?: '';
$directory = getenv('SHARED_CATALOGUE_TEST_OUTPUT') ?: '';
$port = getenv('SHARED_CATALOGUE_TEST_PORT') ?: '33097';
if (! preg_match('/^codex_shared_catalogue_[a-z0-9_]+$/D', $database) || ! is_dir($directory) || ! ctype_digit($port)) {
    throw new RuntimeException('Explicit isolated database and private output directory required.');
}
$mode = $argv[1] ?? '';
foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $directory.'/absent-config.php', 'DB_CONNECTION' => 'mysql',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $k => $v) {
    putenv($k.'='.$v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
if ($mode === 'run') {
    $pdo = new PDO('mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $q = $pdo->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name=?');
    $q->execute([$database]);
    if ($q->fetch()) {
        throw new RuntimeException('Test database already exists. Choose a fresh name; do not overwrite it.');
    }
    $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::getDatabaseName() !== $database || DB::getDriverName() !== 'mysql' || ! app()->environment('testing')) {
    throw new RuntimeException('Isolation failure.');
}
$options = function (string $file) use ($directory): array {
    return json_decode(file_get_contents($directory.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
};
if ($mode === 'worker') {
    $args = $options($argv[3]);
    $args['--output'] = $directory.'/'.$argv[2];
    $exit = Artisan::call('transcript-replacement:catalogue', $args);
    echo Artisan::output();
    exit($exit);
}
if ($mode !== 'run') {
    throw new RuntimeException('Use run or worker.');
}
$started = microtime(true);
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL: '.$label);
    } $checks[] = $label;
};
$rejected = function (callable $call, string $fragment) use ($check) {
    try {
        $call();
        throw new RuntimeException('Expected controlled rejection: '.$fragment);
    } catch (Throwable $e) {
        $check(str_contains($e->getMessage(), $fragment) || str_contains($e->errorCode ?? '', $fragment), $fragment);
    }
};
SharedCatalogueFixture::initialize();
SharedCatalogueFixture::installMariaProtections();
$protection = app(SharedCatalogueProtection::class);
$scripts = $protection->scripts();
$rejected(fn () => DB::table('courses')->where('course_id', 413)->update(['credit_hours' => 4]), 'academic_catalog_history_locked');
foreach (['00_preflight.sql', '01_apply.sql', '02_verify.sql', '01_apply.sql', '02_verify.sql'] as $file) {
    SharedCatalogueFixture::executePackage($scripts[$file]);
}
$protection->assertReady();
(new ApprovedCatalogCodeCorrection)->assertReady();
$check(true, 'install_reapply_runtime_and_D05_compatible');
DB::unprepared('CREATE OR REPLACE TRIGGER sc_cat_courses_u BEFORE UPDATE ON courses FOR EACH ROW BEGIN DO 0; END');
$rejected(fn () => SharedCatalogueFixture::executePackage($scripts['00_preflight.sql']), 'shared_catalogue_unknown_trigger');
$rejected(fn () => SharedCatalogueFixture::executePackage($scripts['01_apply.sql']), 'shared_catalogue_unknown_trigger');
$actual = DB::selectOne("SELECT action_statement body FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='sc_cat_courses_u'");
$check(SharedCatalogueProtection::normalize($actual->body) === 'BEGIN DO 0; END', 'unknown_trigger_not_overwritten');
DB::unprepared('CREATE OR REPLACE TRIGGER sc_cat_courses_u BEFORE UPDATE ON courses FOR EACH ROW '.$protection->triggers()['sc_cat_courses_u']);
DB::unprepared('CREATE OR REPLACE FUNCTION sc_shared_credit_allowed(course_key INT,code_value VARCHAR(50),old_credit INT,new_credit INT) RETURNS TINYINT RETURN 1');
$rejected(fn () => SharedCatalogueFixture::executePackage($scripts['01_apply.sql']), 'shared_catalogue_unknown_function');
DB::unprepared('CREATE OR REPLACE FUNCTION sc_shared_credit_allowed(course_key INT,code_value VARCHAR(50),old_credit INT,new_credit INT) RETURNS TINYINT READS SQL DATA '.$protection->functionBody());
$protection->assertReady();
$workbook = $directory.'/synthetic.xlsm';
$hash = TranscriptReplacementFixture::writeShared($workbook, [], false, [
    2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'E' => '-', 'G' => '4'],
    3 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'E' => '-', 'G' => '4'],
]);
$source = app(SharedExamWorkbookSource::class)->prepare($workbook, $hash);
CompletionFiles::write($directory.'/source.json', $source);
$sourceHash = hash_file('sha256', $directory.'/source.json');
$base = ['--source' => $directory.'/source.json', '--source-hash' => $sourceHash, '--workbook' => $workbook, '--actor' => '1'];
$previewArgs = $base + ['action' => 'preview', '--output' => $directory.'/review.json'];
$exit = Artisan::call('transcript-replacement:catalogue', $previewArgs);
$check($exit === 0, 'real_command_persisted_source_preview:'.Artisan::output());
$review = $options('review.json');
$check($review['blockers'] === [], 'live_review_no_blockers');
$check(DB::table('user_activity_logs')->count() === 0, 'preview_no_writes');
$priorReview = $review;
unset($priorReview['title_decisions_profile'], $priorReview['proposal']['title_decisions_profile'], $priorReview['proposal']['title_decisions']);
$rejected(fn () => app(SharedCatalogueService::class)->apply(User::findOrFail(1), $source, $priorReview,
    CompletionData::hash($priorReview), $priorReview['expected_revision'], (string) Str::uuid()), 'shared_catalogue_review_changed');
$check(DB::table('user_activity_logs')->count() === 0, 'old_unexecuted_review_rejected_without_receipt');
$args = $base + ['action' => 'apply', '--review' => $directory.'/review.json', '--review-hash' => CompletionData::hash($review),
    '--expected-revision' => $review['expected_revision'], '--operation-id' => (string) Str::uuid(), '--confirm' => 'apply-catalogue-only'];
// Failure after the credit change must roll back the credit, epoch, permit and all receipts/history.
DB::unprepared("CREATE TRIGGER synthetic_history_fault AFTER UPDATE ON courses FOR EACH ROW UPDATE student_course_results SET final_mark='99.00'");
$failed = $args + ['--output' => $directory.'/must-not-exist.json'];
$check(Artisan::call('transcript-replacement:catalogue', $failed) !== 0, 'history_fault_rejected');
$check((int) DB::table('courses')->value('credit_hours') === 3 && DB::table('student_course_results')->value('final_mark') === '73.00'
    && DB::table('user_activity_logs')->count() === 0 && app(AcademicCatalogTransaction::class)->revision() === $review['expected_revision'], 'failure_full_rollback');
DB::unprepared('DROP TRIGGER synthetic_history_fault');
// An independent writer owns the epoch while a reviewed write waits. The stale review is rejected after commit.
$other = new PDO('mysql:host=127.0.0.1;port='.$port.';dbname='.$database.';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$other->beginTransaction();
$other->query('SELECT revision FROM academic_catalog_control WHERE control_id=1 FOR UPDATE')->fetch();
CompletionFiles::write($directory.'/apply-arguments.json', $args);
$spawn = function ($name, $arguments = 'apply-arguments.json') use ($directory) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $name, $arguments], [0 => ['pipe', 'r'], 1 => ['file', $directory.'/'.$name.'.stdout', 'w'], 2 => ['file', $directory.'/'.$name.'.stderr', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start independent PHP worker.');
    } fclose($pipes[0]);

    return $process;
};
DB::unprepared('CREATE TRIGGER synthetic_registration_epoch AFTER INSERT ON student_course_registrations FOR EACH ROW CALL sc_catalog_touch()');
$p = $spawn('stale.json');
usleep(250000);
$other->exec('INSERT INTO student_course_registrations(student_id,course_offering_id) VALUES(1,2)');
$other->commit();
$check(proc_close($p) !== 0 && ! file_exists($directory.'/stale.json'), 'independent_registration_change_rejects_review');
// Review again; same immutable source, new review and UUID. Two workers race the SAME intent.
$previewArgs['--output'] = $directory.'/review-current.json';
$check(Artisan::call('transcript-replacement:catalogue', $previewArgs) === 0, 'fresh_live_review');
$review = $options('review-current.json');
$args['--review'] = $previewArgs['--output'];
$args['--review-hash'] = CompletionData::hash($review);
$args['--expected-revision'] = $review['expected_revision'];
$args['--operation-id'] = (string) Str::uuid();
// Keep prior argument artifacts immutable too.
CompletionFiles::write($directory.'/apply-arguments-current.json', $args);
$a = $spawn('worker-a.json', 'apply-arguments-current.json');
$b = $spawn('worker-b.json', 'apply-arguments-current.json');
$check(proc_close($a) === 0 && proc_close($b) === 0, 'two_independent_connections_same_uuid_succeed');
$check($options('worker-a.json') === $options('worker-b.json'), 'same_uuid_exact_result_replay');
$check((int) DB::table('courses')->value('credit_hours') === 4 && DB::table('courses')->count() === 1
    && DB::table('user_activity_logs')->where('action_code', 'shared_catalogue.credit_applied')->count() === 1, 'one_credit_write_no_duplicate_origin');
$check(DB::table('student_course_results')->value('final_mark') === '73.00' && DB::table('student_grade_components')->value('mark') === '0.00'
    && DB::table('program_courses')->count() === 1 && DB::table('grade_approvals')->value('approved_at') === '2025-01-01', 'marks_memberships_and_approval_preserved');
$check(DB::selectOne('SELECT @shared_catalogue_credit_permit permit')->permit === null, 'permit_cleared');
$rejected(fn () => DB::table('courses')->update(['credit_hours' => 5]), 'academic_catalog_history_locked');
$service = app(SharedCatalogueService::class);
$actor = User::findOrFail(1);
$check($service->verify($actor, $args['--operation-id'])['status'] === 'VERIFIED', 'status_verify_after_replay');
$count = DB::table('user_activity_logs')->count();
$args['--output'] = $directory.'/repeat.json';
$check(Artisan::call('transcript-replacement:catalogue', $args) === 0 && DB::table('user_activity_logs')->count() === $count, 'command_repeat_no_audit_duplication');
$check(hash_file('sha256', $workbook) === $hash && hash_file('sha256', $directory.'/source.json') === $sourceHash, 'source_files_unchanged');
// New source-backed origins keep unknown contact hours NULL and do not rewrite existing memberships.
$newBook = $directory.'/synthetic-new-origin.xlsm';
$newHash = TranscriptReplacementFixture::writeShared($newBook, [], false, [
    2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'SYN-NEW', 'D' => 'مادة اصطناعية جديدة', 'E' => '-', 'G' => '3'],
    3 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'SYN-NEW', 'D' => 'مادة اصطناعية جديدة', 'E' => '-', 'G' => '3'],
]);
$newSource = app(SharedExamWorkbookSource::class)->prepare($newBook, $newHash);
$newReview = $service->preview($actor, $newSource);
$newId = (string) Str::uuid();
$created = $service->apply($actor, $newSource, $newReview, CompletionData::hash($newReview), $newReview['expected_revision'], $newId);
$origin = DB::table('courses')->where('course_code', 'SYN-NEW')->first();
$check($origin && $origin->theoretical_hours === null && $origin->practical_hours === null
    && DB::table('program_courses')->count() === 1 && count($created['changes']) === 1, 'source_origin_null_contact_hours_no_membership_copy');
$check($service->verify($actor, $newId)['status'] === 'VERIFIED', 'new_origin_verify');
// Approved spelling exceptions operate with the existing installed SQL package.
SharedCatalogueTitleFixture::seed();
$titleSource = SharedCatalogueTitleFixture::source();
$titleSource['curriculum'][0]['cells']['G']['value'] = '4'; // Keep the separately tested programming credit correction.
$titleSource['curriculum'][0]['row_hash'] = CompletionData::hash($titleSource['curriculum'][0]['cells']);
$titleReview = $service->preview($actor, $titleSource);
$titleId = (string) Str::uuid();
$check($titleReview['blockers'] === [] && count($titleReview['proposal']['title_decisions']) === 3
    && count($titleReview['proposal']['changes']) === 1, 'title_decisions_preserve_two_no_ops');
$titleResult = $service->apply($actor, $titleSource, $titleReview, CompletionData::hash($titleReview), $titleReview['expected_revision'], $titleId);
$check(DB::table('courses')->where('course_id', 864)->value('course_name') === 'منشآت بيتون مسلح (1)'
    && DB::table('courses')->where('course_id', 872)->value('course_name') === 'هندسة الأساسات (1)'
    && DB::table('courses')->where('course_id', 875)->value('course_name') === 'هندسة الأساسات (2)', 'approved_titles_saved_exactly');
$check(count($titleResult['changes']) === 1 && count($titleResult['approved_title_decisions']) === 3
    && $titleResult['changes'][0]['before']['course_name'] === 'منشأت بيتون مسلح (1)'
    && $titleResult['changes'][0]['after']['course_name'] === 'منشآت بيتون مسلح (1)', 'title_audit_records_approval_and_actual_diff');
$check(DB::table('courses')->whereIn('course_id', [864, 872, 875])->where('credit_hours', 3)->where('theoretical_hours', 2)->where('practical_hours', 2)->count() === 3
    && DB::table('student_course_results')->value('final_mark') === '73.00', 'title_correction_keeps_hours_and_marks');
$titleLogCount = DB::table('user_activity_logs')->count();
$check($titleResult === $service->apply($actor, $titleSource, $titleReview, CompletionData::hash($titleReview), $titleReview['expected_revision'], $titleId)
    && DB::table('user_activity_logs')->count() === $titleLogCount && $service->verify($actor, $titleId)['status'] === 'VERIFIED', 'title_replay_and_verify_no_duplicate');
$protection->assertReady();
$check(true, 'existing_protection_unchanged_after_title_approval');
$rejected(fn () => SharedCatalogueFixture::executePackage($scripts['03_rollback.sql']), 'shared_catalogue_rollback_refused_preserve_history');
$version = DB::selectOne('SELECT VERSION() version')->version;
$report = ['server_version' => $version, 'php_version' => PHP_VERSION, 'synthetic_only' => true, 'checks' => $checks,
    'check_count' => count($checks), 'elapsed_seconds' => round(microtime(true) - $started, 3), 'php_peak_bytes' => memory_get_peak_usage(true),
    'remaining_limits' => ['Synthetic used/fixed predicates; full production DDL was not imported.', 'No university data applied.']];
CompletionFiles::write($directory.'/verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
