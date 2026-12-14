<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One lecture of the weekly timetable: an offering in a period, a room and (usually) a teacher. */
class TimetableEntry extends Model
{
    protected $table = 'timetable_entries';

    protected $primaryKey = 'timetable_entry_id';

    protected $fillable = [
        'course_offering_id', 'component_type', 'day_of_week', 'period_number', 'start_time', 'end_time',
        'room_id', 'faculty_member_id', 'group_label', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'course_offering_id' => 'integer',
            'day_of_week' => 'integer',
            'period_number' => 'integer',
            'room_id' => 'integer',
            'faculty_member_id' => 'integer',
        ];
    }

    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id', 'course_offering_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(UniversityRoom::class, 'room_id', 'room_id');
    }

    public function facultyMember(): BelongsTo
    {
        return $this->belongsTo(FacultyMember::class, 'faculty_member_id', 'faculty_member_id');
    }
}
