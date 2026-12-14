<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UniversityRoom extends Model
{
    protected $table = 'university_rooms';

    protected $primaryKey = 'room_id';

    protected $fillable = [
        'building_id', 'room_type', 'room_number', 'room_name', 'floor_number',
        'capacity', 'equipment', 'college_id', 'available_days', 'status',
    ];

    protected function casts(): array
    {
        return [
            'building_id' => 'integer',
            'room_number' => 'integer',
            'floor_number' => 'integer',
            'capacity' => 'integer',
            'college_id' => 'integer',
        ];
    }

    /** @return list<int>|null ISO weekdays, or null when the room follows the university days. */
    public function availableDayList(): ?array
    {
        if ($this->available_days === null || $this->available_days === '') {
            return null;
        }

        return array_values(array_map('intval', explode(',', (string) $this->available_days)));
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(UniversityBuilding::class, 'building_id', 'building_id');
    }

    public function college(): BelongsTo
    {
        return $this->belongsTo(College::class, 'college_id', 'college_id');
    }
}
