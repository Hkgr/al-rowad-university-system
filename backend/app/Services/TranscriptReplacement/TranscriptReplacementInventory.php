<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/**
 * The user's current-database mark scope, not an instruction to erase every
 * academic table. Pure inventory: no DB access, delete, revision or apply receipt.
 */
final class TranscriptReplacementInventory
{
    public const CONTRACT = 'transcript-workbook-replacement.inventory.v1';

    public const AUTHORITY = 'all-current-database-marks-are-experimental.2026-12-03.v1';

    private const MARKS = [
        'student_course_results' => 'student_course_result_id',
        'student_grade_components' => 'student_grade_component_id',
    ];

    private const RELATED = [
        'student_course_registrations' => 'student_course_registration_id',
        'grade_approvals' => 'grade_approval_id',
        'grade_part_approvals' => 'grade_part_approval_id',
        'grade_audit_logs' => 'grade_audit_log_id',
        'grade_part_approval_events' => 'grade_part_approval_event_id',
    ];

    private const PROTECTED = [
        'student_course_incomplete_cases',
        'student_course_incomplete_events',
        'historical_exam_work_items',
        'historical_exam_outcomes',
        'registration_credit_evidence',
    ];

    public function build(array $bundle, array $state, string $snapshotHash): array
    {
        $legacy = ($bundle['contract'] ?? null) === TranscriptWorkbookSource::CONTRACT
            && ($bundle['policy']['excluded_years'] ?? null) === ['2025-2026'];
        $current = ($bundle['contract'] ?? null) === SharedExamWorkbookSource::CONTRACT
            && ($bundle['authority'] ?? null) === SharedExamWorkbookSource::AUTHORITY
            && ($bundle['source']['marks_sheet'] ?? null) === SharedExamWorkbookSource::MARKS_SHEET
            && ($bundle['source']['curriculum_sheet'] ?? null) === SharedExamWorkbookSource::PLAN_SHEET
            && ($bundle['policy']['credits'] ?? null) === 'الخطة_الدرسية.G_only_no_mark_credit_fallback'
            && ($bundle['policy']['excluded_years'] ?? null) === [];
        if ((! $legacy && ! $current) || ! preg_match('/^[a-f0-9]{64}$/D', $snapshotHash)) {
            throw new \InvalidArgumentException('A recognized source bundle and snapshot fingerprint are required.');
        }
        $required = [...array_keys(self::MARKS), ...array_keys(self::RELATED), ...self::PROTECTED,
            'students', 'courses', 'course_offerings', 'academic_programs', 'departments', 'colleges', 'program_courses', 'academic_plan_versions',
            'student_academic_plan_assignments'];
        foreach ($required as $table) {
            if (! array_key_exists($table, $state) || ! is_array($state[$table]) || ! array_is_list($state[$table])) {
                throw new \InvalidArgumentException('Inventory evidence is missing: '.$table);
            }
        }

        $tables = [];
        foreach (self::MARKS as $table => $key) {
            $tables[$table] = $this->table($state[$table], $key);
        }
        $related = [];
        foreach (self::RELATED as $table => $key) {
            $related[$table] = $this->table($state[$table], $key);
        }
        $protected = [];
        $blockers = [];
        foreach (self::PROTECTED as $table) {
            $protected[$table] = ['rows' => count($state[$table]), 'content_hash' => CompletionData::hash($state[$table])];
            if ($state[$table] !== []) {
                $blockers[] = ['code' => 'protected_history_requires_separate_review', 'table' => $table,
                    'rows' => count($state[$table])];
            }
        }
        $preserved = [];
        foreach (['students', 'courses', 'course_offerings', 'academic_programs', 'academic_plan_versions',
            'student_academic_plan_assignments'] as $table) {
            $preserved[$table] = ['rows' => count($state[$table]), 'content_hash' => CompletionData::hash($state[$table])];
        }
        $decisions = $legacy ? (new TranscriptIdentityDecisions)->review($bundle, $state)
            : (new SharedExamIdentityDecisions)->review($bundle, $state);
        if ($current) {
            $blockers[] = ['code' => 'new_source_catalogue_identity_review_required'];
        }
        foreach ($decisions['blockers'] as $code) {
            $blockers[] = ['code' => $code];
        }

        return [
            'contract' => self::CONTRACT,
            'authority' => self::AUTHORITY,
            'basis' => 'LOCAL_SQL_SNAPSHOT_NOT_LIVE_REVIEW',
            'snapshot_sha256' => $snapshotHash,
            'source_bundle_content_hash' => CompletionData::hash($bundle),
            'academic_identity_decisions' => $decisions,
            'scope' => [
                'experimental_marks' => 'every_existing_result_and_student_component_row_in_the_reviewed_database',
                'old_marks_year_filter' => null,
                'old_marks_source_filter' => null,
                'incoming_excluded_years' => $bundle['policy']['excluded_years'],
                'incoming_held_rows_remain_held' => true,
                'related_records' => 'inventory_only_not_blanket_deletion_authority',
                'services_and_old_receipts' => 'preserve',
                'student_profiles_and_accounts' => 'preserve',
            ],
            'experimental_marks' => $tables,
            'related_records_for_review' => $related,
            'protected_history' => $protected,
            'preserved_context' => $preserved,
            'blockers' => $blockers,
            'status' => 'INVENTORIED_NOT_APPLY_AUTHORIZATION',
            'runtime_schema_validated' => false,
            'database_connected' => false,
            'database_writes' => false,
            'apply_authorized' => false,
        ];
    }

    private function table(array $rows, string $key): array
    {
        $references = [];
        foreach ($rows as $row) {
            $id = (string) ($row[$key] ?? '');
            if (! ctype_digit($id) || (int) $id < 1 || isset($references[$id])) {
                throw new \InvalidArgumentException('Invalid or duplicate inventory identity: '.$key);
            }
            $references[$id] = ['id' => $id, 'row_hash' => CompletionData::hash($row)];
        }
        ksort($references, SORT_NUMERIC);

        return ['rows' => count($rows), 'references' => array_values($references),
            'content_hash' => CompletionData::hash(array_values($references))];
    }
}
