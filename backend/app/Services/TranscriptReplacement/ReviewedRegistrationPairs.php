<?php

namespace App\Services\TranscriptReplacement;

use App\Models\StudentCourseRegistration;
use App\Services\AcademicPlanContext;
use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\SupplementaryExamTargetGuard;
use Illuminate\Support\Facades\DB;

/** A single student's reviewed cross-programme pairs. No global cancellation filter. */
final class ReviewedRegistrationPairs
{
    public const REVIEW = 'shared-registration-pairs.review.v1';

    public const DECISION = 'keep_completed_home_attempt_drop_empty_foreign_duplicate_record_primary_once';

    public function __construct(private SharedMarkProjection $projection) {}

    public function project(array $study, array $bundle, array $authority, array $state, array $enrolment): array
    {
        $pairs = $study['details'] ?? [];
        if (($study['contract'] ?? null) !== 'remaining-pair-review.v1' || ($study['status'] ?? null) !== 'ACADEMIC_DECISION_REQUIRED'
            || ($study['review_flags'] ?? null) !== [] || ($study['write_authorized'] ?? null) !== false
            || ! is_array($pairs) || ! array_is_list($pairs) || ! $pairs || count($pairs) > ExperimentalRegistrationReview::MAX_TARGETS
            || count(array_unique(array_column($pairs, 'student_id'))) !== 1) {
            ExperimentalRegistrationReview::fail('pair_study_invalid');
        }
        $studentId = $pairs[0]['student_id'];
        $student = array_column($state['students'], null, 'student_id')[$studentId] ?? null;
        $assignment = DB::table('student_academic_plan_assignments')->where('student_id', $studentId)->where('current_slot', 1)->get();
        if (! $student || ($student['deleted_at'] ?? null) !== null
            || DB::table('student_statuses')->where('student_status_id', $student['student_status_id'])->value('status_code') !== 'active'
            || in_array(SharedMarkAuthority::number($student['student_number']), array_column($enrolment, 'student_number'), true)
            || $assignment->count() !== 1 || $study['assignment_hash'] !== CompletionData::hash((array) $assignment->sole())
            || ($assignment->sole()->ended_at ?? null) !== null || (int) $assignment->sole()->academic_program_id !== (int) $student['academic_program_id']) {
            ExperimentalRegistrationReview::fail('pair_student_or_assignment_changed');
        }
        $programme = (int) $student['academic_program_id'];
        $plan = AcademicPlanContext::fixed($programme, (int) $assignment->sole()->academic_plan_version_id);
        $regs = array_column($state['student_course_registrations'], null, 'student_course_registration_id');
        $offerings = array_column($state['course_offerings'], null, 'course_offering_id');
        $courses = array_column($state['courses'], null, 'course_id');
        $statuses = array_column($state['registration_statuses'], 'status_code', 'registration_status_id');
        $components = collect($state['student_grade_components'])->groupBy('student_course_registration_id');
        $drops = $seen = $rows = $subjects = [];
        foreach ($pairs as $pair) {
            $cid = $pair['course_id'];
            $member = $plan->membership($cid);
            if (! $member || isset($subjects[$cid]) || isset($rows[$pair['row']]) || $pair['review_flags'] !== []
                || $pair['programme'] !== $programme || $pair['student_id'] !== $studentId || $pair['registration'] !== $pair['aligned']
                || empty($courses[$cid]['is_active']) || CompletionData::hash(SharedMarkAuthority::course($courses[$cid])) !== CompletionData::hash($pair['target'])) {
                ExperimentalRegistrationReview::fail('pair_membership_or_subject_changed');
            }
            $subjects[$cid] = true;
            $rows[$pair['row']] = $pair;
            $periods = [];
            foreach (['aligned' => 'completed', 'other' => 'registered'] as $role => $status) {
                $id = $pair[$role];
                $leg = $pair['context'][$role];
                $r = $regs[$id] ?? null;
                $oid = $leg['offering_id'];
                $o = $offerings[$oid] ?? null;
                $marks = $components->get($id, collect())->sortBy('student_grade_component_id')->values();
                if (! is_int($id) || isset($seen[$id]) || ! $r || ! $o || $o['status'] !== 'closed'
                    || $leg['registration_hash'] !== CompletionData::hash($r) || $leg['registration_status'] !== $status
                    || $statuses[$r['registration_status_id']] !== $status || $r['result_status_id'] !== null
                    || (int) $r['student_id'] !== $studentId || (int) $r['course_offering_id'] !== $oid || (int) $o['course_id'] !== $cid
                    || (int) $r['academic_plan_version_id'] !== $plan->versionId || (int) $r['plan_program_course_id'] !== (int) $member->getKey()
                    || (int) $o['academic_program_id'] !== $leg['programme'] || $leg['programme'] < 1
                    || ($leg['programme'] === $programme) !== ($role === 'aligned')
                    || $marks->contains(fn ($m) => $m['mark'] !== null) || CompletionData::hash($marks->all()) !== $leg['components_hash']
                    || ExperimentalRegistrationCorrectionEvidence::hasCorrection($id)) {
                    ExperimentalRegistrationReview::fail('pair_registration_changed');
                }
                $roster = StudentCourseRegistration::where('course_offering_id', $oid)->academicAttempts(false)
                    ->orderBy('student_course_registration_id')->pluck('student_course_registration_id')->map(fn ($v) => (int) $v)->all();
                $approvals = DB::table('grade_approvals as g')->join('approval_statuses as s', 's.approval_status_id', '=', 'g.approval_status_id')
                    ->where('g.course_offering_id', $oid)->where('s.is_active', 1)->pluck('s.status_code')->all();
                if ($approvals !== ['returned_for_correction'] || ! in_array($id, $roster, true)
                    || count($roster) !== $leg['roster_size'] || CompletionData::hash($roster) !== $leg['roster_hash']) {
                    ExperimentalRegistrationReview::fail('pair_approval_or_roster_changed');
                }
                IncompleteOutcomeGuard::assertOrdinaryWrite($id);
                HistoricalOutcomeGuard::assertOrdinaryWrite($id);
                SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable($id);
                SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsReadable([$oid]);
                $seen[$id] = true;
                $periods[$role] = [(int) $o['academic_year_id'], (int) $o['semester_id']];
            }
            if ($periods['aligned'] !== $periods['other'] || $pair['offering'] !== $pair['context']['aligned']['offering_id']) {
                ExperimentalRegistrationReview::fail('pair_period_changed');
            }
            $id = $pair['other'];
            IncompleteOutcomeGuard::assertRegistrationTransition($id, 'dropped');
            SupplementaryExamTargetGuard::assertAvailable($id);
            SupplementaryExamTargetGuard::assertFixedRosterAvailable($id);
            $drops[$id] = ['registration_id' => $id, 'before' => $regs[$id], 'components_hash' => $pair['context']['other']['components_hash'],
                'classification' => 'EMPTY_FOREIGN_PROGRAMME_DUPLICATE', 'retained_id' => $pair['aligned']];
        }

        // Only this projection omits these exact empty duplicates. Any third attempt
        // (including a dropped one) still participates in the ordinary ambiguity check.
        $state['student_course_registrations'] = array_values(array_diff_key($regs, $drops));
        $proposal = $this->projection->build($bundle, $state, $authority);
        $selected = [];
        foreach ($proposal['intents'] as $row) {
            $pair = $rows[$row['source_reference']['row']] ?? null;
            if (! $pair) {
                continue;
            }
            $id = $pair['aligned'];
            $c = $row['context'];
            $exam = $row['examination_cents'];
            if (isset($selected[$id]) || $row['selection'] !== 'SELECTED_WHOLE_SOURCE_ROW' || $row['blockers'] !== []
                || count($row['source_attempts'] ?? []) !== 1 || $row['source_row_hash'] !== $pair['row_hash']
                || $row['source_code'] !== $pair['code'] || $row['target']['course_code'] !== $pair['code']
                || $row['target']['credit_basis'] !== 'source_plan' || $row['target']['credit_hours'] !== $pair['credit_hours']
                || $row['target']['credit_hours'] !== $pair['target']['credit_hours']
                || $c['registration_id'] !== $id || $c['student_id'] !== $studentId || $c['course_id'] !== $pair['course_id']
                || $c['academic_program_id'] !== $programme || $row['source_year'] !== $pair['year']
                || $row['study_period']['semester_in_study_year'] !== $pair['semester']
                || $row['outcome'] !== 'passed' || ! is_int($exam) || ! is_int($row['coursework_cents'])
                || ExamProjection::cents($row['source_values']['examinations']['regular']) !== $exam
                || $row['coursework_cents'] !== $pair['coursework_cents'] || $row['total_cents'] !== $pair['total'] * 100
                || $row['total_cents'] !== $row['coursework_cents'] + $exam) {
                ExperimentalRegistrationReview::fail('pair_source_or_attempt_changed');
            }
            $selected[$id] = $row;
        }
        if (count($selected) !== count($pairs)) {
            ExperimentalRegistrationReview::fail('pair_source_incomplete');
        }

        return ['drops' => $drops, 'selected' => $selected];
    }
}
