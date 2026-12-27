<?php

namespace App\Services\TranscriptReplacement;

use App\Models\User;
use App\Services\AcademicPlanContext;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\StudentCompletion\CompletionData;
use App\Support\HistoricalExamSchema;
use App\Support\SharedExaminationOutcome;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Internal operator boundary for an explicit, immutable pair decision. */
trait ImportsReviewedRegistrationPairs
{
    use VoidsReviewedRegistrations;

    public function previewRegistrationPairs(User $actor, array $study, array $bundle, array $authority, string $workbook): array
    {
        $this->reset->authorize($actor);
        if (($study['actor'] ?? null) !== (int) $actor->getKey() || ($study['revision'] ?? null) !== $this->catalogue->revision()) {
            $this->fail('pair_actor_or_revision_changed');
        }
        $enrolment = app(ExperimentalRegistrationReview::class)->currentEnrollment($workbook, $bundle['source']['sha256']);
        $publication = app(SharedMarkPublication::class);
        // Verify the last publication, which legitimately superseded the previous import's approval snapshot.
        if ($publication->verify($actor, $study['approval_id'])['status'] !== 'VERIFIED') {
            $this->fail('pair_parent_changed');
        }

        // The outcome guards intentionally lock inside a writer transaction.
        // Fence the external preview by revision and keep those guards on their read path.
        return ExperimentalRegistrationReview::read($this->catalogue, fn () => TransactionSchemaProof::within(function () use ($actor, $study, $bundle, $authority, $enrolment, $publication) {
            AcademicPlanContext::assertReady();
            $parent = $publication->status($actor, $study['approval_id']);
            if ($study['revision'] !== $this->catalogue->revision() || $parent['revision_after'] !== $study['revision']
                || $study['approval_hash'] !== CompletionData::hash($parent) || $parent['import_operation_id'] !== $study['import_id']) {
                $this->fail('pair_parent_mismatch');
            }
            $gaps = array_column($parent['blocked_offerings'], 'uncovered_registration_ids', 'course_offering_id');
            unset($parent);
            $base = $this->receipts->find('shared_marks_result', $study['import_id']);
            if (($base['actor_id'] ?? null) !== (int) $actor->getKey() || $study['import_hash'] !== CompletionData::hash($base['value']['result'])
                || ($base['value']['result']['primary_bundle_hash'] ?? $base['value']['intent']['bundle_hash'] ?? null) !== CompletionData::hash($bundle)) {
                $this->fail('pair_import_mismatch');
            }
            $prior = array_column($base['value']['result']['results'], null, 'registration_id');
            unset($base);
            $state = app(ExamDatabase::class)->read($actor);
            $actions = app(ReviewedRegistrationPairs::class)->project($study, $bundle, $authority, $state, $enrolment);
            $ids = array_keys($actions['selected'] + $actions['drops']);
            if ($this->dependencies($ids) || array_intersect_key($prior, array_flip($ids))) {
                $this->fail('pair_protected_registration');
            }
            foreach ($study['details'] as $pair) {
                foreach (['aligned', 'other'] as $role) {
                    if (! in_array($pair[$role], $gaps[$pair['context'][$role]['offering_id']] ?? [], true)) {
                        $this->fail('pair_not_in_parent_gaps');
                    }
                }
            }
            $scope = fn () => $this->contexts->manualRecordingBatchForRoot($actor, array_column($actions['selected'], 'context'));
            $batch = DB::transactionLevel() ? $scope() : DB::transaction($scope);
            if ($batch['errors']) {
                $this->fail('pair_recording_context_changed');
            }
            $checked = [];
            foreach ($actions['selected'] as $id => $intent) {
                $actions['selected'][$id]['recording_context'] = $this->context($intent['context'], $state, null, $checked);
            }
            $drop = DB::table('registration_statuses')->where('status_code', 'dropped')->where('is_active', 1)->sole();

            return CompletionData::canonical($actions + [
                'contract' => ReviewedRegistrationPairs::REVIEW, 'status' => 'REVIEW_REQUIRED', 'actor_id' => (int) $actor->getKey(),
                'expected_revision' => $study['revision'], 'study_hash' => CompletionData::hash($study),
                'bundle_hash' => $authority['bundle_hash'], 'authority_hash' => CompletionData::hash($authority),
                'enrolment_hash' => CompletionData::hash($enrolment), 'drop_id' => (int) $drop->registration_status_id,
                'database_writes' => false, 'official_approvals_created' => 0,
            ]);
        }));
    }

    /** One transaction for cancellation evidence, the primary results and both receipts. */
    public function applyRegistrationPairs(User $actor, array $study, array $bundle, array $authority, string $workbook,
        array $review, string $hash, string $operation, string $decision): array
    {
        $this->reset->authorize($actor);
        if (! Str::isUuid($operation) || $decision !== ReviewedRegistrationPairs::DECISION
            || ($review['contract'] ?? null) !== ReviewedRegistrationPairs::REVIEW || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['study_hash'] ?? null) !== CompletionData::hash($study) || ($review['bundle_hash'] ?? null) !== CompletionData::hash($bundle)
            || ($review['authority_hash'] ?? null) !== CompletionData::hash($authority) || ! hash_equals($hash, CompletionData::hash($review))
            || ! hash_equals($bundle['source']['sha256'], hash_file('sha256', $workbook))) {
            $this->fail('pair_review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'decision' => $decision, 'manifest_hash' => $review['study_hash'],
            'review_hash' => $hash, 'expected_revision' => $review['expected_revision'], 'bundle_hash' => $review['bundle_hash'],
            'authority_hash' => $review['authority_hash'], 'previous_approval_operation_id' => $study['approval_id']];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $study, $bundle, $authority, $workbook, $hash, $operation, $intent) {
            $this->reset->authorize($actor);
            if ($saved = $this->receipts->find('shared_marks_result', $operation)) {
                if ($saved['actor_id'] !== $intent['actor_id'] || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('pair_operation_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->receipts->find('shared_marks_start', $operation) || $this->receipts->find(ExperimentalRegistrationCorrectionEvidence::RESULT, $operation)
                || $this->catalogue->revision() !== $intent['expected_revision']) {
                $this->fail('pair_operation_reserved_or_stale');
            }
            $this->lockRegistrationPairs($study['details']);
            $fresh = $this->previewRegistrationPairs($actor, $study, $bundle, $authority, $workbook);
            if (! hash_equals($hash, CompletionData::hash($fresh))) {
                $this->fail('pair_review_changed');
            }
            $base = $this->status($actor, $study['import_id']);
            $results = $base['results'];
            $held = $base['held_observations'];
            $identities = $base['resolved_identity_checks'] ?? [];
            unset($base);
            $preserved = app(ExamEvidence::class)->capture($actor, ['actions' => []]);
            $this->receipts->put($actor, 'shared_marks_start', $operation, $intent);
            $events = $links = [];
            foreach ($fresh['drops'] as $id => $drop) {
                $event = $this->voidReviewedRegistration($actor, $drop, $fresh['drop_id'], $operation, $hash,
                    $intent['manifest_hash'], 'Empty cross-programme duplicate of completed registration '.$drop['retained_id']);
                $events[$id] = CompletionData::hash($event);
                $links[$id] = $drop['retained_id'];
                $preserved['student_course_registrations'][$id] = CompletionData::hash($event['after']);
            }
            foreach ($fresh['selected'] as $id => $row) {
                $record = $this->record($actor, $fresh['bundle_hash'], $bundle['source']['sha256'], $row, $operation, $hash, now('UTC')->format('Y-m-d H:i:s'));
                if ($record['registration_id'] !== $id || $record['created_registration']) {
                    $this->fail('pair_wrong_result_target');
                }
                $results[] = $record;
                $preserved['student_course_registrations'][$id] = CompletionData::hash((array) DB::table('student_course_registrations')
                    ->where('student_course_registration_id', $id)->sole());
            }
            $after = app(ExamEvidence::class)->capture($actor, ['actions' => []]);
            $count = count($links);
            foreach ($preserved + $after as $table => $_) {
                $added = in_array($table, ['student_course_results', HistoricalExamSchema::WORK, HistoricalExamSchema::CREDITS, HistoricalExamSchema::OUTCOMES], true) ? $count : 0;
                if (count($after[$table] ?? []) !== count($preserved[$table] ?? []) + $added || array_diff_assoc($preserved[$table] ?? [], $after[$table] ?? [])) {
                    $this->fail('pair_preserved_evidence_changed');
                }
            }
            if (count(array_unique(array_column($results, 'registration_id'))) !== count($results)
                || ! hash_equals($bundle['source']['sha256'], hash_file('sha256', $workbook))) {
                $this->fail('pair_result_or_source_changed');
            }
            $common = ['operation_id' => $operation, 'review_hash' => $hash, 'previous_approval_operation_id' => $study['approval_id'],
                'revision_before' => $intent['expected_revision'], 'revision_after' => $this->catalogue->revision(),
                'voided_registrations' => $count, 'retained_by_voided_id' => $links, 'student_status_changes' => 0];
            $voided = $common + ['status' => 'EXPERIMENTAL_REGISTRATIONS_VOIDED', 'row_event_hashes' => $events,
                'preserved' => [
                    'student_course_registrations' => array_intersect_key($after['student_course_registrations'], $links),
                    'student_grade_components' => array_intersect_key($after['student_grade_components'] ?? [],
                        array_flip(DB::table('student_grade_components')->whereIn('student_course_registration_id', array_keys($links))
                            ->pluck('student_grade_component_id')->all())),
                ],
                'components_deleted' => 0, 'offering_approvals_changed' => false, 'import_operation_id' => $operation];
            $this->receipts->put($actor, ExperimentalRegistrationCorrectionEvidence::RESULT, $operation, ['intent' => $intent, 'result' => $voided]);
            $result = CompletionData::canonical($common + ['status' => 'SUPPLEMENT_IMPORTED_PENDING_APPROVAL',
                'supplement_source_contract' => ReviewedRegistrationPairs::REVIEW, 'primary_bundle_hash' => $fresh['bundle_hash'],
                'previous_import_operation_id' => $study['import_id'], 'previous_approval_result_hash' => $study['approval_hash'],
                'imported_results' => count($results), 'newly_imported_results' => $count, 'inherited_imported_results' => count($results) - $count,
                'results' => $results, 'resolved_identity_checks' => $identities, 'held_observations' => $held, 'preserved' => $after,
                'official_approvals_created' => 0, 'student_component_marks_created' => 0, 'new_historical_registrations' => 0,
                'result_announcements_created' => 0, 'student_identities_changed' => false]);
            $this->receipts->put($actor, 'shared_marks_result', $operation, ['intent' => $intent, 'result' => $result]);

            unset($preserved, $events);
            $this->verifyRegistrationPairs($actor, $operation, $fresh);

            return $result;
        }));
    }

    /** Confirm exact post-state and both halves of each audited cancellation. */
    public function verifyRegistrationPairs(User $actor, string $operation, array $review): void
    {
        $this->reset->authorize($actor);
        if (! Str::isUuid($operation)) {
            $this->fail('pair_operation_invalid');
        }
        $receipt = $this->receipts->find('shared_marks_result', $operation);
        if (($receipt['actor_id'] ?? null) !== (int) $actor->getKey()) {
            $this->fail('pair_result_not_found');
        }
        $saved = $receipt['value']['result'];
        $correction = $this->receipts->find(ExperimentalRegistrationCorrectionEvidence::RESULT, $operation);
        $start = $this->receipts->find('shared_marks_start', $operation);
        $hash = CompletionData::hash($review);
        if (($saved['supplement_source_contract'] ?? null) !== ReviewedRegistrationPairs::REVIEW
            || ($correction['actor_id'] ?? null) !== (int) $actor->getKey() || ($start['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($start['value']['decision'] ?? null) !== ReviewedRegistrationPairs::DECISION || $start['value']['review_hash'] !== $hash
            || CompletionData::hash($receipt['value']['intent']) !== CompletionData::hash($start['value'])
            || CompletionData::hash($correction['value']['intent']) !== CompletionData::hash($start['value'])
            || $saved['review_hash'] !== $hash || $saved['operation_id'] !== $operation) {
            $this->fail('pair_receipts_changed');
        }
        $links = array_map(fn ($drop) => $drop['retained_id'], $review['drops']);
        if (CompletionData::hash($links) !== CompletionData::hash($saved['retained_by_voided_id'])
            || CompletionData::hash($links) !== CompletionData::hash($correction['value']['result']['retained_by_voided_id'])
            || $this->dependencies(array_keys($links))) {
            $this->fail('pair_links_changed');
        }
        $state = app(ExamDatabase::class)->read($actor);
        $proof = ExperimentalRegistrationCorrectionEvidence::explanations(array_keys($links), $state);
        foreach ($review['drops'] as $id => $drop) {
            if (($proof[$id]['before'] ?? null) !== CompletionData::hash($drop['before'])
                || $proof[$id]['after'] !== $saved['preserved']['student_course_registrations'][$id]) {
                $this->fail('pair_correction_evidence_changed');
            }
        }
        $records = array_column(array_slice($saved['results'], -count($links)), null, 'registration_id');
        $outcomes = array_column($state[HistoricalExamSchema::OUTCOMES], null, 'student_course_registration_id');
        foreach ($review['selected'] as $id => $intent) {
            $event = $outcomes[$id] ?? null;
            if (! $event || $event['work_item_id'] !== ($records[$id]['work_item_id'] ?? null)) {
                $this->fail('pair_outcome_missing');
            }
            $after = json_decode($event['after_values'], true, flags: JSON_THROW_ON_ERROR);
            $result = $after['snapshot']['results'][0];
            $expected = SharedExaminationOutcome::evidence($intent, $review['bundle_hash'], $hash, (int) $result['result_status_id']);
            if (CompletionData::hash($after['shared_source_outcome']) !== CompletionData::hash($expected)
                || $after['snapshot']['applicable_credit_evidence']['operation_id'] !== $operation || $result['result_announced_at'] !== null
                || $records[$id]['result_id'] !== (int) $result['student_course_result_id']) {
                $this->fail('pair_outcome_changed');
            }
        }
    }

    private function lockRegistrationPairs(array $pairs): void
    {
        $legs = array_merge(...array_map(fn ($p) => array_values($p['context']), $pairs));
        $offerings = array_column($legs, 'offering_id');
        DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->sole();
        foreach (['academic_programs' => 'academic_program_id', 'students' => 'student_id', 'courses' => 'course_id',
            'course_offerings' => 'course_offering_id', 'grade_approvals' => 'grade_approval_id', 'grade_part_approvals' => 'grade_part_approval_id',
            'student_course_registrations' => 'student_course_registration_id', 'grade_components' => 'grade_component_id'] as $table => $pk) {
            $query = match ($table) {
                'academic_programs' => DB::table($table)->whereIn($pk, array_column($legs, 'programme')),
                'students' => DB::table($table)->whereIn($pk, array_column($pairs, 'student_id')),
                'courses' => DB::table($table)->whereIn($pk, array_column($pairs, 'course_id')),
                default => DB::table($table)->whereIn('course_offering_id', $offerings),
            };
            $query->orderBy($pk)->lockForUpdate()->get([$pk]);
        }
        $ids = [...array_column($pairs, 'aligned'), ...array_column($pairs, 'other')];
        foreach (['student_grade_components' => 'student_grade_component_id', 'student_course_results' => 'student_course_result_id',
            HistoricalExamSchema::WORK => 'work_item_id', HistoricalExamSchema::CREDITS => 'credit_evidence_id', HistoricalExamSchema::OUTCOMES => 'historical_outcome_id'] as $table => $pk) {
            DB::table($table)->whereIn('student_course_registration_id', $ids)->orderBy($pk)->lockForUpdate()->get([$pk]);
        }
    }
}
