<?php

namespace App\Services;

use App\Exceptions\RegistrationException;
use App\Exceptions\SemesterRegistrationPhase6Exception;
use App\Models\AcademicYear;
use App\Models\CourseOffering;
use App\Models\CourseOfferingClosureRequest;
use App\Models\CourseOfferingMinimumEnrollmentReview;
use App\Models\CoursePrerequisite;
use App\Models\ProgramCourse;
use App\Models\RegistrationStatus;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentCourseRegistration;
use App\Models\User;
use App\Models\StudentRegistrationRequest;
use App\Models\StudentRegistrationRequestItem;
use App\Models\StudentRegistrationModificationItem;
use App\Models\StudentRegistrationModificationRequest;
use App\Models\StudentRegistrationReplacementItem;
use App\Models\StudentRegistrationReplacementRequest;
use App\Support\AcademicCalendarPolicyResult;
use App\Support\CourseRequirementClassification;
use App\Support\CourseRegistrationDeadlineResult;
use App\Support\CourseRegistrationPhase;
use App\Support\RegistrationMaterializationContext;
use App\Support\StudentAffairsCourseRegistration;
use App\Support\RegistrationProjectionContext;
use App\Support\RegistrationModificationWorkflow;
use App\Support\SupplementaryExamTargetGuard;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class RegistrationService
{
    public const DEFAULT_MAX_CREDIT_HOURS = 18;

    public const HIGH_CGPA_MAX_CREDIT_HOURS = 21;

    public const HIGH_CGPA_THRESHOLD = 3.0;

    public const RECOMMENDED_MINIMUM_CREDIT_HOURS = 12;

    /**
     * Canonical lock order: Student -> CourseOffering (ascending id) ->
     * StudentCourseRegistration (ascending id) -> current withdrawal request.
     * See RegistrationLifecycle.
     */

    private const COURSE_REGISTRATION_EVENT_TYPE = 'course_registration';

    public function __construct(
        private AcademicRequirementService $requirements,
        private AcademicCalendarPolicyService $academicCalendarPolicy,
        private GradeService $grades,
        private CourseOfferingScheduleService $schedules,
    ) {
    }

    public function paginate(int $perPage = 15): LengthAwarePaginator
    {
        return StudentCourseRegistration::query()
            ->with(['student', 'courseOffering.course', 'courseOffering.academicYear', 'courseOffering.semester', 'registrationStatus', 'resultStatus'])
            ->latest('student_course_registration_id')
            ->paginate($perPage);
    }

    public function findOrFail(int $registrationId): StudentCourseRegistration
    {
        return StudentCourseRegistration::query()
            ->with(['student', 'courseOffering.course', 'courseOffering.academicYear', 'courseOffering.semester', 'registrationStatus', 'resultStatus'])
            ->findOrFail($registrationId);
    }

    public function registerStudent(array $data, ?int $authenticatedUserId = null): array
    {
        throw RegistrationException::liveWorkflowRequired();
    }

    /**
     * Explicit Exam Board exception: request/advisor, current-year, student-window, OPEN enrollment and timetable gates are waived.
     * No caller-supplied academic identity, status, advisor, date or approval is persisted.
     * Recording also waives new-enrollment eligibility, but requires persisted academic relationship evidence and attempt integrity.
     */
    public function prepareManualGradeRegistration(Student $student, CourseOffering $offering,
        \App\Models\User $actor, array $confirmation): StudentCourseRegistration
    {
        $access = app(\App\Support\ExamManualGradeEntryAccess::class);
        $access->authorizeOffering($actor, $student, $offering);
        if (($confirmation['confirmed'] ?? false) !== true || trim($confirmation['reason'] ?? '') === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['reason' => 'Explicit confirmation and reason are required.']);
        }
        return AcademicPlanContext::transaction(function () use ($student, $offering, $actor, $confirmation, $access) {
            $student = $this->lockStudent((int) $student->getKey());
            $offering = $this->lockOffering((int) $offering->getKey());
            $access->authorizeOffering($actor, $student, $offering);
            foreach (['course_id', 'academic_year_id', 'semester_id'] as $field) {
                if ((int) $offering->$field !== (int) ($confirmation[$field] ?? 0)) {
                    throw new RegistrationException('The selected offering context changed.', status: 409, errorCode: 'manual_grade_entry_stale');
                }
            }
            $approvals = \App\Models\GradePartApproval::query()->where('course_offering_id', $offering->getKey())
                ->orderBy('component_type')->lockForUpdate()->get();
            if ($this->grades->isOfficiallyApprovedOffering($offering)
                || $approvals->contains(fn ($p) => !in_array($p->status, ['draft', 'returned'], true))) {
                throw new RegistrationException('Grading for this offering is locked.', status: 409, errorCode: 'official_result_locked');
            }
            SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsMutable([$offering->getKey()]);
            $existing = StudentCourseRegistration::query()->where('student_id', $student->getKey())
                ->where('course_offering_id', $offering->getKey())->with('registrationStatus')
                ->orderBy('student_course_registration_id')->lockForUpdate()->get();
            if ($existing->count() > 1) {
                throw new RegistrationException('Select an existing attempt explicitly; ambiguous context.', status: 409, errorCode: 'manual_registration_ambiguous');
            }
            $registration = $existing->first();
            if ($registration) {
                SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable((int) $registration->getKey());
                if (! $registration->allowsGradeEntry()) {
                    throw new RegistrationException('Existing attempt is not eligible for manual grading.', status: 409, errorCode: 'manual_registration_ineligible');
                }
            } else {
                // Preserve recording identity/attempt integrity; never revive the ordinary legacy endpoint.
                $this->assertManualGradeAcademicIdentity($student, $offering, $actor);
                if (StudentCourseRegistration::query()->where('student_id', $student->getKey())->academicAttempts(false)
                    ->whereHas('courseOffering', fn ($q) => $q->where('course_id', $offering->course_id)
                        ->where('academic_year_id', $offering->academic_year_id)->where('semester_id', $offering->semester_id))->exists()) {
                    $this->throwDuplicateRegistrationException();
                }
                $registration = $this->performRegisterStudent([
                    'student_id' => $student->getKey(), 'course_offering_id' => $offering->getKey(),
                ], (int) $actor->getKey(), RegistrationMaterializationContext::EXAM_MANUAL_RECORDING)['registration'];
            }
            \App\Models\UserActivityLog::query()->create([
                'user_id' => $actor->getKey(), 'module_code' => 'grades',
                'action_code' => 'manual_grade_entry.registration',
                'description' => json_encode(['student_id' => $student->getKey(),
                    'course_offering_id' => $offering->getKey(), 'registration_id' => $registration->getKey(),
                    'reused' => $existing->isNotEmpty(), 'waived' => $existing->isEmpty() ? \App\Support\ExamManualGradeEntryAccess::RECORDING_EXEMPTIONS : [],
                    'reason' => trim($confirmation['reason'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            return $registration;
        }, 3);
    }

    /** Canonical ordinary-registration eligibility; recording never invokes these enrollment gates. */
    public function assertAcademicRegistrationCandidate(Student $student, CourseOffering $courseOffering): array
    {
        $academicStanding = $this->officialRegistrationAcademicStanding($student);
        if ($this->hasPassedCourse($student, (int) $courseOffering->course_id, $academicStanding)) {
            throw RegistrationException::courseAlreadyPassed();
        }

        $missingPrerequisites = $this->getMissingPrerequisites(
            $student,
            (int) $courseOffering->course_id,
            $academicStanding,
        );
        if ($missingPrerequisites !== []) {
            $labels = collect($missingPrerequisites)
                ->map(fn (array $course): string => $course['course_code'].' - '.$course['course_name'])
                ->implode(', ');

            throw new RegistrationException(
                'Student has missing prerequisites: '.$labels.'.',
                ['course_offering_id' => ['Missing prerequisites: '.$labels.'.']]
            );
        }

        $courseCreditHours = \App\Support\ApplicableCourseCredits::candidateHours($student,$courseOffering);
        $hours = $this->getHoursSnapshot(
            $student,
            (int) $courseOffering->academic_year_id,
            (int) $courseOffering->semester_id,
            $academicStanding,
        );

        if (($hours['registered_hours'] + $courseCreditHours) > $hours['max_allowed_hours']) {
            throw new RegistrationException('Credit hour limit exceeded for this academic term.', [
                'course_offering_id' => ['Credit hour limit exceeded for this academic term.'],
            ]);
        }

        $this->requirements->assertRegistrationCandidateAllowed($student, $courseOffering);

        return [$academicStanding, $hours];
    }

    public function assertManualGradeAcademicIdentity(Student $student, CourseOffering $offering, \App\Models\User $actor): void
    {
        if ($student->academic_program_id === null
            || (int) $student->academic_program_id !== (int) $offering->academic_program_id
            || !in_array($offering->status, ['open', 'closed'], true)
            || !AcademicYear::query()->whereKey($offering->academic_year_id)->exists()
            || !Semester::query()->whereKey($offering->semester_id)->exists()) {
            throw new RegistrationException('هوية المقرر أو البرنامج أو فترة العلامات غير متوافقة.', status: 409, errorCode: 'manual_academic_context_invalid');
        }
        app(CourseOfferingContextService::class)->resolveManualRecordingIdentity($student, $offering->course,
            (int) $offering->academic_year_id, (int) $offering->semester_id, $actor);
    }

    public function registerStudentWithinTransaction(array $data, ?int $authenticatedUserId = null): array
    {
        try {
            return $this->performRegisterStudent(
                $data,
                $authenticatedUserId,
                RegistrationMaterializationContext::STUDENT_WINDOW,
            );
        } catch (QueryException $exception) {
            if ($this->isDuplicateRegistrationQueryException($exception)) {
                $this->throwDuplicateRegistrationException();
            }

            throw $exception;
        }
    }

    /** Trusted boundary bound to a current submitted request and its item. */
    public function materializeAdvisorApprovedRequestItemWithinTransaction(
        StudentRegistrationRequest $request,
        StudentRegistrationRequestItem $item,
        int $advisorUserId,
        ?CarbonInterface $at = null,
    ): array {
        if (DB::transactionLevel() < 1 || ! $request->exists || ! $item->exists) {
            throw RegistrationException::liveWorkflowRequired();
        }

        $lockedRequest = StudentRegistrationRequest::query()
            ->whereKey($request->getKey())
            ->lockForUpdate()
            ->first();
        $lockedItem = StudentRegistrationRequestItem::query()
            ->whereKey($item->getKey())
            ->lockForUpdate()
            ->first();

        if ($lockedRequest === null
            || $lockedItem === null
            || ! $lockedRequest->isSubmitted()
            || $lockedRequest->expired_at !== null
            || $lockedRequest->approved_at !== null
            || (int) $lockedItem->student_registration_request_id !== (int) $lockedRequest->getKey()
            || $lockedItem->student_course_registration_id !== null
        ) {
            throw RegistrationException::liveWorkflowRequired();
        }

        AcademicPlanRecords::assertCurrentRequest($lockedRequest);
        $requestPeerOfferingIds = StudentRegistrationRequestItem::query()
            ->where('student_registration_request_id', $lockedRequest->getKey())
            ->where('student_registration_request_item_id', '<>', $lockedItem->getKey())
            ->orderBy('student_registration_request_item_id')
            ->lockForUpdate()
            ->pluck('course_offering_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $offering = CourseOffering::query()
            ->whereKey($lockedItem->course_offering_id)
            ->lockForUpdate()
            ->first();
        if ($offering === null
            || (int) $offering->academic_year_id !== (int) $lockedRequest->academic_year_id
            || (int) $offering->semester_id !== (int) $lockedRequest->semester_id
        ) {
            throw RegistrationException::liveWorkflowRequired();
        }

        $evaluatedAt = $at === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($at)->utc();
        $deadline = $this->courseRegistrationDeadlines(
            (int) $lockedRequest->academic_year_id,
            (int) $lockedRequest->semester_id,
            $evaluatedAt,
        );
        if ($deadline->phase === CourseRegistrationPhase::CONFIGURATION_ERROR) {
            $this->throwDeadlineConfigurationException($deadline);
        }
        if (! $deadline->isAdvisorDecisionOpen()
            || $lockedRequest->last_submitted_at === null
            || $deadline->startsAt === null
            || $deadline->studentRegistrationEndsAt === null
            || CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->lt($deadline->startsAt)
            || CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->gt($deadline->studentRegistrationEndsAt)
        ) {
            throw RegistrationException::courseRegistrationWindowClosed();
        }

        try {
            return $this->performRegisterStudent(
                [
                    'student_id' => (int) $lockedRequest->student_id,
                    'course_offering_id' => (int) $lockedItem->course_offering_id,
                    'advisor_user_id' => $advisorUserId,
                    'registration_date' => $evaluatedAt->toDateString(),
                ],
                $advisorUserId,
                RegistrationMaterializationContext::ADVISOR_APPROVAL,
                $requestPeerOfferingIds,
            );
        } catch (QueryException $exception) {
            if ($this->isDuplicateRegistrationQueryException($exception)) {
                $this->throwDuplicateRegistrationException();
            }

            throw $exception;
        }
    }

    /** Trusted boundary bound to a current submitted Phase 5 add item. */
    public function materializeAdvisorApprovedModificationItemWithinTransaction(
        StudentRegistrationModificationRequest $request,
        StudentRegistrationModificationItem $item,
        int $advisorUserId,
        ?CarbonInterface $at = null,
    ): array {
        if (DB::transactionLevel() < 1 || ! $request->exists || ! $item->exists) {
            throw RegistrationException::liveWorkflowRequired();
        }

        $lockedRequest = StudentRegistrationModificationRequest::query()
            ->whereKey($request->getKey())
            ->lockForUpdate()
            ->first();
        $lockedStudent = $lockedRequest === null ? null : Student::query()
            ->whereKey($lockedRequest->student_id)
            ->lockForUpdate()
            ->first();
        $itemSnapshot = StudentRegistrationModificationItem::query()
            ->whereKey($item->getKey())
            ->first();
        if ($lockedRequest === null
            || $lockedStudent === null
            || $itemSnapshot === null
            || $lockedRequest->status !== RegistrationModificationWorkflow::STATUS_SUBMITTED
            || ! $lockedRequest->isCurrent()
            || $lockedRequest->expired_at !== null
            || $lockedRequest->superseded_at !== null
            || $lockedRequest->approved_at !== null
            || $lockedRequest->materialized_at !== null
            || $itemSnapshot->operation !== RegistrationModificationWorkflow::OPERATION_ADD
            || (int) $itemSnapshot->student_registration_modification_request_id !== (int) $lockedRequest->getKey()
            || $itemSnapshot->source_student_course_registration_id !== null
            || $itemSnapshot->materialized_student_course_registration_id !== null
        ) {
            throw RegistrationException::liveWorkflowRequired();
        }

        AcademicPlanRecords::assertCurrentRequest($lockedRequest);
        $peerIds = StudentRegistrationModificationItem::query()
            ->where('student_registration_modification_request_id', $lockedRequest->getKey())
            ->where('operation', RegistrationModificationWorkflow::OPERATION_ADD)
            ->where('student_registration_modification_item_id', '<>', $itemSnapshot->getKey())
            ->orderBy('course_offering_id')
            ->pluck('course_offering_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $offering = CourseOffering::query()
            ->whereKey($itemSnapshot->course_offering_id)
            ->lockForUpdate()
            ->first();
        if ($offering === null
            || (int) $offering->academic_year_id !== (int) $lockedRequest->academic_year_id
            || (int) $offering->semester_id !== (int) $lockedRequest->semester_id
        ) {
            throw RegistrationException::liveWorkflowRequired();
        }

        // The Offering owns the operational transition and is locked before
        // the persisted delta item. The request lock prevents supported edits
        // while these identifiers are being resolved.
        $lockedItem = StudentRegistrationModificationItem::query()
            ->whereKey($itemSnapshot->getKey())
            ->lockForUpdate()
            ->first();
        if ($lockedItem === null
            || $lockedItem->operation !== RegistrationModificationWorkflow::OPERATION_ADD
            || (int) $lockedItem->student_registration_modification_request_id !== (int) $lockedRequest->getKey()
            || (int) $lockedItem->course_offering_id !== (int) $offering->getKey()
            || $lockedItem->source_student_course_registration_id !== null
            || $lockedItem->materialized_student_course_registration_id !== null
        ) {
            throw RegistrationException::liveWorkflowRequired();
        }

        $evaluatedAt = $at === null ? CarbonImmutable::now('UTC') : CarbonImmutable::instance($at)->utc();
        $deadline = $this->courseRegistrationDeadlines(
            (int) $lockedRequest->academic_year_id,
            (int) $lockedRequest->semester_id,
            $evaluatedAt,
        );
        if ($deadline->phase === CourseRegistrationPhase::CONFIGURATION_ERROR) {
            $this->throwDeadlineConfigurationException($deadline);
        }
        if (! $deadline->isAdvisorDecisionOpen()
            || $lockedRequest->last_submitted_at === null
            || $deadline->startsAt === null
            || $deadline->studentRegistrationEndsAt === null
            || CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->lt($deadline->startsAt)
            || CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->gt($deadline->studentRegistrationEndsAt)
        ) {
            throw RegistrationException::courseRegistrationWindowClosed();
        }

        return $this->performRegisterStudent([
            'student_id' => (int) $lockedRequest->student_id,
            'course_offering_id' => (int) $lockedItem->course_offering_id,
            'advisor_user_id' => $advisorUserId,
            'registration_date' => $evaluatedAt->toDateString(),
        ], $advisorUserId, RegistrationMaterializationContext::ADVISOR_APPROVAL, $peerIds);
    }

    public function materializeAdvisorApprovedReplacementItemWithinTransaction(
        StudentRegistrationReplacementRequest $request,
        StudentRegistrationReplacementItem $item,
        int $advisorUserId,
        ?CarbonInterface $at = null,
    ): array {
        if (DB::transactionLevel()<1 || !$request->exists || !$item->exists) throw RegistrationException::liveWorkflowRequired();
        $evaluatedAt=$at===null?CarbonImmutable::now('UTC'):CarbonImmutable::instance($at)->utc();
        $lockedRequest=StudentRegistrationReplacementRequest::query()->whereKey($request->getKey())->lockForUpdate()->first();
        $lockedStudent=$lockedRequest===null?null:Student::query()->whereKey($lockedRequest->student_id)->lockForUpdate()->first();
        if($lockedRequest===null||$lockedStudent===null||$lockedRequest->status!=='submitted'||(int)$lockedRequest->current_slot!==1||$lockedRequest->expired_at!==null||$lockedRequest->superseded_at!==null||$lockedRequest->approved_at!==null||$lockedRequest->materialized_at!==null)throw RegistrationException::liveWorkflowRequired();
        AcademicPlanRecords::assertCurrentRequest($lockedRequest);

        $deadline=$this->academicCalendarPolicy->courseRegistrationReplacementDeadlines((int)$lockedRequest->academic_year_id,(int)$lockedRequest->semester_id,$evaluatedAt);
        if((int)$deadline->academicCalendarEventId!==(int)$lockedRequest->academic_calendar_event_id)throw SemesterRegistrationPhase6Exception::stale();
        if(!$deadline->isAdvisorDecisionOpen()||$lockedRequest->last_submitted_at===null||$deadline->startsAt===null||$deadline->studentRegistrationEndsAt===null||CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->lt($deadline->startsAt)||CarbonImmutable::instance($lockedRequest->last_submitted_at)->utc()->gt($deadline->studentRegistrationEndsAt))throw RegistrationException::courseRegistrationWindowClosed();

        $snapshot=StudentRegistrationReplacementItem::query()->where('student_registration_replacement_request_id',$lockedRequest->getKey())->orderBy('student_registration_replacement_item_id')->get();
        if($snapshot->isEmpty()||!$snapshot->contains(fn($row)=>(int)$row->getKey()===(int)$item->getKey()))throw RegistrationException::liveWorkflowRequired();
        $sourceIds=$snapshot->pluck('source_student_course_registration_id')->map(fn($id)=>(int)$id)->sort()->values();
        $targetIds=$snapshot->pluck('replacement_course_offering_id')->map(fn($id)=>(int)$id)->sort()->values();
        $sources=StudentCourseRegistration::query()->with('registrationStatus')->whereIn('student_course_registration_id',$sourceIds)->orderBy('student_course_registration_id')->lockForUpdate()->get()->keyBy('student_course_registration_id');
        $targets=CourseOffering::query()->with('course')->whereIn('course_offering_id',$targetIds)->orderBy('course_offering_id')->lockForUpdate()->get()->keyBy('course_offering_id');
        $items=StudentRegistrationReplacementItem::query()->where('student_registration_replacement_request_id',$lockedRequest->getKey())->orderBy('student_registration_replacement_item_id')->lockForUpdate()->get();
        if($items->pluck('student_registration_replacement_item_id')->all()!==$snapshot->pluck('student_registration_replacement_item_id')->all()
            ||$items->count()!==$sourceIds->unique()->count()||$items->count()!==$targetIds->unique()->count()
            ||$sources->count()!==$sourceIds->unique()->count()||$targets->count()!==$targetIds->unique()->count())throw SemesterRegistrationPhase6Exception::stale();

        $governance=app(SemesterOfferingGovernanceService::class);
        foreach($items as $lockedItem){
            if((int)$lockedItem->student_registration_replacement_request_id!==(int)$lockedRequest->getKey()||$lockedItem->materialized_student_course_registration_id!==null||$lockedItem->source_consumed_slot!==null)throw RegistrationException::liveWorkflowRequired();
            $source=$sources->get((int)$lockedItem->source_student_course_registration_id);$target=$targets->get((int)$lockedItem->replacement_course_offering_id);
            $review=CourseOfferingMinimumEnrollmentReview::query()->whereKey($lockedItem->source_minimum_enrollment_review_id)->lockForUpdate()->first();
            $closure=$review?->course_offering_closure_request_id===null?null:CourseOfferingClosureRequest::query()->whereKey($review->course_offering_closure_request_id)->lockForUpdate()->first();
            if($source===null||$target===null||(int)$source->student_id!==(int)$lockedStudent->getKey()||$source->registrationStatus?->status_code!==StudentCourseRegistration::CANCELLED_STATUS||$review===null||(int)$review->course_offering_id!==(int)$source->course_offering_id||$review->status!=='cancelled'||(int)$review->academic_year_id!==(int)$lockedRequest->academic_year_id||(int)$review->semester_id!==(int)$lockedRequest->semester_id||$closure===null||(int)$closure->course_offering_id!==(int)$source->course_offering_id||$closure->materialized_at===null||$closure->status!=='approved'||StudentRegistrationReplacementItem::query()->where('source_student_course_registration_id',$source->getKey())->where('source_consumed_slot',1)->where('student_registration_replacement_item_id','<>',$lockedItem->getKey())->exists())throw SemesterRegistrationPhase6Exception::stale();
            if($target->status!=='open'||(int)$target->academic_year_id!==(int)$lockedRequest->academic_year_id||(int)$target->semester_id!==(int)$lockedRequest->semester_id||(int)$target->academic_program_id!==(int)$lockedStudent->academic_program_id)throw SemesterRegistrationPhase6Exception::fail('replacement_target_not_eligible','Replacement target is not eligible.');
            $governance->assertFinallyApprovedForReplacement($target);
        }

        $targetCollection=$targets->values();$failures=$this->evaluateRegistrationCandidatesForProjection($lockedStudent,$targetCollection);
        $currentIds=$this->currentOfferingIds($lockedStudent);foreach($targetIds->unique() as $targetId)if(in_array((int)$targetId,$currentIds,true))$failures[]=['course_offering_id'=>(int)$targetId,'reason'=>'registration_duplicate'];
        $projection=new RegistrationProjectionContext(proposedAddOfferingIds:$targetIds->unique()->all());
        $requirementFailures=$this->requirements->validateProjectedCandidates($lockedStudent,$targetCollection,$projection);
        $timetables=$this->schedules->registrationEvaluations($lockedStudent,$targetCollection,$currentIds,$targetIds->unique()->all());foreach($timetables as $targetId=>$evaluation)if(($evaluation['reason']??null)!==null)$failures[]=['course_offering_id'=>(int)$targetId,'reason'=>$evaluation['reason'],'timetable'=>$evaluation];
        $hours=$this->hoursSnapshot($lockedStudent,(int)$lockedRequest->academic_year_id,(int)$lockedRequest->semester_id);$replacementHours=(int)$targetCollection->sum(fn($offering)=>\App\Support\ApplicableCourseCredits::candidateHours($lockedStudent,$offering));if($hours['registered_hours']+$replacementHours>$hours['max_allowed_hours'])$failures[]=['reason'=>'credit_hours_exceeded'];
        if($failures!==[]||$requirementFailures!==[])throw SemesterRegistrationPhase6Exception::fail('registration_replacement_validation_failed','The complete replacement request is not eligible.',409,['items'=>array_merge($failures,$requirementFailures)]);

        if($items->firstWhere('student_registration_replacement_item_id',$item->getKey())===null)throw RegistrationException::liveWorkflowRequired();
        $materialized=[];
        foreach($items->sortBy('replacement_course_offering_id') as $lockedItem){
            $peerOfferingIds=$targetIds->reject(fn($id)=>(int)$id===(int)$lockedItem->replacement_course_offering_id)->unique()->values()->all();
            $result=$this->performRegisterStudent(['student_id'=>(int)$lockedRequest->student_id,'course_offering_id'=>(int)$lockedItem->replacement_course_offering_id,'advisor_user_id'=>$advisorUserId,'registration_date'=>$evaluatedAt->toDateString()],$advisorUserId,RegistrationMaterializationContext::ADVISOR_APPROVAL,$peerOfferingIds);
            try{$lockedItem->update(['materialized_student_course_registration_id'=>$result['registration']->getKey(),'source_consumed_slot'=>1]);}
            catch(QueryException $exception){$message=strtolower($exception->getMessage());if(str_contains($message,'uq_srrpi_source_consumed')||str_contains($message,'source_student_course_registration_id, student_registration_replacement_items.source_consumed_slot'))throw SemesterRegistrationPhase6Exception::consumed();throw $exception;}
            $materialized[(int)$lockedItem->getKey()]=$result['registration'];
        }
        return ['registrations'=>$materialized];
    }

    public function hoursSnapshot(
        Student $student,
        int $academicYearId,
        int $semesterId,
        ?RegistrationProjectionContext $projection = null,
    ): array
    {
        return $this->getHoursSnapshot($student, $academicYearId, $semesterId, projection: $projection);
    }

    public function currentOfferingIds(Student $student, ?RegistrationProjectionContext $projection = null): array
    {
        return $this->currentRegisteredOfferingIds($student, $projection);
    }

    public function courseRegistrationWindow(int $academicYearId, int $semesterId): AcademicCalendarPolicyResult
    {
        return $this->academicCalendarPolicy->evaluate(
            self::COURSE_REGISTRATION_EVENT_TYPE,
            $academicYearId,
            $semesterId,
        );
    }

    public function courseRegistrationDeadlines(
        int $academicYearId,
        int $semesterId,
        ?CarbonInterface $at = null,
    ): CourseRegistrationDeadlineResult {
        return $this->academicCalendarPolicy->courseRegistrationDeadlines(
            $academicYearId,
            $semesterId,
            $at,
        );
    }

    public function courseRegistrationReplacementDeadlines(
        int $academicYearId,
        int $semesterId,
        ?CarbonInterface $at = null,
    ): CourseRegistrationDeadlineResult {
        return $this->academicCalendarPolicy->courseRegistrationReplacementDeadlines($academicYearId, $semesterId, $at);
    }

    public function assertCourseRegistrationWindowOpen(int $academicYearId, int $semesterId): void
    {
        $this->assertCourseRegistrationStudentWindowOpen($academicYearId, $semesterId);
    }

    public function assertCourseRegistrationStudentWindowOpen(
        int $academicYearId,
        int $semesterId,
        ?CarbonInterface $at = null,
    ): void {
        $result = $this->courseRegistrationDeadlines($academicYearId, $semesterId, $at);
        if ($result->phase === CourseRegistrationPhase::STUDENT_OPEN) {
            return;
        }
        if ($result->phase !== CourseRegistrationPhase::CONFIGURATION_ERROR) {
            throw RegistrationException::courseRegistrationWindowClosed();
        }
        $this->throwDeadlineConfigurationException($result);
    }

    private function throwDeadlineConfigurationException(CourseRegistrationDeadlineResult $result): never
    {
        if (in_array($result->reasonCode, ['unknown_academic_year', 'academic_year_not_operational'], true)) {
            throw RegistrationException::academicCalendarYearContextInvalid();
        }
        if (in_array($result->reasonCode, ['unknown_semester', 'semester_inactive'], true)) {
            throw RegistrationException::academicCalendarSemesterContextInvalid();
        }

        throw RegistrationException::academicCalendarConfigurationInvalid();
    }

    /**
     * Staff entry of courses already confirmed by the advisor on paper.
     * Academic gates stay in force. The student self-registration window does not.
     *
     * @param  list<int>  $offeringIds
     * @return array{registered_count: int, registered_hours: int, max_allowed_hours: int, remaining_hours: int}
     */
    public function registerByStudentAffairs(User $actor, int $studentId, array $offeringIds): array
    {
        if (! $actor->hasPermission(StudentAffairsCourseRegistration::PERMISSION)) {
            throw new AccessDeniedHttpException('لا تملك صلاحية تسجيل مواد الطلاب.');
        }

        $offeringIds = array_values(array_unique(array_map(intval(...), $offeringIds)));
        if ($offeringIds === []) {
            throw new RegistrationException('اختر مادة واحدة على الأقل.', [
                'course_offering_ids' => ['اختر مادة واحدة على الأقل.'],
            ]);
        }

        $offerings = CourseOffering::query()->whereIn('course_offering_id', $offeringIds)->get();
        if ($offerings->count() !== count($offeringIds)) {
            throw new RegistrationException('إحدى المواد المختارة غير موجودة.', [
                'course_offering_ids' => ['إحدى المواد المختارة غير موجودة.'],
            ]);
        }
        if ($offerings->pluck('academic_year_id')->unique()->count() !== 1
            || $offerings->pluck('semester_id')->unique()->count() !== 1) {
            throw new RegistrationException('كل المواد يجب أن تكون من نفس السنة والفصل.', [
                'course_offering_ids' => ['كل المواد يجب أن تكون من نفس السنة والفصل.'],
            ]);
        }

        AcademicPlanRecords::ensureRegistrationPlanLookup();

        try {
            return AcademicPlanContext::transaction(function () use ($actor, $studentId, $offeringIds): array {
                try {
                    $results = [];
                    foreach ($offeringIds as $index => $offeringId) {
                        $results[] = $this->performRegisterStudent([
                            'student_id' => $studentId,
                            'course_offering_id' => $offeringId,
                            'notes' => StudentAffairsCourseRegistration::NOTE,
                        ], (int) $actor->getKey(), RegistrationMaterializationContext::STUDENT_AFFAIRS_ENTRY, array_values(array_slice($offeringIds, $index + 1)));
                    }
                } catch (QueryException $exception) {
                    if ($this->isDuplicateRegistrationQueryException($exception)) {
                        throw new RegistrationException('الطالب مسجّل أصلًا في إحدى هذه المواد.', [
                            'course_offering_id' => ['الطالب مسجّل أصلًا في إحدى هذه المواد.'],
                        ]);
                    }

                    throw $exception;
                }
                $last = $results[array_key_last($results)];

                return [
                    'registered_count' => count($results),
                    'registered_hours' => (int) $last['registered_hours'],
                    'max_allowed_hours' => (int) $last['max_allowed_hours'],
                    'remaining_hours' => (int) $last['remaining_hours'],
                ];
            });
        } catch (QueryException $exception) {
            if ($this->isDuplicateRegistrationQueryException($exception)) {
                throw new RegistrationException('الطالب مسجّل أصلًا في إحدى هذه المواد.', [
                    'course_offering_id' => ['الطالب مسجّل أصلًا في إحدى هذه المواد.'],
                ]);
            }

            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            throw new RegistrationException(
                $driverCode === 0 ? 'تعذر تسجيل المواد المختارة.' : 'تعذر تسجيل المواد المختارة. ('.$driverCode.')',
                ['course_offering_ids' => ['تعذر تسجيل المواد المختارة.']],
                409,
                'student_affairs_registration_failed',
            );
        } catch (RegistrationException $exception) {
            if (preg_match('/\p{Arabic}/u', $exception->getMessage()) === 1) {
                throw $exception;
            }

            throw new RegistrationException(
                $this->studentAffairsRegistrationMessage($exception),
                $exception->errors,
                $exception->status,
                $exception->errorCode,
                $exception->data,
            );
        }
    }

    private function studentAffairsRegistrationMessage(RegistrationException $exception): string
    {
        $byCode = match ($exception->errorCode) {
            RegistrationException::COURSE_ALREADY_PASSED => 'الطالب ناجح أصلًا في هذه المادة.',
            RegistrationException::TIMETABLE_CONFLICT => 'يوجد تعارض في أوقات المواد المختارة.',
            RegistrationException::OFFERING_SCHEDULE_INCOMPLETE => 'جدول إحدى المواد غير مكتمل.',
            RegistrationException::TIMETABLE_REFERENCE_INCOMPLETE => 'جدول إحدى المواد المرجعية غير مكتمل.',
            RegistrationException::TIMETABLE_SCHEMA_NOT_READY => 'جدول المواد غير جاهز.',
            default => null,
        };
        if ($byCode !== null) {
            return $byCode;
        }

        $message = $exception->getMessage();
        if (str_contains($message, 'not open for registration')) {
            return 'المادة غير مفتوحة للتسجيل.';
        }
        if (str_contains($message, 'already registered')) {
            return 'الطالب مسجّل أصلًا في إحدى هذه المواد.';
        }
        if (str_contains($message, 'missing prerequisites')) {
            return 'تنقص الطالب متطلبات سابقة: '.str_replace('Student has missing prerequisites: ', '', $message);
        }
        if (str_contains($message, 'Credit hour limit')) {
            return 'تجاوز مجموع الساعات الحد الأعلى المسموح لهذا الفصل.';
        }
        if (str_contains($message, 'student does not exist')) {
            return 'الطالب غير موجود.';
        }
        if (str_contains($message, 'not part of the student current program')) {
            return 'المادة ليست ضمن خطة الطالب الحالية.';
        }
        if (str_contains($message, 'not available')) {
            return 'المادة غير مطروحة لبرنامج الطالب.';
        }

        return 'تعذر تسجيل المواد المختارة.';
    }

    private function performRegisterStudent(
        array $data,
        ?int $authenticatedUserId,
        RegistrationMaterializationContext $context,
        array $requestOfferingIds = [],
    ): array
    {
        $student = Student::query()
            ->whereKey($data['student_id'])
            ->lockForUpdate()
            ->first();
        if ($student === null) {
            throw new RegistrationException('The selected student does not exist.', [
                'student_id' => ['The selected student does not exist.'],
            ]);
        }

        $courseOffering = CourseOffering::query()
            ->with('course')
            ->whereKey($data['course_offering_id'])
            ->lockForUpdate()
            ->first();

        if ($courseOffering === null) {
            throw new RegistrationException('The selected course offering does not exist.', [
                'course_offering_id' => ['The selected course offering does not exist.'],
            ]);
        }

        if ($courseOffering->status !== 'open' && $context !== RegistrationMaterializationContext::EXAM_MANUAL_RECORDING) {
            throw new RegistrationException('The selected course offering is not open for registration.', [
                'course_offering_id' => ['The selected course offering is not open for registration.'],
            ]);
        }

        StudentCourseRegistration::query()
            ->where('student_id', $student->student_id)
            ->where('course_offering_id', $courseOffering->course_offering_id)
            ->orderBy('student_course_registration_id')
            ->lockForUpdate()
            ->get();

        if ($this->registrationExists($student->student_id, $courseOffering->course_offering_id)) {
            $this->throwDuplicateRegistrationException();
        }

        $existing = $this->lockedRegistrationForOffering(
            $student->student_id,
            $courseOffering->course_offering_id
        );
        if ($existing !== null
            && $existing->registrationStatus?->status_code === StudentCourseRegistration::WITHDRAWN_STATUS) {
            throw RegistrationException::withdrawnNotReactivatable();
        }

        if ($context !== RegistrationMaterializationContext::EXAM_MANUAL_RECORDING) {
            [$academicStanding] = $this->assertAcademicRegistrationCandidate($student, $courseOffering);
        }
        $registeredByUserId = $authenticatedUserId;
        if ($registeredByUserId === null) {
            throw new RegistrationException('registered_by_user_id is required when no authenticated user is available.', [
                'registered_by_user_id' => ['The registered by user field is required.'],
            ]);
        }

        $registeredStatusId = $this->registrationStatusId('registered');
        if ($registeredStatusId === null) {
            throw new ModelNotFoundException('Registration status "registered" was not found.');
        }

        // Direct/student materialization always receives a fresh evaluation
        // after locking the authoritative Offering. The advisor entry point
        // independently re-locks and validates its submitted request proof and
        // deadlines before it can reach this shared persistence core.
        if ($context === RegistrationMaterializationContext::STUDENT_WINDOW) {
            $this->assertCourseRegistrationStudentWindowOpen(
                (int) $courseOffering->academic_year_id,
                (int) $courseOffering->semester_id,
            );
        }

        // Selected only by the authorized domain boundary; never by request input.
        if ($context !== RegistrationMaterializationContext::EXAM_MANUAL_RECORDING) {
            $timetable = $this->schedules->registrationEvaluations(
                $student,
                collect([$courseOffering]),
                $this->currentRegisteredOfferingIds($student),
                $requestOfferingIds,
            )[(int) $courseOffering->course_offering_id];
            $this->assertTimetableEvaluation($timetable);
        }

        $registrationDate = $data['registration_date'] ?? now()->toDateString();
        $reactivatable = $this->findReactivatableRegistration(
            $student->student_id,
            $courseOffering->course_offering_id
        );

        if ($reactivatable !== null) {
            $reactivatable->update([
                'registration_date' => $registrationDate,
                'registered_by_user_id' => $registeredByUserId,
                'advisor_user_id' => $data['advisor_user_id'] ?? null,
                'registration_status_id' => $registeredStatusId,
                'result_status_id' => null,
                'notes' => $data['notes'] ?? null,
            ]);
            $registration = $reactivatable->fresh();
        } else {
            $registration = StudentCourseRegistration::query()->create([
                'student_id' => $student->student_id,
                'course_offering_id' => $courseOffering->course_offering_id,
                'registration_date' => $registrationDate,
                'registered_by_user_id' => $registeredByUserId,
                'advisor_user_id' => $data['advisor_user_id'] ?? null,
                'registration_status_id' => $registeredStatusId,
                'result_status_id' => null,
                'notes' => $data['notes'] ?? null,
            ]);
        }

        AcademicPlanRecords::pinRegistration($registration, $student, (int) $courseOffering->course_id);

        $registration->load([
            'student',
            'courseOffering.course',
            'courseOffering.academicYear',
            'courseOffering.semester',
            'registrationStatus',
        ]);

        if ($context === RegistrationMaterializationContext::EXAM_MANUAL_RECORDING) {
            return ['registration' => $registration];
        }

        $updatedHours = $this->getHoursSnapshot(
            $student,
            (int) $courseOffering->academic_year_id,
            (int) $courseOffering->semester_id,
            $academicStanding,
        );

        return [
            'registration' => $registration,
            'registered_hours' => $updatedHours['registered_hours'],
            'max_allowed_hours' => $updatedHours['max_allowed_hours'],
            'remaining_hours' => $updatedHours['remaining_hours'],
        ];
    }

    private function registrationExists(int $studentId, int $courseOfferingId): bool
    {
        return StudentCourseRegistration::query()
            ->where('student_id', $studentId)
            ->where('course_offering_id', $courseOfferingId)
            ->whereHas(
                'registrationStatus',
                fn (Builder $query) => $query->where('status_code', StudentCourseRegistration::CURRENT_STATUS)
            )
            ->exists();
    }

    private function findReactivatableRegistration(int $studentId, int $courseOfferingId): ?StudentCourseRegistration
    {
        $registration = StudentCourseRegistration::query()
            ->with('registrationStatus')
            ->where('student_id', $studentId)
            ->where('course_offering_id', $courseOfferingId)
            ->whereHas(
                'registrationStatus',
                fn (Builder $query) => $query->whereIn('status_code', StudentCourseRegistration::REACTIVATABLE_STATUSES)
            )
            ->first();

        // An explicitly voided experimental entry is historical correction evidence,
        // not an ordinary student drop that may be silently reactivated.
        if ($registration && \App\Services\TranscriptReplacement\ExperimentalRegistrationCorrectionEvidence::hasCorrection((int) $registration->getKey())) {
            throw RegistrationException::liveWorkflowRequired();
        }

        return $registration;
    }

    private function lockedRegistrationForOffering(int $studentId, int $courseOfferingId): ?StudentCourseRegistration
    {
        return StudentCourseRegistration::query()
            ->with('registrationStatus')
            ->where('student_id', $studentId)
            ->where('course_offering_id', $courseOfferingId)
            ->orderBy('student_course_registration_id')
            ->first();
    }

    private function isDuplicateRegistrationQueryException(QueryException $exception): bool
    {
        $errorCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        return $errorCode === 1062
            || str_contains($message, 'uq_student_course_offering');
    }

    private function throwDuplicateRegistrationException(): never
    {
        throw new RegistrationException('Student is already registered in this course offering.', [
            'course_offering_id' => ['Student is already registered in this course offering.'],
        ]);
    }

    public function dropRegistration(StudentCourseRegistration $registration): StudentCourseRegistration
    {
        throw RegistrationException::liveWorkflowRequired();
    }

    public function withdrawRegistration(StudentCourseRegistration $registration): StudentCourseRegistration
    {
        throw RegistrationException::liveWorkflowRequired();
    }

    public function selfDrop(Student $student, StudentCourseRegistration $registration): StudentCourseRegistration
    {
        return AcademicPlanContext::transaction(function () use ($student, $registration): StudentCourseRegistration {
            $this->lockStudent((int) $student->student_id);
            $offering = $this->lockOffering((int) $registration->course_offering_id);
            $locked = $this->lockRegistration((int) $registration->student_course_registration_id);
            $locked->load(['registrationStatus', 'courseOffering']);

            if ((int) $locked->student_id !== (int) $student->student_id) {
                throw RegistrationException::notOwned();
            }

            $statusCode = $locked->registrationStatus?->status_code;
            if (in_array($statusCode, [
                StudentCourseRegistration::DROPPED_STATUS,
                StudentCourseRegistration::WITHDRAWN_STATUS,
            ], true)) {
                throw RegistrationException::notCurrent();
            }

            if ($statusCode !== StudentCourseRegistration::CURRENT_STATUS) {
                throw RegistrationException::notCurrent();
            }

            if ($offering->status !== 'open') {
                throw RegistrationException::selfDropClosed();
            }

            $workflowManagedTerm = StudentRegistrationRequest::query()
                ->where('student_id', $locked->student_id)
                ->where('academic_year_id', $offering->academic_year_id)
                ->where('semester_id', $offering->semester_id)
                ->where('status', StudentRegistrationRequest::STATUS_APPROVED)
                ->exists();
            if ($workflowManagedTerm) {
                throw RegistrationException::registrationModificationRequired();
            }

            $this->transitionRegisteredToDropped($locked, $offering);

            return $locked->fresh()->load([
                'student',
                'courseOffering.course',
                'courseOffering.academicYear',
                'courseOffering.semester',
                'registrationStatus',
                'resultStatus',
            ]);
        });
    }

    public function transitionRegisteredToDropped(
        StudentCourseRegistration $lockedRegistration,
        CourseOffering $lockedOffering
    ): void {
        \App\Support\IncompleteOutcomeGuard::assertRegistrationTransition((int) $lockedRegistration->getKey(), 'dropped');
        SupplementaryExamTargetGuard::assertAvailable((int) $lockedRegistration->getKey());
        SupplementaryExamTargetGuard::assertFixedRosterAvailable((int) $lockedRegistration->getKey());
        $this->assertLockedRegistrationIsRegistered($lockedRegistration);
        $droppedStatusId = $this->registrationStatusId(StudentCourseRegistration::DROPPED_STATUS);
        if ($droppedStatusId === null) {
            throw new ModelNotFoundException('Registration status "dropped" was not found.');
        }

        $lockedRegistration->update(['registration_status_id' => $droppedStatusId]);
    }

    public function transitionRegisteredToWithdrawn(
        StudentCourseRegistration $lockedRegistration,
        CourseOffering $lockedOffering
    ): void {
        \App\Support\IncompleteOutcomeGuard::assertRegistrationTransition((int) $lockedRegistration->getKey(), 'withdrawn');
        SupplementaryExamTargetGuard::assertAvailable((int) $lockedRegistration->getKey());
        SupplementaryExamTargetGuard::assertFixedRosterAvailable((int) $lockedRegistration->getKey());
        $this->assertLockedRegistrationIsRegistered($lockedRegistration);
        $withdrawnStatusId = $this->registrationStatusId(StudentCourseRegistration::WITHDRAWN_STATUS);
        if ($withdrawnStatusId === null) {
            throw new ModelNotFoundException('Registration status "withdrawn" was not found.');
        }

        $lockedRegistration->update(['registration_status_id' => $withdrawnStatusId]);
    }

    public function transitionRegisteredToCancelled(
        StudentCourseRegistration $lockedRegistration,
        CourseOffering $lockedOffering
    ): void {
        \App\Support\IncompleteOutcomeGuard::assertRegistrationTransition((int) $lockedRegistration->getKey(), 'cancelled');
        SupplementaryExamTargetGuard::assertAvailable((int) $lockedRegistration->getKey());
        SupplementaryExamTargetGuard::assertFixedRosterAvailable((int) $lockedRegistration->getKey());
        $this->assertLockedRegistrationIsRegistered($lockedRegistration);
        if ($lockedOffering->status !== CourseOfferingOpeningService::STATUS_CLOSED) throw RegistrationException::notCurrent();
        $statusId=$this->registrationStatusId(StudentCourseRegistration::CANCELLED_STATUS);
        if ($statusId===null) throw new ModelNotFoundException('Registration status "cancelled" was not found.');
        $lockedRegistration->update(['registration_status_id'=>$statusId]);
    }

    public function lockStudent(int $studentId): Student
    {
        $student = Student::query()->whereKey($studentId)->lockForUpdate()->first();
        if ($student === null) {
            throw new RegistrationException('The selected student does not exist.', [
                'student_id' => ['The selected student does not exist.'],
            ]);
        }

        return $student;
    }

    public function lockOffering(int $offeringId): CourseOffering
    {
        $offering = CourseOffering::query()->whereKey($offeringId)->lockForUpdate()->first();
        if ($offering === null) {
            throw new RegistrationException('The selected course offering does not exist.', [
                'course_offering_id' => ['The selected course offering does not exist.'],
            ]);
        }

        return $offering;
    }

    public function lockRegistration(int $registrationId): StudentCourseRegistration
    {
        return StudentCourseRegistration::query()
            ->with('registrationStatus')
            ->whereKey($registrationId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function getRegisteredHours(Student $student, int $academicYearId, int $semesterId): array
    {
        $hours = $this->getHoursSnapshot($student, $academicYearId, $semesterId);

        return [
            'student_id' => $student->student_id,
            'academic_year_id' => $academicYearId,
            'semester_id' => $semesterId,
            'registered_hours' => $hours['registered_hours'],
            'official_cgpa' => $hours['official_cgpa'],
            'max_allowed_hours' => $hours['max_allowed_hours'],
            'remaining_hours' => $hours['remaining_hours'],
            'recommended_minimum_hours' => $hours['recommended_minimum_hours'],
        ];
    }

    public function getRegistrationSummary(Student $student, ?int $academicYearId = null, ?int $semesterId = null): array
    {
        $student->load(['currentAcademicLevel', 'studentStatus', 'academicProgram']);

        $registrationsQuery = $student->studentCourseRegistrations()
            ->with([
                'courseOffering.course',
                'courseOffering.academicYear',
                'courseOffering.semester',
                'registrationStatus',
            ])
            ->current();

        if ($academicYearId !== null) {
            $registrationsQuery->whereHas(
                'courseOffering',
                fn (Builder $query) => $query->where('academic_year_id', $academicYearId)
            );
        }

        if ($semesterId !== null) {
            $registrationsQuery->whereHas(
                'courseOffering',
                fn (Builder $query) => $query->where('semester_id', $semesterId)
            );
        }

        $registrations = $registrationsQuery
            ->orderBy('student_course_registration_id')
            ->get();
        $registrations->each(
            fn (StudentCourseRegistration $registration) => $registration->setRelation('student', $student)
        );
        $registrationOfferings = $registrations
            ->pluck('courseOffering')
            ->filter()
            ->unique('course_offering_id')
            ->values();
        $registrationSchedules = $this->schedules->describeMany($registrationOfferings);
        $registrationOfferings->each(function (CourseOffering $offering) use ($registrationSchedules): void {
            $offering->setAttribute(
                'official_timetable',
                $registrationSchedules[(int) $offering->course_offering_id] ?? null,
            );
        });

        $resolvedYearId = $academicYearId ?? (int) ($registrations->first()?->courseOffering?->academic_year_id ?? 0);
        $resolvedSemesterId = $semesterId ?? (int) ($registrations->first()?->courseOffering?->semester_id ?? 0);
        $academicStanding = $this->officialRegistrationAcademicStanding($student);

        $hours = $resolvedYearId > 0 && $resolvedSemesterId > 0
            ? $this->getHoursSnapshot($student, $resolvedYearId, $resolvedSemesterId, $academicStanding)
            : [
                'registered_hours' => 0,
                'official_cgpa' => $academicStanding['official_cgpa'],
                'max_allowed_hours' => $academicStanding['max_allowed_hours'],
                'remaining_hours' => $academicStanding['max_allowed_hours'],
                'recommended_minimum_hours' => self::RECOMMENDED_MINIMUM_CREDIT_HOURS,
            ];

        $academicYear = $academicYearId !== null
            ? AcademicYear::query()->find($academicYearId)
            : $registrations->first()?->courseOffering?->academicYear;

        $semester = $semesterId !== null
            ? Semester::query()->find($semesterId)
            : $registrations->first()?->courseOffering?->semester;

        return [
            'student' => $student,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'academic_year_id' => $academicYearId ?? ($resolvedYearId > 0 ? $resolvedYearId : null),
            'semester_id' => $semesterId ?? ($resolvedSemesterId > 0 ? $resolvedSemesterId : null),
            'total_registered_courses' => $registrations->count(),
            'total_registered_hours' => $hours['registered_hours'],
            'official_cgpa' => $hours['official_cgpa'],
            'max_allowed_hours' => $hours['max_allowed_hours'],
            'remaining_hours' => $hours['remaining_hours'],
            'recommended_minimum_hours' => $hours['recommended_minimum_hours'],
            'registrations' => $registrations,
        ];
    }

    public function getAvailableCourses(Student $student, ?int $academicYearId = null, ?int $semesterId = null): Collection
    {
        $query = CourseOffering::query()
            ->with([
                'course',
                'academicYear',
                'semester',
                'department',
                'academicProgram',
                'facultyMember',
            ])
            ->where('status', 'open')
            ->where(function (Builder $builder) use ($student): void {
                $builder->whereNull('academic_program_id')
                    ->orWhere('academic_program_id', $student->academic_program_id);
            });

        if ($academicYearId !== null) {
            $query->where('academic_year_id', $academicYearId);
        }

        if ($semesterId !== null) {
            $query->where('semester_id', $semesterId);
        }

        $offerings = $query->orderBy('course_offering_id')->get();
        CourseRequirementClassification::classifyStudentOfferings(
            $student->academic_program_id === null ? null : (int) $student->academic_program_id,
            $offerings,
            $student,
        );

        $registeredOfferingIds = $this->currentRegisteredOfferingIds($student);
        $academicStanding = $this->officialRegistrationAcademicStanding($student);

        $hours = ($academicYearId !== null && $semesterId !== null)
            ? $this->getHoursSnapshot($student, $academicYearId, $semesterId, $academicStanding)
            : null;

        $requirementContext = $this->requirements->buildRegistrationCommitmentContext($student);
        $timetable = $this->schedules->registrationEvaluations(
            $student,
            $offerings,
            $registeredOfferingIds,
            [],
        );

        return $offerings->map(function (CourseOffering $offering) use ($student, $registeredOfferingIds, $hours, $requirementContext, $academicStanding, $timetable): CourseOffering {
            return $this->annotateOfferingEligibility(
                $offering,
                $student,
                $registeredOfferingIds,
                $hours,
                requirementContext: $requirementContext,
                academicStanding: $academicStanding,
                timetable: $timetable[(int) $offering->course_offering_id] ?? null,
            );
        });
    }

    public function registrationsForStudent(Student $student, int $perPage = 15): LengthAwarePaginator
    {
        return StudentCourseRegistration::query()
            ->with(['courseOffering.course', 'courseOffering.academicYear', 'courseOffering.semester', 'registrationStatus', 'resultStatus'])
            ->where('student_id', $student->student_id)
            ->latest('student_course_registration_id')
            ->paginate($perPage);
    }

    public function registrationsForCourseOffering(CourseOffering $courseOffering, int $perPage = 15): LengthAwarePaginator
    {
        return StudentCourseRegistration::query()
            ->with(['student', 'registrationStatus', 'resultStatus'])
            ->where('course_offering_id', $courseOffering->course_offering_id)
            ->latest('student_course_registration_id')
            ->paginate($perPage);
    }

    public function getMissingPrerequisites(
        Student $student,
        int $courseId,
        ?array $academicStanding = null,
    ): array
    {
        $academicStanding ??= $this->officialRegistrationAcademicStanding($student);
        $prerequisites = CoursePrerequisite::query()
            ->with('prerequisiteCourse')
            ->where('course_id', $courseId)
            ->get();

        $missing = [];

        foreach ($prerequisites as $prerequisite) {
            if (! $this->hasPassedCourse(
                $student,
                (int) $prerequisite->prerequisite_course_id,
                $academicStanding,
            )) {
                $course = $prerequisite->prerequisiteCourse;
                $missing[] = [
                    'course_id' => $prerequisite->prerequisite_course_id,
                    'course_code' => $course?->course_code,
                    'course_name' => $course?->course_name,
                ];
            }
        }

        return $missing;
    }

    public function hasPassedCourse(
        Student $student,
        int $courseId,
        ?array $academicStanding = null,
    ): bool
    {
        $academicStanding ??= $this->officialRegistrationAcademicStanding($student);

        return in_array($courseId, $academicStanding['official_passed_course_ids'], true);
    }

    /**
     * Evaluate the canonical completed-course and prerequisite rules for a
     * projected registration set without materializing any registration.
     *
     * @param Collection<int, CourseOffering> $offerings
     * @return list<array<string, mixed>>
     */
    public function evaluateRegistrationCandidatesForProjection(
        Student $student,
        Collection $offerings,
    ): array {
        $academicStanding = $this->officialRegistrationAcademicStanding($student);
        $failures = [];

        foreach ($offerings->filter(fn ($offering): bool => $offering instanceof CourseOffering)
            ->unique('course_offering_id')
            ->sortBy('course_offering_id') as $offering) {
            $offeringId = (int) $offering->course_offering_id;
            $courseId = (int) $offering->course_id;
            if ($this->hasPassedCourse($student, $courseId, $academicStanding)) {
                $failures[] = [
                    'course_offering_id' => $offeringId,
                    'reason' => RegistrationException::COURSE_ALREADY_PASSED,
                ];
            }

            $missing = $this->getMissingPrerequisites($student, $courseId, $academicStanding);
            if ($missing !== []) {
                $failures[] = [
                    'course_offering_id' => $offeringId,
                    'reason' => 'missing_prerequisites',
                    'missing_prerequisites' => $missing,
                ];
            }
        }

        return $failures;
    }

    public function getSelfRegistrationOfferings(
        Student $student,
        int $academicYearId,
        int $semesterId,
        int $pendingRequestHours = 0,
        array $requestOfferingIds = [],
        ?RegistrationProjectionContext $projection = null,
    ): Collection
    {
        $query = CourseOffering::query()
            ->with([
                'course',
                'academicYear',
                'semester',
                'department',
                'academicProgram',
                'facultyMember.employee',
            ]);
        $this->constrainSelfRegistrationOfferings($query, $student);
        $query
            ->where('academic_year_id', $academicYearId)
            ->where('semester_id', $semesterId);

        $offerings = $query->orderBy('course_offering_id')->get();
        CourseRequirementClassification::classifyStudentOfferings(
            $student->academic_program_id === null ? null : (int) $student->academic_program_id,
            $offerings,
            $student,
        );
        $registeredOfferingIds = $this->currentRegisteredOfferingIds($student, $projection);
        $academicStanding = $this->officialRegistrationAcademicStanding($student);
        $hours = $this->getHoursSnapshot($student, $academicYearId, $semesterId, $academicStanding, $projection);
        $requirementContext = $this->requirements->buildRegistrationCommitmentContext($student, $projection);
        $timetable = $this->schedules->registrationEvaluations(
            $student,
            $offerings,
            $registeredOfferingIds,
            $requestOfferingIds,
            $projection,
        );

        return $offerings->map(function (CourseOffering $offering) use (
            $student,
            $registeredOfferingIds,
            $hours,
            $pendingRequestHours,
            $requestOfferingIds,
            $requirementContext,
            $academicStanding,
            $timetable,
        ): CourseOffering {
            return $this->annotateOfferingEligibility(
                $offering,
                $student,
                $registeredOfferingIds,
                $hours,
                $pendingRequestHours,
                $requestOfferingIds,
                $requirementContext,
                $academicStanding,
                $timetable[(int) $offering->course_offering_id] ?? null,
            );
        });
    }

    public function selfRegistrationOpenSemesters(Student $student, int $academicYearId): Collection
    {
        $semesterIds = $this->constrainSelfRegistrationOfferings(CourseOffering::query(), $student)
            ->where('academic_year_id', $academicYearId)
            ->whereNotNull('semester_id')
            ->distinct()
            ->pluck('semester_id');

        if ($semesterIds->isEmpty()) {
            return collect();
        }

        return Semester::query()
            ->whereIn('semester_id', $semesterIds)
            ->orderBy('semester_order')
            ->get();
    }

    public function assertSelfRegistrationAllowed(Student $student, CourseOffering $offering): void
    {
        if ($student->academic_program_id === null) {
            throw new RegistrationException('Student is not assigned to an academic program.', [
                'student_id' => ['Student is not assigned to an academic program.'],
            ]);
        }

        if ($offering->status !== 'open') {
            throw new RegistrationException('The selected course offering is not open for registration.', [
                'course_offering_id' => ['The selected course offering is not open for registration.'],
            ]);
        }

        if ($offering->academic_program_id === null
            || (int) $offering->academic_program_id !== (int) $student->academic_program_id) {
            throw new RegistrationException('The selected course offering is not available for this academic program.', [
                'course_offering_id' => ['The selected course offering is not available for this academic program.'],
            ]);
        }

        if ($offering->academic_year_id === null || $offering->semester_id === null) {
            throw new RegistrationException('The selected course offering does not belong to a complete academic term.', [
                'course_offering_id' => ['The selected course offering does not belong to a complete academic term.'],
            ]);
        }

        $currentYearId = app(AcademicTermResolver::class)->uniqueCurrentAcademicYearId();
        if ($currentYearId === null || (int) $offering->academic_year_id !== $currentYearId) {
            throw new RegistrationException('The selected course offering is not open for the current academic term.', [
                'course_offering_id' => ['The selected course offering is not open for the current academic term.'],
            ]);
        }

        if (! $this->courseIsOnActiveProgramCurriculum($student, (int) $offering->course_id)) {
            throw new RegistrationException(
                'The selected course is not part of the student current program curriculum.',
                ['course_offering_id' => [AcademicRequirementService::REASON_COURSE_OUTSIDE_CURRENT_CURRICULUM]],
                422,
                AcademicRequirementService::REASON_COURSE_OUTSIDE_CURRENT_CURRICULUM
            );
        }

        $visible = $this->constrainSelfRegistrationOfferings(
            CourseOffering::query()->whereKey($offering->course_offering_id),
            $student
        )->exists();

        if (! $visible) {
            throw new RegistrationException('The selected course offering is not available for student self-registration.', [
                'course_offering_id' => ['The selected course offering is not available for student self-registration.'],
            ]);
        }
    }

    public function assertSelfDropAllowed(Student $student, StudentCourseRegistration $registration): void
    {
        if ((int) $registration->student_id !== (int) $student->student_id) {
            throw RegistrationException::notOwned();
        }

        $registration->loadMissing(['registrationStatus', 'courseOffering']);

        if (in_array($registration->registrationStatus?->status_code, [
            StudentCourseRegistration::DROPPED_STATUS,
            StudentCourseRegistration::WITHDRAWN_STATUS,
        ], true)) {
            throw RegistrationException::notCurrent();
        }

        if ($registration->registrationStatus?->status_code !== StudentCourseRegistration::CURRENT_STATUS) {
            throw RegistrationException::notCurrent();
        }

        if ($registration->courseOffering?->status !== 'open') {
            throw RegistrationException::selfDropClosed();
        }
    }

    private function annotateOfferingEligibility(
        CourseOffering $offering,
        Student $student,
        array $registeredOfferingIds,
        ?array $hours,
        int $pendingRequestHours = 0,
        array $requestOfferingIds = [],
        ?array $requirementContext = null,
        ?array $academicStanding = null,
        ?array $timetable = null,
    ): CourseOffering {
        $academicStanding ??= $this->officialRegistrationAcademicStanding($student);
        $missing = $this->getMissingPrerequisites(
            $student,
            (int) $offering->course_id,
            $academicStanding,
        );
        $reasons = [];
        $courseCreditHours = \App\Support\ApplicableCourseCredits::candidateHours($student,$offering);
        $offeringId = (int) $offering->course_offering_id;
        $alreadyInRequest = in_array($offeringId, $requestOfferingIds, true);

        if (in_array($offeringId, $registeredOfferingIds, true)) {
            $reasons[] = 'already_registered';
        }

        if ($alreadyInRequest) {
            $reasons[] = 'already_in_request';
        }

        if ($this->hasPassedCourse($student, (int) $offering->course_id, $academicStanding)) {
            $reasons[] = RegistrationException::COURSE_ALREADY_PASSED;
        }

        if ($missing !== []) {
            $reasons[] = 'missing_prerequisites';
        }

        $committedHours = $hours === null ? null : ((int) $hours['registered_hours'] + max($pendingRequestHours, 0));
        if (
            $hours !== null
            && ! $alreadyInRequest
            && ($committedHours + $courseCreditHours) > $hours['max_allowed_hours']
        ) {
            $reasons[] = 'credit_limit_exceeded';
        }

        $evaluation = $this->requirements->evaluateRegistrationCandidate($student, $offering, $requirementContext);
        if (! $evaluation['allowed'] && is_string($evaluation['reason']) && $evaluation['reason'] !== '') {
            $reasons[] = $evaluation['reason'];
        }

        if ($timetable !== null && is_string($timetable['reason'] ?? null)) {
            $reasons[] = $timetable['reason'];
        }

        $offering->setAttribute('eligibility_status', $reasons === [] ? 'eligible' : 'not_eligible');
        $offering->setAttribute('eligibility_reasons', array_values(array_unique($reasons)));
        $offering->setAttribute('missing_prerequisites', $missing);
        $offering->setAttribute('official_timetable', $timetable['schedule'] ?? null);
        $offering->setAttribute('timetable_conflicts', $timetable['conflicts'] ?? []);
        $offering->setAttribute('incomplete_timetable_sources', $timetable['incomplete_timetable_sources'] ?? []);

        return $offering;
    }

    public function timetableEvaluations(
        Student $student,
        Collection $offerings,
        array $officialOfferingIds,
        array $requestOfferingIds,
    ): array {
        return $this->schedules->registrationEvaluations(
            $student,
            $offerings,
            $officialOfferingIds,
            $requestOfferingIds,
        );
    }

    private function assertTimetableEvaluation(array $evaluation): void
    {
        $reason = $evaluation['reason'] ?? null;
        if ($reason === null) {
            return;
        }
        if ($reason === RegistrationException::TIMETABLE_SCHEMA_NOT_READY) {
            throw RegistrationException::timetableSchemaNotReady();
        }
        if ($reason === RegistrationException::OFFERING_SCHEDULE_INCOMPLETE) {
            throw RegistrationException::offeringScheduleIncomplete($evaluation['schedule'] ?? []);
        }
        if ($reason === RegistrationException::TIMETABLE_CONFLICT) {
            throw RegistrationException::timetableConflict($evaluation['conflicts'] ?? []);
        }
        if ($reason === RegistrationException::TIMETABLE_REFERENCE_INCOMPLETE) {
            throw RegistrationException::timetableReferenceIncomplete($evaluation['incomplete_timetable_sources'] ?? []);
        }
    }

    private function constrainSelfRegistrationOfferings(Builder $query, Student $student): Builder
    {
        if ($student->academic_program_id === null) {
            return $query->whereRaw('1 = 0');
        }

        $programId = (int) $student->academic_program_id;
        $query
            ->where('course_offerings.status', 'open')
            ->whereNotNull('course_offerings.academic_program_id')
            ->where('course_offerings.academic_program_id', $programId);

        $curriculumCourseIds = AcademicPlanContext::forStudent($student)->courses()
            ->where('is_active', true)
            ->pluck('course_id');

        if ($curriculumCourseIds->isNotEmpty()) {
            $query->whereIn('course_offerings.course_id', $curriculumCourseIds);
        }

        return $query;
    }

    private function courseIsOnActiveProgramCurriculum(Student $student, int $courseId): bool
    {
        if ($student->academic_program_id === null) {
            return false;
        }

        $programId = (int) $student->academic_program_id;
        $context = AcademicPlanContext::forStudent($student);
        $hasCurriculum = $context->courses()
            ->where('is_active', true)
            ->exists();

        if (! $hasCurriculum) {
            return true;
        }

        return $context->courses()
            ->where('course_id', $courseId)
            ->where('is_active', true)
            ->exists();
    }

    private function currentRegisteredOfferingIds(
        Student $student,
        ?RegistrationProjectionContext $projection = null,
    ): array
    {
        $query = StudentCourseRegistration::query()
            ->where('student_id', $student->student_id)
            ->current();
        if ($projection !== null) {
            $query->whereNotIn('student_course_registration_id', $projection->excludedRegistrationIds())
                ->whereNotIn('course_offering_id', $projection->excludedOfferingIds());
        }

        return $query
            ->pluck('course_offering_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function getHoursSnapshot(
        Student $student,
        int $academicYearId,
        int $semesterId,
        ?array $academicStanding = null,
        ?RegistrationProjectionContext $projection = null,
    ): array
    {
        $academicStanding ??= $this->officialRegistrationAcademicStanding($student);
        $hoursQuery = StudentCourseRegistration::query()
            ->join('course_offerings', 'course_offerings.course_offering_id', '=', 'student_course_registrations.course_offering_id')
            ->join('courses', 'courses.course_id', '=', 'course_offerings.course_id')
            ->join('registration_statuses', 'registration_statuses.registration_status_id', '=', 'student_course_registrations.registration_status_id')
            ->where('student_course_registrations.student_id', $student->student_id)
            ->where('course_offerings.academic_year_id', $academicYearId)
            ->where('course_offerings.semester_id', $semesterId)
            ->where('registration_statuses.status_code', StudentCourseRegistration::CURRENT_STATUS);
        if ($projection !== null) {
            $hoursQuery->whereNotIn('student_course_registrations.student_course_registration_id', $projection->excludedRegistrationIds())
                ->whereNotIn('student_course_registrations.course_offering_id', $projection->excludedOfferingIds());
        }
        $registeredHours = (int) $hoursQuery->sum(DB::raw(\App\Support\ApplicableCourseCredits::sql('student_course_registrations','courses')));

        $maxAllowedHours = (int) $academicStanding['max_allowed_hours'];

        return [
            'registered_hours' => $registeredHours,
            'official_cgpa' => $academicStanding['official_cgpa'],
            'max_allowed_hours' => $maxAllowedHours,
            'remaining_hours' => max($maxAllowedHours - $registeredHours, 0),
            'recommended_minimum_hours' => self::RECOMMENDED_MINIMUM_CREDIT_HOURS,
            'official_passed_course_ids' => $academicStanding['official_passed_course_ids'],
        ];
    }

    /**
     * Registration-facing projection of GradeService's canonical official
     * cumulative metrics. No GPA or grade-approval mathematics lives here.
     *
     * @return array{official_cgpa: ?float, max_allowed_hours: int, official_passed_course_ids: list<int>}
     */
    private function officialRegistrationAcademicStanding(Student $student): array
    {
        $metrics = $this->grades->officialCumulativeMetrics($student);
        $canonicalCgpa = $metrics['cumulative_gpa'] ?? null;
        $cgpa = $canonicalCgpa === null
            ? null
            : (float) $canonicalCgpa;
        $passedCourseIds = collect($metrics['official_completed_courses'] ?? [])
            ->pluck('course_id')
            ->filter(fn ($courseId): bool => $courseId !== null)
            ->map(fn ($courseId): int => (int) $courseId)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'official_cgpa' => $cgpa,
            'max_allowed_hours' => $cgpa !== null && $cgpa >= self::HIGH_CGPA_THRESHOLD
                ? self::HIGH_CGPA_MAX_CREDIT_HOURS
                : self::DEFAULT_MAX_CREDIT_HOURS,
            'official_passed_course_ids' => $passedCourseIds,
        ];
    }

    private function registrationStatusId(string $statusCode): ?int
    {
        return RegistrationStatus::query()
            ->where('status_code', $statusCode)
            ->value('registration_status_id');
    }

    private function assertLockedRegistrationIsRegistered(StudentCourseRegistration $registration): void
    {
        $registration->loadMissing('registrationStatus');
        if ($registration->registrationStatus?->status_code !== StudentCourseRegistration::CURRENT_STATUS) {
            throw RegistrationException::notCurrent();
        }
    }

}
