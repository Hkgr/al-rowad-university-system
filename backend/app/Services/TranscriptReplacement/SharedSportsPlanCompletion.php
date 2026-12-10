<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicPlanException;
use App\Models\AcademicPlanVersion;
use App\Models\ProgramCourse;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlacementSchema;
use App\Services\AcademicPlanContext;
use App\Services\AcademicPlanWorkflow;
use App\Services\CatalogCompletion\ApprovedCatalogManifest;
use App\Services\CatalogCompletion\ApprovedSharedSportsPlan;
use App\Services\CatalogCompletion\CatalogCompletionPublication;
use App\Services\ScientificPlanChangeService;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\ScientificCourseAccess;
use App\Support\ScientificProgramAccess;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One reviewed publication + bounded assignment transaction. Never a grade/reset writer. */
final class SharedSportsPlanCompletion
{
    public const REVIEW = 'shared-sports-plan-assignment.review.v1';

    private const RECEIPT = 'shared_sports_plan_result';

    public function __construct(private AcademicCatalogTransaction $tx, private AcademicPlanWorkflow $plans,
        private ScientificProgramAccess $access, private ScientificPlanChangeService $workspace,
        private CompletionReceipts $receipts) {}

    public function preview(User $actor, array $targets): array
    {
        $this->authorize($actor, $targets);

        return $this->tx->snapshot(fn () => TransactionSchemaProof::within(fn () => $this->project($actor, $targets)));
    }

    public function apply(User $actor, array $targets, array $review, string $reviewHash, string $revision, string $id): array
    {
        $this->authorize($actor, $targets);
        if (! Str::isUuid($id) || ! preg_match('/^[0-9]+$/D', $revision)) {
            $this->fail('invalid_operation');
        }
        $id = strtolower($id);
        $intent = ['manifest_hash' => ApprovedSharedSportsPlan::SHA256, 'targets_hash' => CompletionData::hash($targets),
            'review_hash' => $reviewHash, 'expected_revision' => $revision];

        return $this->tx->run(fn () => TransactionSchemaProof::within(function () use ($actor, $targets, $review, $reviewHash, $revision, $id, $intent) {
            $this->authorize($actor, $targets);
            if ($saved = $this->receipts->find(self::RECEIPT, $id)) {
                $this->checkReceipt($actor, $saved, $intent);

                return $saved['value']['result']; // Authorized exact replay precedes stale revision rejection.
            }
            if ($this->tx->revision() !== $revision) {
                $this->fail('stale');
            }
            $this->access->programs($actor)->whereKey(40)->lockForUpdate()->firstOrFail();
            Student::withTrashed()->whereIn('student_id', array_column($targets['students'], 'student_id'))->orderBy('student_id')->lockForUpdate()->get();
            $current = $this->project($actor, $targets);
            if (($review['contract'] ?? null) !== self::REVIEW || ($review['status'] ?? null) !== 'REVIEW_REQUIRED'
                || ! hash_equals($reviewHash, CompletionData::hash($review)) || ! hash_equals($reviewHash, CompletionData::hash($current))) {
                $this->fail('review_changed');
            }
            if ($current['blockers'] !== []) {
                $this->fail('assignment_blocked');
            }
            $manifest = new ApprovedSharedSportsPlan;
            $source = AcademicPlanVersion::findOrFail(15);
            $draft = $this->plans->copy($actor, 40, 15, ['revision' => $this->tx->revision(), 'label' => 'الخطة المعتمدة من ملف شؤون الامتحانات — 140 ساعة']);
            $versionId = (int) $draft['version']->getKey();
            $this->plans->saveRequirements($actor, 40, $versionId, $manifest->data['requirements'] + ['revision' => $this->tx->revision()]);
            foreach ($manifest->data['courses'] as $member) {
                $courseId = $member['course_id'];
                unset($member['course_id']);
                $this->plans->saveMembership($actor, 40, $versionId, $courseId, $member + ['revision' => $this->tx->revision()]);
            }
            $approved = $this->plans->approve($actor, 40, $versionId, ['revision' => $this->tx->revision(), 'confirmed' => true]);
            $this->plans->setDefault($actor, 40, $versionId, ['revision' => $this->tx->revision(), 'confirmed' => true]);
            $after = $this->workspace->values($approved);
            $proof = ['manifest_hash' => ApprovedSharedSportsPlan::SHA256, 'profile' => $manifest->data['profile'],
                'source_version_id' => (int) $source->getKey(), 'source_fingerprint' => $current['historical_source_fingerprint'],
                'content_fingerprint' => hash('sha256', json_encode($after, JSON_THROW_ON_ERROR)),
                'source_workbook_sha256' => $manifest->data['source']['workbook_sha256'],
                'template_version_id' => 16, 'template_values' => $manifest->data['template_values'],
                'source_rows' => $manifest->data['source']['rows'], 'choice_budgets' => $manifest->data['source']['choice_budgets'],
                'operation_id' => $id, 'scope' => 'explicit_reviewed_student_cohort_and_new_admissions'];
            DB::table('academic_plan_events')->insert(['academic_program_id' => 40, 'academic_plan_version_id' => $versionId,
                'action' => 'catalog_completion_published', 'actor_user_id' => $actor->getKey(), 'context' => json_encode($proof, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            $assigned = $this->plans->transferCatalogCompletion($actor, 40, $versionId, ['request_id' => $id,
                'revision' => $this->tx->revision(), 'manifest_hash' => ApprovedSharedSportsPlan::SHA256,
                'student_ids' => array_column($targets['students'], 'student_id')]);
            if (! hash_equals($current['protected_history'], $this->history())) {
                $this->fail('history_changed');
            }
            $result = CompletionData::canonical(['status' => 'PLAN_ASSIGNED', 'operation_id' => $id, 'manifest_hash' => ApprovedSharedSportsPlan::SHA256,
                'academic_program_id' => 40, 'academic_plan_version_id' => $versionId, 'source_version_id' => 15, 'previous_default_version_id' => 16,
                'student_ids' => $assigned['student_ids'], 'assigned_students' => count($assigned['student_ids']),
                'total_credit_hours' => 140, 'revision_before' => $revision, 'revision_after' => $this->tx->revision(),
                'protected_history' => $current['protected_history'], 'marks_changed' => false, 'official_approvals_created' => 0]);
            $this->receipts->put($actor, self::RECEIPT, $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    public function status(User $actor, array $targets, string $id): array
    {
        $this->authorize($actor, $targets);
        if (! Str::isUuid($id)) {
            $this->fail('invalid_operation');
        }
        $saved = $this->receipts->find(self::RECEIPT, strtolower($id));
        if (! $saved) {
            $this->fail('operation_not_found');
        }
        $intent = $saved['value']['intent'];
        $this->checkReceipt($actor, $saved, array_replace($intent, ['manifest_hash' => ApprovedSharedSportsPlan::SHA256, 'targets_hash' => CompletionData::hash($targets)]));

        return $saved['value']['result'];
    }

    public function verify(User $actor, array $targets, string $id): array
    {
        return $this->tx->snapshot(fn () => TransactionSchemaProof::within(function () use ($actor, $targets, $id) {
            $saved = $this->status($actor, $targets, $id);
            $blockers = [];
            try {
                app(CatalogCompletionPublication::class)->assertTarget($actor, ['academic_program_id' => 40,
                    'academic_plan_version_id' => $saved['academic_plan_version_id']], ApprovedSharedSportsPlan::SHA256);
                foreach ($targets['students'] as $expected) {
                    if (AcademicPlanContext::forStudent(Student::withTrashed()->findOrFail($expected['student_id']))->versionId !== $saved['academic_plan_version_id']) {
                        $blockers[] = 'student_assignment_changed:'.$expected['student_id'];
                    }
                }
            } catch (AcademicPlanException $e) {
                $blockers[] = $e->errorCode;
            }
            if (! hash_equals($saved['protected_history'], $this->history())) {
                $blockers[] = 'protected_history_changed';
            }

            return ['status' => $blockers ? 'BLOCKED' : 'VERIFIED', 'operation_id' => strtolower($id), 'blockers' => $blockers,
                'assigned_students' => $saved['assigned_students'], 'academic_plan_version_id' => $saved['academic_plan_version_id'],
                'revision' => $this->tx->revision(), 'writes_performed' => false];
        }));
    }

    private function project(User $actor, array $targets): array
    {
        $manifest = new ApprovedSharedSportsPlan;
        $blockers = [];
        foreach (range(1, 4) as $order) {
            if ((int) DB::table('academic_levels')->where('academic_level_id', $order)->value('level_order') !== $order) {
                $blockers[] = 'advisory_level_context_changed:'.$order;
            }
        }
        foreach ([1, 2] as $order) {
            if ((int) DB::table('semesters')->where('semester_id', $order)->value('semester_order') !== $order) {
                $blockers[] = 'advisory_semester_context_changed:'.$order;
            }
        }
        $placement = AcademicPlacementSchema::inspect();
        if (! $placement['ready']) {
            $blockers[] = 'academic_placement_schema_not_ready:'.$placement['reason'];
        }
        $program = $this->access->programs($actor)->findOrFail(40);
        if ((int) $program->department_id !== 40 || $program->program_code !== 'RU2-ES-TS' || (int) $program->default_academic_plan_version_id !== 16) {
            $blockers[] = 'reviewed_program_context_changed';
        }
        $template = AcademicPlanVersion::where('academic_program_id', 40)->findOrFail(16);
        if ($template->status !== 'approved' || ! $template->fixed_at || (int) $template->source_version_id !== 15
            || $template->calculation_policy !== 'explicit_zero_v1') {
            $blockers[] = 'template_not_fixed_approved';
        }
        $actual = $this->workspace->values($this->plans->versionProjection($actor, $program, $template));
        if (! hash_equals(CompletionData::hash($manifest->data['template_values']), CompletionData::hash($actual))) {
            $blockers[] = 'template_plan_changed';
        }
        if ($placement['ready']) {
            try {
                app(CatalogCompletionPublication::class)->assertTarget($actor, ['academic_program_id' => 40, 'academic_plan_version_id' => 16], ApprovedCatalogManifest::SHA256);
            } catch (AcademicPlanException $e) {
                $blockers[] = $e->errorCode;
            }
        }
        $source = AcademicPlanVersion::where('academic_program_id', 40)->findOrFail(15);
        if ($source->status !== 'transitional' || ! $source->fixed_at || (int) $source->total_credit_hours !== 147
            || $source->calculation_policy !== 'legacy' || $source->source_version_id !== null || ProgramCourse::where('academic_plan_version_id', 15)->exists()
            || DB::table('academic_requirement_groups')->where('academic_plan_version_id', 15)->exists()) {
            $blockers[] = 'historical_source_changed';
        }
        $live = app(ScientificCourseAccess::class)->courses($actor)->whereIn('course_id', array_column($manifest->data['origins'], 'course_id'))->get()->keyBy('course_id');
        foreach ($manifest->data['origins'] as $expected) {
            $course = $live->get($expected['course_id']);
            if (! $course || ! hash_equals(CompletionData::hash($expected), CompletionData::hash(SharedMarkAuthority::course($course->getAttributes())))) {
                $blockers[] = 'approved_course_changed:'.$expected['course_id'];
            }
        }
        foreach ($targets['students'] as $expected) {
            $student = Student::withTrashed()->findOrFail($expected['student_id']);
            if ($student->student_number !== $expected['student_number'] || AcademicPlanContext::forStudent($student)->versionId !== 15) {
                $blockers[] = 'reviewed_student_context_changed:'.$expected['student_id'];
            }
        }
        $rows = $this->plans->catalogCompletionStudentReadiness($actor, 40, array_column($targets['students'], 'student_id'));
        foreach ($rows as $row) {
            foreach ($row['blockers'] as $reason) {
                $blockers[] = 'student:'.$row['student_id'].':'.$reason;
            }
        }

        return ['contract' => self::REVIEW, 'status' => $blockers ? 'BLOCKED' : 'REVIEW_REQUIRED', 'expected_revision' => $this->tx->revision(),
            'total_credit_hours' => 140, 'counts' => ['students' => count($rows), 'memberships' => count($manifest->data['courses']),
                'historical_settled_registrations' => array_sum(array_column(array_column($rows, 'registration_readiness'), 'historical_settled_registrations')),
                'blocking_registrations' => array_sum(array_column(array_column($rows, 'registration_readiness'), 'blocking_registrations'))],
            'manifest_hash' => ApprovedSharedSportsPlan::SHA256, 'targets_hash' => CompletionData::hash($targets),
            'requirements' => $manifest->data['requirements'], 'source_version_id' => 15, 'template_version_id' => 16,
            'source_rows' => count($manifest->data['source']['rows']), 'memberships' => count($manifest->data['courses']),
            'historical_source_fingerprint' => CatalogCompletionPublication::sourceFingerprint(15),
            'protected_history' => $this->history(), 'placement_schema' => $placement, 'students' => $rows,
            'blockers' => array_values(array_unique($blockers)), 'writes_performed' => false];
    }

    private function authorize(User $actor, array $targets): void
    {
        foreach ([ScientificProgramAccess::PLANS, ScientificProgramAccess::APPROVE, ScientificProgramAccess::ASSIGN] as $permission) {
            $this->access->authorize($actor, $permission);
        }
        AcademicPlanContext::assertReady();
        if (($targets['contract'] ?? null) !== 'alrowad.sports-assignment-read-review.v1' || ($targets['academic_program_id'] ?? null) !== 40
            || ($targets['from_version_id'] ?? null) !== 15 || ($targets['to_version_id'] ?? null) !== 16 || count($targets['students'] ?? []) < 1 || count($targets['students']) > 50) {
            $this->fail('targets_invalid');
        }
        $ids = [];
        foreach ($targets['students'] as $row) {
            if (! is_int($row['student_id'] ?? null) || ! is_string($row['student_number'] ?? null) || trim($row['student_number']) === '' || isset($ids[$row['student_id']])) {
                $this->fail('targets_invalid');
            }
            $ids[$row['student_id']] = true;
        }
        $this->access->programs($actor)->findOrFail(40);
        abort_unless(Student::withTrashed()->where('academic_program_id', 40)->whereIn('student_id', array_keys($ids))->count() === count($ids), 403);
    }

    private function history(): string
    {
        $hash = hash_init('sha256');
        foreach (['students', 'student_course_registrations', 'student_course_results', 'student_grade_components', 'course_offerings',
            'grade_approvals', 'grade_part_approvals', 'grade_part_approval_events', 'grade_audit_logs', 'student_academic_terms',
            'student_course_incomplete_cases', 'student_course_incomplete_events', 'student_progression_decisions', 'student_graduation_decisions',
            'registration_credit_evidence', 'plan_course_credit_evidence', 'historical_exam_work_items', 'historical_exam_outcomes'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            hash_update($hash, $table);
            foreach (DB::table($table)->orderBy($columns[0])->cursor() as $row) {
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
            }
        }
        foreach ([15, 16] as $version) {
            hash_update($hash, CatalogCompletionPublication::sourceFingerprint($version));
        }

        return hash_final($hash);
    }

    private function checkReceipt(User $actor, array $saved, array $intent): void
    {
        abort_unless((int) $saved['actor_id'] === (int) $actor->getKey(), 403);
        if (! hash_equals(CompletionData::hash($saved['value']['intent']), CompletionData::hash($intent))) {
            $this->fail('request_mismatch');
        }
    }

    private function fail(string $code): never
    {
        throw AcademicPlanException::conflict('shared_sports_'.$code, 'The approved plan/assignment context changed ('.$code.'); preserve the review and explicitly inspect current state.');
    }
}
