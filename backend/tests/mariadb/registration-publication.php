<?php

// Only after the synthetic historical-exams.php suite on a new marked CatalogEnvironment.
use AlRowad\Operator\ExperimentalRegistrationPreview\ReadOnlySqlGuard;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicPlanContext;
use App\Services\CourseOfferingContextService;
use App\Services\GradeService;
use App\Services\RegistrationService;
use App\Services\StudentCompletion\CompletionData as D;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Services\TranscriptReplacement\RegistrationPublication;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\SharedExaminationOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/CatalogEnvironment.php';
require dirname(__DIR__, 2).'/tools/experimental-registration-preview/ReadOnlySqlGuard.php';
$env = new CatalogEnvironment;
$env->laravel();
$pdo = DB::connection()->getPdo();
$env->guard($pdo);
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
});
$check = fn ($v, $msg) => $v ?: throw new RuntimeException($msg);
echo $pdo->query('SELECT VERSION()')->fetchColumn()."\n";
if (! HistoricalExamSchema::installed()) {
    foreach (['00_preflight.sql', '01_apply.sql', '02_verify.sql'] as $name) {
        $r = $env->package($pdo, $name, null, 'historical-exam-approved-reconciliation');
        $last = end($r);
        $check(in_array($last['result'] ?? null, ['READY', 'APPLIED_OR_ALREADY_COMPATIBLE', 'PASS'], true), 'Historical evidence installation');
    }
}
HistoricalExamSchema::requireReady();
$path = dirname(__DIR__, 2).'/database/manual/registration-publication/';
if (! Schema::hasTable('historical_result_publications')) {
    $check($pdo->query(file_get_contents($path.'00_preflight.sql'))->fetchObject()->result === 'READY_FOR_INSTALL', 'Preflight failed');
    foreach (explode(';', file_get_contents($path.'01_apply.sql')) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
}
$check($pdo->query(file_get_contents($path.'02_verify.sql'))->fetchObject()->result === 'SCHEMA_VERIFIED', 'Missing protections');
if (! Schema::hasColumn('approval_statuses', 'is_active')) {
    DB::statement('ALTER TABLE approval_statuses ADD is_active TINYINT NOT NULL DEFAULT 1');
}
DB::table('approval_statuses')->updateOrInsert(['approval_status_id' => 5], ['status_code' => 'returned_for_correction', 'is_active' => 1]);
$actor = User::findOrFail(2);
$operation = (string) Str::uuid();
$oid = AcademicPlanContext::transaction(function () use ($actor, $operation) {
    $year = DB::table('academic_years')->insertGetId(['year_name' => '2200-2201', 'start_date' => '2200-09-01', 'end_date' => '2201-08-31', 'is_current' => false], 'academic_year_id');
    $course = Course::findOrFail(1);
    $officer = User::findOrFail(20000);
    $offering = null;
    foreach (['covered', 'gap'] as $suffix) {
        $student = Student::create(['student_number' => 'SYN-RP-'.$suffix, 'first_name' => 'Synthetic', 'last_name' => $suffix, 'father_name' => 'Parent', 'academic_program_id' => 900, 'current_academic_level_id' => 1, 'enrollment_date' => '2023-12-10', 'student_status_id' => 1]);
        $offering ??= app(CourseOfferingContextService::class)->createManualRecordingOffering($student, $course, $year, 1, $officer);
        $reg = app(RegistrationService::class)->prepareManualGradeRegistration($student, $offering, $officer, ['confirmed' => true, 'reason' => 'Synthetic publication', 'course_id' => 1, 'academic_year_id' => $year, 'semester_id' => 1]);
        if ($suffix === 'covered') {
            $r = $reg;
        }
    }
    $rid = $r->getKey();
    $oid = $offering->getKey();
    DB::table('grade_approvals')->insert(['grade_approval_id' => 900001, 'course_offering_id' => $oid, 'approval_status_id' => 5]);
    $work = (string) Str::uuid();
    $hash = hash('sha256', 'synthetic');
    $ref = ['workbook_sha256' => $hash, 'sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'row' => 2];
    $ctx = ['student_id' => $r->student_id, 'course_id' => 1, 'academic_year_id' => $year, 'semester_id' => 1, 'academic_program_id' => 900];
    $values = ['total' => '55', 'coursework' => '30', 'examinations' => ['25'], 'selected_examination_cache' => '25', 'outcome' => 'راسب'];
    $intent = ['source_reference' => $ref, 'source_row_hash' => $hash, 'source_values' => $values, 'context' => $ctx, 'target' => ['credit_hours' => 3], 'total_cents' => 5500,
        'coursework_cents' => 3000, 'examination_cents' => 2500, 'outcome' => 'failed', 'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    $e = SharedExaminationOutcome::evidence($intent, $hash, $hash, 2);
    $stamp = ['work_item_id' => $work, 'created_at' => now(), 'actor_user_id' => $actor->getKey(), 'student_course_registration_id' => $rid];
    $source = ['operation_id' => $operation, 'action_id' => $hash];
    DB::table(HistoricalExamSchema::WORK)->insert($stamp + $ctx + $source + ['course_offering_id' => $oid, 'kind' => 'correction_review', 'source_reference' => 'synthetic:2', 'baseline_hash' => $hash, 'proposal' => D::json(['source_evidence' => $e])]);
    $result = DB::table('student_course_results')->insertGetId(['student_course_registration_id' => $rid, 'final_mark' => 55, 'coursework_total' => 30, 'result_status_id' => 2, 'is_deprived' => 0], 'student_course_result_id');
    DB::table('student_course_registrations')->where('student_course_registration_id', $rid)->update(['result_status_id' => 2]);
    DB::table(HistoricalExamSchema::CREDITS)->insert($stamp + $source + ['revision' => 1, 'credit_hours' => 3, 'basis' => 'reviewed_shared_source_plan', 'source_hash' => $hash]);
    $snapshot = HistoricalOutcomeGuard::snapshot($rid);
    DB::table(HistoricalExamSchema::OUTCOMES)->insert($stamp + ['revision' => 1, 'request_id' => (string) Str::uuid(), 'request_hash' => $hash, 'reason' => 'Synthetic source',
        'before_values' => '{}', 'after_values' => D::json(['snapshot' => $snapshot, 'shared_source_outcome' => $e])]);
    $fixture = ['registration_id' => $rid, 'result_id' => $result, 'work_item_id' => $work, 'source_reference' => $ref];
    app(CompletionReceipts::class)->put($actor, 'shared_marks_result', $operation, ['result' => ['operation_id' => $operation, 'imported_results' => 1, 'results' => [$fixture]]]);

    return $oid;
});
$service = app(RegistrationPublication::class);
$guard = new ReadOnlySqlGuard;
$readOnly = true;
DB::connection()->beforeExecuting(function ($sql) use (&$readOnly, $guard) {
    if ($readOnly) {
        $guard->assertRead($sql);
    }
});
$review = $service->preview($actor, $operation, [$oid]);
$check(count($review['held']) === 1 && count($review['selected']) === 1, 'mixed roster');
$readOnly = false;
$id = (string) Str::uuid();
$apply = fn () => $service->approve($actor, $review, D::hash($review), $review['expected_revision'], $id);
$saved = $apply();
$check($saved === $apply(), 'replay');
$readOnly = true;
$check($service->verify($actor, $id)['status'] === 'VERIFIED', 'verify');
$check($service->status($actor, $id) === $saved, 'status');
$grades = app(GradeService::class);
$check($grades->officialAcademicAttempts(Student::findOrFail($review['selected'][0]['student_id']))->count() === 1, 'approved result');
$check($grades->officialAcademicAttempts(Student::findOrFail($review['held'][0]['student_id']))->count() === 0, 'held result');
$readOnly = false;
foreach (['UPDATE historical_result_publications SET final_mark=0', 'DELETE FROM historical_result_publications'] as $stmt) {
    try {
        $pdo->exec($stmt);
        throw new RuntimeException('Mutable publication');
    } catch (PDOException $e) {
        $check(str_contains($e->getMessage(),'historical_publication_immutable'),'unexpected SQL error');
    }
}
echo "PASS installation / guarded preview / mixed roster / approval / replay / status / verification / scoped reads / immutable grants\n";

$path = dirname(__DIR__, 2).'/database/manual/conditional-pass/';
$check($pdo->query(file_get_contents($path.'00_preflight.sql'))->fetchObject()->result === 'READY_FOR_INSTALL', 'Conditional preflight');
foreach (explode(';', file_get_contents($path.'01_apply.sql')) as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec($statement);
    }
}
$check($pdo->query(file_get_contents($path.'02_verify.sql'))->fetchObject()->result === 'SCHEMA_VERIFIED', 'Conditional protections');

$file = sys_get_temp_dir().'/synthetic-'.Str::uuid().'.xlsm';
try {
    $digest = Tests\Support\TranscriptReplacementFixture::write($file, [2 => [
        'A' => 'SYN', 'D' => '1', 'H' => 'SYN-RP-covered', 'E' => 'C1', 'F' => 'مادة 1',
        'G' => '3', 'L' => '55', 'M' => 'ناجح شرطي', 'R' => '2200/2201',
    ]]);
    $cells = app(App\Services\TranscriptReplacement\TranscriptWorkbookSource::class)
        ->consumeSelectedSheets($file, $digest, ['OutcomeofMater'], fn ($s) => iterator_to_array($s['OutcomeofMater'])[2]);
    $pin = $review['selected'][0];
    $scope = [['row' => 2, 'row_hash' => D::hash($cells), 'registration_id' => $pin['student_course_registration_id'],
        'student_id' => $pin['student_id'], 'course_id' => 1, 'program_id' => 900, 'offering_id' => $oid,
        'primary_row' => 2, 'primary_hash' => hash('sha256', 'synthetic'), 'course_title' => 'مادة 1']];
    $student = Student::findOrFail($pin['student_id']);
    $decisions = app(App\Services\TranscriptReplacement\ConditionalPassReview::class);
    $readOnly = true;
    $decision = $decisions->preview($actor, $operation, $file, $digest, $scope);
    $check($grades->officialAttemptResultStatus($grades->officialAcademicAttempts($student)->first()) === 'failed', 'initial failure');
    $readOnly = false;
    $uuid = (string) Str::uuid();
    $approve = fn () => $decisions->approve($actor, $decision, D::hash($decision), $decision['expected_revision'], $uuid, $file);
    $receipt = $approve();
    $check($approve() === $receipt, 'conditional replay');
    $readOnly = true;
    $check($decisions->verify($actor, $uuid)['status'] === 'VERIFIED', 'conditional verification');
    $check($service->verify($actor, $id)['status'] === 'VERIFIED', 'publication verification after correction');
    $check($grades->officialAttemptResultStatus($grades->officialAcademicAttempts($student)->first()) === 'passed', 'official pass');
    $check($grades->calculateCgpa($student)['cgpa'] === 1.75, 'conditional CGPA');
    $check(App\Services\Ministry\MinistryQueries::officialResults()->where('scr.student_id', $student->getKey())
        ->value('rst.status_code') === 'passed', 'ministry projection');
    $readOnly = false;
    foreach (['UPDATE historical_conditional_passes SET final_mark=50', 'DELETE FROM historical_conditional_passes'] as $stmt) {
        try {
            $pdo->exec($stmt);
            throw new RuntimeException('Mutable conditional pass');
        } catch (PDOException $e) {
            $check(str_contains($e->getMessage(), 'conditional_pass_immutable'), 'unexpected SQL error');
        }
    }
    echo "PASS conditional source / approval / replay / original publication / CGPA / ministry / immutable decision\n";
} finally {
    if (is_file($file)) {
        unlink($file);
    }
}
