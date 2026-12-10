<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\GradeApproval;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlanContext;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalExamSchema;
use App\Support\IncompleteOutcomeGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Global experimental-mark reset. No student, registration, definition or history is deleted. */
final class ExperimentalMarkReset
{
    public const CONTRACT = 'experimental-marks-reset.review.v1';

    public const AUTHORITY = TranscriptReplacementInventory::AUTHORITY;

    private const TABLES = [
        'student_course_results' => 'student_course_result_id',
        'student_grade_components' => 'student_grade_component_id',
        'student_course_registrations' => 'student_course_registration_id',
        'grade_approvals' => 'grade_approval_id',
        'grade_part_approvals' => 'grade_part_approval_id',
    ];

    private const PRESERVED = [
        'students', 'courses', 'course_offerings', 'grade_components', 'program_courses',
        'academic_programs', 'academic_plan_versions', 'academic_requirement_groups',
        'program_course_requirement_groups', 'student_academic_plan_assignments',
        'grade_audit_logs', 'grade_part_approval_events', 'student_progression_decisions',
        'student_graduation_decisions',
    ];

    private const PROTECTED = [
        'student_course_incomplete_cases', 'student_course_incomplete_events',
        'historical_exam_work_items', 'historical_exam_outcomes', 'registration_credit_evidence',
        'student_exam_deferrals', 'grade_appeals', 'supplementary_exam_registrations',
        'supplementary_exam_materializations', 'supplementary_exam_theoretical_deferrals',
    ];

    public function __construct(private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts) {}

    public function authorize(User $actor): void
    {
        abort_unless(User::find($actor->getKey())?->isSuperAdmin(), 403, 'An active existing super_admin is required.');
    }

    /** The returned private artifact IS the before-image. It must be persisted before reset. */
    public function preview(User $actor, string $bundleHash): array
    {
        $this->authorize($actor);
        if (! preg_match('/^[a-f0-9]{64}$/D', $bundleHash)) {
            $this->fail('source_hash_required');
        }

        return $this->catalogue->snapshot(function () use ($actor, $bundleHash) {
            $this->authorize($actor);
            AcademicPlanContext::assertReady();
            $backup = [];
            foreach (self::TABLES as $table => $pk) {
                $backup[$table] = $this->rows($table, $pk);
            }
            $preserved = [];
            foreach (self::PRESERVED as $table) {
                $preserved[$table] = $this->fingerprint($table);
            }
            $blockers = $this->blockers($backup);

            return CompletionData::canonical([
                'contract' => self::CONTRACT, 'authority' => self::AUTHORITY, 'actor_id' => (int) $actor->getKey(),
                'bundle_hash' => $bundleHash, 'expected_revision' => $this->catalogue->revision(),
                'backup' => $backup, 'preserved' => $preserved, 'blockers' => $blockers,
                'counts' => [
                    'results' => count($backup['student_course_results']),
                    'populated_components' => count(array_filter($backup['student_grade_components'], fn ($r) => $r['mark'] !== null)),
                    'cached_registration_outcomes' => count(array_filter($backup['student_course_registrations'], fn ($r) => $r['result_status_id'] !== null)),
                    'offering_approval_records_retained' => count($backup['grade_approvals']),
                    'part_approvals_returned' => count($backup['grade_part_approvals']),
                ],
                'effect' => 'delete_experimental_results_clear_marks_and_cached_outcomes_return_approvals_preserve_history',
                'status' => $blockers === [] ? 'REVIEW_REQUIRED' : 'BLOCKED', 'database_writes' => false,
                'component_rows' => 'retain_identifiers_and_audit_foreign_keys_clear_mark_to_null',
                'registrations' => 'retain_identity_dates_status_and_plan_references',
                'old_approvals' => 'retain_identifiers_return_mutable_decision_and_append_before_after_audit',
                'historical_snapshots' => 'preserve_do_not_relabel_as_current_results',
            ]);
        });
    }

    /** One transaction: an interruption either commits the whole result receipt or rolls everything back. */
    public function reset(User $actor, array $review, string $hash, string $expected, string $id, string $persistedPath, string $persistedSha, ?array $importPreflight = null): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ! hash_equals(CompletionData::hash($review), $hash)
            || ($review['contract'] ?? null) !== self::CONTRACT || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['expected_revision'] ?? null) !== $expected || ($review['blockers'] ?? null) !== []) {
            $this->fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'bundle_hash' => $review['bundle_hash'],
            'review_hash' => $hash, 'expected_revision' => $expected, 'backup_sha256' => $persistedSha];
        if ($importPreflight !== null) {
            if (($importPreflight['contract'] ?? null) !== SharedMarkImport::PREFLIGHT
                || ($importPreflight['actor_id'] ?? null) !== (int) $actor->getKey()
                || ($importPreflight['expected_revision'] ?? null) !== $expected
                || ($importPreflight['bundle_hash'] ?? null) !== $review['bundle_hash']
                || ($importPreflight['reset_review_hash'] ?? null) !== $hash
                || ($importPreflight['status'] ?? null) !== 'REVIEW_REQUIRED'
                || ($importPreflight['proposal']['counts']['selected_contexts'] ?? 0) < 1) {
                $this->fail('import_preflight_invalid');
            }
            $intent['import_preflight_hash'] = CompletionData::hash($importPreflight);
        }

        return $this->catalogue->run(function () use ($actor, $review, $hash, $expected, $id, $intent, $persistedPath, $persistedSha) {
            $this->authorize($actor);
            if ($saved = $this->receipts->find('experimental_reset_result', $id)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->receipts->find('experimental_reset_start', $id)) {
                $this->fail('incomplete_receipt_requires_inspection');
            }
            $this->assertBackup($review, $persistedPath, $persistedSha);
            if ($expected !== $this->catalogue->revision()) {
                $this->fail('stale');
            }
            AcademicPlanContext::assertReady();
            DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
            // Catalog -> program -> student -> course -> offering -> approvals -> registration -> definitions/results/marks.
            foreach (['academic_programs' => 'academic_program_id', 'students' => 'student_id', 'courses' => 'course_id',
                'course_offerings' => 'course_offering_id', 'grade_approvals' => 'grade_approval_id',
                'grade_part_approvals' => 'grade_part_approval_id', 'student_course_registrations' => 'student_course_registration_id',
                'grade_components' => 'grade_component_id', 'student_course_results' => 'student_course_result_id',
                'student_grade_components' => 'student_grade_component_id'] as $table => $pk) {
                DB::table($table)->select($pk)->orderBy($pk)->lockForUpdate()->get();
            }
            $current = $this->preview($actor, $review['bundle_hash']);
            if ($current['blockers'] !== [] || ! hash_equals($hash, CompletionData::hash($current))) {
                $this->fail('review_changed');
            }
            $this->receipts->put($actor, 'experimental_reset_start', $id, $intent);
            $now = now('UTC')->format('Y-m-d H:i:s');
            $reason = 'Reviewed experimental mark reset '.$id;
            $audit = [];
            foreach ($current['backup']['student_grade_components'] as $mark) {
                if ($mark['mark'] !== null) {
                    $audit[] = ['student_grade_component_id' => $mark['student_grade_component_id'], 'old_mark' => $mark['mark'],
                        'new_mark' => null, 'changed_by_user_id' => $actor->getKey(), 'change_reason' => $reason, 'changed_at' => $now];
                }
            }
            foreach (array_chunk($audit, 400) as $chunk) {
                DB::table('grade_audit_logs')->insert($chunk);
            }
            DB::table('student_grade_components')->update(['mark' => null, 'grade_status' => 'draft',
                'entered_by_user_id' => null, 'entered_at' => null, 'updated_at' => $now]);
            DB::table('student_course_results')->delete();
            DB::table('student_course_registrations')->whereNotNull('result_status_id')->update(['result_status_id' => null, 'updated_at' => $now]);
            $returned = DB::table('approval_statuses')->where('status_code', GradeApproval::EDITABLE_STATUS)->value('approval_status_id');
            foreach ($current['backup']['grade_approvals'] as $old) {
                $pk = $old['grade_approval_id'];
                DB::table('grade_approvals')->where('grade_approval_id', $pk)->update(['approval_status_id' => $returned,
                    'approved_by_user_id' => null, 'approval_role' => 'experimental_mark_reset',
                    'approval_date' => null, 'approval_notes' => $reason, 'updated_at' => $now]);
                $this->receipts->put($actor, 'experimental_reset_approval', (string) Uuid::uuid5($id, 'approval:'.$pk), [
                    'reset_operation_id' => $id, 'review_hash' => $hash, 'before' => $old,
                    'after' => $this->normalize((array) DB::table('grade_approvals')->where('grade_approval_id', $pk)->first()),
                ]);
            }
            foreach ($current['backup']['grade_part_approvals'] as $old) {
                $pk = $old['grade_part_approval_id'];
                DB::table('grade_part_approvals')->where('grade_part_approval_id', $pk)->update([
                    'status' => 'returned', 'reviewed_by_user_id' => $actor->getKey(), 'reviewed_at' => $now,
                    'review_notes' => $reason, 'updated_at' => $now,
                ]);
                $new = (array) DB::table('grade_part_approvals')->where('grade_part_approval_id', $pk)->first();
                DB::table('grade_part_approval_events')->insert(['grade_part_approval_id' => $pk,
                    'submission_version' => $old['submission_version'], 'action' => 'experimental_reset',
                    'old_values' => CompletionData::json($old), 'new_values' => CompletionData::json($new),
                    'performed_by_user_id' => $actor->getKey(), 'performed_at' => $now]);
            }
            $after = $this->currentFingerprint();
            $this->assertPreserved($current);
            if (! is_file($persistedPath) || ! hash_equals($persistedSha, hash_file('sha256', $persistedPath))) {
                $this->fail('backup_changed_during_reset');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'status' => 'EXPERIMENTAL_MARKS_CLEARED', 'counts' => $current['counts'],
                'bundle_hash' => $review['bundle_hash'],
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(), 'after' => $after,
                'backup_sha256' => $persistedSha, 'backup_content_hash' => $hash,
                'new_marks_imported' => false, 'new_marks_approved' => false]);
            $this->receipts->put($actor, 'experimental_reset_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        });
    }

    public function status(User $actor, string $id): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id)) {
            $this->fail('operation_invalid');
        }
        $saved = $this->receipts->find('experimental_reset_result', $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->authorize($actor);

        return $this->catalogue->snapshot(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $actual = $this->currentFingerprint();
            $empty = ! DB::table('student_course_results')->exists()
                && ! DB::table('student_grade_components')->whereNotNull('mark')->exists()
                && ! DB::table('student_course_registrations')->whereNotNull('result_status_id')->exists();
            $same = hash_equals(CompletionData::hash($saved['after']), CompletionData::hash($actual));

            return ['operation_id' => $id, 'status' => $same && $empty ? 'VERIFIED' : 'CHANGED',
                'current_revision' => $this->catalogue->revision(), 'marks_empty' => $empty, 'matches_reset' => $same,
                'database_writes' => false, 'instruction' => 'Verify reset before preparing the separate marks import. Never reset again to repair a later import.'];
        });
    }

    private function assertBackup(array $review, string $path, string $sha): void
    {
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
        if (! is_file($path) || ! preg_match('/^[a-f0-9]{64}$/D', $sha)
            || str_starts_with(strtolower(str_replace('\\', '/', realpath($path))), $root)
            || ! hash_equals($sha, hash_file('sha256', $path))) {
            $this->fail('persisted_private_backup_required');
        }
        $persisted = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($persisted) || ! hash_equals(CompletionData::hash($review), CompletionData::hash($persisted))) {
            $this->fail('persisted_private_backup_changed');
        }
    }

    private function blockers(array $backup): array
    {
        $b = [];
        // Never clear the old marks before the existing target writer's schema is usable.
        if (! HistoricalExamSchema::ready()) {
            $b[] = 'historical_source_import_schema_not_ready';
        }
        if (IncompleteOutcomeGuard::installed() && ! IncompleteOutcomeGuard::ready()) {
            $b[] = 'incomplete_lifecycle_schema_not_ready';
        }
        foreach (self::PROTECTED as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                $b[] = 'protected_academic_evidence:'.$table;
            }
        }
        $allowed = DB::table('result_statuses')->whereIn('status_code', ['passed', 'failed'])->pluck('result_status_id')->map('strval')->all();
        foreach (['student_course_results', 'student_course_registrations'] as $table) {
            foreach ($backup[$table] as $row) {
                if ($row['result_status_id'] !== null && ! in_array((string) $row['result_status_id'], $allowed, true)) {
                    $b[] = 'protected_result_status:'.$table.':'.$row[self::TABLES[$table]];
                }
            }
        }
        if (! DB::table('approval_statuses')->where('status_code', GradeApproval::EDITABLE_STATUS)->where('is_active', 1)->exists()) {
            $b[] = 'active_returned_for_correction_approval_status_required';
        }
        $offerings = array_count_values(array_column($backup['grade_approvals'], 'course_offering_id'));
        foreach ($offerings as $offering => $count) {
            if ($count > 1) {
                $b[] = 'multiple_current_approvals_require_review:'.$offering;
            }
        }
        if ($backup['student_course_results'] === []
            && ! array_filter($backup['student_grade_components'], fn ($r) => $r['mark'] !== null)
            && ! array_filter($backup['student_course_registrations'], fn ($r) => $r['result_status_id'] !== null)) {
            $b[] = 'no_experimental_marks_to_clear';
        }
        // Inspect every installed FK, including packages not known at implementation time.
        foreach ($this->resultReferences() as $name => $foreignKeys) {
            foreach ($foreignKeys as $fk) {
                if (! in_array($fk['foreign_table'], ['student_course_results', 'student_grade_components'], true)) {
                    continue;
                }
                if ($fk['foreign_table'] === 'student_grade_components') {
                    continue; // Identifiers and all dependent audit rows remain, marks alone become NULL.
                }
                $q = DB::table($name);
                foreach ($fk['columns'] as $column) {
                    $q->whereNotNull($column);
                }
                if ($q->exists()) {
                    $b[] = 'result_reference:'.$name.':'.implode(',', $fk['columns']);
                }
            }
        }
        if (DB::getDriverName() === 'mysql') {
            $engines = collect(Schema::getTables())->keyBy('name');
            foreach ([...array_keys(self::TABLES), 'grade_audit_logs', 'grade_part_approval_events', 'user_activity_logs',
                'academic_catalog_control', 'academic_plan_control'] as $table) {
                if (($engines[$table]['engine'] ?? null) !== 'InnoDB') {
                    $b[] = 'transactional_table_required:'.$table;
                }
            }
        }

        return array_values(array_unique($b));
    }

    /** One schema-qualified metadata read on MariaDB, rather than reopening every table for its FK definitions. */
    private function resultReferences(): array
    {
        if (DB::getDriverName() === 'mysql') {
            $references = [];
            foreach (DB::table('information_schema.KEY_COLUMN_USAGE')->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->whereIn('REFERENCED_TABLE_NAME', ['student_course_results', 'student_grade_components'])
                ->orderBy('TABLE_NAME')->orderBy('CONSTRAINT_NAME')->orderBy('ORDINAL_POSITION')
                ->get(['TABLE_NAME', 'CONSTRAINT_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME']) as $row) {
                $key = $row->CONSTRAINT_NAME;
                $references[$row->TABLE_NAME][$key]['foreign_table'] = $row->REFERENCED_TABLE_NAME;
                $references[$row->TABLE_NAME][$key]['columns'][] = $row->COLUMN_NAME;
            }

            return $references;
        }

        return collect(Schema::getTables())->mapWithKeys(fn ($table) => [$table['name'] => Schema::getForeignKeys($table['name'])])->all();
    }

    private function assertPreserved(array $review): void
    {
        foreach ($review['preserved'] as $table => $before) {
            $appendOnly = in_array($table, ['grade_audit_logs', 'grade_part_approval_events'], true);
            $actual = $this->fingerprint($table, $appendOnly ? ($before['last_id'] ?? '0') : null);
            if (! hash_equals(CompletionData::hash($before), CompletionData::hash($actual))) {
                $this->fail('preserved_history_changed:'.$table);
            }
        }
        foreach (['student_course_registrations' => ['result_status_id', 'updated_at'],
            'student_grade_components' => ['mark', 'grade_status', 'entered_by_user_id', 'entered_at', 'updated_at'],
            'grade_approvals' => ['approval_status_id', 'approved_by_user_id', 'approval_role', 'approval_date', 'approval_notes', 'updated_at']] as $table => $allowed) {
            $pk = self::TABLES[$table];
            $rows = array_column($this->rows($table, $pk), null, $pk);
            foreach ($review['backup'][$table] as $old) {
                $row = $rows[$old[$pk]] ?? null;
                if ($row === null || CompletionData::hash(array_diff_key($old, array_flip($allowed)))
                    !== CompletionData::hash(array_diff_key($row, array_flip($allowed)))) {
                    $this->fail('preserved_row_changed:'.$table.':'.$old[$pk]);
                }
            }
            if (count($rows) !== count($review['backup'][$table])) {
                $this->fail('preserved_identity_set_changed:'.$table);
            }
        }
    }

    private function rows(string $table, string $pk): array
    {
        return DB::table($table)->orderBy($pk)->get()->map(fn ($r) => $this->normalize((array) $r))->all();
    }

    private function currentFingerprint(): array
    {
        $out = [];
        foreach (array_unique([...array_keys(self::TABLES), ...self::PRESERVED]) as $table) {
            $out[$table] = $this->fingerprint($table);
        }

        return $out;
    }

    private function fingerprint(string $table, ?string $through = null): array
    {
        if (! Schema::hasTable($table)) {
            return ['schema' => 'absent'];
        }
        $pk = collect(Schema::getIndexes($table))->first(fn ($i) => $i['primary']);
        if (! $pk || count($pk['columns']) !== 1) {
            $this->fail('table_identity_required:'.$table);
        }
        $hash = hash_init('sha256');
        $count = 0;
        $last = '0';
        $query = DB::table($table)->orderBy($pk['columns'][0]);
        if ($through !== null) {
            $query->where($pk['columns'][0], '<=', $through);
        }
        foreach ($query->cursor() as $row) {
            hash_update($hash, CompletionData::json($this->normalize((array) $row))."\n");
            $last = (string) $row->{$pk['columns'][0]};
            $count++;
        }

        return ['rows' => $count, 'sha256' => hash_final($hash), 'last_id' => $last];
    }

    private function normalize(array $row): array
    {
        return array_map(fn ($v) => is_int($v) ? (string) $v : $v, $row);
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Experimental mark reset stopped; preserve the review and UUID.', 'experimental_reset_'.$code);
    }
}
