<?php

namespace App\Services;

use App\Exceptions\AcademicCatalogException;
use App\Exceptions\AcademicPlanException;
use App\Exceptions\CourseOfferingClosureException;
use App\Exceptions\CourseOfferingContextException;
use App\Exceptions\GradeException;
use App\Models\AcademicProgram;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\ProgramCourse;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Support\CourseOfferingContext;
use App\Support\ExamManualGradeEntryAccess;
use App\Support\SemesterOfferingGovernance;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CourseOfferingContextService
{
    public const UNIQUE_INDEX = 'uq_course_offering_program_term';

    public function __construct(private DataScopeService $dataScope) {}

    public function resolveContext(
        int $courseId,
        int $academicProgramId,
        int $academicYearId,
        int $semesterId,
        ?int $departmentId = null,
        ?User $actor = null,
        bool $assertUnique = true,
        ?int $ignoreOfferingId = null,
        ?ProgramCourse $sourceMembership = null,
    ): CourseOfferingContext {
        // An optimistic proof spans context reads and the eventual first use.
        // Once the package is installed, a stale context cannot create an offering.
        $catalogRevision = Schema::hasTable('academic_catalog_control')
            ? app(AcademicCatalogTransaction::class)->revision() : null;
        $program = AcademicProgram::query()
            ->with(['department.college'])
            ->find($academicProgramId);

        if ($program === null) {
            throw CourseOfferingContextException::programContextIncomplete();
        }

        $department = $program->department;
        $college = $department?->college;
        if ($department === null || $department->department_id === null || $college === null) {
            throw CourseOfferingContextException::programContextIncomplete();
        }

        $resolvedDepartmentId = (int) $department->department_id;
        if ($departmentId !== null && (int) $departmentId !== $resolvedDepartmentId) {
            throw CourseOfferingContextException::programDepartmentMismatch();
        }

        if ($actor !== null && ! $this->dataScope->canAccessProgram($actor, (int) $program->academic_program_id)) {
            throw CourseOfferingContextException::programOutsideUserScope();
        }

        $course = Course::query()->find($courseId);
        $year = AcademicYear::query()->find($academicYearId);
        $semester = Semester::query()->find($semesterId);
        if ($course === null || $year === null || $semester === null) {
            throw CourseOfferingContextException::programContextIncomplete();
        }

        $programCourses = AcademicPlanContext::forOfferingSource((int) $program->academic_program_id, $sourceMembership)->courses()
            ->where('course_id', (int) $course->course_id)
            ->where('is_active', true)
            ->get();
        $programCourse = $programCourses->count() === 1 ? $programCourses->sole() : null;

        if ($programCourse === null) {
            throw CourseOfferingContextException::courseNotInProgram();
        }

        $context = new CourseOfferingContext(
            $course,
            $programCourse,
            $program,
            $department,
            $college,
            $year,
            $semester,
            $catalogRevision,
        );

        if ($assertUnique) {
            $this->assertUniqueIdentity($context, $ignoreOfferingId);
        }

        return $context;
    }

    public function resolveFromProgramCourse(
        ProgramCourse $programCourse,
        int $academicYearId,
        int $semesterId,
        ?User $actor = null,
        bool $assertUnique = true,
        ?int $ignoreOfferingId = null,
    ): CourseOfferingContext {
        if (! $programCourse->is_active || $programCourse->course_id === null || $programCourse->academic_program_id === null) {
            throw CourseOfferingContextException::courseNotInProgram();
        }

        return $this->resolveContext(
            (int) $programCourse->course_id,
            (int) $programCourse->academic_program_id,
            $academicYearId,
            $semesterId,
            null,
            $actor,
            $assertUnique,
            $ignoreOfferingId,
            $programCourse,
        );
    }

    public function assertUniqueIdentity(CourseOfferingContext $context, ?int $ignoreOfferingId = null): void
    {
        $identity = $context->offeringAttributes();
        $query = CourseOffering::query()
            ->where('course_id', $identity['course_id'])
            ->where('academic_program_id', $identity['academic_program_id'])
            ->where('academic_year_id', $identity['academic_year_id'])
            ->where('semester_id', $identity['semester_id']);

        if ($ignoreOfferingId !== null) {
            $query->whereKeyNot($ignoreOfferingId);
        }

        if ($query->exists()) {
            throw CourseOfferingContextException::duplicate();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createOffering(CourseOfferingContext $context, array $attributes = []): CourseOffering
    {
        if (Schema::hasTable('academic_catalog_control')) {
            if ($context->catalogRevision === null) {
                throw new AcademicCatalogException('أعد تحميل سياق البرنامج قبل إنشاء الطرح.', 'academic_catalog_stale');
            }

            return app(AcademicCatalogTransaction::class)->run(
                fn () => $this->persistClosedOffering(array_merge($context->offeringAttributes(), $attributes)),
                $context->catalogRevision,
            );
        }

        return $this->persistClosedOffering(array_merge($context->offeringAttributes(), $attributes));
    }

    /** An identity UPDATE can be the first use of its destination curriculum too.
     * The caller already owns its canonical offering transaction/lock. A nested
     * catalog lock is retained until that outer transaction commits, never just
     * until the optimistic comparison returns.
     */
    public function retainCatalogProofWithinTransaction(CourseOfferingContext $context): void
    {
        if (! Schema::hasTable('academic_catalog_control') && $context->catalogRevision === null) {
            return;
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Offering context proof requires its existing write transaction.');
        }
        if ($context->catalogRevision === null) {
            throw new AcademicCatalogException('أعد تحميل سياق البرنامج قبل تعديل هوية الطرح.', 'academic_catalog_stale');
        }
        app(AcademicCatalogTransaction::class)->run(static fn () => null, $context->catalogRevision);
    }

    /** Recording evidence, not enrollment eligibility or an invented historical curriculum. */
    public function resolveManualRecordingIdentity(Student $student, Course $course, int $yearId, int $semesterId, User $actor): array
    {
        app(ExamManualGradeEntryAccess::class)->authorize($actor, $student);
        abort_unless($this->dataScope->scopeManualGradeCourses(Course::query(), $actor)->whereKey($course->getKey())->exists(), 403);
        $program = AcademicProgram::with('department.college')->find($student->academic_program_id);
        abort_unless($program && $this->dataScope->canMutateProgram($actor, $program), 403);
        if (! $program->department?->college) {
            throw CourseOfferingContextException::programContextIncomplete();
        }
        AcademicYear::findOrFail($yearId);
        Semester::findOrFail($semesterId);
        // Inactive membership is persisted evidence too. No classifications or dates are inferred.
        $membershipIds = AcademicPlanContext::forStudent($student)->courses()->where('course_id', $course->getKey())
            ->orderBy('program_course_id')->pluck('program_course_id')->all();
        $attemptIds = StudentCourseRegistration::where('student_id', $student->getKey())
            ->whereHas('courseOffering', fn ($q) => $q->where('course_id', $course->getKey())->where('academic_program_id', $program->getKey()))
            ->orderBy('student_course_registration_id')->pluck('student_course_registration_id')->all();

        return $this->manualRecordingDescription($student, $course, $program, $yearId, $semesterId, $membershipIds, $attemptIds);
    }

    private function manualRecordingDescription(Student $student, Course $course, AcademicProgram $program, int $yearId, int $semesterId, array $membershipIds, array $attemptIds): array
    {
        if (! $program->department?->college) {
            throw CourseOfferingContextException::programContextIncomplete();
        }
        if ($membershipIds === [] && $attemptIds === []) {
            throw new GradeException('لا توجد علاقة برنامج محفوظة أو محاولة سابقة تربط هذا المقرر ببرنامج الطالب.', status: 409, errorCode: 'manual_recording_relationship_missing');
        }

        return ['attributes' => ['course_id' => (int) $course->getKey(), 'academic_program_id' => (int) $program->getKey(),
            'department_id' => (int) $program->department_id, 'academic_year_id' => $yearId, 'semester_id' => $semesterId],
            'evidence' => ['program_course_ids' => $membershipIds, 'registration_ids' => $attemptIds]];
    }

    /** Root-only READ planning for the private source workflow. Ordinary callers and ALL writers retain their existing guards. */
    public function manualRecordingBatchForRoot(User $actor, array $targets): array
    {
        abort_unless(DB::transactionLevel() > 0 && User::find($actor->getKey())?->isSuperAdmin(), 403);
        app(ExamManualGradeEntryAccess::class)->authorize($actor);
        $studentIds = array_values(array_unique(array_column($targets, 'student_id')));
        $courseIds = array_values(array_unique(array_column($targets, 'course_id')));
        $students = $this->dataScope->scopeManualGradeStudents(Student::query(), $actor)->whereKey($studentIds)->get()->keyBy('student_id');
        $courses = $this->dataScope->scopeManualGradeCourses(Course::query(), $actor)->whereKey($courseIds)->get()->keyBy('course_id');
        $programs = $this->dataScope->scopeProgramsForMutation(AcademicProgram::query(), $actor)->whereKey($students->pluck('academic_program_id')->unique())
            ->with('department.college')->get()->keyBy('academic_program_id');
        $years = AcademicYear::whereKey(array_unique(array_column($targets, 'academic_year_id')))->pluck('academic_year_id')->flip();
        $semesters = Semester::whereKey(array_unique(array_column($targets, 'semester_id')))->pluck('semester_id')->flip();
        $attempts = [];
        foreach (DB::table('student_course_registrations as r')->join('course_offerings as o', 'o.course_offering_id', '=', 'r.course_offering_id')
            ->whereIn('r.student_id', $studentIds)->whereIn('o.course_id', $courseIds)->orderBy('r.student_course_registration_id')
            ->get(['r.student_course_registration_id', 'r.student_id', 'o.course_id', 'o.academic_program_id']) as $row) {
            $attempts[$row->student_id.':'.$row->academic_program_id.':'.$row->course_id][] = $row->student_course_registration_id;
        }
        $plans = [];
        $members = [];
        $contexts = [];
        $errors = [];
        foreach ($targets as $target) {
            $key = implode(':', [$target['student_id'], $target['course_id'], $target['academic_year_id'], $target['semester_id']]);
            $student = $students->get($target['student_id']);
            $course = $courses->get($target['course_id']);
            $program = $student ? $programs->get($student->academic_program_id) : null;
            if (! $student || ! $course || ! $program || (int) $student->academic_program_id !== $target['academic_program_id']
                || ! $years->has($target['academic_year_id']) || ! $semesters->has($target['semester_id'])) {
                $errors[$key] = 'manual_recording_scope_or_identity_unavailable';

                continue;
            }
            if ($target['registration_id'] !== null) {
                continue;
            } // Existing attempt is independent evidence; do not re-pin it to today's curriculum.
            try {
                // One canonical assigned-context resolution per student, NOT per source row.
                $plan = $plans[$student->getKey()] ??= AcademicPlanContext::forStudent($student);
                $group = $plan->programId.':'.($plan->versionId ?? 'legacy');
                if (! isset($members[$group])) {
                    $members[$group] = $plan->courses()->whereIn('course_id', $courseIds)->orderBy('program_course_id')->get(['program_course_id', 'course_id'])
                        ->groupBy('course_id')->map(fn ($rows) => $rows->pluck('program_course_id')->all())->all();
                }
                $contexts[$key] = $this->manualRecordingDescription($student, $course, $program, $target['academic_year_id'], $target['semester_id'],
                    $members[$group][$course->getKey()] ?? [], $attempts[$student->getKey().':'.$program->getKey().':'.$course->getKey()] ?? []);
            } catch (AcademicPlanException|GradeException|CourseOfferingContextException $e) {
                $errors[$key] = $e->errorCode;
            }
        }

        return ['students' => $students, 'courses' => $courses, 'contexts' => $contexts, 'errors' => $errors];
    }

    public function createManualRecordingOffering(Student $student, Course $course, int $yearId, int $semesterId, User $actor): CourseOffering
    {
        $identity = $this->resolveManualRecordingIdentity($student, $course, $yearId, $semesterId, $actor);

        return $this->persistClosedOffering($identity['attributes']);
    }

    private function persistClosedOffering(array $attributes): CourseOffering
    {
        try {
            $payload = $attributes;
            // User-facing / dean opening paths must not assign an instructor.
            // Legacy faculty_member_id is synchronized only after dual VP approval.
            $payload['faculty_member_id'] = null;
            // New offerings cannot be created OPEN: instructor coverage requires an
            // existing offering_id for Phase 4 assignment requests. Persist closed
            // and let CourseOfferingOpeningService perform the later open.
            $payload['status'] = CourseOfferingOpeningService::STATUS_CLOSED;

            return CourseOffering::query()->create($payload);
        } catch (QueryException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw CourseOfferingContextException::duplicate();
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateOffering(CourseOffering $offering, array $attributes): CourseOffering
    {
        try {
            unset($attributes['faculty_member_id']);
            $this->applyCapacityChange($offering, $attributes);
            // Opening is an academic invariant owned by CourseOfferingOpeningService.
            // Generic update must not write status=open even for courses.manage / super_admin.
            if (array_key_exists('status', $attributes)
                && (string) $attributes['status'] === CourseOfferingOpeningService::STATUS_OPEN) {
                unset($attributes['status']);
            }
            // Semantic OPEN → CLOSED is owned by Phase 7 closure materialization.
            // CLOSED → CLOSED is not a transition and may be stripped so unrelated
            // metadata updates still succeed.
            if (array_key_exists('status', $attributes)
                && (string) $attributes['status'] === CourseOfferingOpeningService::STATUS_CLOSED) {
                if ((string) $offering->status === CourseOfferingOpeningService::STATUS_OPEN) {
                    throw CourseOfferingClosureException::workflowRequired();
                }
                unset($attributes['status']);
            }
            $offering->update($attributes);

            return $offering;
        } catch (QueryException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw CourseOfferingContextException::duplicate();
            }

            throw $exception;
        }
    }

    public function isDuplicateKey(QueryException $exception): bool
    {
        $errorCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        return $errorCode === 1062
            || str_contains($message, self::UNIQUE_INDEX);
    }

    /**
     * Offering-first lock, then current registered rows. This maintains the
     * legacy administrative capacity snapshot only; registration eligibility
     * and lifecycle transitions neither consume nor mutate available_seats.
     *
     * occupied = current StudentCourseRegistration rows with status_code registered.
     * available_seats = new_capacity - occupied.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function applyCapacityChange(CourseOffering $offering, array &$attributes): void
    {
        unset($attributes['available_seats']);
        if (! array_key_exists('capacity', $attributes)) {
            return;
        }

        CourseOffering::query()
            ->whereKey($offering->course_offering_id)
            ->lockForUpdate()
            ->firstOrFail();

        $occupied = StudentCourseRegistration::query()
            ->where('course_offering_id', $offering->course_offering_id)
            ->current()
            ->orderBy('student_course_registration_id')
            ->lockForUpdate()
            ->count();
        // occupied current registrations = current registered rows (status_code registered).

        $newCapacity = (int) $attributes['capacity'];
        if ($newCapacity < $occupied) {
            throw CourseOfferingContextException::capacityBelowOccupied();
        }

        $attributes['capacity'] = $newCapacity;
        $attributes['available_seats'] = $newCapacity - $occupied;
    }

    public function hasHistoricalDependents(CourseOffering $offering): bool
    {
        // Governance history and every already-open Offering make the
        // operational identity immutable. Legacy OPEN rows stay readable;
        // no governance row is fabricated for them.
        if ((SemesterOfferingGovernance::schemaReady()
                && $offering->semesterOfferingRequest()->exists())
            || (string) $offering->status === CourseOfferingOpeningService::STATUS_OPEN) {
            return true;
        }

        return $offering->studentCourseRegistrations()->exists()
            || $offering->attendanceSessions()->exists()
            || $offering->gradeApprovals()->exists()
            || $offering->gradePartApprovals()->exists()
            || $offering->gradeComponents()->exists()
            || (Schema::hasTable('teaching_assignment_requests')
                && $offering->teachingAssignmentRequests()->exists());
    }

    public function identityWouldChange(CourseOffering $offering, int $courseId, int $programId, int $yearId, int $semesterId): bool
    {
        return (int) $offering->course_id !== $courseId
            || (int) ($offering->academic_program_id ?? 0) !== $programId
            || (int) $offering->academic_year_id !== $yearId
            || (int) $offering->semester_id !== $semesterId;
    }

    public function assertIdentityChangeAllowed(CourseOffering $offering, int $courseId, int $programId, int $yearId, int $semesterId): void
    {
        if ($this->identityWouldChange($offering, $courseId, $programId, $yearId, $semesterId)
            && $this->hasHistoricalDependents($offering)) {
            throw CourseOfferingContextException::identityLocked();
        }
    }
}
