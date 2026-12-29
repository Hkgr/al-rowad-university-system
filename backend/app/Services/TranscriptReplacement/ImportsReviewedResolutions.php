<?php

namespace App\Services\TranscriptReplacement;

use App\Models\Course;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Support\ReviewedExamMaximum;
use App\Support\ReviewedTranscriptResolution;
use Illuminate\Support\Facades\DB;

trait ImportsReviewedResolutions
{
    /** Operator-only resolution of reviewed existing attempts. No new registrations or reactivation. */
    public function recordTranscriptResolution(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, ReviewedTranscriptResolution::SOURCE);
    }

    public function recordReviewedExamMaximum(User $actor, array $intent, string $operation, string $reviewHash): array
    {
        return $this->recordReviewedRow($actor, $intent, $operation, $reviewHash, ReviewedExamMaximum::SOURCE);
    }

    private function assertResolutionTarget(User $actor, array $intent, array $batch, bool $examMaximum): void
    {
        $policy = $examMaximum ? ReviewedExamMaximum::class : ReviewedTranscriptResolution::class;
        $p = $intent['secondary_supplement'];
        $c = $intent['context'];
        $id = $c['registration_id'];
        $review = $batch['review'] ?? [];
        if (($batch['operator_decision'] ?? null) !== $policy::AUTHORITY
            || ($review['contract'] ?? null) !== $policy::SOURCE
            || ($review['decision'] ?? null) !== $policy::AUTHORITY
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['selection_hash'] ?? null) !== $batch['selection_hash']
            || CompletionData::hash($review) !== $batch['review_hash']
            || ($review['evidence_review_hash'] ?? null) !== ($p['evidence_review_hash'] ?? null)
            || ! isset($review['proofs'][$id]) || ! isset($p['review_hash'])
            || CompletionData::hash($review['proofs'][$id]) !== CompletionData::hash(array_diff_key($p, ['review_hash' => true]))
            || CompletionData::hash($policy::intent($c, $p)) !== CompletionData::hash($intent)) {
            $this->fail('resolution_not_reviewed');
        }
        $r = StudentCourseRegistration::whereKey($id)->lockForUpdate()->sole();
        $student = Student::whereKey($c['student_id'])->lockForUpdate()->sole();
        $course = Course::whereKey($c['course_id'])->lockForUpdate()->sole();
        if (CompletionData::hash($r->getAttributes()) !== $p['registration_hash']
            || DB::table('students')->where('student_number', $student->student_number)->count() !== 1
            || CompletionData::hash(SharedMarkAuthority::course($course->getAttributes())) !== CompletionData::hash($p['approved_course']['expected'])
            || DB::table('academic_years')->where('academic_year_id', $c['academic_year_id'])->value('year_name') !== $p['year']
            || (int) DB::table('semesters')->where('semester_id', $c['semester_id'])->value('semester_order') !== $p['semester_order']
            || ! DB::table('grade_approvals')->where('course_offering_id', $p['offering_id'])->where('grade_approval_id', $p['approval_id'])->exists()
            || DB::table('student_course_registrations as sr')->join('course_offerings as co', 'sr.course_offering_id', '=', 'co.course_offering_id')
                ->where('sr.student_id', $c['student_id'])->where('co.course_id', $c['course_id'])
                ->when($examMaximum, fn ($query) => $query
                    ->where('co.academic_year_id', $c['academic_year_id'])->where('co.semester_id', $c['semester_id']))
                ->where('sr.student_course_registration_id', '<>', $id)->exists()) {
            $this->fail('resolution_context_changed');
        }
        $this->assertExistingAttemptScope($actor, $c, $p['offering_id'], false);
    }
}
