<?php

/** Guarded disposable MariaDB only. No private dump/workbook/student records are loaded. */
require __DIR__.'/CatalogEnvironment.php';
$environment = new CatalogEnvironment;
$environment->connect();
$app = $environment->laravel();
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, ($e->errorCode ?? get_class($e)).': '.$e->getMessage().PHP_EOL);
    exit(1);
});
use App\Exceptions\AcademicPlanException;
use App\Models\Student;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlacementSchema;
use App\Services\AcademicPlanWorkflow;
use App\Services\CatalogCompletion\ApprovedCatalogManifest;
use App\Services\CatalogCompletion\ApprovedSharedSportsPlan;
use App\Services\CatalogCompletion\CatalogCompletionPublication;
use App\Services\ScientificPlanChangeService;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedCatalogueProjection;
use App\Services\TranscriptReplacement\SharedCatalogueProtection;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedSportsPlanCompletion;
use App\Support\ScientificProgramAccess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedCatalogueFixture;

$mode = $argv[1] ?? '';
$output = $argv[2] ?? $environment->config['directory'];
if (! is_dir($output) || DB::getDatabaseName() !== 'alrowad_uni_rust') {
    throw new RuntimeException('Guarded private output directory required.');
}
$p = DB::getPdo();
$actor = User::findOrFail(1);
$tx = app(AcademicCatalogTransaction::class);
$workflow = app(AcademicPlanWorkflow::class);
$service = app(SharedSportsPlanCompletion::class);
$check = static function (bool $ok, string $label): void {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }echo 'PASS '.$label.PHP_EOL;
};
if ($mode === 'worker') {
    echo 'READY'.PHP_EOL;
    flush();
    $job = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    try {
        $r = $service->apply($actor, $job['targets'], $job['review'], $job['review_hash'], $job['revision'], $job['operation_id']);
        echo json_encode(['ok' => true, 'result' => $r], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable$e) {
        echo json_encode(['ok' => false, 'code' => $e->errorCode ?? get_class($e), 'message' => $e->getMessage()], JSON_THROW_ON_ERROR).PHP_EOL;
    }exit;
}
if ($mode === 'legacy-fixture') {
    $check(! DB::getSchemaBuilder()->hasTable('academic_plan_control'), 'seed synthetic legacy contexts before plan installation');
    $p->exec("ALTER TABLE program_courses MODIFY academic_program_id INT NOT NULL, MODIFY course_id INT NOT NULL, MODIFY course_type VARCHAR(50) NOT NULL COMMENT 'mandatory or elective', MODIFY academic_level_id INT NOT NULL, MODIFY recommended_semester_id INT NOT NULL");
    $p->exec('ALTER TABLE user_roles ADD COLUMN IF NOT EXISTS assigned_at DATETIME NULL');
    foreach (['academic_levels' => 'level_order', 'semesters' => 'semester_order'] as $table => $column) {
        $p->exec("ALTER TABLE $table ADD COLUMN IF NOT EXISTS $column INT NULL");
    }
    DB::table('academic_levels')->where('academic_level_id', 1)->update(['level_order' => 1]);
    DB::table('semesters')->where('semester_id', 1)->update(['semester_order' => 1]);
    foreach (range(2, 5) as $i) {
        DB::table('academic_levels')->insert(['academic_level_id' => $i, 'level_name' => 'Synthetic year '.$i, 'level_order' => $i]);
    }
    DB::table('semesters')->insert(['semester_id' => 2, 'semester_name' => 'Synthetic second', 'semester_order' => 2]);
    foreach ([ScientificProgramAccess::VIEW, ScientificProgramAccess::PLANS, ScientificProgramAccess::APPROVE, ScientificProgramAccess::ASSIGN] as $code) {
        $id = DB::table('permissions')->where('permission_code', $code)->value('permission_id');
        if (! $id) {
            $id = DB::table('permissions')->insertGetId(['module_id' => 1, 'permission_code' => $code], 'permission_id');
        }DB::table('role_permissions')->updateOrInsert(['role_id' => 1, 'permission_id' => $id]);
    }
    DB::table('colleges')->insert(['college_id' => 40, 'college_code' => 'ES', 'college_name' => 'Synthetic sports college']);
    DB::table('departments')->insert(['department_id' => 40, 'college_id' => 40, 'department_code' => 'SPORTS', 'department_name' => 'Synthetic sports department']);
    DB::table('academic_programs')->insert(['academic_program_id' => 40, 'department_id' => 40, 'program_code' => 'RU2-ES-TS', 'program_name' => 'Synthetic sports programme', 'total_credit_hours' => 147]);
    $m = (new ApprovedSharedSportsPlan)->data;
    foreach ($m['origins'] as $c) {
        $id = $c['course_id'];
        $c['credit_hours'] = match ($c['course_code']) {
            'ES221' => 3,'ES421' => 2,'TS423' => 3,default => $c['credit_hours']
        };
        unset($c['course_id']);
        if ($existing = DB::table('courses')->where('course_id', $id)->first()) {
            if ($existing->course_code !== $c['course_code']) {
                throw new RuntimeException('Unexpected synthetic origin ID collision.');
            }DB::table('courses')->where('course_id', $id)->update($c);
        } else {
            DB::table('courses')->insert($c + ['course_id' => $id]);
        }
    }
    foreach (range(0, 49) as $i) {
        DB::table('students')->insert(['student_id' => 2000 + $i, 'academic_program_id' => 40, 'student_number' => 'SYNTHETIC-SPORT-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)]);
    }
    DB::table('students')->insert(['student_id' => 1040, 'academic_program_id' => 40, 'student_number' => 'SYNTHETIC-OUTSIDE']);
    $p->exec('ALTER TABLE permissions ADD COLUMN IF NOT EXISTS permission_name VARCHAR(150) NULL');
    DB::table('course_offerings')->insert(['course_offering_id' => 9001, 'course_id' => 1, 'academic_program_id' => 40, 'department_id' => 40, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'CLOSED']);
    DB::table('student_course_registrations')->insert(['student_course_registration_id' => 9001, 'student_id' => 1040, 'course_offering_id' => 9001, 'registration_status_id' => 2]);
    DB::table('student_course_results')->insert(['student_course_result_id' => 9001, 'student_course_registration_id' => 9001, 'result_status_id' => 1, 'final_mark' => 80, 'theoretical_total' => 80]);
    DB::table('grade_approvals')->insert(['course_offering_id' => 9001, 'approval_status_id' => 1]);
    $p->exec('CREATE TABLE student_grade_components(student_grade_component_id INT PRIMARY KEY,student_course_registration_id INT NOT NULL,grade_component_id INT NOT NULL,obtained_mark DECIMAL(6,3) NULL,created_at DATETIME NULL,updated_at DATETIME NULL) ENGINE=InnoDB');
    DB::table('grade_components')->insert(['grade_component_id' => 9001, 'course_offering_id' => 9001, 'component_type' => 'theoretical', 'max_mark' => 100, 'is_required' => 1]);
    DB::table('student_grade_components')->insert(['student_grade_component_id' => 9001, 'student_course_registration_id' => 9001, 'grade_component_id' => 9001, 'obtained_mark' => 0]);
    $p->exec('CREATE TABLE grade_part_approvals(grade_part_approval_id INT PRIMARY KEY,course_offering_id INT NOT NULL,component_type VARCHAR(20) NOT NULL,status VARCHAR(20) NOT NULL,submission_version INT NOT NULL,approved_at DATETIME NULL) ENGINE=InnoDB');
    $p->exec("INSERT INTO grade_part_approvals VALUES(9001,9001,'theoretical','approved',2,'2025-04-02 12:00:00')");
    $p->exec('CREATE TABLE grade_part_approval_events(grade_part_approval_event_id INT PRIMARY KEY,grade_part_approval_id INT NOT NULL,action VARCHAR(30) NOT NULL,performed_at DATETIME NOT NULL) ENGINE=InnoDB');
    $p->exec("INSERT INTO grade_part_approval_events VALUES(9001,9001,'approved','2025-04-02 12:00:00')");
    echo 'Synthetic source identities and historical evidence prepared; no private data imported'.PHP_EOL;
    exit;
}
if ($mode === 'prepare') {
    $check(! DB::table('academic_plan_versions')->exists(), 'fresh synthetic uninitialized plan fixture');
    $m = (new ApprovedSharedSportsPlan)->data;
    $targets = ['contract' => 'alrowad.sports-assignment-read-review.v1', 'academic_program_id' => 40, 'from_version_id' => 15, 'to_version_id' => 16, 'students' => []];
    foreach (range(0, 49) as $i) {
        $number = 'SYNTHETIC-SPORT-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
        $targets['students'][] = ['student_id' => 2000 + $i, 'student_number' => $number];
    }
    $p->exec('ALTER TABLE academic_plan_versions AUTO_INCREMENT=15');
    $workflow->fixTransition($actor, 40, ['revision' => $tx->revision(), 'confirmed' => true]);
    $draft = $workflow->copy($actor, 40, 15, ['revision' => $tx->revision(), 'label' => 'Synthetic recorded 141-hour approval']);
    $check((int) $draft['version']->getKey() === 16, 'known source and template IDs');
    $workflow->saveRequirements($actor, 40, 16, ['revision' => $tx->revision(), 'total_credit_hours' => 141, 'groups' => $m['template_values']['groups']]);
    foreach ($m['template_values']['courses'] as $member) {
        $id = $member['course_id'];
        unset($member['course_id']);
        $workflow->saveMembership($actor, 40, 16, $id, $member + ['revision' => $tx->revision()]);
    }
    $approved = $workflow->approve($actor, 40, 16, ['revision' => $tx->revision(), 'confirmed' => true]);
    $workflow->setDefault($actor, 40, 16, ['revision' => $tx->revision(), 'confirmed' => true]);
    $actual = app(ScientificPlanChangeService::class)->values($approved);
    DB::table('academic_plan_events')->insert(['academic_program_id' => 40, 'academic_plan_version_id' => 16, 'action' => 'catalog_completion_published', 'actor_user_id' => 1, 'created_at' => now(),
        'context' => json_encode(['manifest_hash' => ApprovedCatalogManifest::SHA256, 'source_version_id' => 15, 'source_fingerprint' => CatalogCompletionPublication::sourceFingerprint(15), 'content_fingerprint' => hash('sha256', json_encode($actual, JSON_THROW_ON_ERROR)), 'after' => $actual], JSON_THROW_ON_ERROR)]);
    $protection = new SharedCatalogueProtection;
    foreach (['00_preflight.sql', '01_apply.sql', '02_verify.sql'] as $file) {
        SharedCatalogueFixture::executePackage($protection->scripts()[$file]);
    }
    $protection->assertReady();
    // Reproduce the ALREADY COMPLETED source-credit correction through its real durable,
    // connection-bound SQL permits. These synthetic receipts authorize ONLY three changes;
    // no trigger, constraint, scope check or session safety setting is disabled.
    $tx->run(function () use ($m, $p) {
        $id = (string) Str::uuid();
        $intent = ['authority' => SharedExamWorkbookSource::AUTHORITY, 'profile' => SharedCatalogueProjection::PROFILE,
            'operation_id' => $id, 'bundle_hash' => str_repeat('a', 64), 'review_hash' => str_repeat('b', 64)];
        $start = UserActivityLog::create(['user_id' => 1, 'module_code' => 'academic_structure', 'action_code' => 'shared_catalogue.started', 'description' => CompletionData::json($intent)]);
        foreach ($m['origins'] as $c) {
            $old = DB::table('courses')->where('course_id', $c['course_id'])->first();
            if ((int) $old->credit_hours === $c['credit_hours']) {
                continue;
            }
            $permit = UserActivityLog::create(['user_id' => 1, 'module_code' => 'academic_structure', 'action_code' => 'shared_catalogue.credit_permit', 'description' => CompletionData::json($intent +
                ['start_log_id' => (int) $start->getKey(), 'connection_id' => (int) $p->query('SELECT CONNECTION_ID()')->fetchColumn(), 'course_id' => $c['course_id'], 'course_code' => $c['course_code'], 'before_credit' => (int) $old->credit_hours, 'after_credit' => $c['credit_hours']])]);
            DB::statement('SET @shared_catalogue_credit_permit = ?', [$permit->getKey()]);
            try {
                DB::table('courses')->where('course_id', $c['course_id'])->update(['credit_hours' => $c['credit_hours']]);
            } finally {
                DB::statement('SET @shared_catalogue_credit_permit = NULL');
            }
            UserActivityLog::create(['user_id' => 1, 'module_code' => 'academic_structure', 'action_code' => 'shared_catalogue.credit_applied', 'description' => CompletionData::json(['operation_id' => $id, 'permit_log_id' => (int) $permit->getKey()])]);
        }
        UserActivityLog::create(['user_id' => 1, 'module_code' => 'academic_structure', 'action_code' => 'shared_catalogue.result', 'description' => CompletionData::json(['operation_id' => $id])]);
    });
    CompletionFiles::write($output.'/targets.json', $targets);
    echo json_encode(['server' => $p->query('SELECT VERSION()')->fetchColumn(), 'synthetic_students' => 50, 'revision' => $tx->revision()], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if ($mode !== 'run') {
    throw new RuntimeException('Use prepare,run,worker.');
}
$started = microtime(true);
$checks = [];
$assert = function (bool $ok, string $label) use (&$checks, $check) {
    $check($ok, $label);
    $checks[] = $label;
};
$targets = json_decode(file_get_contents($output.'/targets.json'), true, flags: JSON_THROW_ON_ERROR);
$raw = (array) DB::selectOne(AcademicPlacementSchema::verificationSql());
$assert($raw['result'] === 'FAIL' && str_contains($raw['detail'], 'guard:sc_cat_courses_u') && str_contains($raw['detail'], 'guard:sc_plan_course_u'), 'old verifier false-negative reproduced after known credit-profile installation');
$assert(AcademicPlacementSchema::inspect()['ready'], 'new verifier accepts only the fully verified credit profile');
$protect = new SharedCatalogueProtection;
DB::unprepared('CREATE OR REPLACE TRIGGER sc_cat_courses_u BEFORE UPDATE ON courses FOR EACH ROW BEGIN DO 0; END');
$assert(! AcademicPlacementSchema::inspect()['ready'], 'no-op trigger remains rejected');
DB::unprepared('CREATE OR REPLACE TRIGGER sc_cat_courses_u BEFORE UPDATE ON courses FOR EACH ROW '.$protect->triggers()['sc_cat_courses_u']);
DB::unprepared('CREATE OR REPLACE FUNCTION sc_shared_credit_allowed(course_key INT,code_value VARCHAR(50),old_credit INT,new_credit INT) RETURNS TINYINT RETURN 1');
$assert(! AcademicPlacementSchema::inspect()['ready'], 'permissive replacement function remains rejected');
DB::unprepared('CREATE OR REPLACE FUNCTION sc_shared_credit_allowed(course_key INT,code_value VARCHAR(50),old_credit INT,new_credit INT) RETURNS TINYINT READS SQL DATA '.$protect->functionBody());
$assert(AcademicPlacementSchema::inspect()['ready'], 'known protections restored and fully verified');
$review = $service->preview($actor, $targets);
$assert($review['status'] === 'REVIEW_REQUIRED', 'real MariaDB source-plan review ready for synthetic cohort');
// Independently committed pending work invalidates the immutable reviewed epoch.
$other = $environment->connect();
$other->beginTransaction();
$other->query('SELECT revision FROM academic_catalog_control WHERE control_id=1 FOR UPDATE')->fetchColumn();
$other->exec("INSERT INTO student_registration_requests(student_id,status)VALUES(2000,'draft')");
$request = (int) $other->lastInsertId();
$other->commit();
try {
    $service->apply($actor, $targets, $review, CompletionData::hash($review), $review['expected_revision'], (string) Str::uuid());
    throw new RuntimeException('Stale apply accepted');
} catch (AcademicPlanException$e) {
    $assert($e->errorCode === 'shared_sports_stale', 'independent registration change rejects old reviewed write');
}
$assert($service->preview($actor, $targets)['status'] === 'BLOCKED', 'pending work blocks refreshed preview');
$tx->run(fn () => DB::table('student_registration_requests')->where('student_registration_request_id', $request)->update(['status' => 'cancelled']));
$review = $service->preview($actor, $targets);
$id = (string) Str::uuid();
$job = ['targets' => $targets, 'review' => $review, 'review_hash' => CompletionData::hash($review), 'revision' => $review['expected_revision'], 'operation_id' => $id];
$before = DB::table('student_course_results')->orderBy('student_course_result_id')->get()->toJson();
$source = CatalogCompletionPublication::sourceFingerprint(15);
$old = CatalogCompletionPublication::sourceFingerprint(16);
$process = null;
$pipes = [];
$result = $tx->run(function () use ($service, $actor, $targets, $review, $id, $job, $output, &$process, &$pipes) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $output], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
    if (! is_resource($process) || trim(fgets($pipes[1])) !== 'READY') {
        throw new RuntimeException('Independent worker failed to start.');
    }
    fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR).PHP_EOL);
    fflush($pipes[0]);

    return $service->apply($actor, $targets, $review, CompletionData::hash($review), $review['expected_revision'], $id);
});
$line = fgets($pipes[1]);
$child = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
$stderr = stream_get_contents($pipes[2]);
foreach ($pipes as $pipe) {
    fclose($pipe);
}$exit = proc_close($process);
$assert($exit === 0 && $stderr === '' && ($child['ok'] ?? false) && CompletionData::hash($child['result']) === CompletionData::hash($result), 'two independent executions same UUID produce one exact result');
$assert($result['assigned_students'] === 50 && $result['total_credit_hours'] === 140, 'fifty explicit synthetic students assigned source-based 140-hour plan');
$assert(DB::table('academic_plan_versions')->where('academic_program_id', 40)->count() === 3, 'one new plan only');
$assert(CatalogCompletionPublication::sourceFingerprint(15) === $source && CatalogCompletionPublication::sourceFingerprint(16) === $old, 'both previous academic references remain unchanged');
$assert(DB::table('student_course_results')->orderBy('student_course_result_id')->get()->toJson() === $before, 'official historical result content remains unchanged');
$options = ['--actor' => '1', '--targets' => $output.'/targets.json', '--targets-hash' => hash_file('sha256', $output.'/targets.json'), '--operation-id' => $id];
foreach (['status', 'verify'] as $action) {
    $exit = Artisan::call('transcript-replacement:shared-sports-plan', ['action' => $action] + $options + ['--output' => $output.'/'.$action.'.json']);
    $assert($exit === 0, 'actual CLI '.$action);
}
$assert(json_decode(file_get_contents($output.'/verify.json'), true, flags: JSON_THROW_ON_ERROR)['status'] === 'VERIFIED', 'published source plan and complete preserved history verified');
$assert($result === $service->apply($actor, $targets, $review, CompletionData::hash($review), $review['expected_revision'], $id), 'original reviewed request replays after revision changed');
$altered = $targets;
array_pop($altered['students']);
try {
    $service->apply($actor, $altered, $review, CompletionData::hash($review), $review['expected_revision'], $id);
    throw new RuntimeException('Changed UUID content accepted');
} catch (AcademicPlanException$e) {
    $assert($e->errorCode === 'shared_sports_request_mismatch','same UUID cannot identify a changed cohort');
}
CompletionFiles::write($output.'/verification.json',['server' => $p->query('SELECT VERSION()')->fetchColumn(), 'php' => PHP_VERSION, 'checks' => $checks, 'elapsed_seconds' => microtime(true) - $started,
    'php_peak_bytes' => memory_get_peak_usage(true), 'result' => $result, 'synthetic_only' => true, 'private_sql_imported' => false, 'selected_student_history_fixture' => '50 selected students without registrations; separate unrelated official result/components retained; closed selected registrations covered by SQLite behavior tests']);
echo json_encode(['checks' => count($checks), 'elapsed_seconds' => microtime(true) - $started, 'php_peak_bytes' => memory_get_peak_usage(true), 'status' => 'PASS'],JSON_THROW_ON_ERROR).PHP_EOL;
