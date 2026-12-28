<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\PublishedHistoricalResult as Grants;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Explicitly release adopted historical results. Never mutate the offering or a grade. */
final class RegistrationPublication
{
    private const CONTRACT = 'historical-registration-publication.review.v1';

    private const RECEIPT = 'registration_publication';

    public function __construct(private ExperimentalMarkReset $access, private SharedMarkImport $imports,
        private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts) {}

    /** @param list<int> $offeringIds @param list<int> $deferred Additional individual results deliberately held for review. */
    public function preview(User $actor, string $importId, array $offeringIds, array $deferred = []): array
    {
        $this->access->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(
            fn () => $this->project($actor, $importId, $offeringIds, $deferred)
        ));
    }

    private function project(User $actor, string $importId, array $offeringIds, array $deferred): array
    {
        $this->access->authorize($actor);
        $this->schema();
        if (! Str::isUuid($importId) || ! $offeringIds || ! $this->validIds($offeringIds) || ! $this->validIds($deferred)) {
            $this->fail('invalid_scope');
        }
        sort($offeringIds);
        sort($deferred);
        $saved = $this->imports->status($actor, $importId);
        $byId = array_column($saved['results'], null, 'registration_id');
        if (count($byId) !== count($saved['results']) || count($byId) !== $saved['imported_results'] || $saved['operation_id'] !== $importId) {
            $this->fail('import_scope');
        }
        $importHash = CompletionData::hash($saved);
        unset($saved);

        $roster = StudentCourseRegistration::query()->academicAttempts(false)->whereIn('course_offering_id', $offeringIds)
            ->orderBy('student_course_registration_id')->get();
        $approvals = DB::table('grade_approvals as ga')->join('approval_statuses as ast', 'ast.approval_status_id', '=', 'ga.approval_status_id')
            ->join('course_offerings as co', 'co.course_offering_id', '=', 'ga.course_offering_id')
            ->whereIn('co.course_offering_id', $offeringIds)->orderBy('ga.grade_approval_id')
            ->get(['ga.*', 'ast.status_code', 'ast.is_active', 'co.status as offering_status'])->groupBy('course_offering_id');
        foreach ($offeringIds as $oid) {
            $rows = $approvals->get($oid, collect());
            if ($rows->count() !== 1 || $rows->first()->status_code !== 'returned_for_correction' || ! $rows->first()->is_active
                || $rows->first()->offering_status !== 'closed') {
                $this->fail('offering_not_returned');
            }
        }
        $existing = DB::table(Grants::TABLE)->whereIn('course_offering_id', $offeringIds)->pluck('student_course_registration_id')->all();
        $live = Grants::ids()->whereIn('grant_row.course_offering_id', $offeringIds)->pluck('grant_row.student_course_registration_id')->all();
        if (array_diff($existing, $live) || array_diff($existing, $roster->modelKeys())) {
            $this->fail('previous_publication_changed');
        }

        $candidates = Grants::candidates()->whereIn('pr.course_offering_id', $offeringIds)->get()->groupBy('student_course_registration_id');
        $selected = $held = $already = $seen = [];
        foreach ($roster->chunk(200) as $batch) {
            HistoricalOutcomeGuard::assertBatch($batch);
            foreach ($batch as $registration) {
                $rid = (int) $registration->getKey();
                $oid = (int) $registration->course_offering_id;
                $identity = ['student_course_registration_id' => $rid, 'student_id' => (int) $registration->student_id, 'course_offering_id' => $oid];
                if (! isset($byId[$rid])) {
                    if (in_array($rid, $existing, true) || $registration->getRelation('historicalOutcome') !== null) {
                        $this->fail('import_not_cumulative');
                    }
                    $held[] = $identity + ['reason' => 'outside_reviewed_import'];

                    continue;
                }

                $seen[$oid] = true;
                $matches = $candidates->get($rid, collect());
                $event = $registration->getRelation('historicalOutcome');
                $source = $event ? json_decode($event->after_values, true, flags: JSON_THROW_ON_ERROR)['shared_source_outcome'] ?? null : null;
                if ($matches->count() !== 1 || ! $event || (int) $event->historical_outcome_id !== (int) $matches->first()->historical_outcome_id
                    || ! $source || CompletionData::hash($source['source_reference']) !== CompletionData::hash($byId[$rid]['source_reference'])
                    || (int) $matches->first()->student_course_result_id !== $byId[$rid]['result_id']
                    || $matches->first()->work_item_id !== $byId[$rid]['work_item_id']) {
                    $this->fail('source_identity_changed');
                }
                $pin = (array) $matches->first();
                if (in_array($rid, $existing, true)) {
                    $already[] = $rid;
                } elseif (in_array($rid, $deferred, true)) {
                    $held[] = $pin + ['reason' => 'explicit_review_hold'];
                } else {
                    $selected[] = $pin;
                }
            }
        }
        $manual = array_filter($held, fn ($row) => $row['reason'] === 'explicit_review_hold');
        if (array_diff($offeringIds, array_keys($seen)) || count($manual) !== count($deferred)) {
            $this->fail('scope_not_matched');
        }

        return CompletionData::canonical(['contract' => self::CONTRACT, 'actor_id' => (int) $actor->getKey(),
            'import_operation_id' => $importId, 'source_import_result_hash' => $importHash, 'expected_revision' => $this->catalogue->revision(),
            'offering_ids' => $offeringIds, 'deferred_registration_ids' => $deferred,
            'selected' => $selected, 'held' => $held, 'previously_published_ids' => $already,
            'roster_size' => $roster->count(), 'status' => $selected ? 'REVIEW_REQUIRED' : 'NO_NEW_RESULTS',
            'database_writes' => false, 'offering_approval_changes' => 0, 'announcement_dates_changed' => false]);
    }

    public function approve(User $actor, array $review, string $hash, string $expected, string $id): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::CONTRACT
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ($review['status'] ?? null) !== 'REVIEW_REQUIRED' || ! hash_equals(CompletionData::hash($review), $hash)) {
            $this->fail('review_invalid');
        }

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $review, $hash, $expected, $id) {
            $this->access->authorize($actor);
            if ($receipt = $this->receipts->find(self::RECEIPT, $id)) {
                if ($receipt['actor_id'] !== (int) $actor->getKey() || $receipt['value']['review_hash'] !== $hash) {
                    $this->fail('intent_changed');
                }

                return $receipt['value'];
            }
            if ($this->catalogue->revision() !== $expected) {
                $this->fail('stale');
            }
            $oids = $review['offering_ids'];
            foreach (['course_offerings' => 'course_offering_id', 'grade_approvals' => 'grade_approval_id', 'student_course_registrations' => 'student_course_registration_id'] as $table => $key) {
                DB::table($table)->whereIn('course_offering_id', $oids)->orderBy($key)->lockForUpdate()->get([$key]);
            }
            $current = $this->project($actor, $review['import_operation_id'], $oids, $review['deferred_registration_ids']);
            if (! hash_equals($hash, CompletionData::hash($current))) {
                $this->fail('review_changed');
            }

            $stamp = ['operation_id' => $id, 'import_operation_id' => $current['import_operation_id'], 'review_hash' => $hash,
                'actor_user_id' => (int) $actor->getKey(), 'published_at_utc' => now('UTC')->format('Y-m-d H:i:s')];
            foreach (array_chunk($current['selected'], 100) as $batch) {
                DB::table(Grants::TABLE)->insert(array_map(fn ($pin) => $pin + $stamp, $batch));
            }
            $after = $this->catalogue->revision();
            if ((int) $after !== (int) $expected + count($current['selected'])) {
                $this->fail('revision_not_advanced');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'review_hash' => $hash, 'review' => $current,
                'published_at_utc' => $stamp['published_at_utc'], 'revision_before' => $expected, 'revision_after' => $after,
                'status' => 'HISTORICAL_RESULTS_PUBLISHED', 'published_results' => count($current['selected']), 'held_registrations' => count($current['held']),
                'marks_changed' => false, 'offering_approval_changes' => 0, 'student_status_changes' => 0, 'announcement_dates_changed' => false]);
            $this->assertPublished($result);
            $this->receipts->put($actor, self::RECEIPT, $id, $result);

            return $result;
        }));
    }

    public function status(User $actor, string $id): array
    {
        $this->access->authorize($actor);
        $receipt = Str::isUuid($id) ? $this->receipts->find(self::RECEIPT, $id) : null;
        if (! $receipt || $receipt['actor_id'] !== (int) $actor->getKey() || ($receipt['value']['operation_id'] ?? null) !== $id
            || CompletionData::hash($receipt['value']['review']) !== $receipt['value']['review_hash']) {
            $this->fail('receipt_invalid');
        }

        return $receipt['value'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->access->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $this->schema();
            $review = $saved['review'];
            if (CompletionData::hash($this->imports->status($actor, $review['import_operation_id'])) !== $review['source_import_result_hash']) {
                $this->fail('import_changed');
            }
            $this->assertPublished($saved);
            foreach (array_chunk(array_column($review['selected'], 'student_course_registration_id'), 200) as $batch) {
                HistoricalOutcomeGuard::assertBatch(StudentCourseRegistration::whereKey($batch)->get());
            }

            return ['operation_id' => $id, 'status' => 'VERIFIED', 'published_results' => $saved['published_results'],
                'held_at_review' => $saved['held_registrations'], 'database_writes' => false];
        }));
    }

    private function assertPublished(array $saved): void
    {
        $review = $saved['review'];
        $query = DB::table(Grants::TABLE)->where('operation_id', $saved['operation_id']);
        $actual = $query->orderBy('student_course_registration_id')->get()->map(fn ($row) => (array) $row)->all();
        $expected = array_map(fn ($pin) => $pin + ['actor_user_id' => $review['actor_id'], 'published_at_utc' => $saved['published_at_utc'],
            'operation_id' => $saved['operation_id'], 'import_operation_id' => $review['import_operation_id'], 'review_hash' => $saved['review_hash']], $review['selected']);
        if (CompletionData::hash($actual) !== CompletionData::hash($expected) ||
            Grants::ids()->where('grant_row.operation_id', $saved['operation_id'])->count() !== count($expected)) {
            $this->fail('postcondition_failed');
        }
    }

    private function schema(): void
    {
        if (! Grants::installed()) {
            $this->fail('schema_missing');
        }
        if (DB::getDriverName() === 'mysql') {
            $triggers = DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->where('EVENT_OBJECT_TABLE', Grants::TABLE)->where('ACTION_TIMING', 'BEFORE')->pluck('ACTION_STATEMENT', 'EVENT_MANIPULATION');
            if (DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', Grants::TABLE)->value('ENGINE') !== 'InnoDB'
                || trim($triggers->get('INSERT', '')) !== 'CALL sc_catalog_touch()'
                || trim($triggers->get('UPDATE', '')) !== "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='historical_publication_immutable'"
                || $triggers->get('DELETE') !== $triggers->get('UPDATE')) {
                $this->fail('schema_unprotected');
            }
        }
        HistoricalExamSchema::requireReady();
        if (IncompleteOutcomeGuard::installed()) {
            IncompleteOutcomeGuard::assertReady();
        }
    }

    private function validIds(array $ids): bool
    {
        return array_is_list($ids) && count(array_unique($ids)) === count($ids)
            && ! array_filter($ids, fn ($id) => ! is_int($id) || $id < 1);
    }

    private function fail(string $reason): never
    {
        throw new AcademicCatalogException("Historical registration approval stopped ($reason). Preserve the review and UUID.", 'registration_publication_'.$reason);
    }
}
