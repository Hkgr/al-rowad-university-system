<?php

namespace App\Support;

use App\Models\StudentCourseRegistration;
use Illuminate\Support\Collection;

/**
 * One weighted average for every current transcript, period and consumer.
 * Callers supply officially eligible attempts and the existing outcome evaluator.
 * No workbook source, UI switch or historical snapshot can select another policy.
 */
final class TranscriptGpaPolicy
{
    /** @return Collection<int, array{registration: StudentCourseRegistration, evaluation: array}> */
    public static function select(Collection $registrations, callable $evaluate): Collection
    {
        return $registrations
            ->map(fn (StudentCourseRegistration $registration): array => [
                'registration' => $registration,
                'evaluation' => $evaluate($registration),
            ])
            ->groupBy(function (array $attempt): string {
                $registration = $attempt['registration'];
                $courseId = $registration->courseOffering?->course_id;

                // A missing relationship must not merge unrelated registrations.
                return $courseId === null ? 'registration:'.$registration->getKey() : 'course:'.$courseId;
            })
            ->map(function (Collection $attempts): array {
                $included = $attempts->filter(fn (array $attempt): bool => $attempt['evaluation']['included']);
                if ($included->isEmpty()) {
                    return $attempts->sortByDesc(fn (array $attempt): int => (int) $attempt['registration']->getKey())->first();
                }

                // Retained marks cannot turn an official F/Z into passing points.
                // The final identity tie-break matches the SQL report projection.
                return $included->sortByDesc(fn (array $attempt): array => [
                    $attempt['evaluation']['grade_points'],
                    $attempt['registration']->studentCourseResult?->final_mark ?? 0,
                    (int) $attempt['registration']->getKey(),
                ])->first();
            })
            ->values();
    }

    /** @return array{gpa: ?float, included_credit_hours: int, included_courses_count: int, total_grade_points: float} */
    public static function summarize(Collection $selected): array
    {
        $hours = 0;
        $weighted = 0.0;
        $count = 0;
        foreach ($selected as $attempt) {
            $evaluation = $attempt['evaluation'];
            if (! $evaluation['included']) continue;
            $hours += $evaluation['credit_hours'];
            $weighted += $evaluation['grade_points'] * $evaluation['credit_hours'];
            $count++;
        }

        return [
            'gpa' => $hours > 0 ? round($weighted / $hours, 2) : null,
            'included_credit_hours' => $hours,
            'included_courses_count' => $count,
            'total_grade_points' => round($weighted, 2),
        ];
    }

    /** SQL counterpart for the existing per-student, best-attempt report rows. */
    public static function weightedAverageSql(string $points, string $hours): string
    {
        foreach ([$points, $hours] as $column) {
            if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.]*\z/', $column)) {
                throw new \InvalidArgumentException('GPA columns must be server-owned identifiers.');
            }
        }

        return "1.0 * SUM($points * $hours) / NULLIF(SUM($hours), 0)";
    }
}
