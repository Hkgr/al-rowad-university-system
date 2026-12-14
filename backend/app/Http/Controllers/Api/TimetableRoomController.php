<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\College;
use App\Models\UniversityBuilding;
use App\Models\UniversityRoom;
use App\Support\Timetable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Buildings and rooms of the university, the first part of the weekly
 * timetables. Guarded by the timetable.manage permission (routes/api.php).
 * Rooms are never deleted: a room that is no longer used is set inactive.
 */
class TimetableRoomController extends Controller
{
    public function index(): JsonResponse
    {
        if (! Timetable::schemaReady()) {
            return $this->ok(['ready' => false, 'buildings' => [], 'colleges' => [], 'university_days' => Timetable::UNIVERSITY_DAYS]);
        }

        $typeOrder = array_flip(Timetable::ROOM_TYPES);
        $buildings = UniversityBuilding::query()
            ->with('rooms.college')
            ->orderBy('building_id')
            ->get()
            ->map(fn (UniversityBuilding $building): array => [
                'building_id' => (int) $building->building_id,
                'building_code' => $building->building_code,
                'building_name' => $building->building_name,
                'description' => $building->description,
                'rooms' => $building->rooms
                    ->sortBy(fn (UniversityRoom $room): string => sprintf('%d-%05d', $typeOrder[$room->room_type] ?? 9, $room->room_number))
                    ->values()
                    ->map(fn (UniversityRoom $room): array => $this->payload($room))
                    ->all(),
            ])
            ->all();

        return $this->ok([
            'ready' => true,
            'buildings' => $buildings,
            'colleges' => College::query()->where('is_active', true)->orderBy('college_name')
                ->get(['college_id', 'college_name'])
                ->map(fn (College $college): array => ['college_id' => (int) $college->college_id, 'college_name' => $college->college_name])
                ->all(),
            'university_days' => Timetable::UNIVERSITY_DAYS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertReady();
        $data = $request->validate([
            'building_id' => ['required', 'integer', 'exists:university_buildings,building_id'],
            'room_type' => ['required', Rule::in(Timetable::ROOM_TYPES)],
            // Omitted: the next free number of this type in this building.
            'room_number' => ['nullable', 'integer', 'min:1', 'max:999'],
        ] + $this->detailRules(), $this->messages());

        $data['room_number'] ??= 1 + (int) UniversityRoom::query()
            ->where('building_id', $data['building_id'])
            ->where('room_type', $data['room_type'])
            ->max('room_number');
        $this->assertNumberIsFree((int) $data['building_id'], $data['room_type'], (int) $data['room_number']);

        $room = $this->save(new UniversityRoom(), $data);

        return $this->ok($this->payload($room), 'تمت إضافة القاعة.', 201);
    }

    public function update(Request $request, int $room): JsonResponse
    {
        $this->assertReady();
        $model = UniversityRoom::query()->findOrFail($room);
        $data = $request->validate([
            // Building and type define the numbering, so they are fixed once created.
            'building_id' => ['prohibited'],
            'room_type' => ['prohibited'],
            'room_number' => ['sometimes', 'required', 'integer', 'min:1', 'max:999'],
        ] + $this->detailRules(), $this->messages());

        if (isset($data['room_number'])) {
            $this->assertNumberIsFree((int) $model->building_id, $model->room_type, (int) $data['room_number'], (int) $model->room_id);
        }

        $room = $this->save($model, $data);

        return $this->ok($this->payload($room), 'تم حفظ بيانات القاعة.');
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(): array
    {
        return [
            'room_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'floor_number' => ['sometimes', 'nullable', 'integer', 'min:-2', 'max:30'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'equipment' => ['sometimes', 'nullable', 'string', 'max:255'],
            'college_id' => ['sometimes', 'nullable', 'integer', 'exists:colleges,college_id'],
            'available_days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'available_days.*' => ['integer', 'between:1,7', 'distinct'],
            'status' => ['sometimes', 'required', Rule::in(Timetable::ROOM_STATUSES)],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'required' => 'هذا الحقل مطلوب.',
            'integer' => 'القيمة يجب أن تكون رقمًا صحيحًا.',
            'min' => 'القيمة أصغر من المسموح.',
            'max' => 'القيمة أكبر من المسموح.',
            'between' => 'القيمة غير مسموحة.',
            'in' => 'القيمة غير مسموحة.',
            'exists' => 'القيمة المختارة غير موجودة.',
            'distinct' => 'اليوم مكرر.',
            'prohibited' => 'لا يمكن تغيير البناء أو نوع القاعة بعد إنشائها.',
        ];
    }

    /** @param array<string, mixed> $data */
    private function save(UniversityRoom $room, array $data): UniversityRoom
    {
        if (array_key_exists('available_days', $data)) {
            $days = array_values(array_unique(array_map('intval', $data['available_days'] ?? [])));
            sort($days);
            // Following the university's own days is stored as NULL.
            $data['available_days'] = $days === [] || $days === Timetable::UNIVERSITY_DAYS ? null : implode(',', $days);
        }

        try {
            $room->fill($data)->save();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23000') {
                throw ValidationException::withMessages(['room_number' => ['رقم القاعة مستخدم في هذا البناء لنفس النوع.']]);
            }
            throw $exception;
        }

        return $room->refresh()->load('college');
    }

    private function assertNumberIsFree(int $buildingId, string $type, int $number, ?int $exceptRoomId = null): void
    {
        $taken = UniversityRoom::query()
            ->where('building_id', $buildingId)
            ->where('room_type', $type)
            ->where('room_number', $number)
            ->when($exceptRoomId !== null, fn ($query) => $query->where('room_id', '<>', $exceptRoomId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['room_number' => ['رقم القاعة مستخدم في هذا البناء لنفس النوع.']]);
        }
    }

    private function assertReady(): void
    {
        abort_unless(Timetable::schemaReady(), 503, 'جداول القاعات غير مهيأة في قاعدة البيانات بعد.');
    }

    /** @return array<string, mixed> */
    private function payload(UniversityRoom $room): array
    {
        return [
            'room_id' => (int) $room->room_id,
            'building_id' => (int) $room->building_id,
            'room_type' => $room->room_type,
            'room_number' => (int) $room->room_number,
            'room_name' => $room->room_name,
            'floor_number' => $room->floor_number,
            'capacity' => $room->capacity,
            'equipment' => $room->equipment,
            'college_id' => $room->college_id,
            'college_name' => $room->college?->college_name,
            'available_days' => $room->availableDayList(),
            'status' => $room->status,
        ];
    }

    private function ok(mixed $data, string $message = 'Operation completed successfully', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
