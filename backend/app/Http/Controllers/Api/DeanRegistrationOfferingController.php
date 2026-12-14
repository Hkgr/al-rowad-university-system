<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dean\BulkPrepareDeanRegistrationOfferingRequest;
use App\Http\Requests\Dean\OpenDeanRegistrationOfferingRequest;
use App\Http\Requests\Dean\ReplaceCourseOfferingTimetableRequest;
use App\Http\Requests\Dean\UpdateSemesterOfferingProposalRequest;
use App\Models\CourseOffering;
use App\Services\DeanRegistrationOfferingService;
use App\Services\CourseOfferingScheduleService;
use App\Services\PreviousCourseFailureService;
use App\Services\SemesterOfferingGovernanceService;
use App\Support\Timetable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class DeanRegistrationOfferingController extends Controller
{
    public function __construct(
        private DeanRegistrationOfferingService $registrationOfferings,
        private SemesterOfferingGovernanceService $governance,
        private CourseOfferingScheduleService $schedules,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->assertCanView($request);

        $validated = $request->validate([
            'academic_year_id' => ['required_with:academic_program_id', 'integer', 'min:1', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['required_with:academic_program_id', 'integer', 'min:1', 'exists:semesters,semester_id'],
            'department_id' => ['sometimes', 'integer', 'min:1', 'exists:departments,department_id'],
            'academic_program_id' => ['sometimes', 'integer', 'min:1', 'exists:academic_programs,academic_program_id'],
            'academic_plan_version_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'min:1', 'max:150'],
        ]);

        return $this->successResponse(
            $this->registrationOfferings->catalog($request->user(), $validated)
        );
    }

    /**
     * Students of the selected program who failed a course officially and
     * have not passed it since, grouped by course. Read-only help for the
     * dean's decision to open a course in the semester.
     */
    public function previousFailures(Request $request, PreviousCourseFailureService $failures): JsonResponse
    {
        $this->assertCanView($request);
        $this->governance->assertDeanView($request->user());

        $validated = $request->validate([
            'academic_program_id' => ['required', 'integer', 'min:1', 'exists:academic_programs,academic_program_id'],
        ]);

        return $this->successResponse([
            'academic_program_id' => (int) $validated['academic_program_id'],
            'courses' => $failures->forProgram($request->user(), (int) $validated['academic_program_id']),
        ]);
    }

    public function open(OpenDeanRegistrationOfferingRequest $request): JsonResponse
    {
        $this->assertCanView($request);
        $result = $this->registrationOfferings->openFromProgramCourse(
            $request->user(),
            $request->validated()
        );

        return $this->successResponse($result, $this->successMessage($result['action'] ?? null));
    }

    public function bulkPrepare(BulkPrepareDeanRegistrationOfferingRequest $request): JsonResponse
    {
        $this->assertCanView($request);
        $result = $this->registrationOfferings->bulkPrepare(
            $request->user(),
            $request->validated()
        );

        return $this->successResponse($result, $this->bulkSuccessMessage($result));
    }

    public function reopen(Request $request, CourseOffering $courseOffering): JsonResponse
    {
        $this->assertCanView($request);
        $request->validate([
            'exceptional' => ['prohibited'],
            'force' => ['prohibited'],
            'skip_coverage' => ['prohibited'],
            'bypass' => ['prohibited'],
        ]);
        $result = $this->registrationOfferings->reopenOffering($request->user(), $courseOffering);
        $action = ($result['action'] ?? null) === 'unchanged' ? 'reopened' : ($result['action'] ?? 'reopened');

        return $this->successResponse($result, $this->successMessage($action));
    }

    public function close(Request $request, CourseOffering $courseOffering): JsonResponse
    {
        $this->assertCanView($request);
        $result = $this->registrationOfferings->closeOffering($request->user(), $courseOffering);

        return $this->successResponse($result, $this->successMessage('closed'));
    }

    public function updateProposal(
        UpdateSemesterOfferingProposalRequest $request,
        CourseOffering $courseOffering,
    ): JsonResponse {
        $this->assertCanView($request);
        $updated = $this->governance->updateProposal($request->user(), $courseOffering, $request->validated());

        return $this->successResponse($this->governance->payload($updated), 'تم حفظ إعدادات الطرح الفصلي.');
    }

    public function submit(Request $request, CourseOffering $courseOffering): JsonResponse
    {
        $this->assertCanView($request);
        $request->validate([
            'status' => ['prohibited'],
            'submission_version' => ['prohibited'],
            'materialized_at' => ['prohibited'],
        ]);
        $updated = $this->governance->submit($request->user(), $courseOffering);

        return $this->successResponse($this->governance->payload($updated), 'تم إرسال الطرح إلى نائب الرئيس العلمي.');
    }

    public function replaceTimetable(
        ReplaceCourseOfferingTimetableRequest $request,
        CourseOffering $courseOffering,
    ): JsonResponse {
        // Once the university timetable is installed, مدير الشؤون الإدارية alone
        // sets the days, times and rooms; the dean only reads them.
        if (Timetable::scheduleSchemaReady()) {
            $message = 'جدول الدوام يسجله مدير الشؤون الإدارية؛ يمكنك الاطلاع عليه فقط.';

            return response()->json(['success' => false, 'message' => $message, 'error_code' => 'timetable_managed_centrally', 'errors' => []], 409);
        }

        $description = $this->schedules->replace(
            $request->user(),
            $courseOffering,
            $request->validated('slots'),
        );

        return $this->successResponse($description, 'تم حفظ الجدول الأسبوعي الرسمي للمقرر.');
    }

    private function successMessage(?string $action): string
    {
        return match ($action) {
            'created', 'created_pending_coverage', 'created_closed' => 'تم إنشاء طرح المادة. يجب استكمال تكليف المدرسين المعتمدين قبل فتحها.',
            'prepared' => 'تم حفظ تجهيز الطرح الفصلي، ولم يُفتح التسجيل بعد.',
            'reopened' => 'تمت إعادة فتح التسجيل للمادة بنجاح.',
            'closed' => 'تم إغلاق التسجيل للمادة بنجاح.',
            default => 'تمت إتاحة المادة للتسجيل بنجاح.',
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function bulkSuccessMessage(array $result): string
    {
        $created = (int) ($result['created_count'] ?? 0);
        $existing = (int) ($result['existing_count'] ?? 0);
        $failed = (int) ($result['failed_count'] ?? 0);

        return "تم تجهيز {$created} طروحات. {$existing} كانت موجودة مسبقًا. {$failed} أخطاء.";
    }

    private function assertCanView(Request $request): void
    {
        $user = $request->user();
        if ($user === null || ! $user->hasPermission('courses.view')) {
            throw new AccessDeniedHttpException('ليس لديك صلاحية لعرض مواد الكلية.');
        }
    }

    protected function successResponse(mixed $data = [], string $message = 'Operation completed successfully', int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
