<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/** Weekly timetables: buildings and rooms, managed by the administrative affairs director. */
final class Timetable
{
    public const PERMISSION_MANAGE = 'timetable.manage';

    /** مدير الشؤون الإدارية — under the administrative vice president; assigned by a super admin. */
    public const ROLE_DIRECTOR = 'administrative_affairs_director';

    public const ROOM_TYPES = ['hall', 'amphitheater', 'lab'];

    public const ROOM_STATUSES = ['active', 'needs_equipment', 'inactive'];

    /** ISO weekdays the university works: Tuesday to Saturday (Sunday and Monday are off). */
    public const UNIVERSITY_DAYS = [2, 3, 4, 5, 6];

    /** Lectures and period times, from database/sql/university-timetable-schedule/01_apply.sql. */
    public static function scheduleSchemaReady(): bool
    {
        return self::schemaReady() && Schema::hasTable('university_lecture_periods') && Schema::hasTable('timetable_entries');
    }

    /** Times per college and year, from database/sql/university-timetable-year-times/01_apply.sql. */
    public static function yearTimesReady(): bool
    {
        return self::scheduleSchemaReady()
            && Schema::hasTable('university_year_lecture_periods')
            && Schema::hasColumn('timetable_entries', 'start_time');
    }

    /** The tables come from database/sql/university-timetable-rooms/01_apply.sql. */
    public static function schemaReady(): bool
    {
        return Schema::hasTable('university_buildings') && Schema::hasTable('university_rooms');
    }
}
