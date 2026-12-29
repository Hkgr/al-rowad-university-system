<?php

namespace App\Services\TranscriptReplacement;

use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\ReviewedPriorityTranscript;
use App\Support\SharedExaminationOutcome as Outcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator-only reconciliation of closed attempts. The caller owns the locked catalogue transaction. */
trait ImportsReconciledAttempts
{
    public const RECONCILIATION = 'closed-attempt-reconciliation.v1';

    public function recordReconciledAttempt(User $actor, string $operation, string $reviewHash, int $sourceRow): array
    {
        $this->reset->authorize($actor);
        if (! $actor->isSuperAdmin() || DB::transactionLevel() < 1 || ! Str::isUuid($operation)) {
            $this->fail('reconciliation_transaction_required');
        }
        $receipt = $this->receipts->find('shared_marks_start', $operation);
        $review = $receipt['value']['review'] ?? [];
        $p = $review['proofs'][$sourceRow] ?? [];
        $c = $p['context'] ?? [];
        if (($receipt['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['contract'] ?? null) !== self::RECONCILIATION
            || ($review['status'] ?? null) !== 'REVIEW_REQUIRED'
            || Data::hash($review) !== $reviewHash
            || ($receipt['value']['review_hash'] ?? null) !== $reviewHash
            || $this->receipts->find('shared_marks_result', $operation)
            || ($review['selection_hash'] ?? null) !== ($p['approved_selection_hash'] ?? null)
            || ($review['evidence_review_hash'] ?? null) !== ($p['evidence_review_hash'] ?? null)
            || ($p['source_row'] ?? null) !== $sourceRow || $sourceRow < 2
            || ! array_key_exists('registration_id', $c) || isset($p['review_hash'])) {
            $this->fail('reconciliation_review_mismatch');
        }
        $created = $c['registration_id'] === null;
        $equivalence = ($p['contract'] ?? null) === Outcome::EQUIVALENCE_SOURCE;
        $sid = $c['student_id'];
        $oid = $p['offering_id'];
        $cid = $c['course_id'];
        $student = DB::table('students')->where('student_id', $sid)->whereNull('deleted_at')->lockForUpdate()->sole();
        $offering = DB::table('course_offerings')->where('course_offering_id', $oid)->lockForUpdate()->sole();
        $course = DB::table('courses')->where('course_id', $cid)->lockForUpdate()->sole();
        $approval = DB::table('grade_approvals as ga')->join('approval_statuses as a', 'a.approval_status_id', '=', 'ga.approval_status_id')
            ->where('ga.course_offering_id', $oid)->lockForUpdate()->sole(['ga.grade_approval_id', 'a.status_code', 'a.is_active']);
        $pid = $c['academic_program_id'];
        $year = DB::table('academic_years')->where('academic_year_id', $c['academic_year_id'])->value('year_name');
        $term = DB::table('semesters')->where('semester_id', $c['semester_id'])->value('semester_order');
        $membership = DB::table('program_courses')->where('course_id', $cid)->where('academic_program_id', $pid)
            ->where('academic_plan_version_id', $p['plan_version'])->where('is_active', 1)->lockForUpdate()->sole();
        if (($created && ! $equivalence) || $offering->status !== 'closed'
            || (int) $offering->course_id !== $cid || (int) $offering->academic_program_id !== $pid
            || (int) $offering->academic_year_id !== $c['academic_year_id'] || (int) $offering->semester_id !== $c['semester_id']
            || (int) $student->academic_program_id !== $pid || SharedMarkAuthority::number($student->student_number) !== $p['student_number']
            || DB::table('students')->where('student_number', $student->student_number)->count() !== 1
            || ! DB::table('student_statuses')->where('student_status_id', $student->student_status_id)->where('status_code', 'active')->exists()
            || (int) $membership->program_course_id !== $p['membership']
            || (int) $term !== $p['semester_order'] || $year !== $p['calendar_year']
            || ($p['year'] ?? null) !== ($p['contract'] === ReviewedPriorityTranscript::SOURCE ? Data::year($year) : $year)
            || ! $approval->is_active || (int) $approval->grade_approval_id !== $p['approval_id']
            || $approval->status_code !== ($created ? 'approved' : 'returned_for_correction') || $p['approval'] !== $approval->status_code
            || Data::hash(SharedMarkAuthority::course((array) $course)) !== Data::hash($p['approved_course']['expected'])) {
            $this->fail('reconciliation_changed');
        }
        $this->checkOtherAttempts($p);
        $now = now('UTC')->format('Y-m-d H:i:s');
        if ($created) {
            $scope = $this->contexts->manualRecordingBatchForRoot($actor, [$c]);
            $key = implode(':', [$sid, $cid, $c['academic_year_id'], $c['semester_id']]);
            $assignment = DB::table('student_academic_plan_assignments')->where('student_id', $sid)
                ->where('current_slot', 1)->whereNull('ended_at')->lockForUpdate()->get();
            if ($scope['errors'] || ! isset($scope['contexts'][$key])
                || $assignment->count() !== ($p['plan_version'] === null ? 0 : 1)
                || ($assignment->first()->academic_plan_version_id ?? null) !== $p['plan_version']) {
                $this->fail('reconciliation_plan_changed');
            }
            $completed = DB::table('registration_statuses')->where('status_code', 'completed')->where('is_active', 1)->sole();
            $c['registration_id'] = (int) DB::table('student_course_registrations')->insertGetId([
                'student_id' => $sid, 'course_offering_id' => $oid, 'registered_by_user_id' => $actor->getKey(),
                'registration_date' => substr($now, 0, 10), 'registration_status_id' => $completed->registration_status_id,
                'academic_plan_version_id' => $p['plan_version'], 'plan_program_course_id' => $p['plan_version'] ? $p['membership'] : null,
                'notes' => 'Reviewed historical equivalence (entry date only) '.$operation, 'created_at' => $now, 'updated_at' => $now,
            ], 'student_course_registration_id');
        }
        $rid = $c['registration_id'];
        $row = StudentCourseRegistration::whereKey($rid)->lockForUpdate()->sole();
        $hash = Data::hash($row->getAttributes());
        if ((! $created && $hash !== $p['registration_hash']) || (int) $row->student_id !== $sid || (int) $row->course_offering_id !== $oid
            || $row->academic_plan_version_id !== $p['plan_version'] || $row->plan_program_course_id !== ($p['plan_version'] ? $p['membership'] : null)
            || $row->result_status_id !== null || ! in_array($p['registration_state'], ['registered', 'completed'], true)
            || ! DB::table('registration_statuses')->where('registration_status_id', $row->registration_status_id)
                ->where('status_code', $p['registration_state'])->where('is_active', 1)->exists()) {
            $this->fail('reconciliation_registration_changed');
        }
        $this->assertExistingAttemptScope($actor, $c, $oid, false);
        HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
        foreach ([HistoricalExamSchema::WORK, HistoricalExamSchema::CREDITS] as $table) {
            if (DB::table($table)->where('student_course_registration_id', $rid)->exists()) {
                $this->fail('reconciliation_evidence_exists');
            }
        }
        $intent = ReconciledAttempt::intent($p, $rid, $hash, $reviewHash);
        $result = $this->record($actor, $p['approved_selection_hash'], $p['workbook_sha256'], $intent, $operation, $reviewHash, $now);
        $result['created_registration'] = $created;

        return $result;
    }

    private function checkOtherAttempts(array $p): void
    {
        $c = $p['context'];
        $others = DB::table('student_course_registrations as sr')->join('course_offerings as co', 'co.course_offering_id', '=', 'sr.course_offering_id')
            ->join('registration_statuses as rs', 'rs.registration_status_id', '=', 'sr.registration_status_id')
            ->leftJoin('student_course_results as m', 'm.student_course_registration_id', '=', 'sr.student_course_registration_id')
            ->where('sr.student_id', $c['student_id'])->where('co.course_id', $c['course_id'])
            ->when($c['registration_id'], fn ($q, $id) => $q->where('sr.student_course_registration_id', '<>', $id))
            ->lockForUpdate()->get(['sr.student_course_registration_id as id', 'co.academic_year_id as year_id',
                'co.semester_id', 'rs.status_code', 'm.final_mark']);
        $repeat = $p['later_attempt'] ?? null;
        foreach ($others as $other) {
            if ($other->year_id === $c['academic_year_id'] && $other->semester_id === $c['semester_id']) {
                $this->fail('reconciliation_duplicate');
            }
            if ($other->status_code === 'dropped' && $other->final_mark === null) {
                continue;
            }
            if (! $repeat || $other->id !== $repeat['id'] || $other->final_mark === null
                || $p['contract'] !== ReviewedPriorityTranscript::SOURCE || (float) $other->final_mark !== (float) $repeat['mark']
                || $other->semester_id !== $c['semester_id']
                || Data::year(DB::table('academic_years')->where('academic_year_id', $other->year_id)->value('year_name')) !== $repeat['year']) {
                $this->fail('reconciliation_repeat_changed');
            }
            $repeat = null;
        }
        if ($repeat !== null) {
            $this->fail('reconciliation_later_attempt_missing');
        }
    }
}
