<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Support\TranscriptGpaPolicy;
use Illuminate\Support\Collection;

/** Paper layout only. Each course retains its actual offering and exam period. */
final class ExamTranscriptGuide
{
    /** @param Collection<int, array> $best Official selections across all visible periods. */
    public static function terms(Student $student, Collection $best, array $actualTerms): array
    {
        if ($best->isEmpty()) {
            return [];
        }

        $courses = collect($actualTerms)
            ->flatMap(fn (array $term) => [...$term['courses'], ...$term['attempt_history']])
            ->keyBy('registration_id');
        $entry = self::entryYear($student);
        $plan = collect();
        if ($entry !== null && $student->academic_program_id) {
            // Use this student's assigned version, including courses taken before a
            // plan transfer. Never substitute the newest plan of the department.
            $plan = AcademicPlanContext::forStudent($student)->courses()
                ->where('is_active', true)
                ->whereIn('course_id', $courses->pluck('course_id')->filter()->unique())
                ->with(['academicLevel', 'recommendedSemester'])->get()->groupBy('course_id');
        }

        $buckets = [];
        foreach ($best as $attempt) {
            $registration = $attempt['registration'];
            $course = $courses->get($registration->getKey());
            $offering = $registration->courseOffering;
            $matches = $plan->get($course['course_id']);
            $placement = $matches?->count() === 1 ? $matches->first() : null;
            $level = (int) $placement?->academicLevel?->level_order;
            $semester = $placement?->recommendedSemester;
            $planned = $level > 0 && $semester?->semester_order > 0;

            if ($planned) {
                $year = $entry + $level - 1;
                $yearName = $year.'-'.($year + 1);
                $period = $semester->only(['semester_id', 'semester_name', 'semester_order']);
            } else {
                // Incomplete plans and courses outside the plan remain printable.
                // Neither the digits of a course code nor the current level prove a term.
                $year = $offering?->academicYear?->start_date?->year;
                $yearName = $course['academic_year']['year_name'] ?? null;
                $period = $course['semester'];
                $level = $year && $entry && $year >= $entry ? $year - $entry + 1 : null;
            }

            $yearKey = $year ?? 'actual-'.($course['academic_year']['academic_year_id'] ?? 'unknown');
            $key = $yearKey.'-'.($period['semester_id'] ?? 'unknown');
            $buckets[$key] ??= [
                'display_year_key' => (string) $yearKey,
                'academic_year' => ['year_name' => $yearName],
                'semester' => $period,
                'level_order' => $level,
                'courses' => [],
            ];
            if ($planned) {
                $buckets[$key]['academic_year']['year_name'] = $yearName;
            }
            $course['placement'] = $planned ? 'guide' : 'actual';
            $buckets[$key]['courses'][] = $course;
            $buckets[$key]['attempts'][] = $attempt;
        }

        $ordered = collect($buckets)->sortBy(fn (array $row) => [
            $row['display_year_key'], $row['semester']['semester_order'] ?? PHP_INT_MAX,
            $row['semester']['semester_id'] ?? PHP_INT_MAX,
        ]);
        $running = collect();
        $terms = [];
        foreach ($ordered as $term) {
            $selected = collect($term['attempts']);
            unset($term['attempts']);
            $running = $running->concat($selected);
            $current = TranscriptGpaPolicy::summarize($selected);
            $cumulative = TranscriptGpaPolicy::summarize($running);
            // Same order as the guidance plan in ScientificProgramWorkspaceService.
            $term['courses'] = collect($term['courses'])->sortBy(fn (array $course) => [
                $course['current_course_code'] ?? $course['course_code'], $course['course_id'], $course['registration_id'],
            ])->values()->all();
            $terms[] = $term + [
                'term_gpa' => $current['gpa'],
                'included_credit_hours' => $current['included_credit_hours'],
                'term_grade_points' => $current['total_grade_points'],
                'cumulative_gpa' => $cumulative['gpa'],
                'cumulative_included_credit_hours' => $cumulative['included_credit_hours'],
                'cumulative_grade_points' => $cumulative['total_grade_points'],
            ];
        }

        return $terms;
    }

    private static function entryYear(Student $student): ?int
    {
        $date = $student->enrollment_date?->toDateString();
        if (! $date) {
            return null;
        }

        $years = AcademicYear::where('start_date', '<=', $date)->where('end_date', '>=', $date)->get();

        return $years->count() === 1 ? $years->first()->start_date->year : null;
    }
}
