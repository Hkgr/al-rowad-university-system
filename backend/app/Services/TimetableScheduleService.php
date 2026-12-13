<?php

namespace App\Services;

use App\Models\AcademicLevel;
use App\Models\CourseOffering;
use App\Models\CourseOfferingScheduleSlot;
use App\Models\FacultyMember;
use App\Models\ProgramCourse;
use App\Models\TimetableEntry;
use App\Models\UniversityBuilding;
use App\Models\UniversityRoom;
use App\Models\User;
use App\Support\Timetable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The weekly timetable kept by مدير الشؤون الإدارية.
 *
 * A room or a teacher cannot be in two places in the same day and period. The
 * one exception is a joint lecture: the same teacher in the same room (for
 * example years 3 and 4 together), which must be confirmed explicitly.
 *
 * Every change is mirrored into course_offering_schedule_slots, which student
 * registration already uses for clash checks and which the dean, the advisor
 * and the student already see.
 */
class TimetableScheduleService
{
    private const TYPE_LABELS = ['hall' => 'قاعة', 'amphitheater' => 'مدرج', 'lab' => 'مخبر'];

    public function __construct(private CourseOfferingInstructorCoverageService $coverage)
    {
    }

    /** @return list<array{period_number: int, start_time: string, end_time: string}> */
    public function periods(): array
    {
        return DB::table('university_lecture_periods')->orderBy('period_number')->get()
            ->map(fn ($period): array => [
                'period_number' => (int) $period->period_number,
                'start_time' => substr((string) $period->start_time, 0, 5),
                'end_time' => substr((string) $period->end_time, 0, 5),
            ])->all();
    }

    /**
     * Sets the period times. A period that still holds lectures cannot be dropped.
     *
     * @param  list<array{period_number: int, start_time: string, end_time: string}>  $periods
     */
    public function savePeriods(User $actor, array $periods): void
    {
        usort($periods, fn (array $a, array $b): int => $a['period_number'] <=> $b['period_number']);
        $previousEnd = null;
        foreach ($periods as $period) {
            if ($period['start_time'] >= $period['end_time']) {
                $this->fail('periods', "وقت بداية المحاضرة {$period['period_number']} يجب أن يسبق وقت نهايتها.");
            }
            if ($previousEnd !== null && $period['start_time'] < $previousEnd) {
                $this->fail('periods', "المحاضرة {$period['period_number']} تبدأ قبل انتهاء التي قبلها.");
            }
            $previousEnd = $period['end_time'];
        }

        DB::transaction(function () use ($actor, $periods): void {
            $numbers = array_column($periods, 'period_number');
            $used = TimetableEntry::query()->whereNotIn('period_number', $numbers)->value('period_number');
            if ($used !== null) {
                $this->fail('periods', "لا يمكن حذف المحاضرة {$used} لأن فيها محاضرات مسجلة.");
            }
            DB::table('university_lecture_periods')->whereNotIn('period_number', $numbers)->delete();
            foreach ($periods as $period) {
                DB::table('university_lecture_periods')->updateOrInsert(
                    ['period_number' => $period['period_number']],
                    ['start_time' => $period['start_time'].':00', 'end_time' => $period['end_time'].':00', 'updated_at' => now()],
                );
            }
            // Times changed: refresh the official slots of every scheduled offering.
            TimetableEntry::query()->distinct()->pluck('course_offering_id')
                ->each(fn ($id) => $this->mirrorOfficialSlots($actor, (int) $id));
        });
    }

    /**
     * The lectures of one college in one term, and the offerings that can be placed.
     *
     * @return array{entries: list<array<string, mixed>>, offerings: list<array<string, mixed>>}
     */
    public function collegeWeek(int $academicYearId, int $semesterId, int $collegeId): array
    {
        $offerings = $this->termOfferings($academicYearId, $semesterId)
            ->where(fn (Builder $query) => $query
                ->whereHas('academicProgram.department', fn (Builder $d) => $d->where('college_id', $collegeId))
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('academic_program_id')
                    ->whereHas('department', fn (Builder $d) => $d->where('college_id', $collegeId))))
            ->with(['course', 'academicProgram', 'offeringInstructors'])
            ->get();
        $levels = $this->levelOrders($offerings);

        $entries = TimetableEntry::query()
            ->whereIn('course_offering_id', $offerings->modelKeys())
            ->with(['courseOffering.course', 'courseOffering.academicProgram', 'room.building', 'facultyMember.employee'])
            ->orderBy('day_of_week')->orderBy('period_number')->orderBy('timetable_entry_id')
            ->get()
            ->map(fn (TimetableEntry $entry): array => $this->entryPayload($entry, $levels[(int) $entry->course_offering_id] ?? null))
            ->all();

        return [
            'entries' => $entries,
            'offerings' => $offerings->map(function (CourseOffering $offering) use ($levels): array {
                $required = $this->coverage->requiredRoles($offering->course);

                return [
                    'course_offering_id' => (int) $offering->course_offering_id,
                    'course_code' => $offering->course?->course_code,
                    'course_name' => $offering->course?->course_name,
                    'program_name' => $offering->academicProgram?->program_name,
                    'level' => $levels[(int) $offering->course_offering_id] ?? null,
                    'components' => $required === [] ? ['theoretical'] : array_values($required),
                    // The approved teacher of each component, offered as the default.
                    'teachers' => $offering->offeringInstructors->where('is_active', true)
                        ->mapWithKeys(fn ($slot): array => [$slot->instructor_role => (int) $slot->faculty_member_id])->all(),
                ];
            })->sortBy('course_code')->values()->all(),
        ];
    }

    /**
     * Places a lecture, or returns the clashes that prevent it.
     *
     * @param  array<string, mixed>  $data
     * @return array{entry: ?TimetableEntry, conflicts: list<array<string, mixed>>, can_join: bool, warnings: list<string>}
     */
    public function place(User $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data): array {
            $offering = CourseOffering::query()->with(['course', 'academicProgram.department', 'department'])
                ->lockForUpdate()->findOrFail((int) $data['course_offering_id']);
            // Locking the room and the teacher serialises two people booking them at once.
            $room = UniversityRoom::query()->with('building')->lockForUpdate()->findOrFail((int) $data['room_id']);
            $facultyId = isset($data['faculty_member_id']) ? (int) $data['faculty_member_id'] : null;
            if ($facultyId !== null) {
                FacultyMember::query()->lockForUpdate()->findOrFail($facultyId);
            }
            $day = (int) $data['day_of_week'];
            $period = (int) $data['period_number'];
            $component = (string) $data['component_type'];
            $group = trim((string) ($data['group_label'] ?? '')) ?: null;
            $this->assertPlaceable($offering, $room, $component, $day, $period);

            $sameTime = TimetableEntry::query()
                ->where('day_of_week', $day)->where('period_number', $period)
                ->whereHas('courseOffering', fn (Builder $q) => $q
                    ->where('academic_year_id', $offering->academic_year_id)
                    ->where('semester_id', $offering->semester_id))
                ->with(['courseOffering.course', 'courseOffering.academicProgram.department', 'room.building', 'facultyMember.employee'])
                ->get();

            $conflicts = [];
            $hard = false;
            foreach ($sameTime as $other) {
                $sameOffering = (int) $other->course_offering_id === (int) $offering->course_offering_id;
                $sameRoom = (int) $other->room_id === (int) $room->room_id;
                $sameTeacher = $facultyId !== null && (int) $other->faculty_member_id === $facultyId;
                $kinds = [];
                if ($sameOffering && ($group === null || $other->group_label === null || $other->group_label === $group)) {
                    $kinds[] = 'course';
                }
                if ($sameRoom) {
                    $kinds[] = 'room';
                }
                if ($sameTeacher) {
                    $kinds[] = 'teacher';
                }
                if ($kinds === []) {
                    continue;
                }
                // A joint lecture is the same teacher in the same room for another offering or group.
                $joint = $sameRoom && $sameTeacher && ! in_array('course', $kinds, true);
                if ($joint && ($data['joint'] ?? false)) {
                    continue;
                }
                $hard = $hard || ! $joint;
                $conflicts[] = ['kinds' => $kinds] + $this->entryPayload($other, null);
            }

            if ($conflicts !== []) {
                return ['entry' => null, 'conflicts' => $conflicts, 'can_join' => ! $hard, 'warnings' => []];
            }

            $entry = TimetableEntry::query()->create([
                'course_offering_id' => $offering->course_offering_id,
                'component_type' => $component,
                'day_of_week' => $day,
                'period_number' => $period,
                'room_id' => $room->room_id,
                'faculty_member_id' => $facultyId,
                'group_label' => $group,
                'created_by_user_id' => $actor->user_id,
            ]);
            $warnings = $this->warnings($offering, $room, $day, $period, $group);
            $this->mirrorOfficialSlots($actor, (int) $offering->course_offering_id);

            return ['entry' => $entry, 'conflicts' => [], 'can_join' => false, 'warnings' => $warnings];
        });
    }

    public function remove(User $actor, TimetableEntry $entry): void
    {
        DB::transaction(function () use ($actor, $entry): void {
            $offeringId = (int) $entry->course_offering_id;
            CourseOffering::query()->whereKey($offeringId)->lockForUpdate()->firstOrFail();
            $entry->delete();
            $this->mirrorOfficialSlots($actor, $offeringId);
        });
    }

    private function assertPlaceable(CourseOffering $offering, UniversityRoom $room, string $component, int $day, int $period): void
    {
        $required = $this->coverage->requiredRoles($offering->course);
        if ($required !== [] && ! in_array($component, $required, true)) {
            $this->fail('component_type', 'هذه المادة ليس لها هذا المكوّن (نظري/عملي).');
        }
        if (! in_array($day, Timetable::UNIVERSITY_DAYS, true)) {
            $this->fail('day_of_week', 'هذا اليوم ليس من أيام دوام الجامعة.');
        }
        if (! DB::table('university_lecture_periods')->where('period_number', $period)->exists()) {
            $this->fail('period_number', "حدّد وقت المحاضرة {$period} أولًا من «أوقات المحاضرات».");
        }
        if ($room->status === 'inactive') {
            $this->fail('room_id', 'هذه القاعة غير مستخدمة حاليًا.');
        }
        $days = $room->availableDayList();
        if ($days !== null && ! in_array($day, $days, true)) {
            $this->fail('room_id', 'هذه القاعة غير متاحة للجامعة في هذا اليوم.');
        }
        $collegeId = $offering->academicProgram?->department?->college_id ?? $offering->department?->college_id;
        if ($room->college_id !== null && (int) $room->college_id !== (int) $collegeId) {
            $this->fail('room_id', 'هذه القاعة مخصصة لكلية أخرى.');
        }
    }

    /** @return list<string> Problems worth telling the director about, without blocking. */
    private function warnings(CourseOffering $offering, UniversityRoom $room, int $day, int $period, ?string $group): array
    {
        $warnings = [];
        $registered = $offering->studentCourseRegistrations()->current()->count();
        if ($group === null && $room->capacity !== null && $registered > $room->capacity) {
            $warnings[] = "عدد المسجلين في المادة ({$registered}) أكبر من سعة القاعة ({$room->capacity}).";
        }
        if ($registered > 0) {
            $warnings[] = 'في هذه المادة طلاب مسجلون؛ أبلغهم بأي تغيير في المواعيد.';
        }
        if ($room->status === 'needs_equipment') {
            $warnings[] = 'القاعة المختارة مسجلة على أنها بحاجة تجهيز.';
        }

        return $warnings;
    }

    /**
     * Rewrites the offering's official slots from its lectures. Lectures of
     * groups that meet at different times are left out: each student attends
     * only one of them, and mirroring all would invent clashes.
     */
    private function mirrorOfficialSlots(User $actor, int $offeringId): void
    {
        if (! Schema::hasTable('course_offering_schedule_slots')) {
            return;
        }
        $offering = CourseOffering::query()->with('course')->findOrFail($offeringId);
        $required = $this->coverage->requiredRoles($offering->course);
        $periods = collect($this->periods())->keyBy('period_number');
        $entries = TimetableEntry::query()->where('course_offering_id', $offeringId)->with('room.building')->get()
            ->filter(fn (TimetableEntry $entry): bool => in_array($entry->component_type, $required, true));

        $shared = collect();
        foreach ($entries->groupBy('component_type') as $componentEntries) {
            [$grouped, $whole] = $componentEntries->partition(fn (TimetableEntry $entry): bool => $entry->group_label !== null);
            $times = $grouped->groupBy('group_label')->map(fn (Collection $rows): string => $rows
                ->map(fn (TimetableEntry $entry): string => $entry->day_of_week.'-'.$entry->period_number)
                ->sort()->values()->implode(','));
            $shared = $shared->concat($whole);
            if ($times->unique()->count() === 1) {
                $shared = $shared->concat($grouped);
            }
        }

        CourseOfferingScheduleSlot::query()->where('course_offering_id', $offeringId)->delete();
        $shared->groupBy(fn (TimetableEntry $entry): string => "{$entry->component_type}|{$entry->day_of_week}|{$entry->period_number}")
            ->each(function (Collection $rows) use ($actor, $offeringId, $periods): void {
                $first = $rows->first();
                $time = $periods->get($first->period_number);
                if ($time === null) {
                    return;
                }
                CourseOfferingScheduleSlot::query()->create([
                    'course_offering_id' => $offeringId,
                    'component_type' => $first->component_type,
                    'day_of_week' => $first->day_of_week,
                    'start_time' => $time['start_time'].':00',
                    'end_time' => $time['end_time'].':00',
                    'location_label' => mb_substr($rows->map(fn (TimetableEntry $entry): string => $this->roomLabel($entry->room))->unique()->implode('، '), 0, 150),
                    'created_by_user_id' => $actor->user_id,
                ]);
            });
    }

    /**
     * Terms that have lectures, the current academic year first and then the
     * later semester first.
     *
     * @return list<array{academic_year_id: int, semester_id: int, label: string, is_current_year: bool}>
     */
    public function scheduledTerms(): array
    {
        return DB::table('timetable_entries as e')
            ->join('course_offerings as o', 'o.course_offering_id', '=', 'e.course_offering_id')
            ->join('academic_years as y', 'y.academic_year_id', '=', 'o.academic_year_id')
            ->join('semesters as s', 's.semester_id', '=', 'o.semester_id')
            ->select('o.academic_year_id', 'o.semester_id', 'y.year_name', 'y.is_current', 'y.start_date', 's.semester_name', 's.semester_order')
            ->distinct()
            ->orderByDesc('y.is_current')->orderByDesc('y.start_date')->orderByDesc('s.semester_order')
            ->get()
            ->map(fn ($term): array => [
                'academic_year_id' => (int) $term->academic_year_id,
                'semester_id' => (int) $term->semester_id,
                'label' => $term->semester_name.' '.$term->year_name,
                'is_current_year' => (bool) $term->is_current,
            ])->all();
    }

    /**
     * What every room holds during a term, for anyone signed in. Courses,
     * colleges and teachers only: nothing about students.
     *
     * @return array{buildings: list<array<string, mixed>>, lectures: list<array<string, mixed>>}
     */
    public function roomMap(?int $academicYearId, ?int $semesterId): array
    {
        $buildings = UniversityBuilding::query()->where('is_active', true)->with('rooms')->orderBy('building_id')->get()
            ->map(fn (UniversityBuilding $building): array => [
                'building_id' => (int) $building->building_id,
                'building_name' => $building->building_name,
                'rooms' => $building->rooms->where('status', '<>', 'inactive')
                    ->sortBy(fn (UniversityRoom $room): string => sprintf('%s-%05d', $room->room_type, $room->room_number))
                    ->values()
                    ->map(fn (UniversityRoom $room): array => [
                        'room_id' => (int) $room->room_id,
                        'label' => trim((self::TYPE_LABELS[$room->room_type] ?? $room->room_type).' '.$room->room_number),
                        'room_name' => $room->room_name,
                        'floor_number' => $room->floor_number,
                        'available_days' => $room->availableDayList(),
                        'status' => $room->status,
                    ])->all(),
            ])->all();

        if ($academicYearId === null || $semesterId === null) {
            return ['buildings' => $buildings, 'lectures' => []];
        }

        $entries = TimetableEntry::query()
            ->whereHas('courseOffering', fn (Builder $q) => $q->where('academic_year_id', $academicYearId)->where('semester_id', $semesterId))
            ->with(['courseOffering.course', 'courseOffering.academicProgram.department.college', 'courseOffering.department.college', 'facultyMember.employee'])
            ->orderBy('day_of_week')->orderBy('period_number')->orderBy('timetable_entry_id')
            ->get();
        $levels = $this->levelOrders($entries->pluck('courseOffering')->filter()->unique('course_offering_id')->values());

        return [
            'buildings' => $buildings,
            'lectures' => $entries->map(function (TimetableEntry $entry) use ($levels): array {
                $offering = $entry->courseOffering;
                $department = $offering?->academicProgram?->department ?? $offering?->department;
                $employee = $entry->facultyMember?->employee;

                return [
                    'timetable_entry_id' => (int) $entry->timetable_entry_id,
                    'room_id' => $entry->room_id,
                    'day_of_week' => $entry->day_of_week,
                    'period_number' => $entry->period_number,
                    'course_code' => $offering?->course?->course_code,
                    'course_name' => $offering?->course?->course_name,
                    'college_name' => $department?->college?->college_name,
                    'department_name' => $department?->department_name,
                    'level' => $levels[(int) $entry->course_offering_id] ?? null,
                    'component_type' => $entry->component_type,
                    'group_label' => $entry->group_label,
                    'teacher_name' => $employee ? trim($employee->first_name.' '.$employee->last_name) : null,
                ];
            })->all(),
        ];
    }

    private function termOfferings(int $academicYearId, int $semesterId): Builder
    {
        return CourseOffering::query()->where('academic_year_id', $academicYearId)->where('semester_id', $semesterId);
    }

    /**
     * Study year of each offering, taken from its program's plan.
     *
     * @return array<int, int> course_offering_id => level order
     */
    private function levelOrders(Collection $offerings): array
    {
        $plan = ProgramCourse::query()
            ->whereIn('academic_program_id', $offerings->pluck('academic_program_id')->filter()->unique())
            ->whereIn('course_id', $offerings->pluck('course_id')->unique())
            ->get(['academic_program_id', 'course_id', 'academic_level_id', 'is_active'])
            // An active membership wins over a retired one of the same course.
            ->sortBy(fn (ProgramCourse $row): int => $row->is_active ? 1 : 0)
            ->keyBy(fn (ProgramCourse $row): string => $row->academic_program_id.':'.$row->course_id);
        $orders = AcademicLevel::query()->pluck('level_order', 'academic_level_id');

        $levels = [];
        foreach ($offerings as $offering) {
            $member = $plan->get($offering->academic_program_id.':'.$offering->course_id);
            if ($member !== null && isset($orders[$member->academic_level_id])) {
                $levels[(int) $offering->course_offering_id] = (int) $orders[$member->academic_level_id];
            }
        }

        return $levels;
    }

    public function roomLabel(?UniversityRoom $room): string
    {
        if ($room === null) {
            return '';
        }

        return trim((self::TYPE_LABELS[$room->room_type] ?? $room->room_type).' '.$room->room_number
            .($room->building ? ' — '.$room->building->building_name : ''));
    }

    /** @return array<string, mixed> */
    private function entryPayload(TimetableEntry $entry, ?int $level): array
    {
        $offering = $entry->courseOffering;
        $employee = $entry->facultyMember?->employee;

        return [
            'timetable_entry_id' => (int) $entry->timetable_entry_id,
            'course_offering_id' => (int) $entry->course_offering_id,
            'course_code' => $offering?->course?->course_code,
            'course_name' => $offering?->course?->course_name,
            'program_name' => $offering?->academicProgram?->program_name,
            'level' => $level,
            'component_type' => $entry->component_type,
            'day_of_week' => $entry->day_of_week,
            'period_number' => $entry->period_number,
            'room_id' => $entry->room_id,
            'room_label' => $this->roomLabel($entry->room),
            'faculty_member_id' => $entry->faculty_member_id,
            'teacher_name' => $employee ? trim($employee->first_name.' '.$employee->last_name) : null,
            'group_label' => $entry->group_label,
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
