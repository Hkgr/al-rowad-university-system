<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Separate explicit approval of wholly covered source offerings; import itself never publishes. */
final class SharedMarkPublication
{
    public const REVIEW = 'shared-examination-publication.review.v1';

    public function __construct(private ExperimentalMarkReset $access, private SharedMarkImport $imports,
        private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts) {}

    public function preview(User $actor, string $importId): array
    {
        $this->access->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $importId) {
            HistoricalExamSchema::requireReady();
            if (IncompleteOutcomeGuard::installed()) {
                IncompleteOutcomeGuard::assertReady();
            }
            $saved = $this->imports->status($actor, $importId);
            if (isset($saved['supplement_source_contract'])) {
                $this->fail('supplement_requires_separate_cumulative_publication_review');
            }
            if ($this->imports->verify($actor, $importId)['status'] !== 'VERIFIED') {
                $this->fail('source_import_changed');
            }
            $sourceIds = array_column($saved['results'], 'registration_id');
            $offerings = DB::table('student_course_registrations')->whereIn('student_course_registration_id', $sourceIds)
                ->distinct()->orderBy('course_offering_id')->pluck('course_offering_id')->all();
            $eligible = [];
            $blocked = [];
            $all = StudentCourseRegistration::whereIn('course_offering_id', $offerings)->academicAttempts(false)
                ->orderBy('student_course_registration_id')->get()->groupBy('course_offering_id');
            $approvals = DB::table('grade_approvals')->whereIn('course_offering_id', $offerings)->orderBy('grade_approval_id')->get()->groupBy('course_offering_id');
            foreach ($offerings as $offering) {
                $ids = $all->get($offering, collect())->map->getKey()->all();
                $missing = array_values(array_diff($ids, $sourceIds));
                $current = $approvals->get($offering, collect());
                if ($missing !== [] || $ids === [] || $current->count() > 1) {
                    $blocked[] = ['course_offering_id' => (int) $offering, 'uncovered_registration_ids' => $missing,
                        'reason' => $missing !== [] ? 'offering_not_wholly_covered_by_this_reviewed_import' : 'offering_approval_context_ambiguous'];
                } else {
                    $eligible[] = ['course_offering_id' => (int) $offering, 'registration_ids' => $ids, 'current_approval' => $current->isEmpty() ? null : (array) $current->first()];
                }
            }

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(), 'import_operation_id' => $importId,
                'source_import_result_hash' => CompletionData::hash($saved), 'expected_revision' => $this->catalogue->revision(),
                'eligible_offerings' => $eligible, 'blocked_offerings' => $blocked,
                'status' => $eligible === [] ? 'BLOCKED' : 'REVIEW_REQUIRED', 'database_writes' => false,
                'effect' => 'explicit_approved_source_offerings_only_no_mark_or_history_rewrite',
                'announcement_dates' => 'unknown_historical_dates_remain_null_no_backdating_or_new_announcement']);
        }));
    }

    public function approve(User $actor, array $review, string $hash, string $expected, string $id): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ! hash_equals($hash, CompletionData::hash($review))) {
            $this->fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'import_operation_id' => $review['import_operation_id'], 'review_hash' => $hash, 'expected_revision' => $expected];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $review, $hash, $expected, $id, $intent) {
            $this->access->authorize($actor);
            if ($old = $this->receipts->find('shared_marks_approval_result', $id)) {
                if ($old['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($old['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }

                return $old['value']['result'];
            }
            if ($expected !== $this->catalogue->revision()) {
                $this->fail('stale');
            }
            HistoricalExamSchema::requireReady();
            if (IncompleteOutcomeGuard::installed()) {
                IncompleteOutcomeGuard::assertReady();
            }
            $current = $this->preview($actor, $review['import_operation_id']);
            if ($current['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($hash, CompletionData::hash($current))) {
                $this->fail('review_changed');
            }
            $approved = DB::table('approval_statuses')->where('status_code', 'approved')->where('is_active', 1)->value('approval_status_id');
            if (! $approved) {
                $this->fail('approved_status_missing');
            }
            $import = $this->imports->status($actor, $review['import_operation_id']);
            $preserved = $import['preserved'];
            $after = [];
            foreach ($current['eligible_offerings'] as $offering) {
                DB::table('course_offerings')->where('course_offering_id', $offering['course_offering_id'])->lockForUpdate()->first();
                DB::table('grade_approvals')->where('course_offering_id', $offering['course_offering_id'])->orderBy('grade_approval_id')->lockForUpdate()->get();
                DB::table('student_course_registrations')->where('course_offering_id', $offering['course_offering_id'])->orderBy('student_course_registration_id')->lockForUpdate()->get();
                $now = now('UTC')->format('Y-m-d H:i:s');
                $values = ['approval_status_id' => $approved, 'submitted_by_user_id' => $actor->getKey(), 'submitted_at' => $now,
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
                $this->fail('academic_history_changed');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'import_operation_id' => $review['import_operation_id'],
                'status' => $current['blocked_offerings'] === [] ? 'SOURCE_OFFERINGS_APPROVED' : 'PARTIAL_SOURCE_OFFERINGS_APPROVED',
                'approved_offerings' => count($after), 'blocked_offerings' => $current['blocked_offerings'], 'after_approvals' => $after,
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(), 'preserved' => $preserved,
                'marks_changed' => false, 'announcement_dates_changed' => false, 'ordinary_grade_policy_changed' => false]);
            $this->receipts->put($actor, 'shared_marks_approval_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    public function status(User $actor, string $id): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id)) {
            $this->fail('operation_invalid');
        }
        $saved = $this->receipts->find('shared_marks_approval_result', $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->access->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $blockers = [];
            foreach ($saved['after_approvals'] as $approval) {
                $actual = DB::table('grade_approvals')->where('grade_approval_id', $approval['grade_approval_id'])->first();
                if (! $actual || CompletionData::hash((array) $actual) !== CompletionData::hash($approval)) {
                    $blockers[] = 'source_approval_changed:'.$approval['grade_approval_id'];
                }
            }
            $import = $this->imports->status($actor, $saved['import_operation_id']);
            foreach (array_chunk(array_column($import['results'], 'registration_id'), 200) as $ids) {
                HistoricalOutcomeGuard::assertBatch(StudentCourseRegistration::whereIn('student_course_registration_id', $ids)->get());
            }
            if (! app(ExamEvidence::class)->verify($actor, $saved['preserved'])) {
                $blockers[] = 'preserved_evidence_changed';
            }

            return ['operation_id' => $id, 'status' => $blockers === [] ? 'VERIFIED' : 'CHANGED', 'blockers' => $blockers,
                'approved_offerings' => $saved['approved_offerings'], 'blocked_offerings' => $saved['blocked_offerings'], 'database_writes' => false];
        }));
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Explicit shared-source publication stopped; preserve its review and UUID.', 'shared_publication_'.$code);
    }
}
