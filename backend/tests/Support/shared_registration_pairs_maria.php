<?php

/** Fresh, marked synthetic MariaDB only: seven completed attempts, seven foreign-programme duplicates. */

use App\Exceptions\AcademicCatalogException;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\ReviewedRegistrationPairs;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkProjection;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SharedMarkMariaFixture;
use Tests\Support\TranscriptReplacementFixture;

$start = microtime(true);
SharedMarkMariaFixture::initialize();
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    $checks[] = $label;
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
for ($i = 0; $i < 3; $i++) {
    DB::table('students')->insert(['student_id' => $i + 2, 'student_number' => 'SYN-SUP-'.($i + 1), 'academic_program_id' => 1,
        'current_academic_level_id' => 1, 'first_name' => 'Synthetic', 'last_name' => 'Supplement', 'enrollment_date' => '2023-12-01', 'student_status_id' => 1]);
}
$plans = [2 => ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']];
for ($i = 0; $i < 7; $i++) {
    $cid = 500 + $i;
    $code = 'SYN-SUB-'.($i + 1);
    $name = 'Synthetic subject '.($i + 1);
    DB::table('courses')->insert(['course_id' => $cid, 'course_code' => $code, 'course_name' => $name, 'credit_hours' => $i < 4 ? 3 : 2, 'theoretical_hours' => 2, 'practical_hours' => 1]);
    DB::table('course_departments')->insert(['course_id' => $cid, 'department_id' => 1, 'is_primary' => true]);
    DB::table('program_courses')->insert(['course_id' => $cid, 'academic_program_id' => 1, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
    DB::table('course_offerings')->insert(['course_offering_id' => $i + 2, 'course_id' => $cid, 'academic_program_id' => 1, 'department_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'closed']);
    $plans[$i + 3] = ['A' => 'الهندسة المعلوماتية وتقاناتها', 'B' => '1', 'C' => $code, 'D' => $name, 'G' => $i < 4 ? '3' : '2'];
}
$primaryRows = [2 => ['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => '1', 'F' => 'BR111', 'H' => 'برمجة (1) C++',
    'I' => 'SYNTHETIC', 'K' => '30', 'L' => '50', 'M' => null, 'N' => null, 'O' => null, 'P' => null, 'Q' => '50', 'R' => '80', 'S' => 'ناجح']];

DB::table('academic_programs')->insert(['academic_program_id' => 2, 'department_id' => 1, 'plan_state' => 'legacy', 'total_credit_hours' => 18]);
DB::table('students')->where('student_id', 2)->update(['academic_program_id' => 2]);
DB::table('registration_statuses')->insert(['registration_status_id' => 6, 'status_code' => 'dropped']);
foreach (['academic_plan_version_id', 'plan_program_course_id'] as $col) {
    if (! Schema::hasColumn('student_course_registrations', $col)) {
        Schema::table('student_course_registrations', fn (Blueprint $t) => $t->integer($col)->nullable());
    }
}
if (! Schema::hasColumn('student_course_registrations', 'registration_date')) {
    Schema::table('student_course_registrations', fn (Blueprint $t) => $t->date('registration_date')->nullable());
}
Schema::table('academic_plan_versions', function (Blueprint $t) {
    $t->integer('academic_program_id');
    $t->string('status');
    $t->dateTime('fixed_at');
    $t->string('calculation_policy');
    $t->integer('total_credit_hours');
});
Schema::table('student_academic_plan_assignments', fn (Blueprint $t) => $t->dateTime('ended_at')->nullable());
DB::table('academic_plan_versions')->insert(['academic_plan_version_id' => 1, 'academic_program_id' => 1, 'status' => 'transitional', 'fixed_at' => '2024-01-01', 'calculation_policy' => 'legacy', 'total_credit_hours' => 18]);
DB::table('student_academic_plan_assignments')->insert(['academic_plan_version_id' => 1, 'academic_program_id' => 1, 'student_id' => 3, 'current_slot' => 1]);
for ($i = 0; $i < 7; $i++) {
    $pc = DB::table('program_courses')->where('course_id', 500 + $i);
    $pc->update(['academic_plan_version_id' => 1]);
    $mid = $pc->value('program_course_id');
    DB::table('course_offerings')->insert(['course_offering_id' => 9 + $i, 'course_id' => 500 + $i, 'academic_program_id' => 2, 'department_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'closed']);
    DB::table('program_courses')->insert(['course_id' => 500 + $i, 'academic_program_id' => 2, 'academic_level_id' => 1, 'recommended_semester_id' => 1]);
    foreach ([0, 1] as $leg) {
        $oid = 2 + $i + $leg * 7;
        $rid = 201 + $i + $leg * 100;
        DB::table('grade_approvals')->insert(['grade_approval_id' => 200 + $oid, 'course_offering_id' => $oid, 'approval_status_id' => 2]);
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => 100 + $oid, 'student_id' => 1 + $leg, 'course_offering_id' => $oid, 'registration_status_id' => 4]);
        DB::table('student_course_registrations')->insert(['student_course_registration_id' => $rid, 'student_id' => 3, 'course_offering_id' => $oid, 'registration_status_id' => $leg ? 1 : 4, 'academic_plan_version_id' => 1, 'plan_program_course_id' => $mid, 'registration_date' => '2025-11-03']);
        DB::table('student_grade_components')->insert(['student_course_registration_id' => $rid, 'grade_component_id' => 1, 'mark' => null]);
        if ((! $leg && $i >= 4) || ($leg && $i >= 6)) {
            DB::table('student_course_registrations')->insert(['student_course_registration_id' => 400 + $oid, 'student_id' => 4, 'course_offering_id' => $oid, 'registration_status_id' => 4]);
        }
        $primaryRows[1 + $oid] = array_replace($primaryRows[2], ['F' => $plans[3 + $i]['C'], 'H' => $plans[3 + $i]['D'], 'I' => $leg ? 'SYN-SUP-1' : 'SYNTHETIC']);
    }
    $primaryRows[17 + $i] = array_replace($primaryRows[3 + $i], ['I' => 'SYN-SUP-2', 'K' => '25', 'R' => '75']);
}
ksort($primaryRows);
$primaryPath = $output.'/primary.xlsm';
$primaryHash = TranscriptReplacementFixture::writeShared($primaryPath, $primaryRows, false, $plans, array_fill(2, 7, ['A' => 'SYN-OUTSIDE', 'E' => '2025/2026', 'F' => 'OTHER']));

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

$study = ['contract' => 'remaining-pair-review.v1', 'status' => 'ACADEMIC_DECISION_REQUIRED',
    'actor' => 1, 'revision' => $published['revision_after'], 'review_flags' => [], 'write_authorized' => false,
    'assignment_hash' => CompletionData::hash((array) DB::table('student_academic_plan_assignments')->sole()),
    'approval_id' => $published['operation_id'], 'approval_hash' => CompletionData::hash($published),
    'import_id' => $parent['operation_id'], 'import_hash' => CompletionData::hash($parent), 'details' => []];
$primary = array_column($bundle['marks'], null, 'row_hash');
for ($i = 0; $i < 7; $i++) {
    $row = collect($primary)->firstWhere('reference.row', 17 + $i);
    $target = $authority['rows'][17 + $i]['course']['expected'];
    $legs = [];
    foreach (['aligned' => 201 + $i, 'other' => 301 + $i] as $role => $id) {
        $reg = (array) DB::table('student_course_registrations')->where('student_course_registration_id', $id)->sole();
        $oid = $reg['course_offering_id'];
        $roster = StudentCourseRegistration::where('course_offering_id', $oid)->academicAttempts(false)->orderBy('student_course_registration_id')->pluck('student_course_registration_id')->all();
        $legs[$role] = ['registration_hash' => CompletionData::hash($reg), 'programme' => $role === 'aligned' ? 1 : 2,
            'offering_id' => $oid, 'registration_status' => $role === 'aligned' ? 'completed' : 'registered', 'components_hash' => CompletionData::hash(DB::table('student_grade_components')->where('student_course_registration_id', $id)->get()->map(fn ($v) => (array) $v)->all()),
            'roster_size' => count($roster), 'roster_hash' => CompletionData::hash($roster)];
    }
    $study['details'][] = ['aligned' => 201 + $i, 'registration' => 201 + $i, 'other' => 301 + $i, 'offering' => 2 + $i,
        'student_id' => 3, 'course_id' => 500 + $i, 'code' => $target['course_code'], 'row' => 17 + $i, 'row_hash' => $row['row_hash'],
        'coursework_cents' => 2500, 'total' => 75, 'credit_hours' => $target['credit_hours'], 'programme' => 1, 'year' => '2025-2026', 'semester' => 1,
        'target' => $target, 'context' => $legs, 'review_flags' => []];
}
CompletionFiles::write($output.'/study.json', $study);
$sourceHash = hash_file('sha256', $primaryPath);
$queries = [];
DB::listen(function ($e) use (&$queries) {
    if (preg_match('/^\s*(update|insert|delete|alter|drop|replace)\b|for update/i', $e->sql)) {
        $queries[] = true;
    }
});
$review = $imports->previewRegistrationPairs($actor, $study, $bundle, $authority, $primaryPath);
CompletionFiles::write($output.'/pairs.json', $review);
echo count($review['selected']).' reviewed'.PHP_EOL;
$check(empty($queries), 'read_only_preview');
$review = json_decode(file_get_contents($output.'/pairs.json'), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail(1);
$hash = CompletionData::hash($review);
$uuid = (string) Str::uuid();
$write = fn ($id, $r, $h, $decision) => $imports->applyRegistrationPairs($actor, $study, $bundle, $authority, $primaryPath, $r, $h, $id, $decision);
$stats = function () {
    $tables = ['user_activity_logs', 'academic_catalog_control', 'grade_approvals', 'student_course_registrations', 'student_course_results', 'student_grade_components', 'historical_exam_outcomes', 'historical_exam_work_items', 'registration_credit_evidence', 'course_offerings', 'students'];

    return CompletionData::hash(array_map(fn ($t) => DB::table($t)->orderByRaw('1')->get()->map(fn ($r) => (array) $r)->all(), $tables));
};
$unchanged = $stats();
$state = app(ExamDatabase::class)->read($actor);
$projector = app(ReviewedRegistrationPairs::class);
foreach (['third_attempt', 'marked_duplicate', 'wrong_registration', 'current_enrolment', 'wrong_period', 'changed_assignment'] as $risk) {
    $changed = $state;
    $evidence = $study;
    $enrolment = [];
    if ($risk === 'third_attempt') {
        $extra = collect($state['student_course_registrations'])->firstWhere('student_course_registration_id', 301);
        $changed['student_course_registrations'][] = array_replace($extra, ['student_course_registration_id' => 999, 'registration_status_id' => 6]);
    } elseif ($risk === 'marked_duplicate') {
        $changed['student_grade_components'][] = ['student_grade_component_id' => 999, 'student_course_registration_id' => 301, 'mark' => '0.00'];
    } elseif ($risk === 'current_enrolment') {
        $enrolment[] = ['student_number' => 'SYN-SUP-2'];
    } elseif ($risk === 'wrong_period') {
        $index = array_search(9, array_column($changed['course_offerings'], 'course_offering_id'), true);
        $changed['course_offerings'][$index]['semester_id'] = 2;
    } elseif ($risk === 'changed_assignment') {
        $evidence['assignment_hash'] = str_repeat('0', 64);
    } else {
        $evidence['details'][0]['other'] = 302;
    }
    try {
        $projector->project($evidence, $bundle, $authority, $changed, $enrolment);
        throw new RuntimeException('Unexpected acceptance of '.$risk);
    } catch (AcademicCatalogException $e) {
        $check(str_starts_with($e->errorCode, 'experimental_registration_pair_'), $risk);
    }
}
$unprivileged = new User;
$unprivileged->user_id = 9999;
try {
    $imports->previewRegistrationPairs($unprivileged, $study, $bundle, $authority, $primaryPath);
    throw new RuntimeException('Unauthorised preview');
} catch (HttpException $e) {
    $check($e->getStatusCode() === 403, 'unauthorised_preview');
}
$bad = $review;
$bad['selected'][201]['total_cents'] = 7700;
foreach ([[$review, $hash, ''], [$bad, CompletionData::hash($bad), ReviewedRegistrationPairs::DECISION]] as [$input,$digest,$decision]) {
    try {
        $write($uuid, $input, $digest, $decision);
        throw new RuntimeException('Unexpected acceptance');
    } catch (AcademicCatalogException $e) {
        $expected = $decision === '' ? 'shared_marks_pair_review_invalid' : 'shared_marks_pair_review_changed';
        $check($e->errorCode === $expected, $expected);
    }
}
// The outer writer holds both registrations and the catalogue guard even after
// recording the first result. Probe them on another connection before the fault.
$peer = $environment->connect(true);
$peer->exec('USE '.chr(96).$database.chr(96));
$inject = true;
DB::listen(function ($query) use (&$inject, $peer, $check) {
    if ($inject && str_starts_with($query->sql, 'insert into '.chr(96).'historical_exam_outcomes'.chr(96))) {
        $inject = false;
        foreach (['academic_catalog_control WHERE control_id=1', 'student_course_registrations WHERE student_course_registration_id=201',
            'student_course_registrations WHERE student_course_registration_id=301'] as $target) {
            $peer->beginTransaction();
            try {
                $peer->query('SELECT * FROM '.$target.' FOR UPDATE NOWAIT');
                throw new RuntimeException('Expected an exclusive lock');
            } catch (PDOException $e) {
                $check((int) $e->errorInfo[1] === 1205, 'concurrent_lock_'.$target);
            } finally {
                $peer->rollBack();
            }
        }
        throw new RuntimeException('pair_rollback_probe');
    }
});
try {
    $write($uuid, $review, $hash, ReviewedRegistrationPairs::DECISION);
    throw new RuntimeException('missing rollback');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'pair_rollback_probe') {
        throw $e;
    }
}
$check(! $inject && $stats() === $unchanged, 'rollback_after_first_outcome');

$done = $write($uuid, $review, $hash, ReviewedRegistrationPairs::DECISION);
$check($done['voided_registrations'] === 7 && $done['newly_imported_results'] === 7 && $done['official_approvals_created'] === 0, 'seven_atomic_pairs');
$check($imports->verify($actor, $uuid)['status'] === 'VERIFIED', 'valid_history');
$imports->verifyRegistrationPairs($actor, $uuid, $review);
$after = $stats();
$again = $write($uuid, $review, $hash, ReviewedRegistrationPairs::DECISION);
$check($stats() === $after && CompletionData::hash($again) === CompletionData::hash($done), 'same_receipt');
try {
    $write((string) Str::uuid(), $review, $hash, ReviewedRegistrationPairs::DECISION);
    throw new RuntimeException('Unexpected stale acceptance');
} catch (AcademicCatalogException $e) {
    $check($e->errorCode === 'shared_marks_pair_operation_reserved_or_stale', 'stale_blocked');
}
$check(DB::table('student_course_registrations')->where('student_id', 3)->count() === 14
 && StudentCourseRegistration::where('student_id', 3)->academicAttempts(false)->count() === 7
 && DB::table('student_course_registrations')->whereIn('student_course_registration_id', range(301, 307))->where('registration_status_id', 6)->count() === 7, 'history_retained');
$check(DB::table('student_course_results')->whereIn('student_course_registration_id', range(201, 207))->where('final_mark', '75.00')->count() === 7
 && DB::table('student_course_results')->whereIn('student_course_registration_id', range(301, 307))->count() === 0
 && (int) DB::table('registration_credit_evidence')->where('operation_id', $uuid)->sum('credit_hours') === 18, 'one_result_and_credit_per_course');
$still = app(SharedMarkProjection::class)->build($bundle, app(ExamDatabase::class)->read($actor), $authority);
$check($still['blocker_counts']['existing_registration_ambiguous'] === 7, 'ordinary_projection_still_conservative');
try {
    $write($uuid, $bad, CompletionData::hash($bad), ReviewedRegistrationPairs::DECISION);
    throw new RuntimeException('Reused UUID with a different mark');
} catch (AcademicCatalogException $e) {
    $check($e->errorCode === 'shared_marks_pair_operation_changed', 'uuid_content_mismatch');
}
$check($stats() === $after, 'no_retry_writes');
// A later explicit zero is a populated mark, even on a dropped duplicate.
DB::beginTransaction();
try {
    DB::table('student_grade_components')->where('student_course_registration_id', 301)->update(['mark' => '0.00']);
    try {
        $imports->verifyRegistrationPairs($actor, $uuid, $review);
        throw new RuntimeException('Unexpected acceptance of a changed dropped record');
    } catch (AcademicCatalogException $e) {
        $check($e->errorCode === 'shared_marks_pair_correction_evidence_changed', 'later_component_change_detected');
    }
} finally {
    DB::rollBack();
}
$check($stats() === $after, 'verification_probe_rolled_back');
$check($sourceHash === hash_file('sha256', $primaryPath), 'source_unchanged');
echo json_encode(['passed' => $checks, 'server' => DB::selectOne('SELECT VERSION() as version')->version, 'peak_bytes' => memory_get_peak_usage(true), 'seconds' => round(microtime(true) - $start, 2)], JSON_THROW_ON_ERROR).PHP_EOL;
