<?php

namespace App\Services\TranscriptReplacement;

use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Support\HistoricalExamSchema;
use App\Support\HistoricalOutcomeGuard;
use App\Support\ReviewedPriorityTranscript as Recovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator only. The caller locks the catalogue and persists the reviewed manifest in this transaction. */
trait ImportsTranscriptRecovery
{
    public function recordPriorityRecovery(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        $this->reset->authorize($actor);
        $context = $intent['context'] ?? [];
        $proof = $intent['secondary_supplement'] ?? [];
        $rid = $context['registration_id'] ?? null;
        if (DB::transactionLevel() < 1 || ! Str::isUuid($operation) || ! is_int($rid)
            || ($proof['review_hash'] ?? null) !== $reviewHash
            || Data::hash($intent) !== Data::hash(Recovery::intent($context, $proof))) {
            $this->fail('priority_review_required');
        }
        $envelope = $this->receipts->find('shared_marks_start', $operation);
        $batch = $envelope['value'] ?? [];
        if (($envelope['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($envelope['operation_id'] ?? null) !== $operation
            || ($batch['contract'] ?? null) !== Recovery::SOURCE
            || ($batch['decision'] ?? null) !== Recovery::AUTHORITY
            || ($batch['review_hash'] ?? null) !== $reviewHash
            || ($batch['selection_hash'] ?? null) !== $proof['approved_selection_hash']
            || ($batch['source_hash'] ?? null) !== $proof['workbook_sha256']
            || ($batch['primary_hash'] ?? null) !== $proof['primary_source_sha256']
            || ($batch['authority_hash'] ?? null) !== $proof['primary_authority_hash']
            || ($batch['primary_rows_hash'] ?? null) !== $proof['primary_rows_hash']
            || ($batch['actions'][$rid] ?? null) !== $proof['action']
            || Data::hash($batch['review'] ?? []) !== $reviewHash
            || ($batch['review']['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($batch['review']['selection'] ?? null) !== $batch['selection_hash']
            || ($batch['row_hashes'][$rid] ?? null) !== Data::hash($intent)) {
            $this->fail('priority_receipt_mismatch');
        }
        $r = StudentCourseRegistration::whereKey($rid)->lockForUpdate()->sole();
        $student = DB::table('students')->where('student_id', $r->student_id)->whereNull('deleted_at')->lockForUpdate()->sole();
        $offering = DB::table('course_offerings')->where('course_offering_id', $r->course_offering_id)->sole();
        $course = DB::table('courses')->where('course_id', $offering->course_id)->sole();
        $approval = DB::table('grade_approvals as ga')->join('approval_statuses as ast', 'ast.approval_status_id', '=', 'ga.approval_status_id')
            ->where('ga.course_offering_id', $r->course_offering_id)->where('ast.is_active', 1)->sole(['ga.grade_approval_id', 'ast.status_code']);
        $statuses = DB::table('registration_statuses')->where('is_active', 1)->pluck('status_code', 'registration_status_id');
        $restore = $proof['action'] === 'restore';
        $current = $statuses->get($r->registration_status_id);
        $frozen = array_key_exists('frozen_decision', $batch['review']) || array_key_exists('frozen_decision', $proof);
        $state = DB::table('student_statuses')->where('student_status_id', $student->student_status_id)
            ->lockForUpdate()->value('status_code');
        if ($state !== ($frozen ? 'frozen' : 'active')
            || ($frozen && ! FrozenTranscriptCreation::matchesCreation(
                $proof, $batch['review'], $r->getAttributes(), $student, $operation, (int) $actor->getKey()
            ))) {
            $this->fail('priority_student_scope_changed');
        }
        if (! in_array($current, $restore ? ['dropped'] : ($proof['action'] === 'create' ? ['completed'] : ['registered', 'completed']), true)
            || $r->result_status_id !== null || Data::hash($r->getAttributes()) !== ($proof['registration_hash'] ?? null)
            || (int) $student->student_id !== $context['student_id'] || (int) $student->academic_program_id !== $context['academic_program_id']
            || SharedMarkAuthority::number($student->student_number) !== $proof['student_number']
            || (int) $r->course_offering_id !== $proof['offering_id'] || $offering->status !== 'closed'
            || (int) $offering->academic_program_id !== $context['academic_program_id']
            || (int) $offering->semester_id !== $context['semester_id'] || (int) $offering->academic_year_id !== $context['academic_year_id']
            || Data::year(DB::table('academic_years')->where('academic_year_id', $offering->academic_year_id)->value('year_name')) !== $proof['year']
            || (int) DB::table('semesters')->where('semester_id', $offering->semester_id)->value('semester_order') !== $proof['semester_order']
            || Data::hash(SharedMarkAuthority::course((array) $course)) !== Data::hash($proof['approved_course']['expected'])
            || (int) $approval->grade_approval_id !== ($proof['approval_id'] ?? null) || $approval->status_code !== $proof['approval']
            || DB::table('student_course_registrations as sr')->join('course_offerings as co', 'co.course_offering_id', '=', 'sr.course_offering_id')
                ->where('sr.student_id', $student->student_id)->where('co.course_id', $course->course_id)
                ->where('sr.student_course_registration_id', '<>', $rid)->exists()) {
            $this->fail('priority_target_changed');
        }
        HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
        foreach ([HistoricalExamSchema::WORK, HistoricalExamSchema::CREDITS] as $table) {
            if (DB::table($table)->where('student_course_registration_id', $rid)->exists()) {
                $this->fail('priority_evidence_exists');
            }
        }
        $completed = $statuses->search('completed', true);
        if (! $completed || ($restore && ($batch['void_proofs'][$rid]['after'] ?? null) !== $proof['registration_hash'])) {
            $this->fail('priority_restore_not_authorized');
        }

        return $this->record($actor, $batch['selection_hash'], $batch['source_hash'], $intent, $operation,
            $reviewHash, now('UTC')->format('Y-m-d H:i:s'), $restore ? (int) $completed : null);
    }
}
