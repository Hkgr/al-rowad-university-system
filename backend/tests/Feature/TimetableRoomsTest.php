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
 * Buildings and rooms for the weekly timetables: only مدير الشؤون الإدارية
 * (timetable.manage) reads or changes them. Real HTTP + SQLite; the tables
 * mirror database/sql/university-timetable-rooms/01_apply.sql.
 */
final class TimetableRoomsTest extends TestCase
{
    use AdministrativeGovernanceSchema;

    private const API = '/api/v1/timetable/rooms';

    private const VP_ADMIN = 2;
    private const DEAN = 6;
    private const DIRECTOR = 5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdministrativeGovernanceSchema();
        $this->seedAdministrativeGovernanceFixture();

        DB::table('permissions')->insert(['permission_id' => 20, 'module_id' => 1, 'permission_code' => 'timetable.manage', 'permission_name' => 'timetable']);
        DB::table('roles')->insert(['role_id' => 20, 'role_code' => 'administrative_affairs_director', 'role_name' => 'مدير الشؤون الإدارية']);
        DB::table('role_permissions')->insert(['role_id' => 20, 'permission_id' => 20]);
        DB::table('user_roles')->insert(['user_id' => self::DIRECTOR, 'role_id' => 20, 'is_active' => 1]);
    }

    public function test_only_the_director_can_read_or_change_rooms(): void
    {
        $this->createRoomTables();

        foreach ([self::VP_ADMIN, self::DEAN] as $userId) {
            $this->actingAsUser($userId);
            $this->getJson(self::API)->assertForbidden();
            $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall'])->assertForbidden();
        }
        self::assertSame(0, DB::table('university_rooms')->count());

        $this->actingAsUser(self::DIRECTOR);
        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.university_days', [2, 3, 4, 5, 6])
            ->assertJsonPath('data.buildings.0.building_name', 'المبنى الرئيسي');
    }

    public function test_rooms_are_numbered_per_building_and_type(): void
    {
        $this->createRoomTables();
        $this->actingAsUser(self::DIRECTOR);

        $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall'])->assertCreated()->assertJsonPath('data.room_number', 1);
        $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall'])->assertCreated()->assertJsonPath('data.room_number', 2);
        $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'lab', 'room_name' => 'مخبر الحاسوب'])->assertCreated()->assertJsonPath('data.room_number', 1);
        $this->postJson(self::API, ['building_id' => 2, 'room_type' => 'hall'])->assertCreated()->assertJsonPath('data.room_number', 1);

        $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall', 'room_number' => 2])
            ->assertStatus(422)->assertJsonValidationErrors('room_number');
        self::assertSame(4, DB::table('university_rooms')->count());
    }

    public function test_room_details_college_days_and_status_are_saved_and_fixed_fields_stay_fixed(): void
    {
        $this->createRoomTables();
        $this->actingAsUser(self::DIRECTOR);
        $id = (int) $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall'])->assertCreated()->json('data.room_id');

        $this->putJson(self::API."/{$id}", [
            'capacity' => 60, 'floor_number' => 4, 'college_id' => 1, 'equipment' => 'بروجكتر',
            'available_days' => [5, 4], 'status' => 'needs_equipment',
        ])->assertOk()
            ->assertJsonPath('data.capacity', 60)
            ->assertJsonPath('data.college_id', 1)
            ->assertJsonPath('data.available_days', [4, 5])
            ->assertJsonPath('data.status', 'needs_equipment');

        // The university's own days are stored as "no special days".
        $this->putJson(self::API."/{$id}", ['available_days' => [6, 5, 4, 3, 2]])->assertOk()->assertJsonPath('data.available_days', null);

        $this->putJson(self::API."/{$id}", ['room_type' => 'lab'])->assertStatus(422)->assertJsonValidationErrors('room_type');
        $this->putJson(self::API."/{$id}", ['building_id' => 2])->assertStatus(422)->assertJsonValidationErrors('building_id');
        $this->putJson(self::API."/{$id}", ['capacity' => 0])->assertStatus(422)->assertJsonValidationErrors('capacity');
        $this->putJson(self::API."/{$id}", ['available_days' => [8]])->assertStatus(422);
        $this->putJson(self::API."/{$id}", ['status' => 'demolished'])->assertStatus(422)->assertJsonValidationErrors('status');
        self::assertSame('hall', DB::table('university_rooms')->where('room_id', $id)->value('room_type'));
    }

    public function test_before_the_sql_is_applied_the_screen_says_so_instead_of_failing(): void
    {
        $this->actingAsUser(self::DIRECTOR);

        $this->getJson(self::API)->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.buildings', []);
        $this->postJson(self::API, ['building_id' => 1, 'room_type' => 'hall'])->assertStatus(503);
    }

    private function createRoomTables(): void
    {
        Schema::create('university_buildings', function (Blueprint $t): void {
            $t->increments('building_id');
            $t->string('building_code', 30)->unique();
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
            $t->unique(['building_id', 'room_type', 'room_number']);
        });
        DB::table('university_buildings')->insert([
            ['building_id' => 1, 'building_code' => 'MAIN', 'building_name' => 'المبنى الرئيسي'],
            ['building_id' => 2, 'building_code' => 'SECOND', 'building_name' => 'المبنى الثاني'],
        ]);
    }

    private function actingAsUser(int $userId): void
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }
}
