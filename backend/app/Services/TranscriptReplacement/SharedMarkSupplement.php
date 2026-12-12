<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Exceptions\AcademicPlanException;
use App\Exceptions\CourseOfferingContextException;
use App\Exceptions\GradeException;
use App\Exceptions\RegistrationException;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlanContext;
use App\Services\CourseOfferingContextService;
use App\Services\HistoricalExams\ExamDatabase;
use App\Services\HistoricalExams\ExamEvidence;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\SharedExaminationOutcome;
use App\Support\SupplementaryExamTargetGuard;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Append explicitly approved complete secondary attempts to existing empty registrations only. */
final class SharedMarkSupplement
{
    public const REVIEW = 'shared-secondary-whole-attempts.review.v1';

    public function __construct(private ExperimentalMarkReset $access, private AcademicCatalogTransaction $catalogue,
        private CompletionReceipts $receipts, private SharedMarkImport $imports, private SharedMarkPublication $publication,
        private CourseOfferingContextService $contexts) {}

    public function preview(User $actor, array $source, string $previousApproval): array
    {
        $this->access->authorize($actor);
        if (($source['contract'] ?? null) !== SharedMarkSupplementSource::CONTRACT
            || ($source['authority'] ?? null) !== SharedMarkSupplementSource::AUTHORITY
            || ! is_array($source['rows'] ?? null) || $source['rows'] === [] || count($source['rows']) > SharedMarkSupplementSource::MAX_ROWS) {
            $this->fail('source_invalid');
        }

        return ExperimentalRegistrationReview::read($this->catalogue, fn () => TransactionSchemaProof::within(function () use ($actor, $source, $previousApproval) {
            HistoricalExamSchema::requireReady();
            AcademicPlanContext::assertReady();
            if (IncompleteOutcomeGuard::installed()) {
                IncompleteOutcomeGuard::assertReady();
            }
            $published = $this->publication->status($actor, $previousApproval);
            if ($this->publication->verify($actor, $previousApproval)['status'] !== 'VERIFIED') {
                $this->fail('previous_publication_changed');
            }
            $parentReceipt = $this->receipts->find('shared_marks_result', $published['import_operation_id']);
            if (($parentReceipt['actor_id'] ?? null) !== (int) $actor->getKey()
                || ($parentReceipt['value']['intent']['bundle_hash'] ?? null) !== $source['primary_bundle_hash']) {
                $this->fail('primary_import_anchor_changed');
            }
            $parent = $parentReceipt['value']['result'];
            $state = app(ExamDatabase::class)->read($actor);
            $maps = [];
            foreach (['students' => 'student_id', 'courses' => 'course_id', 'academic_programs' => 'academic_program_id',
                'departments' => 'department_id', 'colleges' => 'college_id', 'course_offerings' => 'course_offering_id',
                'student_course_registrations' => 'student_course_registration_id', 'registration_statuses' => 'registration_status_id'] as $table => $pk) {
                $maps[$table] = array_column($state[$table], null, $pk);
            }
            $ids = [];
            $intents = [];
            foreach ($source['rows'] as $row) {
                $rid = $row['registration_id'];
                if (isset($ids[$rid])) {
                    $this->fail('duplicate_target');
                }
                $ids[$rid] = true;
                $student = $maps['students'][$row['student_id']] ?? null;
                $program = $maps['academic_programs'][$row['academic_program_id']] ?? null;
                $dept = $maps['departments'][$program['department_id'] ?? ''] ?? null;
                $college = $maps['colleges'][$dept['college_id'] ?? ''] ?? null;
                $course = $maps['courses'][$row['course_id']] ?? null;
                $r = $maps['student_course_registrations'][$rid] ?? null;
                $o = $maps['course_offerings'][$row['offering_id']] ?? null;
                $yearIds = array_column(array_filter($state['academic_years'], fn ($y) => CompletionData::year($y['year_name']) === CompletionData::year($row['year'])), 'academic_year_id');
                $semIds = array_column(array_filter($state['semesters'], fn ($s) => (int) $s['semester_order'] === $row['semester_order']), 'semester_id');
                $blockers = [];
                $helper = new SharedCatalogueProjection;
                $unit = $helper->examinationUnit($row['source_cells']['B']['value'] ?? null);
                if (! $student || SharedMarkAuthority::number($student['student_number']) !== $row['student_number']
                    || (int) $student['academic_program_id'] !== $row['academic_program_id'] || ($student['deleted_at'] ?? null) !== null
                    || count(array_filter($state['students'], fn ($s) => SharedMarkAuthority::number($s['student_number']) === $row['student_number'])) !== 1) {
                    $blockers[] = 'resolved_student_number_or_program_changed';
                }
                $studentStatus = array_values(array_filter($state['student_statuses'], fn ($s) => (int) $s['student_status_id'] === (int) ($student['student_status_id'] ?? 0)));
                if (count($studentStatus) !== 1 || $studentStatus[0]['status_code'] !== 'active') {
                    $blockers[] = 'selected_student_not_active';
                }
                if (! $course || CompletionData::hash(SharedMarkAuthority::course($course)) !== CompletionData::hash($row['target']['expected'])
                    || ! $unit || ! $college || $unit[0] !== $college['college_code'] || ($unit[1] !== null && $unit[1] !== $dept['department_code'])) {
                    $blockers[] = 'approved_course_or_scope_changed';
                }
                $sourceCode = SharedMarkAuthority::number($row['source_cells']['E']['value'] ?? null);
                $subjectMatch = false;
                foreach ($row['primary_evidence'] as $p) {
                    $subjectMatch = $subjectMatch || ($helper->sameSourceSubject($row['source_cells']['F']['value'] ?? null, $p['values']['H']['value'] ?? null)
                        && in_array($sourceCode, [SharedMarkAuthority::number($p['values']['F']['value'] ?? null), SharedMarkAuthority::number($course['course_code'] ?? null)], true));
                }
                if (! $subjectMatch || count($yearIds) !== 1 || count($semIds) !== 1 || ! $r || ! is_array($o)
                    || (int) ($r['student_id'] ?? 0) !== $row['student_id'] || (int) ($r['course_offering_id'] ?? 0) !== $row['offering_id']
                    || (int) ($o['course_id'] ?? 0) !== $row['course_id'] || (int) ($o['academic_program_id'] ?? 0) !== $row['academic_program_id']
                    || (int) ($o['academic_year_id'] ?? 0) !== (int) ($yearIds[0] ?? 0) || (int) ($o['semester_id'] ?? 0) !== (int) ($semIds[0] ?? 0)
                    || ! in_array($maps['registration_statuses'][$r['registration_status_id'] ?? '']['status_code'] ?? null, ['registered', 'completed'], true)) {
                    $blockers[] = 'registration_period_or_subject_changed';
                }
                $context = ['student_id' => $row['student_id'], 'academic_program_id' => $row['academic_program_id'], 'course_id' => $row['course_id'],
                    'academic_year_id' => (int) ($yearIds[0] ?? 0), 'semester_id' => (int) ($semIds[0] ?? 0), 'registration_id' => $rid];
                $sameContext = array_filter($state['student_course_registrations'], function ($candidate) use ($maps, $context) {
                    $offering = $maps['course_offerings'][$candidate['course_offering_id']] ?? [];

                    return (int) $candidate['student_id'] === $context['student_id'] && (int) ($offering['course_id'] ?? 0) === $context['course_id']
                        && (int) ($offering['academic_program_id'] ?? 0) === $context['academic_program_id']
                        && (int) ($offering['academic_year_id'] ?? 0) === $context['academic_year_id'] && (int) ($offering['semester_id'] ?? 0) === $context['semester_id'];
                });
                if (count($sameContext) !== 1) {
                    $blockers[] = 'registration_context_not_unique';
                }
                if ($blockers === []) {
                    try {
                        $proof = DB::transaction(fn () => $this->contexts->manualRecordingBatchForRoot($actor, [$context]));
                        $key = implode(':', [$context['student_id'], $context['course_id'], $context['academic_year_id'], $context['semester_id']]);
                        if (isset($proof['errors'][$key])) {
                            $blockers[] = $proof['errors'][$key];
                        }
                        IncompleteOutcomeGuard::assertOrdinaryWrite($rid);
                        HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
                        SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable($rid);
                        if (DB::table('student_course_results')->where('student_course_registration_id', $rid)->exists()
                            || DB::table('student_grade_components')->where('student_course_registration_id', $rid)->whereNotNull('mark')->exists()) {
                            $blockers[] = 'target_no_longer_empty';
                        }
                        if (DB::table('grade_approvals')->join('approval_statuses', 'approval_statuses.approval_status_id', '=', 'grade_approvals.approval_status_id')
                            ->where('course_offering_id', $row['offering_id'])->where('status_code', 'approved')->exists()) {
                            $blockers[] = 'target_offering_already_approved';
                        }
                        SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsReadable([$row['offering_id']]);
                    } catch (GradeException|RegistrationException|CourseOfferingContextException|AcademicPlanException|AcademicCatalogException $e) {
                        $blockers[] = $e->errorCode;
                    }
                }
                $values = ['coursework' => $row['source_cells']['J']['value'], 'examinations' => ['recorded_whole_attempt' => $row['source_cells']['K']['value']],
                    'selected_examination_cache' => $row['source_cells']['K']['value'], 'total' => $row['source_cells']['L']['value'],
                    'outcome' => $row['outcome'] === 'passed' ? 'ناجح' : 'راسب', 'recorded_outcome_label' => $row['recorded_outcome_label']];
                $intents[] = ['context' => $context, 'target' => ['course_id' => $row['course_id'], 'course_code' => $course['course_code'] ?? null,
                    'credit_hours' => $row['target']['credit_hours'], 'credit_basis' => 'source_plan',
                    'credit_source_sha256' => $source['primary_source_sha256'], 'plan_references' => $row['target']['plan_references']], 'source_reference' => $row['source_reference'],
                    'source_row_hash' => $row['source_row_hash'], 'source_values' => $values, 'coursework_cents' => $row['coursework_cents'],
                    'examination_cents' => $row['examination_cents'], 'total_cents' => $row['total_cents'], 'outcome' => $row['outcome'],
                    'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis'],
                    'secondary_supplement' => ['contract' => SharedMarkSupplementSource::CONTRACT, 'source_cells' => $row['source_cells'],
                        'primary_source_sha256' => $source['primary_source_sha256'], 'approved_selection_hash' => $source['approved_selection_hash'],
                        'primary_authority_hash' => $source['primary_authority_hash'], 'primary_evidence' => $row['primary_evidence'],
                        'student_number' => $row['student_number'], 'student_id' => $row['student_id'], 'registration_id' => $rid,
                        'year' => $row['year'], 'semester_order' => $row['semester_order']],
                    'selection' => $blockers === [] ? 'SELECTED_WHOLE_SOURCE_ROW' : 'HELD', 'blockers' => array_values(array_unique($blockers))];
            }
            $identityChecks = [];
            foreach ($source['resolved_identities'] as $i) {
                $s = $maps['students'][$i['student_id']] ?? null;
                $status = array_values(array_filter($state['student_statuses'], fn ($v) => (int) $v['student_status_id'] === (int) ($s['student_status_id'] ?? 0)));
                $identityChecks[] = $i + ['matches_current_identity' => $s && SharedMarkAuthority::number($s['student_number']) === $i['student_number']
                    && (int) $s['academic_program_id'] === $i['academic_program_id'], 'student_status_code' => $status[0]['status_code'] ?? null, 'writes' => false];
            }
            $held = count(array_filter($intents, fn ($i) => $i['blockers'] !== []));
            $changedIdentities = count(array_filter($identityChecks, fn ($i) => ! $i['matches_current_identity']));

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(), 'source_hash' => CompletionData::hash($source),
                'primary_bundle_hash' => $source['primary_bundle_hash'], 'previous_approval_operation_id' => $previousApproval,
                'previous_approval_result_hash' => CompletionData::hash($published), 'previous_import_operation_id' => $published['import_operation_id'],
                'previous_import_result_hash' => CompletionData::hash($parent), 'expected_revision' => $this->catalogue->revision(),
                'intents' => $intents, 'resolved_identity_checks' => $identityChecks, 'counts' => ['requested' => count($intents), 'selected' => count($intents) - $held,
                    'held' => $held, 'resolved_identities' => count($identityChecks), 'changed_identities' => $changedIdentities],
                'status' => $held === 0 && $changedIdentities === 0 ? 'REVIEW_REQUIRED' : 'BLOCKED', 'database_writes' => false,
                'effect' => 'append_exact_reviewed_whole_attempts_no_reset_no_registration_or_identity_change_pending_offering_approval']);
        }));
    }

    public function apply(User $actor, array $source, array $review, string $hash, string $expected, string $id, array $artifacts): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['expected_revision'] ?? null) !== $expected || ($review['source_hash'] ?? null) !== CompletionData::hash($source) || ! hash_equals($hash, CompletionData::hash($review))) {
            $this->fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'source_hash' => CompletionData::hash($source), 'review_hash' => $hash,
            'expected_revision' => $expected, 'previous_approval_operation_id' => $review['previous_approval_operation_id'], 'artifacts' => array_column($artifacts, 'sha256', 'name')];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $source, $review, $hash, $expected, $id, $intent, $artifacts) {
            $this->access->authorize($actor);
            if ($saved = $this->receipts->find('shared_marks_result', $id)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->receipts->find('shared_marks_start', $id)) {
                $this->fail('incomplete_receipt_requires_inspection');
            }
            if ($expected !== $this->catalogue->revision()) {
                $this->fail('stale');
            }
            $this->artifacts($artifacts);
            DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
            foreach (['academic_programs' => 'academic_program_id', 'students' => 'student_id', 'courses' => 'course_id', 'course_offerings' => 'course_offering_id',
                'grade_approvals' => 'grade_approval_id', 'grade_part_approvals' => 'grade_part_approval_id', 'student_course_registrations' => 'student_course_registration_id',
                'grade_components' => 'grade_component_id', 'student_grade_components' => 'student_grade_component_id'] as $table => $pk) {
                DB::table($table)->select($pk)->orderBy($pk)->lockForUpdate()->get();
            }
            $fresh = $this->preview($actor, $source, $review['previous_approval_operation_id']);
            if ($fresh['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($hash, CompletionData::hash($fresh))) {
                $this->fail('review_changed');
            }
            $preserved = app(ExamEvidence::class)->capture($actor, ['actions' => []]);
            $this->receipts->put($actor, 'shared_marks_start', $id, $intent);
            $parent = $this->imports->status($actor, $fresh['previous_import_operation_id']);
            $new = [];
            foreach ($fresh['intents'] as $a) {
                $r = $this->imports->recordSupplement($actor, CompletionData::hash($source), $source['source']['sha256'], $a, $id, $hash, now('UTC')->format('Y-m-d H:i:s'));
                $new[] = $r;
                $preserved['student_course_registrations'][(string) $r['registration_id']] = CompletionData::hash((array) DB::table('student_course_registrations')->where('student_course_registration_id', $r['registration_id'])->first());
            }
            if (! app(ExamEvidence::class)->verify($actor, $preserved)) {
                $this->fail('academic_history_changed');
            }
            $this->artifacts($artifacts);
            $results = [...$parent['results'], ...$new];
            if (count(array_unique(array_column($results, 'registration_id'))) !== count($results)) {
                $this->fail('previous_result_would_be_duplicated');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'status' => 'SUPPLEMENT_IMPORTED_PENDING_APPROVAL',
                'supplement_source_contract' => SharedMarkSupplementSource::CONTRACT, 'source_hash' => CompletionData::hash($source),
                'primary_bundle_hash' => $source['primary_bundle_hash'], 'previous_import_operation_id' => $fresh['previous_import_operation_id'],
                'previous_approval_operation_id' => $fresh['previous_approval_operation_id'], 'previous_approval_result_hash' => $fresh['previous_approval_result_hash'],
                'newly_imported_results' => count($new), 'inherited_imported_results' => count($parent['results']), 'imported_results' => count($results),
                'results' => $results, 'held_observations' => $parent['held_observations'], 'resolved_identity_checks' => $fresh['resolved_identity_checks'],
                'preserved' => $preserved, 'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(),
                'official_approvals_created' => 0, 'student_component_marks_created' => 0, 'new_historical_registrations' => 0, 'student_identities_changed' => false]);
            $this->receipts->put($actor, 'shared_marks_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    public function remaining(User $actor, string $operation): array
    {
        $this->access->authorize($actor);

        return ExperimentalRegistrationReview::read($this->catalogue, function () use ($actor, $operation) {
            $saved = $this->imports->status($actor, $operation);
            if (($saved['supplement_source_contract'] ?? null) !== SharedMarkSupplementSource::CONTRACT || $this->imports->verify($actor, $operation)['status'] !== 'VERIFIED') {
                $this->fail('supplement_changed');
            }
            $sourceIds = array_column($saved['results'], 'registration_id');
            $sourceIdSet = array_fill_keys($sourceIds, true);
            $offerings = DB::table('student_course_registrations')->whereIn('student_course_registration_id', $sourceIds)->distinct()->pluck('course_offering_id')->all();
            $all = StudentCourseRegistration::whereIn('course_offering_id', $offerings)->academicAttempts(false)->orderBy('student_course_registration_id')->get();
            $uncovered = $all->filter(fn ($r) => ! isset($sourceIdSet[$r->getKey()]))->values();
            $uncovered->load(['student' => fn ($q) => $q->withTrashed(), 'courseOffering.course', 'courseOffering.academicYear', 'courseOffering.semester', 'registrationStatus']);

            return CompletionData::canonical(['operation_id' => $operation, 'status' => 'READ_ONLY_REMAINDER', 'current_revision' => $this->catalogue->revision(),
                'counts' => ['newly_imported_results' => $saved['newly_imported_results'], 'cumulative_imported_results' => count($sourceIds),
                    'uncovered_registrations' => $uncovered->count(), 'offerings_with_uncovered_registrations' => $uncovered->pluck('course_offering_id')->unique()->count()],
                'uncovered' => $uncovered->map(fn ($r) => ['registration_id' => (int) $r->getKey(), 'student_id' => (int) $r->student_id,
                    'student_number' => $r->student?->student_number, 'offering_id' => (int) $r->course_offering_id,
                    'course_id' => (int) $r->courseOffering->course_id, 'course_code' => $r->courseOffering->course?->course_code,
                    'year' => $r->courseOffering->academicYear?->year_name, 'semester_order' => $r->courseOffering->semester?->semester_order,
                    'registration_status' => $r->registrationStatus?->status_code])->all(),
                'resolved_identity_checks' => $saved['resolved_identity_checks'], 'official_approval_inferred' => false, 'database_writes' => false]);
        });
    }

    private function artifacts(array $artifacts): void
    {
        if (array_column($artifacts, 'name') !== ['source', 'review']) {
            $this->fail('artifacts_required');
        }
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
        foreach ($artifacts as $a) {
            if (! is_file($a['path']) || str_starts_with(strtolower(str_replace('\\', '/', realpath($a['path']))), $root)
                || ! preg_match('/^[a-f0-9]{64}$/D', $a['sha256']) || ! hash_equals($a['sha256'], hash_file('sha256', $a['path']))) {
                $this->fail('artifact_changed');
            }
        }
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Approved whole-attempt supplement stopped; preserve its source, review and UUID.', 'shared_supplement_'.$code);
    }
}
