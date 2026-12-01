<?php

namespace Tests\Unit;

use App\Models\CourseOffering;
use App\Models\StudentCourseRegistration;
use App\Models\StudentCourseResult;
use App\Support\TranscriptGpaPolicy;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class TranscriptGpaPolicyTest extends TestCase
{
    public function test_equal_mark_tie_is_deterministic_with_the_selected_attempts_own_credits(): void
    {
        $older = $this->registration(2, 1, 80);
        $newer = $this->registration(9, 1, 80);
        $selected = TranscriptGpaPolicy::select(collect([$newer, $older]), fn ($registration): array => [
            'included' => true, 'grade_points' => 3.0, 'credit_hours' => $registration->getKey() === 9 ? 4 : 2,
        ]);
        self::assertSame(9, $selected[0]['registration']->getKey());
        self::assertSame(['gpa' => 3.0, 'included_credit_hours' => 4, 'included_courses_count' => 1, 'total_grade_points' => 12.0], TranscriptGpaPolicy::summarize($selected));
    }

    public function test_unresolved_higher_mark_cannot_replace_the_best_eligible_attempt(): void
    {
        $passed = $this->registration(2, 1, 80);
        $unresolved = $this->registration(9, 1, 99);
        $selected = TranscriptGpaPolicy::select(collect([$passed, $unresolved]), fn ($registration): array => [
            'included' => $registration->getKey() === 2, 'grade_points' => $registration->getKey() === 2 ? 3.0 : 0.0, 'credit_hours' => 3,
        ]);
        self::assertSame(2, $selected[0]['registration']->getKey());
        self::assertSame(3.0, TranscriptGpaPolicy::summarize($selected)['gpa']);
    }

    public function test_missing_course_relations_are_not_combined_and_empty_average_is_null(): void
    {
        $selected = TranscriptGpaPolicy::select(collect([$this->registration(2, null, null), $this->registration(9, null, null)]), fn (): array => [
            'included' => false, 'grade_points' => 0.0, 'credit_hours' => 3,
        ]);
        self::assertCount(2, $selected);
        self::assertNull(TranscriptGpaPolicy::summarize($selected)['gpa']);
        self::assertNull(TranscriptGpaPolicy::summarize(new Collection)['gpa']);
    }

    public function test_sql_counterpart_has_weighted_fractional_division_and_no_empty_zero_fallback(): void
    {
        self::assertSame('1.0 * SUM(grade_points * credit_hours) / NULLIF(SUM(credit_hours), 0)', TranscriptGpaPolicy::weightedAverageSql('grade_points', 'credit_hours'));
        $this->expectException(\InvalidArgumentException::class);
        TranscriptGpaPolicy::weightedAverageSql('points); DROP TABLE courses', 'credit_hours');
    }

    private function registration(int $id, ?int $course, ?float $mark): StudentCourseRegistration
    {
        $registration = new StudentCourseRegistration;
        $registration->setRawAttributes(['student_course_registration_id' => $id]);
        $offering = new CourseOffering;
        $offering->setRawAttributes(['course_id' => $course]);
        $result = new StudentCourseResult;
        $result->setRawAttributes(['final_mark' => $mark]);
        return $registration->setRelation('courseOffering', $offering)->setRelation('studentCourseResult', $result);
    }
}
