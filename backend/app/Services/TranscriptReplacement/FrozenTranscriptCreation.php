<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData as Data;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Additional approval for transcript-only creations. No change to enrolment or current status. */
final class FrozenTranscriptCreation
{
    public const DECISION = 'create-reviewed-frozen-transcript-history-preserve-status.v1';

    /** Commit to the unbound row before the transaction allocates its registration ID. */
    public static function binding(array $proof): string
    {
        if (($proof['frozen_decision'] ?? null) !== self::DECISION
            || ($proof['preserve_status'] ?? null) !== true || ($proof['student_state'] ?? null) !== 'frozen'
            || ($proof['action'] ?? null) !== 'create' || ! in_array($proof['mode'] ?? null, ['standard', 'single'], true)
            || ! is_int($proof['plan'] ?? null) || $proof['plan'] < 1
            || ! is_int($proof['membership'] ?? null) || $proof['membership'] < 1
            || ! is_string($proof['enrollment_date'] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $proof['enrollment_date'])
            || ! is_numeric($proof['source_cells']['J']['value'] ?? null)
            || ($proof['mode'] === 'single' && Data::text($proof['source_cells']['K']['value'] ?? null) !== '-')) {
            throw new InvalidArgumentException('invalid_frozen_transcript_creation');
        }
        // The normal recovery validation binds these four fields after creation.
        unset($proof['review_hash'], $proof['context_hash'], $proof['registration_hash'], $proof['registration_id']);

        return Data::hash($proof);
    }

    public static function matchesReview(array $proof, array $review): bool
    {
        $row = $proof['source_row'] ?? null;

        return is_int($row) && $row >= 2 && ($review['frozen_decision'] ?? null) === self::DECISION
            && ($review['frozen_targets'][$row] ?? null) === self::binding($proof);
    }

    public static function matchesCreation(array $proof, array $review, array $registration, object $student, string $operation, int $actor): bool
    {
        if (! self::matchesReview($proof, $review)
            || $registration['notes'] !== 'Reviewed frozen transcript (entry date only) '.$operation
            || (int) $registration['registered_by_user_id'] !== $actor
            || (int) $registration['academic_plan_version_id'] !== $proof['plan']
            || (int) $registration['plan_program_course_id'] !== $proof['membership']
            || $student->enrollment_date !== $proof['enrollment_date']) {
            return false;
        }
        $year = DB::table('academic_years')->where('academic_year_id', $proof['academic_year_id'])->lockForUpdate()->first();
        if (! $year || ! $year->end_date || $student->enrollment_date > $year->end_date) {
            return false;
        }

        $plans = DB::table('student_academic_plan_assignments')
            ->where('student_id', $student->student_id)->where('current_slot', 1)->whereNull('ended_at')
            ->lockForUpdate()->get();
        if ($plans->count() !== 1 || (int) $plans->first()->academic_program_id !== $proof['academic_program_id']
            || (int) $plans->first()->academic_plan_version_id !== $proof['plan']) {
            return false;
        }

        $members = DB::table('program_courses')->where('academic_program_id', $proof['academic_program_id'])
            ->where('academic_plan_version_id', $proof['plan'])->where('course_id', $proof['course_id'])
            ->where('is_active', 1)->lockForUpdate()->pluck('program_course_id');

        return $members->count() === 1 && (int) $members->first() === $proof['membership'];
    }
}
