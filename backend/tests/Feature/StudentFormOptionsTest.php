<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\StudentDisciplineFixture as Actors;
use Tests\Support\StudentFormFixture;
use Tests\TestCase;

class StudentFormOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StudentFormFixture::install();
    }

    public function test_student_editor_gets_complete_scoped_options_without_academic_crud_permissions_or_writes(): void
    {
        $this->actingAs(Actors::actor(scope: 'department'), 'sanctum');
        for ($id = 3; $id < 23; $id++) {
            DB::table('academic_programs')->insert(['academic_program_id' => $id, 'department_id' => 1, 'program_name' => 'برنامج اصطناعي '.$id, 'program_code' => 'SYN-'.$id]);
        }
        $before = DB::table('students')->get()->toJson();
        $this->getJson('/api/v1/academic-programs')->assertForbidden();
        $this->getJson('/api/v1/student-statuses')->assertOk()->assertJsonPath('data.meta.total', 0);
        $response = $this->getJson('/api/v1/students/form-options')->assertOk()
            ->assertJsonCount(21, 'data.programs')->assertJsonCount(2, 'data.statuses')->assertJsonCount(2, 'data.levels');
        self::assertNotContains(2, array_column($response->json('data.programs'), 'academic_program_id'));
        self::assertSame($before, DB::table('students')->get()->toJson());
    }

    public function test_lookup_denies_missing_manage_permission_and_foreign_student_scope(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum')->getJson('/api/v1/students/form-options')->assertForbidden();
        $this->actingAs(Actors::actor(), 'sanctum')->getJson('/api/v1/students/form-options?student_id=12')->assertForbidden();
        $this->getJson('/api/v1/students/form-options?student_id[]=11')->assertUnprocessable();
    }

    public function test_edit_keeps_inactive_current_values_without_showing_unrelated_inactive_choices(): void
    {
        $this->actingAs(Actors::actor(scope: 'university'), 'sanctum');
        DB::table('academic_programs')->update(['is_active' => false]);
        DB::table('student_statuses')->where('student_status_id', 1)->update(['is_active' => false]);
        $this->getJson('/api/v1/students/form-options?student_id=11')->assertOk()
            ->assertJsonCount(1, 'data.programs')->assertJsonPath('data.programs.0.academic_program_id', 1)
            ->assertJsonCount(2, 'data.statuses')->assertJsonPath('data.student_id', 11)->assertJsonCount(0, 'data.levels');
        $this->getJson('/api/v1/students/form-options')->assertOk()->assertJsonCount(0, 'data.programs')->assertJsonCount(1, 'data.statuses');
    }

    public function test_edit_without_level_preserves_current_level_and_existing_progression_guard(): void
    {
        $this->actingAs(Actors::actor(), 'sanctum');
        $official = (array) DB::table('student_course_results')->first();
        $this->putJson('/api/v1/students/11', ['first_name' => 'تصحيح اصطناعي', 'student_status_id' => 2])->assertOk();
        $student = DB::table('students')->where('student_id', 11)->first();
        self::assertSame(2, $student->current_academic_level_id);
        self::assertSame(2, $student->student_status_id);
        $this->putJson('/api/v1/students/11', ['current_academic_level_id' => 1])->assertStatus(409);
        self::assertSame(2, DB::table('students')->where('student_id', 11)->value('current_academic_level_id'));
        self::assertSame($official, (array) DB::table('student_course_results')->first());
    }
}
