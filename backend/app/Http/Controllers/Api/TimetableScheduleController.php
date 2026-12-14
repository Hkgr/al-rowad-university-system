<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\College;
use App\Models\FacultyMember;
use App\Models\Semester;
use App\Models\TimetableEntry;
use App\Models\UniversityRoom;
use App\Services\TimetableScheduleService;
use App\Support\Timetable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The weekly timetable screen of مدير الشؤون الإدارية. Guarded by the
 * timetable.manage permission (routes/api.php).
 */
class TimetableScheduleController extends Controller
{
    public function __construct(private TimetableScheduleService $schedule)
    {
    }

    public function options(): JsonResponse
    {
        if (! Timetable::yearTimesReady()) {
            return $this->ok(['ready' => false, 'academic_years' => [], 'semesters' => [], 'colleges' => [], 'rooms' => [], 'faculty' => [], 'periods' => [], 'days' => Timetable::UNIVERSITY_DAYS]);
        }

        return $this->ok([
            'ready' => true,
            'academic_years' => AcademicYear::query()->orderByDesc('start_date')->get()
                ->map(fn (AcademicYear $year): array => ['academic_year_id' => (int) $year->academic_year_id, 'year_name' => $year->year_name, 'is_current' => (bool) $year->is_current])->all(),
            'semesters' => Semester::query()->orderBy('semester_order')->get()
                ->map(fn (Semester $semester): array => ['semester_id' => (int) $semester->semester_id, 'semester_name' => $semester->semester_name])->all(),
            'colleges' => College::query()->where('is_active', true)->orderBy('college_name')->get(['college_id', 'college_name'])
                ->map(fn (College $college): array => ['college_id' => (int) $college->college_id, 'college_name' => $college->college_name])->all(),
            'rooms' => UniversityRoom::query()->with('building')->where('status', '<>', 'inactive')
                ->orderBy('building_id')->orderBy('room_type')->orderBy('room_number')->get()
                ->map(fn (UniversityRoom $room): array => [
                    'room_id' => (int) $room->room_id,
                    'label' => $this->schedule->roomLabel($room),
                    'college_id' => $room->college_id,
                    'available_days' => $room->availableDayList(),
                    'capacity' => $room->capacity,
                    'status' => $room->status,
                ])->all(),
            'faculty' => FacultyMember::query()->with('employee')->where('is_active', true)->get()
                ->map(fn (FacultyMember $member): array => [
                    'faculty_member_id' => (int) $member->faculty_member_id,
                    'name' => trim(($member->employee?->first_name ?? '').' '.($member->employee?->last_name ?? '')),
                ])->sortBy('name')->values()->all(),
            'periods' => $this->schedule->periods(),
            'days' => Timetable::UNIVERSITY_DAYS,
        ]);
    }

    /**
     * The read-only room map, open to every signed-in account. Without a term,
     * the first of scheduledTerms() is shown.
     */
    public function roomMap(Request $request): JsonResponse
    {
        if (! Timetable::yearTimesReady()) {
            return $this->ok(['ready' => false, 'terms' => [], 'term' => null, 'days' => Timetable::UNIVERSITY_DAYS, 'buildings' => [], 'lectures' => []]);
        }
        $data = $request->validate([
            'academic_year_id' => ['required_with:semester_id', 'integer'],
            'semester_id' => ['required_with:academic_year_id', 'integer'],
        ]);

        $terms = $this->schedule->scheduledTerms();
        $term = isset($data['academic_year_id'])
            ? collect($terms)->first(fn (array $item): bool => $item['academic_year_id'] === (int) $data['academic_year_id'] && $item['semester_id'] === (int) $data['semester_id'])
            : ($terms[0] ?? null);

        return $this->ok([
            'ready' => true,
            'terms' => $terms,
            'term' => $term,
            'days' => Timetable::UNIVERSITY_DAYS,
        ] + $this->schedule->roomMap($term['academic_year_id'] ?? null, $term['semester_id'] ?? null));
    }

    public function week(Request $request): JsonResponse
    {
        $this->assertReady();
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,academic_year_id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,semester_id'],
            'college_id' => ['required', 'integer', 'exists:colleges,college_id'],
        ]);

        return $this->ok($this->schedule->collegeWeek((int) $data['academic_year_id'], (int) $data['semester_id'], (int) $data['college_id']));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertReady();
        $data = $request->validate([
            'course_offering_id' => ['required', 'integer', 'exists:course_offerings,course_offering_id'],
            'component_type' => ['required', Rule::in(['theoretical', 'practical'])],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'period_number' => ['required', 'integer', 'between:1,12'],
            'room_id' => ['required', 'integer', 'exists:university_rooms,room_id'],
            'faculty_member_id' => ['nullable', 'integer', 'exists:faculty_members,faculty_member_id'],
            'group_label' => ['nullable', 'string', 'max:50'],
            'joint' => ['sometimes', 'boolean'],
        ], ['required' => 'هذا الحقل مطلوب.', 'exists' => 'القيمة المختارة غير موجودة.']);

        $result = $this->schedule->place($request->user(), $data);
        if ($result['entry'] === null) {
            return response()->json([
                'success' => false,
                'message' => $result['can_join']
                    ? 'المدرس والقاعة نفسهما في محاضرة أخرى بنفس الوقت. إن كانت محاضرة مشتركة فأكّد ذلك.'
                    : 'يوجد تعارض في هذا الوقت.',
                'error_code' => 'timetable_conflict',
                'errors' => ['conflicts' => $result['conflicts'], 'can_join' => $result['can_join']],
            ], 409);
        }

        return $this->ok(['timetable_entry_id' => (int) $result['entry']->timetable_entry_id, 'warnings' => $result['warnings']], 'تمت إضافة المحاضرة.', 201);
    }

    public function destroy(Request $request, int $entry): JsonResponse
    {
        $this->assertReady();
        $this->schedule->remove($request->user(), TimetableEntry::query()->findOrFail($entry));

        return $this->ok([], 'تم حذف المحاضرة.');
    }

    public function periods(Request $request): JsonResponse
    {
        $this->assertReady();
        // With a college and study year, an empty list returns that year to the default times.
        $data = $request->validate([
            'college_id' => ['nullable', 'integer', 'required_with:study_year', 'exists:colleges,college_id'],
            'study_year' => ['nullable', 'integer', 'required_with:college_id', 'between:0,12'],
            'academic_year_id' => ['nullable', 'integer', 'required_with:semester_id'],
            'semester_id' => ['nullable', 'integer', 'required_with:academic_year_id'],
            'periods' => [$request->filled('college_id') ? 'present' : 'required', 'array', 'max:12'],
            'periods.*.period_number' => ['required', 'integer', 'between:1,12', 'distinct'],
            'periods.*.start_time' => ['required', 'date_format:H:i'],
            'periods.*.end_time' => ['required', 'date_format:H:i'],
        ], ['required' => 'هذا الحقل مطلوب.', 'date_format' => 'اكتب الوقت بصيغة ساعة:دقيقة.', 'distinct' => 'رقم المحاضرة مكرر.']);

        $number = fn (string $key): ?int => isset($data[$key]) ? (int) $data[$key] : null;
        $this->schedule->savePeriods($request->user(), array_map(fn (array $period): array => [
            'period_number' => (int) $period['period_number'],
            'start_time' => $period['start_time'],
            'end_time' => $period['end_time'],
        ], array_values($data['periods'])), $number('college_id'), $number('study_year'), $number('academic_year_id'), $number('semester_id'));

        return $this->ok([], 'تم حفظ أوقات المحاضرات.');
    }

    private function assertReady(): void
    {
        abort_unless(Timetable::yearTimesReady(), 503, 'جداول الدوام غير مهيأة في قاعدة البيانات بعد.');
    }

    private function ok(mixed $data, string $message = 'Operation completed successfully', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
