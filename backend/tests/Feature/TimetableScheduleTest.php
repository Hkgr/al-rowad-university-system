<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AdministrativeGovernanceSchema;
use Tests\TestCase;

/**
 * The weekly timetable of مدير الشؤون الإدارية over real HTTP + SQLite: period
 * times, clashes and joint lectures, room rules, the mirrored official slots and
 * the dean becoming view-only.
 *
 * Offering 1 (college 1, theory + practical) and offering 3 (college 1) belong to
 * program 1 year 1; offering 2 belongs to college 2. All are in year 1 semester 1.
 */
final class TimetableScheduleTest extends TestCase
{
    use AdministrativeGovernanceSchema;

    private const API = '/api/v1/timetable';

    private const DIRECTOR = 5;
    private const DEAN = 6;

    private const TUESDAY = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdministrativeGovernanceSchema();
        $this->seedAdministrativeGovernanceFixture();
        $this->createTimetableSchema();

        DB::table('permissions')->insert(['permission_id' => 20, 'module_id' => 1, 'permission_code' => 'timetable.manage', 'permission_name' => 'timetable']);
        DB::table('roles')->insert(['role_id' => 20, 'role_code' => 'administrative_affairs_director', 'role_name' => 'مدير الشؤون الإدارية']);
        DB::table('role_permissions')->insert(['role_id' => 20, 'permission_id' => 20]);
        DB::table('user_roles')->insert(['user_id' => self::DIRECTOR, 'role_id' => 20, 'is_active' => 1]);
    }

    public function test_period_times_come_first_and_must_not_overlap(): void
    {
        $this->actingAsUser(self::DIRECTOR);

        $this->postJson(self::API.'/entries', $this->lecture())->assertStatus(422)->assertJsonValidationErrors('period_number');
        $this->putJson(self::API.'/periods', ['periods' => [
            ['period_number' => 1, 'start_time' => '09:00', 'end_time' => '10:30'],
            ['period_number' => 2, 'start_time' => '10:00', 'end_time' => '11:30'],
        ]])->assertStatus(422);
        $this->putJson(self::API.'/periods', ['periods' => [['period_number' => 1, 'start_time' => '11:00', 'end_time' => '10:00']]])->assertStatus(422);
        self::assertSame(0, DB::table('university_lecture_periods')->count());

        $this->savePeriods();
        $this->getJson(self::API.'/options')->assertOk()
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.periods.1.start_time', '10:45')
            ->assertJsonPath('data.rooms.0.label', 'قاعة 1 — المبنى الرئيسي');
    }

    public function test_a_lecture_appears_in_the_college_week_and_in_the_official_slots(): void
    {
        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();
        $this->postJson(self::API.'/entries', $this->lecture())->assertCreated();

        $week = $this->getJson(self::API.'/entries?academic_year_id=1&semester_id=1&college_id=1')->assertOk();
        $week->assertJsonPath('data.entries.0.course_code', 'ACC101')
            ->assertJsonPath('data.entries.0.level', 1)
            ->assertJsonPath('data.entries.0.teacher_name', 'T TeacherA');
        self::assertSame([1, 3], collect($week->json('data.offerings'))->pluck('course_offering_id')->sort()->values()->all());

        $slot = DB::table('course_offering_schedule_slots')->first();
        self::assertSame([1, 'theoretical', self::TUESDAY, '09:00:00', '10:30:00', 'قاعة 1 — المبنى الرئيسي'], [
            (int) $slot->course_offering_id, $slot->component_type, (int) $slot->day_of_week, $slot->start_time, $slot->end_time, $slot->location_label,
        ]);

        // Changing the period time moves the official slot with it.
        $this->savePeriods('08:30');
        self::assertSame('08:30:00', DB::table('course_offering_schedule_slots')->value('start_time'));

        $id = (int) DB::table('timetable_entries')->value('timetable_entry_id');
        $this->deleteJson(self::API."/entries/{$id}")->assertOk();
        self::assertSame(0, DB::table('timetable_entries')->count());
        self::assertSame(0, DB::table('course_offering_schedule_slots')->count());
    }

    public function test_a_room_or_teacher_cannot_be_in_two_places_and_joint_lectures_need_confirmation(): void
    {
        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();
        $this->postJson(self::API.'/entries', $this->lecture())->assertCreated();

        // Same room, another college, another teacher: a plain clash that "joint" cannot override.
        $this->postJson(self::API.'/entries', $this->lecture(['course_offering_id' => 2, 'faculty_member_id' => 2, 'joint' => true]))
            ->assertStatus(409)->assertJsonPath('error_code', 'timetable_conflict')
            ->assertJsonPath('errors.can_join', false)->assertJsonPath('errors.conflicts.0.kinds', ['room']);
        // Same teacher in another room.
        $this->postJson(self::API.'/entries', $this->lecture(['course_offering_id' => 2, 'room_id' => 2]))
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kinds', ['teacher'])->assertJsonPath('errors.can_join', false);
        // The same course twice at once, for the whole class.
        $this->postJson(self::API.'/entries', $this->lecture(['room_id' => 2, 'faculty_member_id' => 2, 'component_type' => 'practical']))
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kinds', ['course']);

        // Same teacher, same room, another offering: a joint lecture once confirmed.
        $joint = $this->lecture(['course_offering_id' => 3]);
        $this->postJson(self::API.'/entries', $joint)->assertStatus(409)->assertJsonPath('errors.can_join', true);
        self::assertSame(1, DB::table('timetable_entries')->count());
        $this->postJson(self::API.'/entries', $joint + ['joint' => true])->assertCreated();
        self::assertSame(2, DB::table('timetable_entries')->count());
    }

    public function test_room_and_day_rules(): void
    {
        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();

        $this->postJson(self::API.'/entries', $this->lecture(['day_of_week' => 1]))->assertStatus(422)->assertJsonValidationErrors('day_of_week');
        // Room 3 is dedicated to college 2, room 4 is open on Thursday and Friday only, room 5 is unused.
        foreach ([3, 4, 5] as $roomId) {
            $this->postJson(self::API.'/entries', $this->lecture(['room_id' => $roomId]))->assertStatus(422)->assertJsonValidationErrors('room_id');
        }
        $this->postJson(self::API.'/entries', $this->lecture(['room_id' => 4, 'day_of_week' => 4]))->assertCreated();
        $this->postJson(self::API.'/entries', $this->lecture(['course_offering_id' => 2, 'room_id' => 2, 'component_type' => 'practical']))
            ->assertStatus(422)->assertJsonValidationErrors('component_type');
    }

    public function test_lab_groups_at_different_times_are_not_forced_on_every_student(): void
    {
        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();
        $groupA = $this->lecture(['component_type' => 'practical', 'group_label' => 'أ']);
        $groupB = $this->lecture(['component_type' => 'practical', 'group_label' => 'ب', 'room_id' => 2, 'faculty_member_id' => 2]);

        // Two groups of one course at the same time are allowed and give one official slot.
        $this->postJson(self::API.'/entries', $groupA)->assertCreated();
        $this->postJson(self::API.'/entries', $groupB)->assertCreated();
        self::assertSame(1, DB::table('course_offering_schedule_slots')->count());

        // Once the groups meet at different times, neither is an obligation for every student.
        $this->postJson(self::API.'/entries', ['period_number' => 2] + $groupB)->assertCreated();
        self::assertSame(0, DB::table('course_offering_schedule_slots')->count());

        // A period that holds lectures cannot be removed.
        $this->putJson(self::API.'/periods', ['periods' => [['period_number' => 1, 'start_time' => '09:00', 'end_time' => '10:30']]])
            ->assertStatus(422);
        self::assertSame(2, DB::table('university_lecture_periods')->count());
    }

    public function test_only_the_director_manages_and_the_dean_can_no_longer_save_a_timetable(): void
    {
        $this->actingAsUser(self::DEAN);
        $this->getJson(self::API.'/options')->assertForbidden();
        $this->postJson(self::API.'/entries', $this->lecture())->assertForbidden();
        $this->putJson(self::API.'/periods', ['periods' => []])->assertForbidden();

        $this->putJson('/api/v1/dean/registration-offerings/1/timetable', ['slots' => [
            ['component_type' => 'theoretical', 'day_of_week' => 2, 'start_time' => '09:00', 'end_time' => '10:00'],
        ]])->assertStatus(409)->assertJsonPath('error_code', 'timetable_managed_centrally');
        self::assertSame(0, DB::table('course_offering_schedule_slots')->count());
    }

    public function test_every_signed_in_account_can_view_the_room_map(): void
    {
        $this->getJson(self::API.'/room-map')->assertUnauthorized();

        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();
        $this->postJson(self::API.'/entries', $this->lecture())->assertCreated();

        $this->actingAsUser(self::DEAN);
        $map = $this->getJson(self::API.'/room-map')->assertOk()
            ->assertJsonPath('data.term.label', 'الأول 2025-2026')
            ->assertJsonPath('data.lectures.0.room_id', 1)
            ->assertJsonPath('data.lectures.0.course_code', 'ACC101')
            ->assertJsonPath('data.lectures.0.teacher_name', 'T TeacherA')
            ->assertJsonPath('data.lectures.0.level', 1)
            ->json('data');
        self::assertNotEmpty($map['lectures'][0]['college_name']);
        self::assertNotEmpty($map['lectures'][0]['department_name']);
        // Unused rooms are not on the map, and nothing about students is sent.
        self::assertSame([1, 2, 3, 4], collect($map['buildings'][0]['rooms'])->pluck('room_id')->sort()->values()->all());
        self::assertStringNotContainsString('student', json_encode($map));

        $this->getJson(self::API.'/room-map?academic_year_id=2&semester_id=1')->assertOk()
            ->assertJsonPath('data.term', null)->assertJsonPath('data.lectures', []);
    }

    public function test_each_college_year_keeps_its_own_times_and_clashes_follow_the_clock(): void
    {
        $this->actingAsUser(self::DIRECTOR);
        $this->savePeriods();

        // Year 1 of college 2 starts at 11:00; the other years keep the default times.
        $late = ['college_id' => 2, 'study_year' => 1, 'academic_year_id' => 1, 'semester_id' => 1];
        $this->putJson(self::API.'/periods', $late + ['periods' => [['period_number' => 1, 'start_time' => '11:00', 'end_time' => '12:30']]])->assertOk();
        self::assertSame(2, DB::table('university_lecture_periods')->count());
        self::assertSame(1, DB::table('university_year_lecture_periods')->count());

        // Both are "lecture 1" in room 1, at different times of the day.
        $this->postJson(self::API.'/entries', $this->lecture())->assertCreated();
        $this->postJson(self::API.'/entries', $this->lecture(['course_offering_id' => 2, 'faculty_member_id' => 2]))->assertCreated();
        self::assertSame(['09:00:00', '11:00:00'], DB::table('timetable_entries')->orderBy('course_offering_id')->pluck('start_time')->all());

        // Lecture 2 of the default times (10:45-12:15) overlaps the 11:00 lecture in the same room.
        $this->postJson(self::API.'/entries', $this->lecture(['course_offering_id' => 3, 'period_number' => 2, 'faculty_member_id' => null]))
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.start_time', '11:00')->assertJsonPath('errors.can_join', false);

        // Changing the default times leaves that year alone.
        $this->savePeriods('08:30');
        self::assertSame(['08:30:00', '11:00:00'], DB::table('timetable_entries')->orderBy('course_offering_id')->pluck('start_time')->all());

        // New times that would put two lectures in one room together are refused and nothing moves.
        $this->putJson(self::API.'/periods', $late + ['periods' => [['period_number' => 1, 'start_time' => '09:00', 'end_time' => '10:00']]])
            ->assertStatus(422)->assertJsonValidationErrors('periods');
        self::assertSame('11:00:00', DB::table('university_year_lecture_periods')->value('start_time'));
        self::assertSame('11:00:00', DB::table('timetable_entries')->where('course_offering_id', 2)->value('start_time'));

        $this->getJson(self::API.'/entries?academic_year_id=1&semester_id=1&college_id=2')->assertOk()
            ->assertJsonPath('data.year_periods.1.0.start_time', '11:00')
            ->assertJsonPath('data.default_periods.0.start_time', '08:30')
            ->assertJsonPath('data.entries.0.end_time', '12:30');

        // Returning the year to the default times is also checked for clashes.
        $this->putJson(self::API.'/periods', $late + ['periods' => []])->assertStatus(422);
        DB::table('timetable_entries')->where('course_offering_id', 1)->delete();
        $this->putJson(self::API.'/periods', $late + ['periods' => []])->assertOk();
        self::assertSame(0, DB::table('university_year_lecture_periods')->count());
        self::assertSame('08:30:00', DB::table('timetable_entries')->where('course_offering_id', 2)->value('start_time'));
    }

    private function savePeriods(string $firstStart = '09:00'): void
    {
        $this->putJson(self::API.'/periods', ['periods' => [
            ['period_number' => 1, 'start_time' => $firstStart, 'end_time' => '10:30'],
            ['period_number' => 2, 'start_time' => '10:45', 'end_time' => '12:15'],
        ]])->assertOk();
    }

    private function lecture(array $overrides = []): array
    {
        return array_merge([
            'course_offering_id' => 1, 'component_type' => 'theoretical', 'day_of_week' => self::TUESDAY,
            'period_number' => 1, 'room_id' => 1, 'faculty_member_id' => 1,
        ], $overrides);
    }

    private function createTimetableSchema(): void
    {
        Schema::create('university_buildings', function (Blueprint $t): void {
            $t->increments('building_id');
            $t->string('building_code', 30);
            $t->string('building_name', 150);
            $t->string('description', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('university_rooms', function (Blueprint $t): void {
            $t->increments('room_id');
            $t->integer('building_id');
            $t->string('room_type', 16);
            $t->integer('room_number');
            $t->string('room_name', 100)->nullable();
            $t->integer('floor_number')->nullable();
            $t->integer('capacity')->nullable();
            $t->string('equipment', 255)->nullable();
            $t->integer('college_id')->nullable();
            $t->string('available_days', 20)->nullable();
            $t->string('status', 20)->default('active');
            $t->timestamps();
        });
        Schema::create('university_lecture_periods', function (Blueprint $t): void {
            $t->integer('period_number')->primary();
            $t->string('start_time', 8);
            $t->string('end_time', 8);
            $t->timestamps();
        });
        Schema::create('university_year_lecture_periods', function (Blueprint $t): void {
            $t->integer('college_id');
            $t->integer('study_year');
            $t->integer('period_number');
            $t->string('start_time', 8);
            $t->string('end_time', 8);
            $t->timestamps();
            $t->primary(['college_id', 'study_year', 'period_number']);
        });
        Schema::create('timetable_entries', function (Blueprint $t): void {
            $t->increments('timetable_entry_id');
            $t->integer('course_offering_id');
            $t->string('component_type', 16);
            $t->integer('day_of_week');
            $t->integer('period_number');
            $t->string('start_time', 8)->nullable();
            $t->string('end_time', 8)->nullable();
            $t->integer('room_id');
            $t->integer('faculty_member_id')->nullable();
            $t->string('group_label', 50)->nullable();
            $t->integer('created_by_user_id');
            $t->timestamps();
        });
        Schema::create('course_offering_schedule_slots', function (Blueprint $t): void {
            $t->increments('course_offering_schedule_slot_id');
            $t->integer('course_offering_id');
            $t->string('component_type', 16);
            $t->integer('day_of_week');
            $t->string('start_time', 8);
            $t->string('end_time', 8);
            $t->string('location_label', 150)->nullable();
            $t->integer('created_by_user_id');
            $t->timestamps();
        });
        Schema::create('program_courses', function (Blueprint $t): void {
            $t->increments('program_course_id');
            $t->integer('academic_program_id');
            $t->integer('course_id');
            $t->integer('academic_level_id');
            $t->integer('recommended_semester_id')->default(1);
            $t->string('course_type', 50)->default('mandatory');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('registration_statuses', function (Blueprint $t): void {
            $t->increments('registration_status_id');
            $t->string('status_code', 50);
            $t->string('status_name', 100)->nullable();
        });
        Schema::create('student_course_registrations', function (Blueprint $t): void {
            $t->increments('student_course_registration_id');
            $t->integer('student_id');
            $t->integer('course_offering_id');
            $t->integer('registration_status_id');
        });

        DB::table('course_offerings')->update(['status' => 'closed']);
        DB::table('program_courses')->insert([
            ['academic_program_id' => 1, 'course_id' => 1, 'academic_level_id' => 1],
            ['academic_program_id' => 1, 'course_id' => 3, 'academic_level_id' => 1],
            ['academic_program_id' => 2, 'course_id' => 2, 'academic_level_id' => 1],
        ]);
        DB::table('university_buildings')->insert(['building_id' => 1, 'building_code' => 'MAIN', 'building_name' => 'المبنى الرئيسي']);
        foreach ([
            [1, 'hall', 1, null, null, 'active'], [2, 'hall', 2, null, null, 'active'], [3, 'hall', 3, 2, null, 'active'],
            [4, 'hall', 4, null, '4,5', 'active'], [5, 'hall', 5, null, null, 'inactive'],
        ] as [$id, $type, $number, $college, $days, $status]) {
            DB::table('university_rooms')->insert(['room_id' => $id, 'building_id' => 1, 'room_type' => $type, 'room_number' => $number, 'college_id' => $college, 'available_days' => $days, 'status' => $status]);
        }
    }

    private function actingAsUser(int $userId): void
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }
}
