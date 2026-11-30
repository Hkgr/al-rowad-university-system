<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AcademicRecordException;
use App\Http\Requests\Student\StoreStudentRequest;
use App\Http\Requests\Student\UpdateStudentRequest;
use App\Http\Resources\AvailableCourseOfferingResource;
use App\Http\Resources\GraduationEligibilityResource;
use App\Http\Resources\StudentAcademicInfoResource;
use App\Http\Resources\StudentCourseRegistrationResource;
use App\Http\Resources\StudentDocumentResource;
use App\Http\Resources\StudentProfileResource;
use App\Http\Resources\StudentRequirementProgressResource;
use App\Http\Resources\StudentResource;
use App\Http\Resources\StudentRegistrationSummaryResource;
use App\Http\Resources\StudentTranscriptResource;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\StudentStatus;
use App\Services\AcademicRequirementService;
use App\Services\AttendanceService;
use App\Services\GradeService;
use App\Services\AcademicProgressionService;
use App\Services\GraduationDecisionService;
use App\Services\GraduationEligibilityService;
use App\Support\AcademicRecordWorkflow;
use App\Support\ApplicableCourseCredits;
use App\Services\RegistrationService;
use App\Services\AcademicAuthorizationService;
use App\Services\DataScopeService;
use App\Services\StudentPermanentDeleteGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class StudentController extends ApiController
{
    public function store(): JsonResponse
    {
        Gate::authorize('create', Student::class);
        $request = app($this->storeRequestClass());
        $data = $request->validated();
        abort_unless(app(DataScopeService::class)->canAccessProgram($request->user(), (int) $data['academic_program_id']), 403);
        $student = \App\Services\AcademicPlanContext::transaction(fn () => Student::query()->create($data));

        return $this->successResponse((new StudentResource($student))->resolve($request), 'Operation completed successfully', 201);
    }

    public function update($id): JsonResponse
    {
        $student = Student::query()->findOrFail($id);
        Gate::authorize('update', $student);
        $request = app($this->updateRequestClass());
        $data = $request->validated();

        if (array_key_exists('academic_program_id', $data)) {
            abort_unless(app(DataScopeService::class)->canAccessProgram($request->user(), (int) $data['academic_program_id']), 403);
        }

        return \App\Services\AcademicPlanContext::transaction(function () use ($student, $data, $request): JsonResponse {
            $locked = Student::query()
                ->whereKey($student->student_id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->loadMissing('studentStatus');

            if (array_key_exists('current_academic_level_id', $data)
                && (int) $data['current_academic_level_id'] !== (int) $locked->current_academic_level_id) {
                throw AcademicRecordException::academicLevelProgressionWorkflowRequired();
            }

            $targetStatusCode = null;
            if (array_key_exists('student_status_id', $data)) {
                $targetStatusCode = StudentStatus::query()
                    ->whereKey((int) $data['student_status_id'])
                    ->value('status_code');
            }

            $currentStatusCode = $locked->studentStatus?->status_code;
            if ($targetStatusCode !== null && $targetStatusCode !== $currentStatusCode) {
                if ($targetStatusCode === AcademicRecordWorkflow::GRADUATED_STATUS
                    || $currentStatusCode === AcademicRecordWorkflow::GRADUATED_STATUS) {
                    throw AcademicRecordException::graduationDecisionWorkflowRequired();
                }
            }

            $programChanged = array_key_exists('academic_program_id', $data)
                && (int) $data['academic_program_id'] !== (int) $locked->academic_program_id;
            $levelUnchanged = ! array_key_exists('current_academic_level_id', $data)
                || (int) $data['current_academic_level_id'] === (int) $locked->current_academic_level_id;

            $locked->update($data);

            if ($programChanged && $levelUnchanged) {
                app(AcademicProgressionService::class)->supersedeCurrentForStudent(
                    $request->user(),
                    $locked,
                    'academic_program_changed'
                );
                app(GraduationDecisionService::class)->supersedeCurrentForStudent(
                    $request->user(),
                    $locked,
                    'academic_program_changed'
                );
            }

            return $this->successResponse(
                (new StudentResource($locked->fresh()))->resolve($request)
            );
        });
    }

    public function graduationEligibility(Student $student, GraduationEligibilityService $graduation): JsonResponse
    {
        Gate::authorize('view', $student);

        return $this->successResponse(
            (new GraduationEligibilityResource(
                $graduation->evaluate($student)
            ))->resolve(request())
        );
    }

    protected function modelClass(): string
    {
        return Student::class;
    }

    protected function resourceClass(): string
    {
        return StudentResource::class;
    }

    protected function storeRequestClass(): string
    {
        return StoreStudentRequest::class;
    }

    protected function updateRequestClass(): string
    {
        return UpdateStudentRequest::class;
    }

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Student::class);
        $request = request();
        $validated = $request->validate([
            'student_status_id' => ['sometimes', 'integer', 'exists:student_statuses,student_status_id'],
            'student_status_code' => ['sometimes', 'string', 'exists:student_statuses,status_code'],
            'academic_program_id' => ['sometimes', 'integer', 'exists:academic_programs,academic_program_id'],
            'current_academic_level_id' => ['sometimes', 'integer', 'exists:academic_levels,academic_level_id'],
            'q' => ['sometimes', 'string', 'min:1', 'max:150'],
            'search' => ['sometimes', 'string', 'min:1', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = app(DataScopeService::class)->scopeStudents(Student::query(), $request->user());

        if (isset($validated['student_status_id'])) {
            $query->where('student_status_id', $validated['student_status_id']);
        } elseif (isset($validated['student_status_code'])) {
            $query->whereHas('studentStatus', fn ($status) => $status->where('status_code', $validated['student_status_code']));
        }

        if (isset($validated['academic_program_id'])) {
            $query->where('academic_program_id', $validated['academic_program_id']);
        }

        if (isset($validated['current_academic_level_id'])) {
            $query->where('current_academic_level_id', $validated['current_academic_level_id']);
        }

        $searchTerm = $validated['q'] ?? $validated['search'] ?? null;

        if ($searchTerm !== null) {
            $query->where(function ($builder) use ($searchTerm): void {
                $builder->where('student_number', 'like', "%{$searchTerm}%")
                    ->orWhere('first_name', 'like', "%{$searchTerm}%")
                    ->orWhere('last_name', 'like', "%{$searchTerm}%")
                    ->orWhere('email', 'like', "%{$searchTerm}%")
                    ->orWhere('phone_number', 'like', "%{$searchTerm}%");
            });
        }

        $students = $query
            ->orderBy('student_number')
            ->paginate($request->integer('per_page', 15));

        $payload = StudentResource::collection($students)
            ->response($request)
            ->getData(true);

        return $this->successResponse($payload);
    }

    public function destroy($id): JsonResponse
    {
        $student = Student::query()->findOrFail($id);
        Gate::authorize('delete', $student);
        $student->delete();

        return $this->successResponse(null, 'Student archived successfully.');
    }

    public function deleted(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Student::class);
        $students = app(DataScopeService::class)->scopeStudents(Student::onlyTrashed(), $request->user())
            ->orderBy('student_number')
            ->paginate($request->integer('per_page', 15));

        return $this->successResponse(
            StudentResource::collection($students)->resolve($request),
            'Deleted students retrieved successfully.'
        );
    }

    public function restore(int $id): JsonResponse
    {
        $student = Student::withTrashed()->findOrFail($id);
        Gate::authorize('restore', $student);

        if (! $student->trashed()) {
            return $this->errorResponse('Student is not archived.', [], 400);
        }

        $student->restore();

        return $this->successResponse(new \stdClass, 'Student restored successfully.');
    }

    public function forceDestroy(int $id, StudentPermanentDeleteGuard $guard): JsonResponse
    {
        return \App\Services\AcademicPlanContext::transaction(function () use ($id, $guard): JsonResponse {
            $student = Student::withTrashed()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();
            Gate::authorize('forceDelete', $student);

            if (! $student->trashed()) {
                return response()->json([
                    'success' => false,
                    'message' => 'A student must be archived before permanent deletion.',
                    'error_code' => StudentPermanentDeleteGuard::REQUIRES_ARCHIVE,
                    'errors' => [],
                ], 409);
            }

            $blockingCategories = $guard->blockingCategories($student);
            if ($blockingCategories !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student cannot be permanently deleted because academic or workflow history exists.',
                    'error_code' => StudentPermanentDeleteGuard::ERROR_CODE,
                    'blocking_categories' => $blockingCategories,
                    'errors' => ['blocking_categories' => $blockingCategories],
                ], 409);
            }

            try {
                $student->forceDelete();
            } catch (QueryException $exception) {
                if (! $guard->isRestrictedForeignKey($exception)) {
                    throw $exception;
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Student cannot be permanently deleted because academic or workflow history exists.',
                    'error_code' => StudentPermanentDeleteGuard::ERROR_CODE,
                    'blocking_categories' => ['related_history'],
                    'errors' => ['blocking_categories' => ['related_history']],
                ], 409);
            }

            return $this->successResponse(null, 'Student permanently deleted successfully.');
        });
    }

    public function search(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Student::class);
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $validated['q'];

        $students = app(DataScopeService::class)->scopeStudents(Student::query(), $request->user())
            ->where(function ($builder) use ($query): void {
                $builder->where('student_number', 'like', "%{$query}%")
                    ->orWhere('first_name', 'like', "%{$query}%")
                    ->orWhere('last_name', 'like', "%{$query}%")
                    ->orWhere('email', 'like', "%{$query}%")
                    ->orWhere('phone_number', 'like', "%{$query}%");
            })
            ->orderBy('student_number')
            ->paginate($request->integer('per_page', 15));

        return $this->successResponse(
            StudentResource::collection($students)->response($request)->getData(true)
        );
    }

    public function profile(Student $student): JsonResponse
    {
        Gate::authorize('view', $student);
        $student->load([
            'currentAcademicLevel',
            'studentStatus',
            'academicProgram.department.college',
        ]);

        return $this->successResponse(
            (new StudentProfileResource($student))->resolve(request())
        );
    }

    public function academicInfo(Student $student): JsonResponse
    {
        Gate::authorize('view', $student);
        $student->load(['academicProgram.department.college', 'currentAcademicLevel', 'studentStatus']);

        return $this->successResponse(
            (new StudentAcademicInfoResource($student))->resolve(request())
        );
    }

    public function requirements(Student $student, AcademicRequirementService $requirements): JsonResponse
    {
        Gate::authorize('view', $student);

        return $this->successResponse(
            (new StudentRequirementProgressResource(
                $requirements->getStudentRequirementProgress($student)
            ))->resolve(request())
        );
    }

    public function documents(Student $student): JsonResponse
    {
        Gate::authorize('view', $student);
        $documents = $student->studentDocuments()
            ->with('documentType')
            ->latest('student_document_id')
            ->paginate(request()->integer('per_page', 15));

        return $this->successResponse(
            StudentDocumentResource::collection($documents)->response(request())->getData(true)
        );
    }

    public function registrations(Student $student): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('registration.view'), 403);
        $user = request()->user();
        $registrationsQuery = app(DataScopeService::class)->scopeRegistrations($student->studentCourseRegistrations(), $user)
            ->with([
                'student',
                'courseOffering.course',
                'courseOffering.academicYear',
                'courseOffering.semester',
                'registrationStatus',
                'resultStatus',
            ]);

        if (app(AcademicAuthorizationService::class)->isRestrictedToOfficialStudentGrades($user)) {
            $registrationsQuery->with([
                'studentCourseResult' => function ($query) use ($user): void {
                    app(GradeService::class)->scopeOfficialApprovedResults($query, (int) $user->student_id);
                    $query->with('resultStatus');
                },
            ]);
        } else {
            $registrationsQuery->with('studentCourseResult.resultStatus');
        }

        $registrations = $registrationsQuery
            ->latest('student_course_registration_id')
            ->paginate(request()->integer('per_page', 15));

        return $this->successResponse(
            StudentCourseRegistrationResource::collection($registrations)->response(request())->getData(true)
        );
    }

    public function registeredCourses(Student $student, Request $request): JsonResponse
    {
        Gate::authorize('view', $student);
        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'nullable', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['sometimes', 'nullable', 'integer', 'exists:semesters,semester_id'],
        ]);

        $registrations = $student->studentCourseRegistrations()
            ->with([
                'courseOffering.course',
                'courseOffering.academicYear',
                'courseOffering.semester',
                'registrationStatus',
            ])
            ->whereHas('registrationStatus', fn ($query) => $query->whereIn('status_code', StudentCourseRegistration::HISTORICAL_ATTEMPT_STATUSES))
            ->get();
        ApplicableCourseCredits::attach($registrations);

        $courses = $registrations->map(function (StudentCourseRegistration $registration): array {
            $offering = $registration->courseOffering;
            $course = $offering?->course;

            return [
                'student_course_registration_id' => $registration->student_course_registration_id,
                'course_code' => (string) ($course->course_code ?? ''),
                'course_name' => (string) ($course->course_name ?? ''),
                'credit_hours' => (int) (ApplicableCourseCredits::hours($registration) ?? 0),
                'academic_year_id' => $offering?->academic_year_id,
                'year_name' => (string) ($offering?->academicYear?->year_name ?? ''),
                'semester_id' => $offering?->semester_id,
                'semester_name' => (string) ($offering?->semester?->semester_name ?? ''),
                'status_code' => (string) ($registration->registrationStatus?->status_code ?? ''),
                'status_name' => (string) ($registration->registrationStatus?->status_name ?? ''),
            ];
        })->sortBy([
            ['year_name', 'desc'],
            ['semester_name', 'asc'],
            ['course_code', 'asc'],
        ])->values();

        $yearIds = $courses->pluck('academic_year_id')->filter()->unique()->values();
        $semesterIds = $courses->pluck('semester_id')->filter()->unique()->values();
        $selectedYear = $validated['academic_year_id'] ?? null;
        $selectedSemester = $validated['semester_id'] ?? null;
        $courses = $courses->filter(function (array $course) use ($selectedYear, $selectedSemester): bool {
            if ($selectedYear !== null && (int) $course['academic_year_id'] !== (int) $selectedYear) {
                return false;
            }
            if ($selectedSemester !== null && (int) $course['semester_id'] !== (int) $selectedSemester) {
                return false;
            }

            return true;
        })->values();

        return $this->successResponse([
            'courses' => $courses,
            'count' => $courses->count(),
            'total_hours' => (int) $courses->sum('credit_hours'),
            'years' => AcademicYear::query()
                ->where(function ($query) use ($yearIds): void {
                    $query->where('is_active', true);
                    if ($yearIds->isNotEmpty()) {
                        $query->orWhereIn('academic_year_id', $yearIds);
                    }
                })
                ->orderByDesc('start_date')
                ->get(['academic_year_id', 'year_name'])
                ->map(fn (AcademicYear $year) => [
                    'academic_year_id' => $year->academic_year_id,
                    'year_name' => $year->year_name,
                ])
                ->values(),
            'semesters' => Semester::query()
                ->where(function ($query) use ($semesterIds): void {
                    $query->where('is_active', true);
                    if ($semesterIds->isNotEmpty()) {
                        $query->orWhereIn('semester_id', $semesterIds);
                    }
                })
                ->orderBy('semester_order')
                ->get(['semester_id', 'semester_name'])
                ->map(fn (Semester $semester) => [
                    'semester_id' => $semester->semester_id,
                    'semester_name' => $semester->semester_name,
                ])
                ->values(),
        ]);
    }

    public function transcript(Student $student, GradeService $gradeService): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('grades.view'), 403);
        app(AcademicAuthorizationService::class)->assertCanAccessStudent(request()->user(), $student);
        return $this->successResponse($gradeService->getTranscript($student));
    }

    public function gpa(Student $student, Request $request, GradeService $gradeService): JsonResponse
    {
        abort_unless($request->user()->hasPermission('grades.view'), 403);
        app(AcademicAuthorizationService::class)->assertCanAccessStudent($request->user(), $student);
        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,semester_id'],
        ]);

        return $this->successResponse(
            $gradeService->calculateGpa(
                $student,
                (int) $validated['academic_year_id'],
                (int) $validated['semester_id']
            )
        );
    }

    public function cgpa(Student $student, GradeService $gradeService): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('grades.view'), 403);
        app(AcademicAuthorizationService::class)->assertCanAccessStudent(request()->user(), $student);
        return $this->successResponse($gradeService->calculateCgpa($student));
    }

    /**
     * Term GPA for a chosen year/semester plus the cumulative GPA, for one
     * page of the dean's students list. Read-only: it reuses the same
     * GradeService calculations as the gpa/cgpa endpoints above, and students
     * outside the caller's data scope are left out of the result.
     *
     * Without academic_year_id/semester_id the latest term that has officially
     * approved results is used, and the response says which term that was.
     */
    public function gpaSummary(Request $request, GradeService $gradeService, DataScopeService $dataScope): JsonResponse
    {
        abort_unless($request->user()->hasPermission('grades.view'), 403);
        $validated = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:100'],
            'student_ids.*' => ['required', 'integer', 'min:1'],
            'academic_year_id' => ['required_with:semester_id', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['required_with:academic_year_id', 'integer', 'exists:semesters,semester_id'],
        ]);

        $term = isset($validated['academic_year_id'])
            ? ['academic_year_id' => (int) $validated['academic_year_id'], 'semester_id' => (int) $validated['semester_id']]
            : $gradeService->latestOfficialResultsTerm();
        $studentIds = array_values(array_unique(array_map('intval', $validated['student_ids'])));

        $students = $dataScope->scopeStudents(Student::query(), $request->user())
            ->whereIn('student_id', $studentIds)
            ->get();

        $rows = $students->map(fn (Student $student): array => [
            'student_id' => (int) $student->student_id,
            'term_gpa' => $term === null
                ? null
                : ($gradeService->calculateGpa($student, $term['academic_year_id'], $term['semester_id'])['gpa'] ?? null),
            'cgpa' => $gradeService->calculateCgpa($student)['cgpa'] ?? null,
        ])->values();

        $academicYearId = $term['academic_year_id'] ?? null;
        $semesterId = $term['semester_id'] ?? null;

        return $this->successResponse([
            'academic_year_id' => $academicYearId,
            'semester_id' => $semesterId,
            'students' => $rows,
        ]);
    }

    public function attendance(Student $student, Request $request, AttendanceService $service): JsonResponse
    {
        abort_unless($request->user()->hasPermission('attendance.view'), 403);
        app(AcademicAuthorizationService::class)->assertCanAccessStudent($request->user(), $student);
        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['sometimes', 'integer', 'exists:semesters,semester_id'],
            'course_offering_id' => ['sometimes', 'integer', 'exists:course_offerings,course_offering_id'],
        ]);

        return $this->successResponse(
            $service->getStudentAttendance(
                $student,
                $validated['academic_year_id'] ?? null,
                $validated['semester_id'] ?? null,
                $validated['course_offering_id'] ?? null,
                $request->user()
            )
        );
    }

    public function absencePercentage(Student $student, Request $request, AttendanceService $service): JsonResponse
    {
        abort_unless($request->user()->hasPermission('attendance.view'), 403);
        app(AcademicAuthorizationService::class)->assertCanAccessStudent($request->user(), $student);
        $validated = $request->validate([
            'course_offering_id' => ['required', 'integer', 'exists:course_offerings,course_offering_id'],
        ]);
        abort_unless(app(DataScopeService::class)->scopeRegistrations(
            $student->studentCourseRegistrations(), $request->user()
        )->where('course_offering_id', $validated['course_offering_id'])->exists(), 403);

        return $this->successResponse(
            $service->getStudentAbsencePercentage($student, (int) $validated['course_offering_id'])
        );
    }

    public function availableCourses(Student $student, Request $request, RegistrationService $service): JsonResponse
    {
        Gate::authorize('view', $student);
        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['sometimes', 'integer', 'exists:semesters,semester_id'],
        ]);

        $offerings = $service->getAvailableCourses(
            $student,
            $validated['academic_year_id'] ?? null,
            $validated['semester_id'] ?? null
        );

        return $this->successResponse(
            AvailableCourseOfferingResource::collection($offerings)->resolve($request)
        );
    }

    public function registeredHours(Student $student, Request $request, RegistrationService $service): JsonResponse
    {
        Gate::authorize('view', $student);
        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,semester_id'],
        ]);

        return $this->successResponse(
            $service->getRegisteredHours(
                $student,
                (int) $validated['academic_year_id'],
                (int) $validated['semester_id']
            )
        );
    }

    public function registrationSummary(Student $student, Request $request, RegistrationService $service): JsonResponse
    {
        Gate::authorize('view', $student);
        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['sometimes', 'integer', 'exists:semesters,semester_id'],
        ]);

        $summary = $service->getRegistrationSummary(
            $student,
            $validated['academic_year_id'] ?? null,
            $validated['semester_id'] ?? null
        );

        return $this->successResponse(
            (new StudentRegistrationSummaryResource($summary))->resolve($request)
        );
    }
}
