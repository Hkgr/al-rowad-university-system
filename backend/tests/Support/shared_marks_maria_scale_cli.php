<?php

/** Verify a COMPLETED synthetic scale through actual commands. Never creates a replacement operation. */
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use Illuminate\Support\Facades\DB;

$original = realpath(getenv('MARK_IMPORT_SCALE_ORIGINAL') ?: '');
$read = static fn ($path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
if (! $original || realpath($output) === $original || ! is_file($original.'/scale-verification.json')
    || DB::table('students')->where('student_id', 1)->value('student_number') !== 'SYNTHETIC') {
    throw new RuntimeException('Completed wholly synthetic scale and a separate fresh output directory are required.');
}
$scale = $read($original.'/scale-verification.json');
if (($scale['synthetic_only'] ?? null) !== true || ($scale['imported_results'] ?? null) !== 14189
    || ($scale['approved_authority'] ?? null) !== true) {
    throw new RuntimeException('The completed approved-authority scale has not been proved.');
}
$op = $read($original.'/scale-import-operation.json');
$approval = $read($original.'/scale-approval-operation.json');
$tables = ['students' => 'student_id', 'courses' => 'course_id', 'program_courses' => 'program_course_id',
    'student_academic_plan_assignments' => 'student_academic_plan_assignment_id', 'academic_programs' => 'academic_program_id',
    'course_offerings' => 'course_offering_id', 'grade_components' => 'grade_component_id', 'student_grade_components' => 'student_grade_component_id',
    'academic_plan_versions' => 'academic_plan_version_id', 'academic_plan_events' => 'academic_plan_event_id',
    'academic_requirement_groups' => 'requirement_group_id', 'program_course_requirement_groups' => 'program_course_requirement_group_id',
    'course_prerequisites' => 'course_prerequisite_id', 'student_course_incomplete_cases' => 'incomplete_case_id',
    'student_course_incomplete_events' => 'incomplete_event_id', 'student_course_results' => 'student_course_result_id',
    'student_course_registrations' => 'student_course_registration_id', 'historical_exam_work_items' => 'work_item_id',
    'historical_exam_outcomes' => 'historical_outcome_id', 'registration_credit_evidence' => 'credit_evidence_id',
    'user_activity_logs' => 'activity_log_id', 'grade_approvals' => 'grade_approval_id', 'grade_part_approvals' => 'grade_part_approval_id',
    'grade_audit_logs' => 'grade_audit_log_id', 'grade_part_approval_events' => 'grade_part_approval_event_id'];
$fingerprint = function () use ($tables): array {
    $result = [];
    foreach ($tables as $table => $pk) {
        $count = 0;
        $hash = hash_init('sha256');
        foreach (DB::table($table)->orderBy($pk)->cursor() as $row) {
            hash_update($hash, CompletionData::json((array) $row)."\n");
            $count++;
        }
        $result[$table] = ['rows' => $count, 'sha256' => hash_final($hash)];
    }

    return $result;
};
$before = $fingerprint();
$commands = [];
$run = function (string $name, array $args) use ($output, $read, &$commands): array {
    CompletionFiles::write($output.'/'.$name.'.args.json', $args);
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=2048M', __DIR__.'/experimental_marks_mariadb.php',
        'worker-import', $name.'.args.json', $name.'.json'],
        [['pipe', 'r'], ['file', $output.'/'.$name.'.stdout', 'w'], ['file', $output.'/'.$name.'.stderr', 'w']], $pipes, dirname(__DIR__, 2));
    if (! is_resource($process)) {
        throw new RuntimeException('Independent actual CLI unavailable.');
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    $commands[$name] = $read($output.'/'.$name.'.json.metrics.json') + ['exit_code' => $code];
    if ($code !== 0 || $commands[$name]['fatal'] !== null) {
        throw new RuntimeException('Actual CLI failed: '.$name.'; inspect the preserved stdout/stderr.');
    }

    return $read($output.'/'.$name.'.json');
};
$status = $run('actual-status', ['action' => 'status', '--actor' => '1', '--operation-id' => $op['operation_id']]);
$replay = $run('actual-exact-replay', ['action' => 'apply', '--actor' => '1', '--source' => $original.'/scale-source.json',
    '--source-hash' => hash_file('sha256', $original.'/scale-source.json'), '--workbook' => $original.'/scale.xlsm',
    '--review' => $original.'/scale-import-review.json', '--review-sha256' => hash_file('sha256', $original.'/scale-import-review.json'),
    '--review-hash' => $op['review_hash'], '--expected-revision' => $op['expected_revision'], '--operation-id' => $op['operation_id'],
    '--confirm' => 'import-reviewed-results-leave-held-rows']);
if ($status !== $replay || $status['imported_results'] !== 14189) {
    throw new RuntimeException('Exact large replay changed the saved operation.');
}
$approvalStatus = $run('actual-approval-status', ['action' => 'approval-status', '--actor' => '1', '--operation-id' => $approval['operation_id']]);
// Import verification was performed BEFORE publication. After publication its old approval baseline has intentionally changed.
$verified = $run('actual-verify-approval', ['action' => 'verify-approval', '--actor' => '1', '--operation-id' => $approval['operation_id']]);
if ($verified['status'] !== 'VERIFIED' || $approvalStatus['approved_offerings'] !== 64) {
    throw new RuntimeException('Actual approval CLI did not verify.');
}
$bundle = $read($original.'/scale-source.json');
$authority = $read($original.'/approved-authority.json');
$decisions = ['contract' => SharedMarkAuthorityCompiler::DECISIONS, 'bundle_hash' => CompletionData::hash($bundle),
    'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []];
$reconstructed = app(AcademicCatalogTransaction::class)->snapshot(fn () => app(SharedMarkAuthorityCompiler::class)->compile($bundle,
    app(ExamDatabase::class)->read(User::findOrFail(1)), $decisions, str_repeat('b', 64)));
if (CompletionData::hash($reconstructed) !== CompletionData::hash($authority)) {
    throw new RuntimeException('Final-code scale authority reconstruction changed.');
}
$after = $fingerprint();
if ($before !== $after) {
    throw new RuntimeException('Actual CLI recovery changed persisted data/history.');
}
$report = ['server_version' => DB::selectOne('SELECT VERSION() v')->v, 'php_version' => PHP_VERSION, 'synthetic_only' => true,
    'actual_commands' => $commands, 'before' => $before, 'after' => $after, 'all_content_unchanged' => true,
    'same_original_uuid_and_review' => true, 'imported_results' => $status['imported_results'], 'approved_offerings' => $approvalStatus['approved_offerings'],
    'original_review_revision' => $op['expected_revision'], 'current_revision' => app(AcademicCatalogTransaction::class)->revision(),
    'final_code_authority_reconstruction_unchanged' => true, 'memory_limit' => ini_get('memory_limit'), 'supervisor_php_peak_bytes' => memory_get_peak_usage(true)];
CompletionFiles::write($output.'/cli-verification.json', $report);
echo CompletionData::json($report).PHP_EOL;
