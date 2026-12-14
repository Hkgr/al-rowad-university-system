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
 * Each college and study year may have its own lecture times; the others use the
 * default ones. So a room or a teacher cannot be in two places at overlapping
 * times, whatever the lecture numbers are. The one exception is a joint lecture:
 * the same teacher in the same room at the same times (for example years 3 and 4
 * together), which must be confirmed explicitly.
 *
 * Every change is mirrored into course_offering_schedule_slots, which student
 * registration already uses for clash checks and which the dean, the advisor
 * and the student already see.
 */
class TimetableScheduleService
{
    private const TYPE_LABELS = ['hall' => 'قاعة', 'amphitheater' => 'مدرج', 'lab' => 'مخبر'];

    private const DAY_LABELS = [1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت', 7 => 'الأحد'];

    private const KIND_LABELS = ['room' => 'القاعة نفسها', 'teacher' => 'المدرس نفسه', 'course' => 'المادة نفسها'];

    public function __construct(private CourseOfferingInstructorCoverageService $coverage)
    {
    }

    /**
     * The default times, used by every college and study year without its own.
     *
     * @return list<array{period_number: int, start_time: string, end_time: string}>
     */
    public function periods(): array
    {
        return DB::table('university_lecture_periods')->orderBy('period_number')->get()
            ->map(fn ($period): array => $this->periodPayload($period))->all();
    }

    /**
     * The study years of a college that have their own times.
     *
     * @return array<int, list<array{period_number: int, start_time: string, end_time: string}>>
     */
    public function yearPeriods(int $collegeId): array
    {
        return DB::table('university_year_lecture_periods')->where('college_id', $collegeId)
            ->orderBy('study_year')->orderBy('period_number')->get()
            ->groupBy('study_year')
            ->map(fn (Collection $rows): array => $rows->map(fn ($period): array => $this->periodPayload($period))->values()->all())
            ->all();
    }

    /**
     * Sets the default times, or those of one college and study year (0 = courses
     * outside the plan). An empty list returns that year to the default times.
     *
     * The lectures that use these times move with them, in the given term only when
     * one is given. A period holding lectures cannot be dropped, and new times that
     * would make two lectures overlap are refused.
     *
     * @param  list<array{period_number: int, start_time: string, end_time: string}>  $periods
     */
    public function savePeriods(User $actor, array $periods, ?int $collegeId = null, ?int $studyYear = null, ?int $academicYearId = null, ?int $semesterId = null): void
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

        DB::transaction(function () use ($actor, $periods, $collegeId, $studyYear, $academicYearId, $semesterId): void {
            $affected = $this->lecturesUsing($collegeId, $studyYear, $academicYearId, $semesterId);
            $effective = collect($periods === [] ? $this->periods() : $periods)->keyBy('period_number');
            $dropped = $affected->first(fn (TimetableEntry $entry): bool => ! $effective->has($entry->period_number));
            if ($dropped !== null) {
                $this->fail('periods', "لا يمكن حذف المحاضرة {$dropped->period_number} لأن فيها محاضرات مسجلة.");
            }

            $this->storePeriods($periods, $collegeId, $studyYear);
            foreach ($affected as $entry) {
                $time = $effective->get($entry->period_number);
                $entry->update(['start_time' => $time['start_time'].':00', 'end_time' => $time['end_time'].':00']);
            }
            $this->assertNoOverlaps($affected);
            // Times changed: refresh the official slots of the offerings that moved.
            $affected->pluck('course_offering_id')->unique()
                ->each(fn ($id) => $this->mirrorOfficialSlots($actor, (int) $id));
        });
    }

    /**
     * The lectures of one college in one term, and the offerings that can be placed.
     *
     * @return array{entries: list<array<string, mixed>>, offerings: list<array<string, mixed>>, default_periods: list<array<string, mixed>>, year_periods: object}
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
            'default_periods' => $this->periods(),
            'year_periods' => (object) $this->yearPeriods($collegeId),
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
            $time = $this->assertPlaceable($offering, $room, $component, $day, $period);
            [$start, $end] = [$time['start_time'].':00', $time['end_time'].':00'];

            $conflicts = [];
            $hard = false;
            foreach ($this->overlapping((int) $offering->academic_year_id, (int) $offering->semester_id, $day, $start, $end) as $other) {
                $kinds = $this->clashKinds($other, (int) $offering->course_offering_id, (int) $room->room_id, $facultyId, $group);
                if ($kinds === []) {
                    continue;
                }
                $joint = $this->isJoint($kinds, $other, $start, $end);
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
                'start_time' => $start,
                'end_time' => $end,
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

    /** @return array{period_number: int, start_time: string, end_time: string} the times of this lecture */
    private function assertPlaceable(CourseOffering $offering, UniversityRoom $room, string $component, int $day, int $period): array
    {
        $required = $this->coverage->requiredRoles($offering->course);
        if ($required !== [] && ! in_array($component, $required, true)) {
            $this->fail('component_type', 'هذه المادة ليس لها هذا المكوّن (نظري/عملي).');
        }
        if (! in_array($day, Timetable::UNIVERSITY_DAYS, true)) {
            $this->fail('day_of_week', 'هذا اليوم ليس من أيام دوام الجامعة.');
        }
        $collegeId = $this->collegeOf($offering);
        $studyYear = $this->levelOrders(collect([$offering]))[(int) $offering->course_offering_id] ?? 0;
        $time = collect($this->yearPeriods($collegeId)[$studyYear] ?? $this->periods())->firstWhere('period_number', $period);
        if ($time === null) {
            $this->fail('period_number', "حدّد وقت المحاضرة {$period} أولًا من «أوقات المحاضرات».");
        }
        if ($room->status === 'inactive') {
            $this->fail('room_id', 'هذه القاعة غير مستخدمة حاليًا.');
        }
        $days = $room->availableDayList();
        if ($days !== null && ! in_array($day, $days, true)) {
            $this->fail('room_id', 'هذه القاعة غير متاحة للجامعة في هذا اليوم.');
        }
        if ($room->college_id !== null && (int) $room->college_id !== $collegeId) {
            $this->fail('room_id', 'هذه القاعة مخصصة لكلية أخرى.');
        }

        return $time;
    }

    private function collegeOf(CourseOffering $offering): int
    {
        return (int) ($offering->academicProgram?->department?->college_id ?? $offering->department?->college_id);
    }

    /** @return array{period_number: int, start_time: string, end_time: string} */
    private function periodPayload(object $period): array
    {
        return [
            'period_number' => (int) $period->period_number,
            'start_time' => substr((string) $period->start_time, 0, 5),
            'end_time' => substr((string) $period->end_time, 0, 5),
        ];
    }

    /** Replaces the rows of the default times, or of one college and study year. */
    private function storePeriods(array $periods, ?int $collegeId, ?int $studyYear): void
    {
        $table = $collegeId === null ? 'university_lecture_periods' : 'university_year_lecture_periods';
        $scope = $collegeId === null ? [] : ['college_id' => $collegeId, 'study_year' => $studyYear];

        DB::table($table)->where($scope)->whereNotIn('period_number', array_column($periods, 'period_number'))->delete();
        foreach ($periods as $period) {
            DB::table($table)->updateOrInsert(
                $scope + ['period_number' => $period['period_number']],
                ['start_time' => $period['start_time'].':00', 'end_time' => $period['end_time'].':00', 'updated_at' => now()],
            );
        }
    }

    /**
     * The lectures that follow the times being saved: those of one college and
     * study year, or, for the default times, of every year without its own.
     *
     * @return Collection<int, TimetableEntry>
     */
    private function lecturesUsing(?int $collegeId, ?int $studyYear, ?int $academicYearId, ?int $semesterId): Collection
    {
        $entries = TimetableEntry::query()
            ->when($academicYearId !== null, fn (Builder $query) => $query->whereHas('courseOffering', fn (Builder $o) => $o
                ->where('academic_year_id', $academicYearId)->where('semester_id', $semesterId)))
            ->with(['courseOffering.course', 'courseOffering.academicProgram.department', 'courseOffering.department'])
            ->lockForUpdate()->get();
        $levels = $this->levelOrders($entries->pluck('courseOffering')->filter()->unique('course_offering_id')->values());
        $own = DB::table('university_year_lecture_periods')->select('college_id', 'study_year')->distinct()->get()
            ->map(fn ($row): string => $row->college_id.':'.$row->study_year)->flip();

        return $entries->filter(function (TimetableEntry $entry) use ($collegeId, $studyYear, $levels, $own): bool {
            $college = $this->collegeOf($entry->courseOffering);
            $year = $levels[(int) $entry->course_offering_id] ?? 0;

            return $collegeId === null ? ! $own->has($college.':'.$year) : $college === $collegeId && $year === $studyYear;
        })->values();
    }

    /**
     * The lectures of a term that run during any part of the given times.
     *
     * @return Collection<int, TimetableEntry>
     */
    private function overlapping(int $academicYearId, int $semesterId, int $day, string $start, string $end): Collection
    {
        return TimetableEntry::query()
            ->where('day_of_week', $day)->where('start_time', '<', $end)->where('end_time', '>', $start)
            ->whereHas('courseOffering', fn (Builder $q) => $q->where('academic_year_id', $academicYearId)->where('semester_id', $semesterId))
            ->with(['courseOffering.course', 'courseOffering.academicProgram.department', 'room.building', 'facultyMember.employee'])
            ->get();
    }

    /** @return list<string> What an overlapping lecture shares: course, room, teacher. */
    private function clashKinds(TimetableEntry $other, int $offeringId, int $roomId, ?int $facultyId, ?string $group): array
    {
        $kinds = [];
        if ((int) $other->course_offering_id === $offeringId && ($group === null || $other->group_label === null || $other->group_label === $group)) {
            $kinds[] = 'course';
        }
        if ((int) $other->room_id === $roomId) {
            $kinds[] = 'room';
        }
        if ($facultyId !== null && (int) $other->faculty_member_id === $facultyId) {
            $kinds[] = 'teacher';
        }

        return $kinds;
    }

    /** A joint lecture: same teacher, room and times, for another offering or group. */
    private function isJoint(array $kinds, TimetableEntry $other, string $start, string $end): bool
    {
        return in_array('room', $kinds, true) && in_array('teacher', $kinds, true) && ! in_array('course', $kinds, true)
            && substr((string) $other->start_time, 0, 5) === substr($start, 0, 5)
            && substr((string) $other->end_time, 0, 5) === substr($end, 0, 5);
    }

    /** Refuses moved lectures that now overlap another one; the transaction rolls back. */
    private function assertNoOverlaps(Collection $moved): void
    {
        foreach ($moved as $entry) {
            $offering = $entry->courseOffering;
            $others = $this->overlapping((int) $offering->academic_year_id, (int) $offering->semester_id, $entry->day_of_week, $entry->start_time, $entry->end_time);
            foreach ($others as $other) {
                if ((int) $other->timetable_entry_id === (int) $entry->timetable_entry_id) {
                    continue;
                }
                $facultyId = $entry->faculty_member_id === null ? null : (int) $entry->faculty_member_id;
                $kinds = $this->clashKinds($other, (int) $entry->course_offering_id, (int) $entry->room_id, $facultyId, $entry->group_label);
                if ($kinds === [] || $this->isJoint($kinds, $other, $entry->start_time, $entry->end_time)) {
                    continue;
                }
                $shared = implode(' و', array_map(fn (string $kind): string => self::KIND_LABELS[$kind], $kinds));
                $this->fail('periods', "لا يمكن حفظ الأوقات: «{$offering->course?->course_name}» و«{$other->courseOffering?->course?->course_name}» "
                    .'تصبحان متداخلتين يوم '.self::DAY_LABELS[$entry->day_of_week]." ({$shared}).");
            }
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
        $entries = TimetableEntry::query()->where('course_offering_id', $offeringId)->with('room.building')->get()
            ->filter(fn (TimetableEntry $entry): bool => in_array($entry->component_type, $required, true));

        $shared = collect();
        foreach ($entries->groupBy('component_type') as $componentEntries) {
            [$grouped, $whole] = $componentEntries->partition(fn (TimetableEntry $entry): bool => $entry->group_label !== null);
            $times = $grouped->groupBy('group_label')->map(fn (Collection $rows): string => $rows
                ->map(fn (TimetableEntry $entry): string => $entry->day_of_week.'-'.$entry->start_time.'-'.$entry->end_time)
                ->sort()->values()->implode(','));
            $shared = $shared->concat($whole);
            if ($times->unique()->count() === 1) {
                $shared = $shared->concat($grouped);
            }
        }

        CourseOfferingScheduleSlot::query()->where('course_offering_id', $offeringId)->delete();
        $shared->groupBy(fn (TimetableEntry $entry): string => "{$entry->component_type}|{$entry->day_of_week}|{$entry->start_time}|{$entry->end_time}")
            ->each(function (Collection $rows) use ($actor, $offeringId): void {
                $first = $rows->first();
                CourseOfferingScheduleSlot::query()->create([
                    'course_offering_id' => $offeringId,
                    'component_type' => $first->component_type,
                    'day_of_week' => $first->day_of_week,
                    'start_time' => $first->start_time,
                    'end_time' => $first->end_time,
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
            ->orderBy('day_of_week')->orderBy('start_time')->orderBy('timetable_entry_id')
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
                    'start_time' => substr((string) $entry->start_time, 0, 5),
                    'end_time' => substr((string) $entry->end_time, 0, 5),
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
            'start_time' => substr((string) $entry->start_time, 0, 5),
            'end_time' => substr((string) $entry->end_time, 0, 5),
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
