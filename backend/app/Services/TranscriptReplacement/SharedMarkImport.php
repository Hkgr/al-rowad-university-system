<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Exceptions\AcademicPlanException;
use App\Exceptions\CourseOfferingContextException;
use App\Exceptions\GradeException;
use App\Exceptions\RegistrationException;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlanContext;
use App\Services\CourseOfferingContextService;
use App\Services\GradeService;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\RegistrationService;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\ReviewedSupplementaryTotal;
use App\Support\ReviewedTranscriptHistory;
use App\Support\SharedExaminationOutcome;
use App\Support\SupplementaryExamTargetGuard;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Stage two is a separate, explicitly reviewed import. No offering approval or announcement is created. */
final class SharedMarkImport
{
    use ImportsReviewedRegistrationPairs;
    use ImportsTranscriptRecovery;
    use ImportsReviewedResolutions;
    use ImportsReconciledAttempts;

    public const REVIEW = 'shared-examination-results.review.v2';

    public const APPROVED_REVIEW = 'shared-examination-results.review.v3';

    public const PREFLIGHT = 'shared-examination-results.preflight.v1';

    public const APPEND_REVIEW = 'shared-examination-results.append-review.v1';

    public function __construct(private ExperimentalMarkReset $reset, private SharedMarkProjection $projection,
        private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts,
        private CourseOfferingContextService $contexts, private RegistrationService $registrations) {}

    public function preview(User $actor, array $bundle, string $resetId, ?array $authority = null): array
    {
        return $this->review($actor, $bundle, $resetId, $authority, false);
    }

    public function preflight(User $actor, array $bundle, array $authority): array
    {
        return $this->review($actor, $bundle, null, $authority, true);
    }

    public function appendPreview(User $actor, array $bundle, string $previousImport, array $authority): array
    {
        return $this->review($actor, $bundle, null, $authority, false, $previousImport);
    }

    private function review(User $actor, array $bundle, ?string $resetId, ?array $authority, bool $beforeReset, ?string $previousImport = null): array
    {
        $this->reset->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $bundle, $resetId, $authority, $beforeReset, $previousImport) {
            $this->reset->authorize($actor);
            $resetReview = null;
            $previous = null;
            if ($previousImport !== null) {
                $previous = $this->status($actor, $previousImport);
                $receipt = $this->receipts->find('shared_marks_result', $previousImport);
                if ($receipt['value']['intent']['bundle_hash'] !== CompletionData::hash($bundle)
                    || $this->verify($actor, $previousImport)['status'] !== 'VERIFIED') {
                    $this->fail('previous_import_changed');
                }
            } elseif ($beforeReset) {
                $resetReview = $this->reset->preview($actor, CompletionData::hash($bundle));
                if ($resetReview['blockers'] !== []) {
                    $this->fail('reset_preflight_blocked');
                }
            } else {
                if ($this->reset->status($actor, $resetId)['bundle_hash'] !== CompletionData::hash($bundle)) {
                    $this->fail('reset_source_does_not_match');
                }
                if ($this->reset->verify($actor, $resetId)['status'] !== 'VERIFIED') {
                    $this->fail('reset_no_longer_matches');
                }
            }
            HistoricalExamSchema::requireReady();
            if (IncompleteOutcomeGuard::installed()) {
                IncompleteOutcomeGuard::assertReady();
            }
            AcademicPlanContext::assertReady();
            $state = app(ExamDatabase::class)->read($actor);
            $holdStates = [];
            if ($authority !== null && $authority['held_students'] !== []) {
                $studentStatuses = DB::table('student_statuses')->pluck('status_code', 'student_status_id')->all();
                $studentsByNumber = array_column($state['students'], null, 'student_number');
                foreach ($authority['held_students'] as $number => $hold) {
                    $student = $studentsByNumber[$number] ?? null;
                    // Import exclusion is immediate; an administrative status change is a
                    // separate reviewed operation and must never bypass ongoing-work guards.
                    $current = $studentStatuses[$student['student_status_id'] ?? ''] ?? null;
                    $holdStates[] = ['student_number' => $number, 'current_status_code' => $current,
                        'requested_status_code' => 'frozen', 'source_observations_excluded' => true,
                        'status_action' => $current === 'frozen' ? 'ALREADY_FROZEN' : 'PENDING_SEPARATE_REVIEW'];
                }
            }
            $proposal = $this->projection->build($bundle, $state, $authority);
            if ($previous !== null) {
                $proposal = $this->excludePreviouslyImported($proposal, $previous);
            }
            $targets = array_values(array_map(fn ($i) => $i['context'], array_filter($proposal['intents'], fn ($i) => $i['selection'] === 'SELECTED_WHOLE_SOURCE_ROW')));
            $batch = $this->contexts->manualRecordingBatchForRoot($actor, $targets);
            $checkedOfferings = [];
            foreach ($proposal['intents'] as &$intent) {
                if ($intent['selection'] !== 'SELECTED_WHOLE_SOURCE_ROW') {
                    continue;
                }
                $c = $intent['context'];
                try {
                    $key = implode(':', [$c['student_id'], $c['course_id'], $c['academic_year_id'], $c['semester_id']]);
                    if (isset($batch['errors'][$key])) {
                        throw new GradeException('Historical recording context is unavailable.', status: 409, errorCode: $batch['errors'][$key]);
                    }
                    $proof = $this->context($c, $state, $batch['contexts'][$key] ?? null, $checkedOfferings, $beforeReset);
                    $intent['recording_context'] = $proof;
                } catch (\Throwable $e) {
                    if (! $e instanceof RegistrationException && ! $e instanceof GradeException
                        && ! $e instanceof CourseOfferingContextException && ! $e instanceof AcademicPlanException
                        && ! $e instanceof AcademicCatalogException && ! $e instanceof HttpException) {
                        throw $e; // Programming/schema defects must not be hidden as an individual source hold.
                    }
                    $code = $e->errorCode ?? 'recording_context_not_authorized';
                    $intent['blockers'][] = $code;
                    $intent['selection'] = 'HELD';
                    $proposal['blocker_counts'][$code] = ($proposal['blocker_counts'][$code] ?? 0) + 1;
                }
            }
            unset($intent);
            $selected = array_filter($proposal['intents'], fn ($i) => $i['selection'] === 'SELECTED_WHOLE_SOURCE_ROW');
            $proposal['counts']['selected_contexts'] = count($selected);
            $proposal['counts']['new_historical_registrations_selected'] = count(array_filter($selected, fn ($i) => $i['context']['registration_id'] === null));
            $proposal['counts']['held_observations'] = count(array_filter($proposal['intents'], fn ($i) => $i['selection'] === 'HELD'));
            $proposal['writer_implemented'] = true;
            $proposal['official_publication'] = false;
            $proposal['status'] = 'LIVE_REVIEW_REQUIRED';

            $extra = $authority === null ? [] : ['approved_authority' => $authority, 'approved_authority_hash' => CompletionData::hash($authority),
                'student_hold_status' => $holdStates];
            if ($previous !== null) {
                $extra += ['previous_import_operation_id' => $previousImport, 'previous_import_result_hash' => CompletionData::hash($previous),
                    'inherited_imported_results' => count($previous['results'])];
            }
            if ($beforeReset) {
                $extra += ['reset_review_hash' => CompletionData::hash($resetReview), 'reset_counts' => $resetReview['counts'],
                    'write_authorization' => false, 'revalidate_after_reset' => true];
            }

            return CompletionData::canonical($extra + ['contract' => $previous !== null ? self::APPEND_REVIEW : ($beforeReset ? self::PREFLIGHT : ($authority === null ? self::REVIEW : self::APPROVED_REVIEW)), 'actor_id' => (int) $actor->getKey(),
                'source_outcome_authority' => SharedExaminationOutcome::AUTHORITY, 'bundle_hash' => CompletionData::hash($bundle),
                'reset_operation_id' => $resetId, 'expected_revision' => $this->catalogue->revision(),
                'recording_date_basis' => 'actual_execution_date_not_invented_historical_date', 'proposal' => $proposal,
                'status' => count($selected) > 0 ? 'REVIEW_REQUIRED' : 'BLOCKED', 'database_writes' => false,
                'effect' => 'reviewed_source_results_pending_existing_offering_approval_no_component_invention',
                'reason' => 'Replace user-declared experimental marks with reviewed database-2 source outcomes and source-plan credits.']);
        }));
    }

    private function context(array $c, array $state, ?array $identity, array &$checkedOfferings, bool $beforeReset = false): array
    {
        if ($c['registration_id'] !== null) {
            $r = StudentCourseRegistration::with('courseOffering')->findOrFail($c['registration_id']);
            IncompleteOutcomeGuard::assertOrdinaryWrite((int) $r->getKey());
            SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable((int) $r->getKey());
            $offering = $r->courseOffering;
            $proof = ['registration_id' => (int) $r->getKey()];
        } else {
            if ($identity === null) {
                $this->fail('recording_identity_proof_missing');
            }
            $choices = array_values(array_filter($state['course_offerings'], fn ($o) => (int) $o['course_id'] === $c['course_id']
                && (int) $o['academic_program_id'] === $c['academic_program_id'] && (int) $o['academic_year_id'] === $c['academic_year_id']
                && (int) $o['semester_id'] === $c['semester_id']));
            if (count($choices) > 1) {
                $this->fail('offering_ambiguous');
            }
            $offering = $choices ? CourseOffering::findOrFail($choices[0]['course_offering_id']) : null;
            $proof = $identity['evidence'];
        }
        if ($offering && ! isset($checkedOfferings[$offering->getKey()])) {
            if (! in_array($offering->status, ['open', 'closed'], true) || (! $beforeReset && app(GradeService::class)->isOfficiallyApprovedOffering($offering))) {
                $this->fail('offering_approved_or_ineligible');
            }
            // Same canonical availability decision, once per offering in this fenced read.
            // The mutable variant repeatedly locks/loads the entire roster for every source row.
            SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsReadable([(int) $offering->getKey()]);
            $checkedOfferings[$offering->getKey()] = true;
        }

        return ['course_offering_id' => $offering ? (int) $offering->getKey() : null,
            'create_offering' => $offering === null, 'evidence' => $proof,
            'new_registration_date_basis' => 'actual_recording_date_not_an_invented_historical_exam_or_enrollment_date'];
    }

    public function apply(User $actor, array $bundle, array $review, string $hash, string $expected, string $id, array $artifacts): array
    {
        $this->reset->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ! in_array($review['contract'] ?? null, [self::REVIEW, self::APPROVED_REVIEW, self::APPEND_REVIEW], true)
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ($review['bundle_hash'] ?? null) !== CompletionData::hash($bundle) || ! hash_equals($hash, CompletionData::hash($review))) {
            $this->fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'bundle_hash' => $review['bundle_hash'], 'review_hash' => $hash,
            'expected_revision' => $expected, 'reset_operation_id' => $review['reset_operation_id'], 'artifacts' => array_column($artifacts, 'sha256', 'name')];
        $authority = $review['contract'] !== self::REVIEW ? ($review['approved_authority'] ?? null) : null;
        $parent = $review['contract'] === self::APPEND_REVIEW ? ($review['previous_import_operation_id'] ?? null) : null;
        if ($review['contract'] !== self::REVIEW) {
            if (! is_array($authority) || ($review['approved_authority_hash'] ?? null) !== CompletionData::hash($authority)) {
                $this->fail('approved_authority_invalid');
            }
            $intent['approved_authority_hash'] = CompletionData::hash($authority);
        }
        if ($parent !== null) {
            $intent['previous_import_operation_id'] = $parent;
            $intent['previous_import_result_hash'] = $review['previous_import_result_hash'];
        } elseif ($review['contract'] === self::APPEND_REVIEW) {
            $this->fail('previous_import_invalid');
        }

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $bundle, $review, $hash, $expected, $id, $intent, $artifacts, $authority, $parent) {
            $this->reset->authorize($actor);
            if ($saved = $this->receipts->find('shared_marks_result', $id)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->receipts->find('shared_marks_start', $id)) {
                $this->fail('partial_receipt_requires_inspection');
            }
            if ($expected !== $this->catalogue->revision()) {
                $this->fail('stale');
            }
            $this->assertArtifacts($artifacts);
            HistoricalExamSchema::requireReady();
            if (IncompleteOutcomeGuard::installed()) {
                IncompleteOutcomeGuard::assertReady();
            }
            DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
            foreach (['academic_programs' => 'academic_program_id', 'students' => 'student_id', 'courses' => 'course_id',
                'course_offerings' => 'course_offering_id', 'grade_approvals' => 'grade_approval_id',
                'grade_part_approvals' => 'grade_part_approval_id', 'student_course_registrations' => 'student_course_registration_id',
                'grade_components' => 'grade_component_id', 'student_grade_components' => 'student_grade_component_id'] as $table => $pk) {
                DB::table($table)->select($pk)->orderBy($pk)->lockForUpdate()->get();
            }
            // A single full revalidation before writes, never once for each imported action.
            $fresh = $parent === null ? $this->preview($actor, $bundle, $review['reset_operation_id'], $authority)
                : $this->appendPreview($actor, $bundle, $parent, $authority);
            if ($fresh['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($hash, CompletionData::hash($fresh))) {
                $this->fail('review_changed');
            }
            $preserved = app(ExamEvidence::class)->capture($actor, ['actions' => []]);
            $this->receipts->put($actor, 'shared_marks_start', $id, $intent);
            $results = [];
            $now = now('UTC')->format('Y-m-d H:i:s');
            foreach ($fresh['proposal']['intents'] as $a) {
                if ($a['selection'] !== 'SELECTED_WHOLE_SOURCE_ROW') {
                    continue;
                }
                $result = $this->record($actor, $review['bundle_hash'], $bundle['source']['sha256'], $a, $id, $hash, $now);
                $results[] = $result;
                if (isset($preserved['student_course_registrations'][(string) $result['registration_id']])) {
                    // This import updates only the cached result status; pinning/date/status/ownership stay unchanged.
                    $preserved['student_course_registrations'][(string) $result['registration_id']] = CompletionData::hash(
                        (array) DB::table('student_course_registrations')->where('student_course_registration_id', $result['registration_id'])->first());
                }
            }
            if (! app(ExamEvidence::class)->verify($actor, $preserved)) {
                $this->fail('preserved_academic_evidence_changed');
            }
            $this->assertArtifacts($artifacts);
            $newCount = count($results);
            $newRegistrationCount = count(array_filter($results, fn ($r) => $r['created_registration']));
            if ($parent !== null) {
                $results = [...$this->status($actor, $parent)['results'], ...$results];
            }
            $extra = $parent === null ? [] : ['previous_import_operation_id' => $parent, 'newly_imported_results' => $newCount,
                'inherited_imported_results' => count($results) - $newCount];
            $result = CompletionData::canonical($extra + ['operation_id' => $id,
                'status' => $fresh['proposal']['counts']['held_observations'] > 0 ? 'PARTIAL_IMPORTED_PENDING_APPROVAL' : 'IMPORTED_PENDING_APPROVAL',
                'counts' => $fresh['proposal']['counts'], 'imported_results' => count($results), 'results' => $results,
                'held_observations' => $fresh['proposal']['counts']['held_observations'], 'blocker_counts' => $fresh['proposal']['blocker_counts'],
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(),
                'official_approvals_created' => 0, 'result_announcements_created' => 0, 'student_component_marks_created' => 0,
                'new_historical_registrations' => $newRegistrationCount,
                'new_registrations' => 'completed_historical_recording_not_current_enrollment', 'preserved' => $preserved]);
            $this->receipts->put($actor, 'shared_marks_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    private function semanticBinding(array $intent): string
    {
        return CompletionData::hash(['context' => array_intersect_key($intent['context'], array_flip(['student_id', 'academic_program_id', 'course_id', 'academic_year_id', 'semester_id'])),
            'course_id' => $intent['target']['course_id'], 'credits' => $intent['target']['credit_hours'],
            'source_row_hash' => $intent['source_row_hash'], 'source_values' => $intent['source_values'],
            'total' => $intent['total_cents'], 'coursework' => $intent['coursework_cents'], 'exam' => $intent['examination_cents'],
            'outcome' => $intent['outcome'] ?? $intent['canonical_outcome']]);
    }

    private function bindingKey(array $context): string
    {
        return implode(':', array_map(fn ($field) => $context[$field], ['student_id', 'academic_program_id', 'course_id', 'academic_year_id', 'semester_id']));
    }

    private function excludePreviouslyImported(array $proposal, array $previous): array
    {
        $bindings = [];
        foreach (array_chunk(array_column($previous['results'], 'work_item_id'), 200) as $workIds) {
            foreach (DB::table(HistoricalExamSchema::WORK)->whereIn('work_item_id', $workIds)->get(['proposal']) as $row) {
                $work = json_decode($row->proposal, true, flags: JSON_THROW_ON_ERROR);
                $e = $work['source_evidence'];
                $key = $this->bindingKey($e['context']);
                $bindings[$key] = $this->semanticBinding($e);
            }
        }
        $already = 0;
        foreach ($proposal['intents'] as &$intent) {
            if ($intent['selection'] !== 'SELECTED_WHOLE_SOURCE_ROW') {
                continue;
            }
            $key = $this->bindingKey($intent['context']);
            if (isset($bindings[$key])) {
                if ($bindings[$key] === $this->semanticBinding($intent)) {
                    $intent['selection'] = 'ALREADY_IMPORTED';
                    $already++;
                } else {
                    $intent['selection'] = 'HELD';
                    $intent['blockers'][] = 'previous_import_outcome_requires_correction_review';
                    $proposal['blocker_counts']['previous_import_outcome_requires_correction_review'] = ($proposal['blocker_counts']['previous_import_outcome_requires_correction_review'] ?? 0) + 1;
                }
            }
        }
        unset($intent);
        $proposal['counts']['already_imported'] = $already;

        return $proposal;
    }

    /** Internal shared writer; supplemental callers must hold the catalog transaction and revalidate their immutable live review. */
    public function recordSupplement(User $actor, string $bundleHash, string $sourceHash, array $intent, string $operation, string $reviewHash, string $now): array
    {
        $this->reset->authorize($actor);
        if (DB::transactionLevel() < 1 || ($intent['secondary_supplement']['contract'] ?? null) !== SharedMarkSupplementSource::CONTRACT
            || ($intent['context']['registration_id'] ?? null) === null) {
            $this->fail('supplement_transaction_required');
        }

        return $this->record($actor, $bundleHash, $sourceHash, $intent, $operation, $reviewHash, $now);
    }

    /**
     * Internal to a locked, explicitly reviewed import. The start receipt commits
     * to each exact row. This path never creates a student, registration or approval.
     */
    public function recordTranscriptTotal(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, SharedExaminationOutcome::TOTAL_SOURCE);
    }

    /** Existing empty registrations only. A transcript total receipt cannot authorize a credit equivalence. */
    public function recordEquivalence(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, SharedExaminationOutcome::EQUIVALENCE_SOURCE);
    }

    /** Internal, after catalog-first locking and a fresh review of the exact existing attempts. */
    public function recordHistoricalTranscript(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, ReviewedTranscriptHistory::SOURCE);
    }

    /** Only the reviewed source exception. This never registers or schedules a supplementary exam. */
    public function recordSupplementaryTranscript(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, ReviewedSupplementaryTotal::SOURCE);
    }

    private function assertSupplementaryTarget(User $actor, array $intent, array $batch): void
    {
        $p = $intent['secondary_supplement'];
        $c = $intent['context'];
        if (($batch['operator_decision'] ?? null) !== ReviewedSupplementaryTotal::AUTHORITY
            || ($batch['reviewed_attempts'][$c['registration_id']] ?? null) !== ($p['existing_attempt_evidence_hash'] ?? null)
            || ($batch['primary_source_hash'] ?? null) !== ($p['primary_source_sha256'] ?? null)
            || ($batch['primary_authority_hash'] ?? null) !== ($p['primary_authority_hash'] ?? null)
            || !ReviewedSupplementaryTotal::valid(SharedExaminationOutcome::evidence(
                $intent, $batch['selection_hash'], $batch['review_hash'], 1
            ))) {
            $this->fail('supplementary_transcript_evidence_invalid');
        }

        $student = Student::whereKey($c['student_id'])->lockForUpdate()->sole();
        $course = Course::whereKey($c['course_id'])->lockForUpdate()->sole();
        $year = DB::table('academic_years')->where('academic_year_id', $c['academic_year_id'])->value('year_name');
        $semester = DB::table('semesters')->where('semester_id', $c['semester_id'])->value('semester_order');
        if ($year !== $p['year'] || (int) $semester !== $p['semester_order']
            || DB::table('students')->where('student_number', $student->student_number)->count() !== 1
            || CompletionData::hash(SharedMarkAuthority::course($course->getAttributes())) !== CompletionData::hash($p['approved_course']['expected'])) {
            $this->fail('supplementary_transcript_context_changed');
        }
        $this->assertExistingAttemptScope($actor, $c, $p['offering_id'], true);
    }

    private function assertHistoricalTarget(User $actor, array $intent, array $batch): void
    {
        $p = $intent['secondary_supplement'];
        $c = $intent['context'];
        $rid = $c['registration_id'];
        if (($batch['operator_decision'] ?? null) !== ReviewedTranscriptHistory::AUTHORITY
            || ($batch['preserve_status'] ?? null) !== true
            || ($batch['reviewed_attempts'][$rid] ?? null) !== ($p['existing_attempt_evidence_hash'] ?? null)
            || !in_array($p['student_status'] ?? null, ReviewedTranscriptHistory::STATES, true)
            || !ReviewedTranscriptHistory::valid(SharedExaminationOutcome::evidence(
                $intent, $batch['selection_hash'], $batch['review_hash'], 1
            ))) {
            $this->fail('historical_transcript_evidence_invalid');
        }

        $student = Student::whereKey($c['student_id'])->lockForUpdate()->sole();
        $course = Course::whereKey($c['course_id'])->lockForUpdate()->sole();
        $year = DB::table('academic_years')->where('academic_year_id', $c['academic_year_id'])->first();
        $semester = DB::table('semesters')->where('semester_id', $c['semester_id'])->value('semester_order');
        $enrolled = $student->getRawOriginal('enrollment_date');
        $attemptHash = CompletionData::hash(['context' => $c, 'course_offering_id' => $p['offering_id'],
            'registration_status' => 'completed', 'student_status' => $p['student_status'],
            'course' => SharedMarkAuthority::course($course->getAttributes())]);
        if (!$year || $year->year_name !== $p['year'] || (int) $semester !== $p['semester_order']
            || !$enrolled || $enrolled !== ($p['enrollment_date'] ?? null) || !$year->start_date || !$year->end_date
            || $enrolled < $year->start_date || $enrolled > $year->end_date
            || $attemptHash !== $p['existing_attempt_evidence_hash']
            || CompletionData::hash(SharedMarkAuthority::course($course->getAttributes())) !== CompletionData::hash($p['approved_course']['expected'])) {
            $this->fail('historical_transcript_context_changed');
        }

        $this->assertExistingAttemptScope($actor, $c, $p['offering_id'], false);
    }

    private function assertExistingAttemptScope(User $actor, array $c, int $offeringId, bool $supplementary): void
    {
        $scope = $this->contexts->manualRecordingBatchForRoot($actor, [$c]);
        // Existing attempts have no new registration context. Keep the actual scope and uniqueness checks.
        if ($scope['errors'] || ($supplementary && $scope['contexts'] !== [])
            || !$scope['students']->has($c['student_id']) || !$scope['courses']->has($c['course_id'])
            || DB::table('student_course_registrations as r')->join('course_offerings as o', 'r.course_offering_id', '=', 'o.course_offering_id')
                ->where('r.student_id', $c['student_id'])->where('o.course_id', $c['course_id'])
                ->where('o.academic_year_id', $c['academic_year_id'])->where('o.semester_id', $c['semester_id'])->count() !== 1) {
            $this->fail($supplementary ? 'supplementary_transcript_scope_changed' : 'historical_transcript_scope_changed');
        }
        SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsReadable([$offeringId]);
    }

    private function recordReviewedRow(User $actor, array $intent, string $operation, string $reviewHash, string $contract): array
    {
        $this->reset->authorize($actor);
        $context = $intent['context'] ?? [];
        $rid = $context['registration_id'] ?? null;
        $proof = $intent['secondary_supplement'] ?? [];
        if (DB::transactionLevel() < 1 || ! Str::isUuid($operation) || ! is_int($rid)
            || ($proof['contract'] ?? null) !== $contract
            || ($proof['review_hash'] ?? null) !== $reviewHash || ($proof['registration_id'] ?? null) !== $rid) {
            $this->fail('transcript_review_required');
        }
        $start = $this->receipts->find('shared_marks_start', $operation);
        $batch = $start['value'] ?? [];
        if (($start['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($batch['contract'] ?? null) !== $contract
            || ($batch['review_hash'] ?? null) !== $reviewHash
            || ($batch['selection_hash'] ?? null) !== ($proof['approved_selection_hash'] ?? null)
            || ($batch['source_hash'] ?? null) !== ($proof['workbook_sha256'] ?? null)
            || ($batch['row_hashes'][$rid] ?? null) !== CompletionData::hash($intent)) {
            $this->fail('transcript_receipt_mismatch');
        }
        $history = $contract === ReviewedTranscriptHistory::SOURCE;
        $supplementary = $contract === ReviewedSupplementaryTotal::SOURCE;
        $examMaximum = $contract === \App\Support\ReviewedExamMaximum::SOURCE;
        $resolution = $examMaximum || $contract === \App\Support\ReviewedTranscriptResolution::SOURCE;
        if ($resolution) {
            $this->assertResolutionTarget($actor, $intent, $batch, $examMaximum);
        } elseif ($supplementary) {
            $this->assertSupplementaryTarget($actor, $intent, $batch);
        } elseif ($history) {
            $this->assertHistoricalTarget($actor, $intent, $batch);
        }
        $registrationStates = match (true) {
            $resolution => [$proof['registration_state']],
            $history => ['completed'],
            $supplementary => ['registered'],
            default => ['registered', 'completed'],
        };
        $studentState = match (true) {
            $resolution => $proof['student_state'],
            $history => $proof['student_status'],
            default => 'active',
        };
        $row = StudentCourseRegistration::whereKey($rid)->lockForUpdate()->sole();
        $student = Student::findOrFail($row->student_id);
        $offer = CourseOffering::findOrFail($row->course_offering_id);
        $course = Course::findOrFail($offer->course_id);
        if ((int) $student->getKey() !== $context['student_id']
            || SharedMarkAuthority::number($student->student_number) !== $proof['student_number']
            || (int) $student->academic_program_id !== $context['academic_program_id']
            || (int) $offer->getKey() !== $proof['offering_id'] || $offer->status !== 'closed'
            || (int) $offer->academic_program_id !== $context['academic_program_id']
            || (int) $offer->academic_year_id !== $context['academic_year_id'] || (int) $offer->semester_id !== $context['semester_id']
            || (int) $course->getKey() !== $context['course_id'] || $course->course_code !== $intent['target']['course_code']
            || (int) $course->credit_hours !== $intent['target']['credit_hours']
            || $row->result_status_id !== null
            || ! DB::table('registration_statuses')->where('registration_status_id', $row->registration_status_id)
                ->whereIn('status_code', $registrationStates)->exists()
            || ! DB::table('student_statuses')->where('student_status_id', $student->student_status_id)
                ->where('status_code', $studentState)->exists()) {
            $this->fail('transcript_target_changed');
        }
        $approvals = DB::table('grade_approvals')->join('approval_statuses', 'approval_statuses.approval_status_id', '=', 'grade_approvals.approval_status_id')
            ->where('course_offering_id', $offer->getKey())->get(['approval_statuses.status_code', 'approval_statuses.is_active']);
        if ($approvals->count() !== 1 || $approvals->sole()->status_code !== 'returned_for_correction' || ! $approvals->sole()->is_active) {
            $this->fail('transcript_approval_changed');
        }
        HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
        foreach ([HistoricalExamSchema::WORK, HistoricalExamSchema::CREDITS] as $table) {
            if (DB::table($table)->where('student_course_registration_id', $rid)->exists()) {
                $this->fail('transcript_evidence_exists');
            }
        }

        return $this->record($actor, $batch['selection_hash'], $batch['source_hash'], $intent, $operation, $reviewHash, now('UTC')->format('Y-m-d H:i:s'));
    }

    private function record(User $actor, string $bundleHash, string $sourceHash, array $a, string $operation, string $reviewHash, string $now, ?int $restoreCompletedStatus = null): array
    {
        $c = $a['context'];
        $student = Student::findOrFail($c['student_id']);
        $course = Course::findOrFail($c['course_id']);
        $created = $c['registration_id'] === null;
        if ($created) {
            $offering = $a['recording_context']['course_offering_id'] ? CourseOffering::findOrFail($a['recording_context']['course_offering_id'])
                : CourseOffering::where('course_id', $c['course_id'])->where('academic_program_id', $c['academic_program_id'])
                    ->where('academic_year_id', $c['academic_year_id'])->where('semester_id', $c['semester_id'])->first();
            $offering ??= $this->contexts->createManualRecordingOffering($student, $course, $c['academic_year_id'], $c['semester_id'], $actor);
            $r = $this->registrations->prepareManualGradeRegistration($student, $offering, $actor, [
                'confirmed' => true, 'reason' => 'Reviewed historical source recording '.$operation,
                'course_id' => $c['course_id'], 'academic_year_id' => $c['academic_year_id'], 'semester_id' => $c['semester_id'],
            ]);
            $completed = DB::table('registration_statuses')->where('status_code', 'completed')->value('registration_status_id');
            if (! $completed) {
                $this->fail('completed_registration_status_missing');
            }
            $r->update(['registration_status_id' => $completed]);
        } else {
            $r = StudentCourseRegistration::findOrFail($c['registration_id']);
        }
        IncompleteOutcomeGuard::assertOrdinaryWrite((int) $r->getKey());
        SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable((int) $r->getKey());
        if (DB::table('student_course_results')->where('student_course_registration_id', $r->getKey())->exists()
            || DB::table('student_grade_components')->where('student_course_registration_id', $r->getKey())->whereNotNull('mark')->exists()) {
            $this->fail('target_no_longer_empty');
        }
        $before = ['snapshot' => HistoricalOutcomeGuard::snapshot((int) $r->getKey()), 'registration_full' => $r->getAttributes()];
        $action = CompletionData::hash([$c, $a['source_reference'], $a['source_row_hash']]);
        $work = (string) Uuid::uuid5($operation, 'work:'.$action);
        $request = (string) Uuid::uuid5($operation, 'outcome:'.$action);
        $status = DB::table('result_statuses')->where('status_code', $a['outcome'])->where('is_active', 1)->value('result_status_id');
        if (! $status) {
            $this->fail('result_status_missing');
        }
        $sourceEvidence = SharedExaminationOutcome::evidence($a, $bundleHash, $reviewHash, (int) $status);
        if (($sourceEvidence['contract'] ?? null) === SharedExaminationOutcome::EQUIVALENCE
            && ! SharedExaminationOutcome::validEquivalenceSource($sourceEvidence)) {
            $this->fail('equivalence_evidence_invalid');
        }
        $proposal = $this->workProposal($a, $student, $course, $r, $sourceEvidence);
        DB::table(HistoricalExamSchema::WORK)->insert(['work_item_id' => $work, 'operation_id' => $operation, 'action_id' => $action,
            'actor_user_id' => $actor->getKey(), 'student_id' => $c['student_id'], 'course_id' => $c['course_id'],
            'academic_program_id' => $c['academic_program_id'], 'academic_year_id' => $c['academic_year_id'], 'semester_id' => $c['semester_id'],
            'course_offering_id' => $r->course_offering_id, 'student_course_registration_id' => $r->getKey(), 'kind' => 'correction_review',
            'source_reference' => $a['source_reference']['sheet'].':'.$a['source_reference']['row'], 'baseline_hash' => CompletionData::hash($before),
            'proposal' => CompletionData::json($proposal), 'created_at' => $now]);
        $decimal = fn ($v) => sprintf('%d.%02d', intdiv($v, 100), $v % 100);
        $resultId = DB::table('student_course_results')->insertGetId([
            'student_course_registration_id' => $r->getKey(), 'theoretical_total' => null, 'practical_total' => null,
            'coursework_total' => $a['coursework_cents'] === null ? '0.00' : $decimal($a['coursework_cents']),
            'final_mark' => $decimal($a['total_cents']), 'result_status_id' => $status, 'is_deprived' => false,
            'calculated_at' => $now, 'calculated_by_user_id' => $actor->getKey(), 'result_announced_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ], 'student_course_result_id');
        $updates = ['result_status_id' => $status, 'updated_at' => $now];
        if ($restoreCompletedStatus !== null) {
            $updates['registration_status_id'] = $restoreCompletedStatus;
        }
        DB::table('student_course_registrations')->where('student_course_registration_id', $r->getKey())->update($updates);
        DB::table(HistoricalExamSchema::CREDITS)->insert(['student_course_registration_id' => $r->getKey(), 'revision' => 1,
            'credit_hours' => $a['target']['credit_hours'], 'basis' => ($a['target']['credit_basis'] ?? 'source_plan') === 'historical_snapshot' ? 'reviewed_shared_historical_snapshot' : 'reviewed_shared_source_plan', 'work_item_id' => $work,
            'operation_id' => $operation, 'action_id' => $action, 'source_hash' => $sourceHash, 'actor_user_id' => $actor->getKey(), 'created_at' => $now]);
        $after = ['snapshot' => HistoricalOutcomeGuard::snapshot((int) $r->getKey()),
            'registration_full' => StudentCourseRegistration::findOrFail($r->getKey())->getAttributes(), 'shared_source_outcome' => $sourceEvidence];
        if (! SharedExaminationOutcome::valid($sourceEvidence, $after['snapshot'], (array) DB::table('course_offerings')->where('course_offering_id', $r->course_offering_id)->first())) {
            $this->fail('source_outcome_evidence_invalid');
        }
        $expectedRegistration = $before['registration_full'];
        if ($restoreCompletedStatus !== null) {
            $expectedRegistration['registration_status_id'] = $restoreCompletedStatus;
        }
        if (! $created && CompletionData::hash(array_diff_key($expectedRegistration, array_flip(['result_status_id', 'updated_at'])))
            !== CompletionData::hash(array_diff_key($after['registration_full'], array_flip(['result_status_id', 'updated_at'])))) {
            $this->fail('historical_registration_changed');
        }
        $digest = CompletionData::hash([$operation, $reviewHash, $action, $sourceEvidence]);
        $outcome = DB::table(HistoricalExamSchema::OUTCOMES)->insertGetId(['student_course_registration_id' => $r->getKey(),
            'work_item_id' => $work, 'revision' => 1, 'request_id' => $request, 'request_hash' => $digest,
            'actor_user_id' => $actor->getKey(), 'reason' => 'Explicit reviewed source replacement '.$operation,
            'before_values' => CompletionData::json($before), 'after_values' => CompletionData::json($after), 'created_at' => $now], 'historical_outcome_id');
        $this->receipts->put($actor, 'exam_correction', $request, ['digest' => $digest, 'before' => $before, 'after' => $after,
            'result' => ['work_item_id' => $work, 'historical_outcome_id' => $outcome, 'status' => 'ADOPTED', 'replayed' => false],
            'source_authority' => $sourceEvidence['authority'], 'review_hash' => $reviewHash]);

        return ['registration_id' => (int) $r->getKey(), 'result_id' => (int) $resultId, 'work_item_id' => $work,
            'created_registration' => $created, 'source_reference' => $a['source_reference']];
    }

    private function workProposal(array $a, Student $student, Course $course, StudentCourseRegistration $r, array $e): array
    {
        $groups = [];
        foreach (['coursework' => $a['coursework_cents'], 'exam' => $a['examination_cents']] as $name => $mark) {
            $groups[$name] = ['source_aggregate_cents' => $mark, 'source_value' => $name === 'coursework' ? $a['source_values']['coursework'] : $a['source_values']['selected_examination_cache'],
                'components' => [], 'missing_component_ids' => [], 'breakdown_complete' => false, 'representation' => 'aggregate_coursework_internal_breakdown_unavailable'];
        }

        $extra = isset($a['source_attempts']) ? ['source_attempts' => $a['source_attempts'],
            'source_attempt_storage' => 'independent_source_attempts_one_selected_canonical_result_no_invented_exam_dates'] : [];

        return $extra + ['shared_replacement_profile' => $e['contract'], 'source_evidence' => $e, 'action' => [
            'classification' => 'reviewed_shared_source_outcome', 'source_values' => $a['source_values'],
            'component_mapping' => ['groups' => $groups], 'absence_evidence' => [], 'effective_final_absence' => false, 'ordinary_ungraded' => false,
            'baseline' => ['student' => $student->getAttributes(), 'course' => $course->getAttributes()], 'period' => [
                'academic_year_id' => $a['context']['academic_year_id'], 'semester_id' => $a['context']['semester_id']],
            'blockers' => [], 'required_next_action' => 'Existing offering approval remains required; no new publication was performed.',
        ]];
    }

    public function status(User $actor, string $id): array
    {
        $this->reset->authorize($actor);
        if (! Str::isUuid($id)) {
            $this->fail('operation_invalid');
        }
        $saved = $this->receipts->find('shared_marks_result', $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->reset->authorize($actor);

        return $this->catalogue->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $blockers = [];
            foreach (array_chunk(array_column($saved['results'], 'registration_id'), 200) as $ids) {
                $registrations = StudentCourseRegistration::whereIn('student_course_registration_id', $ids)->get();
                if ($registrations->count() !== count($ids)) {
                    $blockers[] = 'imported_registration_missing';
                }
                try {
                    HistoricalOutcomeGuard::assertBatch($registrations);
                } catch (GradeException $e) {
                    $blockers[] = $e->errorCode;
                }
            }
            if (! app(ExamEvidence::class)->verify($actor, $saved['preserved'])) {
                $blockers[] = 'preexisting_academic_evidence_changed';
            }

            return ['operation_id' => $id, 'status' => $blockers === [] ? 'VERIFIED' : 'CHANGED', 'blockers' => array_values(array_unique($blockers)),
                'imported_results' => $saved['imported_results'], 'held_observations' => $saved['held_observations'], 'database_writes' => false,
                'official_approval_inferred' => false];
        }));
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Shared mark import stopped. Preserve the source, review and UUID.', 'shared_marks_'.$code);
    }

    private function assertArtifacts(array $artifacts): void
    {
        if (array_column($artifacts, 'name') !== ['source', 'review']) {
            $this->fail('immutable_artifacts_required');
        }
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
        foreach ($artifacts as $file) {
            if (! is_file($file['path']) || ! preg_match('/^[a-f0-9]{64}$/D', $file['sha256'])
                || str_starts_with(strtolower(str_replace('\\', '/', realpath($file['path']))), $root)
                || ! hash_equals($file['sha256'], hash_file('sha256', $file['path']))) {
                $this->fail('immutable_artifact_changed');
            }
        }
    }
}
