<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\ConditionalPass;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\PublishedHistoricalResult as Grants;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Independent academic decisions. The original source result and its grants are immutable. */
final class ConditionalPassReview
{
    private const CONTRACT = 'historical-conditional-pass.review.v1';

    private const RECEIPT = 'conditional_pass';

    public function __construct(private ExperimentalMarkReset $access, private SharedMarkImport $imports,
        private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts,
        private ConditionalPassSource $source) {}

    /** @param list<array> $scope Reviewed registration and primary/secondary row identities, never a mark filter. */
    public function preview(User $actor, string $importId, string $workbook, string $digest, array $scope): array
    {
        $this->access->authorize($actor);
        $evidence = $this->source->load($workbook, $digest, $scope);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(
            fn () => $this->project($actor, $importId, $digest, $scope, $evidence)
        ));
    }

    private function project(User $actor, string $importId, string $digest, array $scope, array $evidence): array
    {
        $this->access->authorize($actor);
        $this->schema(false);
        $saved = $this->imports->status($actor, $importId);
        $byId = array_column($saved['results'], null, 'registration_id');
        if (count($byId) !== count($saved['results']) || count($byId) !== $saved['imported_results'] || $saved['operation_id'] !== $importId) {
            $this->fail('import_scope');
        }
        $importHash = CompletionData::hash($saved);
        unset($saved);

        $links = array_column($scope, null, 'registration_id');
        $ids = array_keys($evidence);
        if (ConditionalPass::installed() && DB::table(ConditionalPass::TABLE)->whereIn('student_course_registration_id', $ids)->exists()) {
            $this->fail('already_decided');
        }
        $registrations = StudentCourseRegistration::query()->academicAttempts(false)->whereKey($ids)
            ->orderBy('student_course_registration_id')->get();
        HistoricalOutcomeGuard::assertBatch($registrations);
        $pins = Grants::versions()->whereIn('pr.student_course_registration_id', $ids)
            ->where('ps.status_code', 'failed')->get()->groupBy('student_course_registration_id');
        $contexts = DB::table('student_course_registrations as r')
            ->join('students as s', 's.student_id', '=', 'r.student_id')
            ->join('course_offerings as o', 'o.course_offering_id', '=', 'r.course_offering_id')
            ->join('courses as c', 'c.course_id', '=', 'o.course_id')
            ->join('academic_years as y', 'y.academic_year_id', '=', 'o.academic_year_id')
            ->join('semesters as t', 't.semester_id', '=', 'o.semester_id')
            ->join('grade_approvals as g', 'g.course_offering_id', '=', 'o.course_offering_id')
            ->join('approval_statuses as a', 'a.approval_status_id', '=', 'g.approval_status_id')
            ->whereIn('r.student_course_registration_id', $ids)->whereNull('s.deleted_at')
            ->whereColumn('o.academic_program_id', 's.academic_program_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_course_registrations as other')
                ->join('course_offerings as alt', 'alt.course_offering_id', '=', 'other.course_offering_id')
                ->join('registration_statuses as state', 'state.registration_status_id', '=', 'other.registration_status_id')
                ->whereIn('state.status_code', ['registered', 'completed'])
                ->whereColumn('other.student_id', 'r.student_id')
                ->whereColumn('alt.course_id', 'o.course_id')
                ->whereColumn('alt.academic_year_id', 'o.academic_year_id')
                ->whereColumn('alt.semester_id', 'o.semester_id')
                ->whereColumn('other.student_course_registration_id', '<>', 'r.student_course_registration_id'))
            ->get(['r.student_course_registration_id', 's.student_number', 'o.academic_program_id', 'c.course_code',
                'c.course_name', 'c.credit_hours', 'y.year_name', 't.semester_order', 'a.status_code'])->keyBy('student_course_registration_id');
        $grants = Grants::ids()->whereIn('grant_row.student_course_registration_id', $ids)->pluck('grant_row.student_course_registration_id')->flip();
        if (DB::table(Grants::TABLE)->whereIn('student_course_registration_id', $ids)->count() !== $grants->count()
            || $registrations->count() !== count($scope)
            || DB::table('result_statuses')->where('status_code', 'passed')->where('is_active', 1)->count() !== 1) {
            $this->fail('context_changed');
        }

        $selected = $visibility = [];
        foreach ($registrations as $registration) {
            $rid = (int) $registration->getKey();
            $link = $links[$rid];
            $row = $evidence[$rid];
            $ctx = $contexts->get($rid);
            $event = $registration->getRelation('historicalOutcome');
            if (! $ctx || ! $event || ! isset($byId[$rid]) || $pins->get($rid, collect())->count() !== 1) {
                $this->fail('not_unique_imported_failure');
            }
            $pin = (array) $pins->get($rid)->first();
            $source = json_decode($event->after_values, true, flags: JSON_THROW_ON_ERROR)['shared_source_outcome'] ?? [];
            if (($source['canonical_outcome'] ?? null) !== 'failed'
                || CompletionData::text($source['source_values']['outcome'] ?? null) !== 'راسب'
                || ($source['source_reference']['sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET
                || $source['source_reference']['row'] !== $link['primary_row'] || $source['source_row_hash'] !== $link['primary_hash']
                || $source['total_cents'] !== $row['mark'] || ExamProjection::cents($pin['final_mark']) !== $row['mark']
                || (int) $event->historical_outcome_id !== (int) $pin['historical_outcome_id']
                || CompletionData::hash($source['source_reference']) !== CompletionData::hash($byId[$rid]['source_reference'])
                || (int) $pin['student_course_result_id'] !== $byId[$rid]['result_id'] || $pin['work_item_id'] !== $byId[$rid]['work_item_id']) {
                $this->fail('source_identity_changed');
            }
            if ((int) $pin['student_id'] !== $link['student_id'] || (int) $pin['course_id'] !== $link['course_id']
                || (int) $pin['course_offering_id'] !== $link['offering_id'] || (int) $ctx->academic_program_id !== $link['program_id']
                || SharedMarkAuthority::number($ctx->student_number) !== $row['number'] || $ctx->course_code !== $row['code']
                || CompletionData::text($ctx->course_name) !== $link['course_title']
                || CompletionData::year($ctx->year_name) !== $row['year'] || (int) $ctx->semester_order !== $row['semester']
                || (int) $pin['credit_hours'] !== $row['credits'] || (int) $ctx->credit_hours !== $row['credits']) {
                $this->fail('attempt_changed');
            }
            $visibility[$rid] = $ctx->status_code === 'approved' ? 'offering' : ($grants->has($rid) ? 'individual' : 'held');
            $selected[] = $pin + ['transcript_hash' => $digest, 'transcript_row' => $row['row'],
                'transcript_row_hash' => $row['row_hash'], 'source_outcome_hash' => CompletionData::hash($source)];
        }

        return CompletionData::canonical(['contract' => self::CONTRACT, 'actor_id' => (int) $actor->getKey(),
            'import_operation_id' => $importId, 'source_import_result_hash' => $importHash, 'expected_revision' => $this->catalogue->revision(),
            'scope' => $scope, 'workbook_sha256' => $digest, 'evidence' => $evidence, 'visibility' => $visibility,
            'selected' => $selected, 'status' => 'REVIEW_REQUIRED', 'database_writes' => false,
            'resolution' => 'passed_with_transcript_points_and_credits', 'marks_changed' => false, 'publications_created' => 0]);
    }

    public function approve(User $actor, array $review, string $hash, string $expected, string $id, string $workbook): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::CONTRACT
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ($review['status'] ?? null) !== 'REVIEW_REQUIRED' || ! hash_equals(CompletionData::hash($review), $hash)) {
            $this->fail('review_invalid');
        }

        $evidence = $this->source->load($workbook, $review['workbook_sha256'], $review['scope']);

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $review, $hash, $expected, $id, $evidence) {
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
            $this->schema();
            $oids = array_unique(array_column($review['scope'], 'offering_id'));
            foreach (['course_offerings' => 'course_offering_id', 'grade_approvals' => 'grade_approval_id', 'student_course_registrations' => 'student_course_registration_id'] as $table => $key) {
                DB::table($table)->whereIn('course_offering_id', $oids)->orderBy($key)->lockForUpdate()->get([$key]);
            }
            DB::table('students')->whereIn('student_id', array_column($review['scope'], 'student_id'))->orderBy('student_id')->lockForUpdate()->get(['student_id']);
            DB::table('student_course_results')->whereIn('student_course_registration_id', array_column($review['scope'], 'registration_id'))
                ->orderBy('student_course_result_id')->lockForUpdate()->get(['student_course_result_id']);
            $current = $this->project($actor, $review['import_operation_id'], $review['workbook_sha256'], $review['scope'], $evidence);
            if (! hash_equals($hash, CompletionData::hash($current))) {
                $this->fail('review_changed');
            }

            $stamp = ['operation_id' => $id, 'import_operation_id' => $current['import_operation_id'], 'review_hash' => $hash,
                'actor_user_id' => (int) $actor->getKey(), 'decided_at_utc' => now('UTC')->format('Y-m-d H:i:s')];
            foreach (array_chunk($current['selected'], 100) as $batch) {
                DB::table(ConditionalPass::TABLE)->insert(array_map(fn ($pin) => $pin + $stamp, $batch));
            }
            $after = $this->catalogue->revision();
            if ((int) $after !== (int) $expected + count($current['selected'])) {
                $this->fail('revision_not_advanced');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'review_hash' => $hash, 'review' => $current,
                'decided_at_utc' => $stamp['decided_at_utc'], 'revision_before' => $expected, 'revision_after' => $after,
                'status' => 'CONDITIONAL_PASSES_CONFIRMED', 'corrected_results' => count($current['selected']), 'publications_created' => 0,
                'marks_changed' => false, 'offering_approval_changes' => 0, 'student_status_changes' => 0, 'announcement_dates_changed' => false]);
            $this->assertDecisions($result);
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
            $this->assertDecisions($saved);
            foreach (array_chunk(array_column($review['selected'], 'student_course_registration_id'), 200) as $batch) {
                $registrations = StudentCourseRegistration::whereKey($batch)->get();
                HistoricalOutcomeGuard::assertBatch($registrations);
                $pins = array_column($review['selected'], null, 'student_course_registration_id');
                foreach ($registrations as $r) {
                    $stored = json_decode($r->getRelation('historicalOutcome')->after_values, true, flags: JSON_THROW_ON_ERROR);
                    if (CompletionData::hash($stored['shared_source_outcome'] ?? []) !== $pins[$r->getKey()]['source_outcome_hash']) {
                        $this->fail('source_identity_changed');
                    }
                }
            }

            return ['operation_id' => $id, 'status' => 'VERIFIED', 'corrected_results' => $saved['corrected_results'],
                'publications_created' => 0, 'database_writes' => false];
        }));
    }

    private function assertDecisions(array $saved): void
    {
        $review = $saved['review'];
        $query = DB::table(ConditionalPass::TABLE)->where('operation_id', $saved['operation_id']);
        $actual = $query->orderBy('student_course_registration_id')->get()->map(fn ($row) => (array) $row)->all();
        $expected = array_map(fn ($pin) => $pin + ['actor_user_id' => $review['actor_id'], 'decided_at_utc' => $saved['decided_at_utc'],
            'operation_id' => $saved['operation_id'], 'import_operation_id' => $review['import_operation_id'], 'review_hash' => $saved['review_hash']], $review['selected']);
        if (CompletionData::hash($actual) !== CompletionData::hash($expected) ||
            ConditionalPass::matches()->where('grant_row.operation_id', $saved['operation_id'])->count() !== count($expected)) {
            $this->fail('postcondition_failed');
        }
    }

    private function schema(bool $required = true): void
    {
        if (! Grants::installed() || ($required && ! ConditionalPass::installed())) {
            $this->fail('schema_missing');
        }
        if (ConditionalPass::installed() && DB::getDriverName() === 'mysql') {
            $triggers = DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->where('EVENT_OBJECT_TABLE', ConditionalPass::TABLE)->where('ACTION_TIMING', 'BEFORE')->pluck('ACTION_STATEMENT', 'EVENT_MANIPULATION');
            if (DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', ConditionalPass::TABLE)->value('ENGINE') !== 'InnoDB'
                || DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
                    ->where('TABLE_NAME', ConditionalPass::TABLE)->where('INDEX_NAME', 'PRIMARY')->pluck('COLUMN_NAME')->all() !== ['student_course_registration_id']
                || trim($triggers->get('INSERT', '')) !== 'CALL sc_catalog_touch()'
                || trim($triggers->get('UPDATE', '')) !== "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='conditional_pass_immutable'"
                || $triggers->get('DELETE') !== $triggers->get('UPDATE')) {
                $this->fail('schema_unprotected');
            }
        }
        HistoricalExamSchema::requireReady();
        if (IncompleteOutcomeGuard::installed()) {
            IncompleteOutcomeGuard::assertReady();
        }
    }

    private function fail(string $reason): never
    {
        throw new AcademicCatalogException("Conditional pass decision stopped ($reason). Preserve the review and UUID.", 'conditional_pass_'.$reason);
    }
}
