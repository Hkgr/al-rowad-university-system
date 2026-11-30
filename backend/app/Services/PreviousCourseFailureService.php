<?php

namespace App\Services;

use App\Models\AcademicProgram;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Read-only helper for the dean's semester-offering preparation page: for
 * each course, the students of a program who failed it in an official result
 * and have not passed it since. Frozen or suspended students are included on
 * purpose (they may come back and need the course); graduated and withdrawn
 * students are left out.
 *
 * Results come from the same official-attempt rules as the transcript
 * (GradeService), so nothing here re-implements grading.
 */
class PreviousCourseFailureService
{
    public const FAILURE_RESULT_STATUSES = ['failed', 'deprived'];

    public const EXCLUDED_STUDENT_STATUSES = ['graduated', 'withdrawn'];

    public function __construct(
        private GradeService $grades,
        private DataScopeService $dataScope,
        private TeachingAssignmentService $teachingAssignments,
    ) {
    }

    /**
     * @return array<int, array{course_id: int, students_count: int, students: list<array<string, mixed>>}>
     */
    public function forProgram(User $user, int $programId): array
    {
        $program = $this->accessibleProgram($user, $programId);

        $byCourse = [];
        foreach ($this->candidateStudents($user, (int) $program->getKey()) as $student) {
            foreach ($this->unresolvedFailures($student) as $courseId => $failure) {
                $byCourse[$courseId][] = $failure;
            }
        }

        ksort($byCourse);

        return collect($byCourse)
            ->map(fn (array $students, int $courseId): array => [
                'course_id' => $courseId,
                'students_count' => count($students),
                'students' => collect($students)->sortBy('student_number')->values()->all(),
            ])
            ->values()
            ->all();
    }

    private function accessibleProgram(User $user, int $programId): AcademicProgram
    {
        $program = AcademicProgram::query()->with('department')->find($programId);
        $collegeIds = $this->teachingAssignments->accessibleCollegeIdList($user);

        if ($program === null
            || ! in_array((int) $program->department?->college_id, $collegeIds, true)
            || ! $this->dataScope->canAccessProgram($user, $programId)) {
            throw (new ModelNotFoundException())->setModel(AcademicProgram::class, [$programId]);
        }

        return $program;
    }

    /**
     * Students of the program, inside the caller's scope, who have at least
     * one attempt whose stored result is not a clean pass. This is only a
     * cheap pre-filter; the exact official check happens per student.
     *
     * @return Collection<int, Student>
     */
    private function candidateStudents(User $user, int $programId): Collection
    {
        return $this->dataScope->scopeStudents(Student::query(), $user)
            ->where('academic_program_id', $programId)
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('studentStatus')
                ->orWhereHas('studentStatus', fn (Builder $status) => $status
                    ->whereNotIn('status_code', self::EXCLUDED_STUDENT_STATUSES)))
            ->whereHas('studentCourseRegistrations', fn (Builder $registration) => $registration
                ->academicAttempts()
                ->whereHas('studentCourseResult', fn (Builder $result) => $result
                    ->where('is_deprived', true)
                    ->orWhereDoesntHave('resultStatus', fn (Builder $status) => $status->where('status_code', 'passed'))))
            ->with('studentStatus')
            ->orderBy('student_number')
            ->get();
    }

    /**
     * @return array<int, array<string, mixed>> keyed by course_id
     */
    private function unresolvedFailures(Student $student): array
    {
        $attempts = $this->grades->loadOfficialVisibleAttempts($student)
            ->filter(fn (StudentCourseRegistration $registration): bool => $registration->registrationStatus?->status_code !== 'withdrawn'
                && $registration->courseOffering?->course_id !== null);

        $failures = [];
        foreach ($attempts->groupBy(fn (StudentCourseRegistration $registration): int => (int) $registration->courseOffering->course_id) as $courseId => $courseAttempts) {
            if ($courseAttempts->contains(fn (StudentCourseRegistration $registration): bool => $this->grades->isOfficiallyPassedAttempt($registration))) {
                continue;
            }

            $failed = $courseAttempts
                ->filter(fn (StudentCourseRegistration $registration): bool => in_array(
                    $this->grades->officialAttemptResultStatus($registration),
                    self::FAILURE_RESULT_STATUSES,
                    true
                ))
                ->sortBy(fn (StudentCourseRegistration $registration): string => ($registration->courseOffering?->academicYear?->start_date?->format('Y-m-d') ?? '0000-00-00')
                    .'-'.str_pad((string) ($registration->courseOffering?->semester?->semester_order ?? 0), 4, '0', STR_PAD_LEFT))
                ->values();

            if ($failed->isEmpty()) {
                continue;
            }

            $last = $failed->last();
            $failures[(int) $courseId] = [
                'student_id' => (int) $student->student_id,
                'student_number' => $student->student_number,
                'full_name' => trim(implode(' ', array_filter([$student->first_name, $student->father_name ?? null, $student->last_name]))),
                'student_status_code' => $student->studentStatus?->status_code,
                'failed_attempts_count' => $failed->count(),
                'last_result_status' => $this->grades->officialAttemptResultStatus($last),
                'last_academic_year' => $last->courseOffering?->academicYear?->year_name,
                'last_semester' => $last->courseOffering?->semester?->semester_name,
            ];
        }

        return $failures;
    }
}
