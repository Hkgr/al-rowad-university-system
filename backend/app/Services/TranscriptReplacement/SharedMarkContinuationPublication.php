<?php

namespace App\Services\TranscriptReplacement;

use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** A new, explicitly chained publication review. Existing v1 reviews and receipts keep their meaning. */
final class SharedMarkContinuationPublication
{
    public const REVIEW = 'shared-examination-publication.continuation-review.v1';

    public function __construct(private ExperimentalMarkReset $access, private AcademicCatalogTransaction $catalogue,
        private CompletionReceipts $receipts, private SharedMarkPublication $publication, private SharedMarkImport $imports,
        private ExperimentalRegistrationCorrection $corrections) {}

    public function preview(User $actor, string $previous, string $correction): array
    {
        $this->access->authorize($actor);

        return ExperimentalRegistrationReview::read($this->catalogue, fn () => TransactionSchemaProof::within(function () use ($actor, $previous, $correction) {
            $published = $this->publication->status($actor, $previous);
            $fixed = $this->corrections->status($actor, $correction);
            if ($fixed['previous_approval_operation_id'] !== $previous || $fixed['import_operation_id'] !== $published['import_operation_id']
                || $this->publication->verify($actor, $previous)['status'] !== 'VERIFIED' || $this->corrections->verify($actor, $correction)['status'] !== 'VERIFIED') {
                ExperimentalRegistrationReview::fail('continuation_anchor_changed');
            }
            $import = $this->imports->status($actor, $published['import_operation_id']);
            $ids = array_column($import['results'], 'registration_id');
            $owned = array_fill_keys(array_column($published['after_approvals'], 'course_offering_id'), true);
            $offerings = DB::table('student_course_registrations')->whereIn('student_course_registration_id', $ids)->distinct()->orderBy('course_offering_id')->pluck('course_offering_id')->all();
            $rosters = StudentCourseRegistration::whereIn('course_offering_id', $offerings)->academicAttempts(false)->orderBy('student_course_registration_id')->get()->groupBy('course_offering_id');
            $approvals = DB::table('grade_approvals')->whereIn('course_offering_id', $offerings)->orderBy('grade_approval_id')->get()->groupBy('course_offering_id');
            $statuses = DB::table('approval_statuses')->pluck('status_code', 'approval_status_id');
            $eligible = [];
            $blocked = [];
            foreach ($offerings as $oid) {
                $roster = $rosters->get($oid, collect())->map->getKey()->all();
                $missing = array_values(array_diff($roster, $ids));
                $rows = $approvals->get($oid, collect());
                if (isset($owned[$oid])) {
                    if ($missing !== [] || $roster === []) {
                        ExperimentalRegistrationReview::fail('previous_publication_roster_changed');
                    }

                    continue;
                }
                $alreadyApproved = $rows->contains(fn ($r) => $statuses->get($r->approval_status_id) === 'approved');
                if ($missing !== [] || $roster === [] || $rows->count() > 1 || $alreadyApproved) {
                    $blocked[] = ['course_offering_id' => (int) $oid, 'uncovered_registration_ids' => $missing,
                        'reason' => $missing ? 'offering_not_wholly_covered_by_this_reviewed_import' : ($alreadyApproved ? 'approval_outside_reviewed_publication_chain' : 'offering_approval_context_ambiguous')];
                } else {
                    $eligible[] = ['course_offering_id' => (int) $oid, 'registration_ids' => $roster, 'current_approval' => $rows->isEmpty() ? null : (array) $rows->sole()];
                }
            }

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(), 'import_operation_id' => $published['import_operation_id'],
                'source_import_result_hash' => CompletionData::hash($import), 'previous_approval_operation_id' => $previous,
                'previous_approval_result_hash' => CompletionData::hash($published), 'registration_correction_operation_id' => $correction,
                'registration_correction_result_hash' => CompletionData::hash($fixed), 'expected_revision' => $this->catalogue->revision(),
                'previously_approved_offerings' => count($owned), 'eligible_offerings' => $eligible, 'blocked_offerings' => $blocked,
                'status' => $eligible ? 'REVIEW_REQUIRED' : 'BLOCKED', 'database_writes' => false,
                'effect' => 'approve_only_newly_covered_source_offerings_preserve_previous_approvals_and_marks']);
        }));
    }

    public function approve(User $actor, array $review, string $hash, string $expected, string $id): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ! hash_equals($hash, CompletionData::hash($review))) {
            ExperimentalRegistrationReview::fail('continuation_review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'import_operation_id' => $review['import_operation_id'], 'review_hash' => $hash,
            'expected_revision' => $expected, 'previous_approval_operation_id' => $review['previous_approval_operation_id'],
            'registration_correction_operation_id' => $review['registration_correction_operation_id']];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $review, $hash, $expected, $id, $intent) {
            $this->access->authorize($actor);
            if ($old = $this->receipts->find('shared_marks_approval_result', $id)) {
                if ($old['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($old['value']['intent']) !== CompletionData::hash($intent)) {
                    ExperimentalRegistrationReview::fail('continuation_operation_changed');
                }

                return $old['value']['result'];
            }
            if ($expected !== $this->catalogue->revision()) {
                ExperimentalRegistrationReview::fail('stale');
            }
            $fresh = $this->preview($actor, $review['previous_approval_operation_id'], $review['registration_correction_operation_id']);
            if ($fresh['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($hash, CompletionData::hash($fresh))) {
                ExperimentalRegistrationReview::fail('continuation_review_changed');
            }
            $parent = $this->publication->status($actor, $review['previous_approval_operation_id']);
            $preserved = $parent['preserved'];
            $after = $parent['after_approvals'];
            $approved = DB::table('approval_statuses')->where('status_code', 'approved')->where('is_active', 1)->get();
            if ($approved->count() !== 1) {
                ExperimentalRegistrationReview::fail('approved_status_missing_or_ambiguous');
            }
            foreach ($fresh['eligible_offerings'] as $offering) {
                DB::table('course_offerings')->where('course_offering_id', $offering['course_offering_id'])->lockForUpdate()->first();
                DB::table('grade_approvals')->where('course_offering_id', $offering['course_offering_id'])->orderBy('grade_approval_id')->lockForUpdate()->get();
                DB::table('student_course_registrations')->where('course_offering_id', $offering['course_offering_id'])->orderBy('student_course_registration_id')->lockForUpdate()->get();
                $now = now('UTC')->format('Y-m-d H:i:s');
                $values = ['approval_status_id' => $approved->sole()->approval_status_id, 'submitted_by_user_id' => $actor->getKey(), 'submitted_at' => $now,
                    'approved_by_user_id' => $actor->getKey(), 'approval_role' => 'reviewed_shared_source', 'approval_date' => $now,
                    'approval_notes' => 'Explicit reviewed source approval '.$id.'; import '.$review['import_operation_id'], 'updated_at' => $now];
                if ($offering['current_approval']) {
                    $pk = $offering['current_approval']['grade_approval_id'];
                    DB::table('grade_approvals')->where('grade_approval_id', $pk)->update($values);
                } else {
                    $pk = DB::table('grade_approvals')->insertGetId($values + ['course_offering_id' => $offering['course_offering_id'], 'created_at' => $now], 'grade_approval_id');
                }
                $row = (array) DB::table('grade_approvals')->where('grade_approval_id', $pk)->first();
                $after[] = $row;
                if (isset($preserved['grade_approvals'][(string) $pk])) {
                    $preserved['grade_approvals'][(string) $pk] = CompletionData::hash($row);
                }
                $this->receipts->put($actor, 'shared_source_approval', (string) Uuid::uuid5($id, 'offering:'.$offering['course_offering_id']), [
                    'publication_operation_id' => $id, 'import_operation_id' => $review['import_operation_id'], 'review_hash' => $hash,
                    'before' => $offering['current_approval'], 'after' => $row]);
            }
            if (! app(ExamEvidence::class)->verify($actor, $preserved)) {
                ExperimentalRegistrationReview::fail('preserved_evidence_changed');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'import_operation_id' => $review['import_operation_id'],
                'previous_approval_operation_id' => $review['previous_approval_operation_id'], 'registration_correction_operation_id' => $review['registration_correction_operation_id'],
                'status' => $fresh['blocked_offerings'] ? 'PARTIAL_SOURCE_OFFERINGS_APPROVED' : 'SOURCE_OFFERINGS_APPROVED',
                'approved_offerings' => count($after), 'newly_approved_offerings' => count($fresh['eligible_offerings']), 'blocked_offerings' => $fresh['blocked_offerings'],
                'after_approvals' => $after, 'preserved' => $preserved, 'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(),
                'marks_changed' => false, 'announcement_dates_changed' => false, 'ordinary_grade_policy_changed' => false]);
            $this->receipts->put($actor, 'shared_marks_approval_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }
}
