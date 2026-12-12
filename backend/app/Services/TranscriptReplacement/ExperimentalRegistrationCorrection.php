<?php

namespace App\Services\TranscriptReplacement;

use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\SupplementaryExamTargetGuard;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Explicit, atomic experimental-data correction. Ordinary registered/completed transitions are unchanged. */
final class ExperimentalRegistrationCorrection
{
    public const REVIEW = 'experimental-registration-correction.review.v1';

    public function __construct(private ExperimentalMarkReset $access, private AcademicCatalogTransaction $catalogue,
        private CompletionReceipts $receipts, private SharedMarkPublication $publication, private ExperimentalRegistrationReview $policy) {}

    public function preview(User $actor, array $manifest, array $bundle, array $authority, array $current): array
    {
        $this->access->authorize($actor);

        return ExperimentalRegistrationReview::read($this->catalogue, fn () => TransactionSchemaProof::within(function () use ($actor, $manifest, $bundle, $authority, $current) {
            $this->access->authorize($actor);
            $this->validateManifest($manifest, $bundle, $authority, $current);
            $publicationId = $manifest['previous_approval_operation_id'];
            $publication = $this->publication->status($actor, $publicationId);
            $importReceipt = $this->receipts->find('shared_marks_result', $publication['import_operation_id']);
            if (! $importReceipt || $importReceipt['actor_id'] !== (int) $actor->getKey()
                || ($importReceipt['value']['intent']['bundle_hash'] ?? null) !== CompletionData::hash($bundle)
                || ($importReceipt['value']['intent']['approved_authority_hash'] ?? null) !== CompletionData::hash($authority)) {
                ExperimentalRegistrationReview::fail('import_source_anchor_changed');
            }
            if ($this->publication->verify($actor, $publicationId)['status'] !== 'VERIFIED') {
                ExperimentalRegistrationReview::fail('previous_publication_changed');
            }
            $state = app(ExamDatabase::class)->read($actor);
            $students = array_column($state['students'], null, 'student_id');
            $courses = array_column($state['courses'], null, 'course_id');
            $offerings = array_column($state['course_offerings'], null, 'course_offering_id');
            $registrations = array_column($state['student_course_registrations'], null, 'student_course_registration_id');
            $statuses = array_column($state['registration_statuses'], 'status_code', 'registration_status_id');
            $studentStatuses = array_column($state['student_statuses'], 'status_code', 'student_status_id');
            $years = array_column($state['academic_years'], 'year_name', 'academic_year_id');
            $terms = array_column($state['semesters'], 'semester_order', 'semester_id');
            $ids = array_column($manifest['registrations'], 'registration_id');
            $epochs = ExperimentalRegistrationReview::timestampEpochs($ids);
            $dependencies = $this->dependencies($ids);
            $import = app(SharedMarkImport::class)->status($actor, $publication['import_operation_id']);
            $importedIds = array_fill_keys(array_column($import['results'], 'registration_id'), true);
            $bindingRows = [];
            foreach ($authority['rows'] as $key => $row) {
                if (isset($row['approved_binding'])) {
                    $bindingRows[$key] = $row['approved_binding'];
                }
            }
            $bindingStates = $bindingRows ? (new SharedMarkCourseBindings(new SharedCatalogueProjection))->review($bundle, $state, $bindingRows) : [];
            $invalidStudents = [];
            foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $source) {
                $row = $authority['rows'][(string) $source['reference']['row']] ?? [];
                if (isset($row['course']) && (! isset($courses[$row['course']['course_id']]) || CompletionData::hash(SharedMarkAuthority::course($courses[$row['course']['course_id']])) !== CompletionData::hash($row['course']['expected']))) {
                    $invalidStudents[SharedMarkAuthority::number($source['student_number'])] = true;
                }
                if (isset($bindingStates[$source['reference']['row']]) && $bindingStates[$source['reference']['row']] !== 'ready') {
                    $invalidStudents[SharedMarkAuthority::number($source['student_number'])] = true;
                }
            }
            $components = collect($state['student_grade_components'] ?? [])->groupBy('student_course_registration_id');
            $actions = [];
            foreach ($manifest['registrations'] as $target) {
                $rid = $target['registration_id'];
                $r = $registrations[$rid] ?? null;
                $student = $r ? ($students[$r['student_id']] ?? null) : null;
                $o = $r ? ($offerings[$r['course_offering_id']] ?? null) : null;
                $c = $o ? ($courses[$o['course_id']] ?? null) : null;
                $b = [];
                if (! $r || ! $student || ! $o || ! $c) {
                    $b[] = 'target_missing_or_out_of_scope';
                }
                if ($r && (! ExperimentalRegistrationReview::matchesRegistration($target['expected_registration'], $r, $epochs[$rid] ?? [])
                    || ! in_array($statuses[$r['registration_status_id']] ?? '', ['registered', 'completed'], true) || $r['result_status_id'] !== null)) {
                    $b[] = 'registration_changed';
                }
                if ($student && (($studentStatuses[$student['student_status_id']] ?? '') !== 'active' || ($student['deleted_at'] ?? null) !== null
                    || ! $this->subsetEquals($target['expected_student'], $student) || isset($invalidStudents[SharedMarkAuthority::number($student['student_number'])]))) {
                    $b[] = 'student_or_source_context_changed';
                }
                if ($o && ! $this->subsetEquals($target['expected_offering'], $o)) {
                    $b[] = 'offering_changed';
                }
                if ($c && ! $this->subsetEquals($target['expected_course'], $c)) {
                    $b[] = 'course_changed';
                }
                if (isset($importedIds[$rid])) {
                    $b[] = 'imported_registration_protected';
                }
                foreach ($dependencies[$rid] ?? [] as $key => $count) {
                    if ($count) {
                        $b[] = 'protected_reference:'.$key;
                    }
                }
                $marks = $components->get($rid, collect())->sortBy('student_grade_component_id')->values()->all();
                if (collect($marks)->contains(fn ($m) => $m['mark'] !== null)) {
                    $b[] = 'component_mark_present';
                }
                $classification = $student && $c && $o ? $this->policy->classify($student, $c, $years[$o['academic_year_id']], (int) $terms[$o['semester_id']], $bundle, $authority, $current) : null;
                if ($classification === null || $classification !== $target['classification']) {
                    $b[] = 'not_a_reviewed_source_exclusion';
                }
                $actions[] = ['registration_id' => $rid, 'classification' => $classification, 'eligible' => $b === [], 'blockers' => array_values(array_unique($b)),
                    'before' => $r, 'components_hash' => CompletionData::hash($marks)];
            }

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(), 'manifest_hash' => CompletionData::hash($manifest),
                'source_hash' => CompletionData::hash($bundle), 'authority_hash' => CompletionData::hash($authority), 'current_enrollment_hash' => CompletionData::hash($current),
                'previous_approval_operation_id' => $publicationId, 'previous_approval_result_hash' => CompletionData::hash($publication),
                'import_operation_id' => $publication['import_operation_id'], 'expected_revision' => $this->catalogue->revision(), 'actions' => $actions,
                'status' => collect($actions)->contains(fn ($a) => ! $a['eligible']) ? 'BLOCKED' : 'REVIEW_REQUIRED', 'database_writes' => false,
                'effect' => 'void_reviewed_empty_experimental_registrations_preserve_rows_components_history_and_source_results']);
        }));
    }

    public function apply(User $actor, array $manifest, array $bundle, array $authority, array $current, array $review, string $hash, string $expected, string $id): array
    {
        $this->access->authorize($actor);
        $this->validateManifest($manifest, $bundle, $authority, $current);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['expected_revision'] ?? null) !== $expected || ! hash_equals($hash, CompletionData::hash($review))) {
            ExperimentalRegistrationReview::fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'review_hash' => $hash, 'expected_revision' => $expected, 'manifest_hash' => CompletionData::hash($manifest),
            'source_hash' => CompletionData::hash($bundle), 'authority_hash' => CompletionData::hash($authority), 'current_enrollment_hash' => CompletionData::hash($current)];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $manifest, $bundle, $authority, $current, $hash, $expected, $id, $intent) {
            $this->access->authorize($actor);
            if ($old = $this->receipts->find(ExperimentalRegistrationCorrectionEvidence::RESULT, $id)) {
                if ($old['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($old['value']['intent']) !== CompletionData::hash($intent)) {
                    ExperimentalRegistrationReview::fail('operation_content_changed');
                }

                return $old['value']['result'];
            }
            if ($expected !== $this->catalogue->revision()) {
                ExperimentalRegistrationReview::fail('stale');
            }
            $this->lockTargets($manifest);
            $fresh = $this->preview($actor, $manifest, $bundle, $authority, $current);
            if ($fresh['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($hash, CompletionData::hash($fresh))) {
                ExperimentalRegistrationReview::fail('review_changed');
            }
            $drop = DB::table('registration_statuses')->where('status_code', 'dropped')->where('is_active', 1)->get();
            if ($drop->count() !== 1) {
                ExperimentalRegistrationReview::fail('dropped_status_missing_or_ambiguous');
            }
            $before = app(ExamEvidence::class)->capture($actor, ['actions' => []]);
            $eventHashes = [];
            foreach ($fresh['actions'] as $action) {
                $rid = $action['registration_id'];
                IncompleteOutcomeGuard::assertRegistrationTransition($rid, 'dropped');
                HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
                SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable($rid);
                SupplementaryExamTargetGuard::assertAvailable($rid);
                SupplementaryExamTargetGuard::assertFixedRosterAvailable($rid);
                // This dedicated, reviewed data-correction boundary supports empty completed entries.
                // It never invokes a student self-drop or changes an offering to manufacture cancellation authority.
                DB::table('student_course_registrations')->where('student_course_registration_id', $rid)->update([
                    'registration_status_id' => $drop->sole()->registration_status_id, 'updated_at' => DB::raw('CURRENT_TIMESTAMP')]);
                $after = (array) DB::table('student_course_registrations')->where('student_course_registration_id', $rid)->first();
                $e = ['correction_operation_id' => $id, 'registration_id' => $rid, 'review_hash' => $hash, 'manifest_hash' => $intent['manifest_hash'],
                    'before' => $action['before'], 'after' => $after, 'components_hash' => $action['components_hash'], 'classification' => $action['classification'], 'reason' => $manifest['reason']];
                if (CompletionData::hash(array_diff_key($action['before'], array_flip(['registration_status_id', 'updated_at']))) !== CompletionData::hash(array_diff_key($after, array_flip(['registration_status_id', 'updated_at'])))) {
                    ExperimentalRegistrationReview::fail('unexpected_registration_write');
                }
                $eventHashes[(string) $rid] = CompletionData::hash($e);
                $before['student_course_registrations'][(string) $rid] = CompletionData::hash($after);
                $this->receipts->put($actor, ExperimentalRegistrationCorrectionEvidence::ROW, (string) Uuid::uuid5($id, 'registration:'.$rid), $e);
            }
            if (! app(ExamEvidence::class)->verify($actor, $before)) {
                ExperimentalRegistrationReview::fail('preserved_evidence_changed');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'status' => 'EXPERIMENTAL_REGISTRATIONS_VOIDED', 'voided_registrations' => count($eventHashes),
                'row_event_hashes' => $eventHashes, 'previous_approval_operation_id' => $fresh['previous_approval_operation_id'], 'import_operation_id' => $fresh['import_operation_id'],
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(), 'preserved' => $before,
                'marks_changed' => false, 'components_deleted' => 0, 'student_statuses_changed' => false, 'offering_approvals_changed' => false]);
            $this->receipts->put($actor, ExperimentalRegistrationCorrectionEvidence::RESULT, $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    public function status(User $actor, string $id): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id)) {
            ExperimentalRegistrationReview::fail('operation_invalid');
        }
        $saved = $this->receipts->find(ExperimentalRegistrationCorrectionEvidence::RESULT, $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            ExperimentalRegistrationReview::fail('result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->access->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $valid = app(ExamEvidence::class)->verify($actor, $saved['preserved']);

            return ['operation_id' => $id, 'status' => $valid ? 'VERIFIED' : 'CHANGED', 'voided_registrations' => $saved['voided_registrations'], 'database_writes' => false];
        }));
    }

    private function validateManifest(array $m, array $bundle, array $authority, array $current): void
    {
        if (($m['contract'] ?? null) !== ExperimentalRegistrationReview::MANIFEST || ($m['source_hash'] ?? null) !== CompletionData::hash($bundle)
            || ($m['authority_hash'] ?? null) !== CompletionData::hash($authority) || ($m['current_enrollment_hash'] ?? null) !== CompletionData::hash($current)
            || ! Str::isUuid($m['previous_approval_operation_id'] ?? '') || trim($m['reason'] ?? '') === '' || strlen($m['reason']) > 2000
            || ! is_array($m['registrations'] ?? null) || ! array_is_list($m['registrations']) || count($m['registrations']) < 1 || count($m['registrations']) > ExperimentalRegistrationReview::MAX_TARGETS) {
            ExperimentalRegistrationReview::fail('manifest_invalid');
        }
        $ids = [];
        foreach ($m['registrations'] as $row) {
            if (! in_array($row['classification'] ?? null, ['STUDENT_ABSENT_FROM_SOURCE', 'SUBJECT_ABSENT_FROM_STUDENT_SOURCE', 'SOURCE_ONLY_IN_OTHER_PERIOD', 'SOURCE_CODE_MAPS_TO_DIFFERENT_APPROVED_SUBJECT'], true)) {
                ExperimentalRegistrationReview::fail('manifest_targets_invalid');
            }
            if (! is_int($row['registration_id'] ?? null) || $row['registration_id'] < 1 || isset($ids[$row['registration_id']])) {
                ExperimentalRegistrationReview::fail('manifest_targets_invalid');
            }
            foreach (['expected_registration', 'expected_student', 'expected_offering', 'expected_course'] as $key) {
                if (! is_array($row[$key] ?? null) || $row[$key] === []) {
                    ExperimentalRegistrationReview::fail('manifest_targets_invalid');
                }
            }
            foreach (['expected_student' => ['student_id', 'student_number', 'academic_program_id', 'student_status_id', 'deleted_at'],
                'expected_offering' => ['course_offering_id', 'course_id', 'department_id', 'academic_program_id', 'academic_year_id', 'semester_id'],
                'expected_course' => ['course_id', 'course_code', 'course_name', 'credit_hours', 'is_active']] as $key => $fields) {
                foreach ($fields as $field) {
                    if (! array_key_exists($field, $row[$key])) {
                        ExperimentalRegistrationReview::fail('manifest_targets_invalid');
                    }
                }
            }
            if ((int) ($row['expected_registration']['student_course_registration_id'] ?? 0) !== $row['registration_id']
                || (int) ($row['expected_student']['student_id'] ?? 0) !== (int) ($row['expected_registration']['student_id'] ?? -1)
                || (int) ($row['expected_offering']['course_offering_id'] ?? 0) !== (int) ($row['expected_registration']['course_offering_id'] ?? -1)
                || (int) ($row['expected_course']['course_id'] ?? 0) !== (int) ($row['expected_offering']['course_id'] ?? -1)) {
                ExperimentalRegistrationReview::fail('manifest_targets_invalid');
            }
            $ids[$row['registration_id']] = true;
        }
        (new SharedMarkAuthority)->validate($bundle, $authority);
    }

    private function subsetEquals(array $expected, array $actual): bool
    {
        return ExperimentalRegistrationReview::scalarRow($expected) === ExperimentalRegistrationReview::scalarRow(array_intersect_key($actual, $expected));
    }

    private function lockTargets(array $manifest): void
    {
        // The catalog epoch is held first. Preserve the existing student -> offering -> registration order.
        DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
        foreach (['students' => ['expected_student', 'student_id'], 'course_offerings' => ['expected_offering', 'course_offering_id'], 'student_course_registrations' => ['expected_registration', 'student_course_registration_id']] as $table => [$key, $id]) {
            $ids = array_values(array_unique(array_map(fn ($t) => (int) $t[$key][$id], $manifest['registrations'])));
            sort($ids, SORT_NUMERIC);
            foreach (array_chunk($ids, 200) as $chunk) {
                DB::table($table)->whereIn($id, $chunk)->orderBy($id)->lockForUpdate()->get();
            }
        }
        foreach (array_chunk(array_column($manifest['registrations'], 'registration_id'), 200) as $chunk) {
            DB::table('student_grade_components')->whereIn('student_course_registration_id', $chunk)->orderBy('student_grade_component_id')->lockForUpdate()->get();
        }
    }

    /** Unknown direct FK references block; nullable empty component rows are preserved, not deleted. */
    private function dependencies(array $ids): array
    {
        $tables = [];
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::table('information_schema.KEY_COLUMN_USAGE')->where('REFERENCED_TABLE_SCHEMA', DB::getDatabaseName())
                ->where('REFERENCED_TABLE_NAME', 'student_course_registrations')->where('REFERENCED_COLUMN_NAME', 'student_course_registration_id')->get() as $fk) {
                if ($fk->TABLE_SCHEMA !== DB::getDatabaseName() || ! preg_match('/^[a-zA-Z0-9_]+$/D', $fk->TABLE_NAME.$fk->COLUMN_NAME)) {
                    ExperimentalRegistrationReview::fail('unknown_dependency_schema');
                }
                $tables[$fk->TABLE_NAME.'.'.$fk->COLUMN_NAME] = [$fk->TABLE_NAME, $fk->COLUMN_NAME];
            }
        }
        foreach (['student_course_results', 'student_course_incomplete_cases', 'historical_exam_work_items', 'historical_exam_outcomes', 'registration_credit_evidence', 'grade_appeals', 'student_exam_deferrals', 'supplementary_exam_registrations', 'supplementary_exam_materializations', 'supplementary_exam_results', 'supplementary_exam_grade_results', 'supplementary_exam_theoretical_deferrals', 'student_registration_request_items', 'student_registration_withdrawal_requests'] as $table) {
            if (Schema::hasColumn($table, 'student_course_registration_id')) {
                $tables[$table.'.student_course_registration_id'] = [$table, 'student_course_registration_id'];
            }
        }
        foreach (['student_registration_modification_items', 'student_registration_replacement_items'] as $table) {
            foreach (['source_student_course_registration_id', 'materialized_student_course_registration_id'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $tables[$table.'.'.$column] = [$table, $column];
                }
            }
        }
        unset($tables['student_grade_components.student_course_registration_id']);
        $out = [];
        foreach ($tables as $key => [$table, $column]) {
            foreach (array_chunk($ids, 200) as $chunk) {
                foreach (DB::table($table)->whereIn($column, $chunk)->select($column.' as registration_id')->selectRaw('COUNT(*) AS total')->groupBy($column)->get() as $row) {
                    $out[(int) $row->registration_id][$key] = (int) $row->total;
                }
            }
        }

        return $out;
    }
}
