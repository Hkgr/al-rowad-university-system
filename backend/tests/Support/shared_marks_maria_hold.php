<?php

/** Synthetic administrative hold through real commands and independent MariaDB connections. */
use App\Exceptions\AcademicCatalogException;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkStudentHold;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SharedMarkMariaFixture;

$start = microtime(true);
SharedMarkMariaFixture::initialize();
// Complete the synthetic administrative projection, not the supplied university schema/data.
foreach (['students' => ['father_name' => 'string'], 'academic_plan_versions' => ['academic_program_id' => 'integer'],
    'academic_requirement_groups' => ['academic_program_id' => 'integer'],
    'supplementary_exam_registrations' => ['student_id' => 'integer'],
    'supplementary_exam_materializations' => ['supplementary_exam_registration_id' => 'integer']] as $table => $columns) {
    foreach ($columns as $column => $type) {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $t->{$type}($column)->nullable());
        }
    }
}
foreach (['student_academic_terms' => 'student_academic_term_id', 'student_registration_requests' => 'student_registration_request_id',
    'student_registration_modification_requests' => 'student_registration_modification_request_id',
    'student_registration_replacement_requests' => 'student_registration_replacement_request_id',
    'student_registration_withdrawal_requests' => 'student_registration_withdrawal_request_id',
    'grade_appeals' => 'grade_appeal_id', 'appeal_statuses' => 'appeal_status_id',
    'student_progression_decisions' => 'student_progression_decision_id', 'student_graduation_decisions' => 'student_graduation_decision_id'] as $table => $pk) {
    if (! Schema::hasTable($table)) {
        Schema::create($table, function (Blueprint $t) use ($pk) {
            $t->increments($pk);
            $t->integer('student_id')->nullable();
            $t->integer('academic_year_id')->nullable();
            $t->integer('semester_id')->nullable();
            $t->string('status')->nullable();
            $t->string('status_code')->nullable();
        });
    }
}
Schema::create('student_statuses', function (Blueprint $t) {
    $t->increments('student_status_id');
    $t->string('status_code');
    $t->string('status_name');
    $t->boolean('is_active')->default(true);
});
if (! Schema::hasColumn('students', 'student_status_id')) {
    Schema::table('students', fn (Blueprint $t) => $t->integer('student_status_id')->nullable());
}
DB::table('student_statuses')->insert([['student_status_id' => 1, 'status_code' => 'active', 'status_name' => 'Active'],
    ['student_status_id' => 89, 'status_code' => 'frozen', 'status_name' => 'Frozen']]);
DB::table('students')->update(['student_status_id' => 1]);
DB::unprepared('CREATE TRIGGER synthetic_hold_student_epoch BEFORE UPDATE ON students FOR EACH ROW UPDATE academic_catalog_control SET revision=revision+1 WHERE control_id=1');
$checks = [];
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    $checks[] = $label;
};
$authority = ['contract' => SharedMarkAuthority::CONTRACT,
    'students' => ['SYNTHETIC' => ['student_id' => 1, 'academic_program_id' => 1]],
    'held_students' => ['SYNTHETIC' => ['proposed_status_code' => 'frozen', 'reason' => 'Explicit synthetic administrative hold']]];
$actor = User::findOrFail(1);
$service = app(SharedMarkStudentHold::class);
$review = $service->preview($actor, $authority);
$check($review['status'] === 'REVIEW_REQUIRED' && $review['students'][0]['to_status_id'] === 89, 'closed_officially_settled_history_allows_review_and_resolves_status_by_code');
CompletionFiles::write($output.'/hold-review.json', $review);
$operation = (string) Str::uuid();
$args = ['action' => 'freeze', '--actor' => '1', '--review' => $output.'/hold-review.json',
    '--review-sha256' => hash_file('sha256', $output.'/hold-review.json'), '--review-hash' => CompletionData::hash($review),
    '--expected-revision' => $review['expected_revision'], '--operation-id' => $operation,
    '--confirm' => 'freeze-reviewed-students-and-hold-import'];
CompletionFiles::write($output.'/hold-args.json', $args);
$before = [];
foreach (['student_course_results', 'student_course_registrations', 'student_grade_components', 'grade_approvals'] as $table) {
    $before[$table] = DB::table($table)->get()->toJson();
}
$workers = [];
foreach (['a', 'b'] as $name) {
    $pipes = [];
    $workers[] = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php',
        'worker-import', 'hold-args.json', 'hold-'.$name.'.json'],
        [['pipe', 'r'], ['file', $output.'/hold-'.$name.'.stdout', 'w'], ['file', $output.'/hold-'.$name.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource(end($workers))) {
        throw new RuntimeException('Independent process unavailable.');
    }
    fclose($pipes[0]);
}
$check(array_map(fn ($p) => proc_close($p), $workers) === [0, 0], 'two_independent_freeze_commands_commit_once_and_replay');
$read = fn ($name) => json_decode(file_get_contents($output.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
$check($read('hold-a.json') === $read('hold-b.json'), 'same_uuid_returns_identical_frozen_result');
$check((int) DB::table('students')->value('student_status_id') === 89 && (int) DB::table('students')->value('academic_program_id') === 1,
    'only_status_changes_without_programme_transfer');
foreach ($before as $table => $json) {
    $check($json === DB::table($table)->get()->toJson(), 'unchanged_'.$table);
}
$check($service->verify($actor, $operation)['status'] === 'VERIFIED', 'frozen_status_verifies');
DB::table('students')->insert(['student_id' => 2, 'student_number' => 'SYN-ONGOING', 'first_name' => 'Synthetic', 'last_name' => 'Ongoing',
    'student_status_id' => 1, 'academic_program_id' => 1, 'current_academic_level_id' => 1, 'enrollment_date' => '2023-12-01']);
DB::table('courses')->insert(['course_id' => 415, 'course_code' => 'SYN-ONGOING', 'course_name' => 'Synthetic ongoing subject',
    'credit_hours' => 3, 'theoretical_hours' => 2, 'practical_hours' => 1]);
DB::table('course_offerings')->insert(['course_offering_id' => 2, 'course_id' => 415, 'department_id' => 1,
    'academic_program_id' => 1, 'academic_year_id' => 1, 'semester_id' => 1, 'status' => 'open']);
DB::table('student_course_registrations')->insert(['student_course_registration_id' => 2, 'student_id' => 2,
    'course_offering_id' => 2, 'registration_status_id' => 1, 'registration_date' => '2025-01-03']);
$blockedAuthority = ['contract' => SharedMarkAuthority::CONTRACT,
    'students' => ['SYN-ONGOING' => ['student_id' => 2, 'academic_program_id' => 1]],
    'held_students' => ['SYN-ONGOING' => ['proposed_status_code' => 'frozen', 'reason' => 'Synthetic blocked administrative decision']]];
$blocked = $service->preview($actor, $blockedAuthority);
$check($blocked['status'] === 'BLOCKED' && $blocked['students'][0]['registrations'] !== [], 'open_unsettled_registration_blocks_freeze_with_registration_references');
try {
    $service->apply($actor, $blocked, CompletionData::hash($blocked), $blocked['expected_revision'], (string) Str::uuid());
    throw new RuntimeException('An ongoing registration was bypassed.');
} catch (AcademicCatalogException $e) {
    $check($e->errorCode === 'shared_student_hold_review_invalid', 'blocked_freeze_is_a_controlled_conflict');
}
$check((int) DB::table('students')->where('student_id', 2)->value('student_status_id') === 1
    && (int) DB::table('student_course_registrations')->where('student_course_registration_id', 2)->value('registration_status_id') === 1,
    'blocked_freeze_preserves_actual_status_and_ongoing_registration');
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'synthetic_only' => true,
    'checks' => $checks, 'check_count' => count($checks), 'elapsed_seconds' => round(microtime(true) - $start, 3), 'php_peak_bytes' => memory_get_peak_usage(true)];
CompletionFiles::write($output.'/hold-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
