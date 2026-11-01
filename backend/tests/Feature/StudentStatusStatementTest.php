<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\StudentDisciplineFixture as Actors;
use Tests\Support\StudentStatementFixture;
use Tests\TestCase;

class StudentStatusStatementTest extends TestCase
{
    private string $url = '/api/v1/students/11/status-statement';

    protected function setUp(): void
    {
        parent::setUp();
        StudentStatementFixture::install();
        $this->travelTo(Carbon::parse('2026-11-02 22:30:00', 'UTC'));
    }

    public function test_actual_role_permission_account_and_scope_are_required_for_both_endpoints(): void
    {
        foreach (['exam_officer', 'student', 'university_owner', 'super_admin', 'vice_president_administrative', 'dean'] as $role) {
            $this->actingAs(Actors::actor($role, ['students.view'], 'university'), 'sanctum');
            $this->getJson($this->url)->assertForbidden();
            $this->postJson($this->url.'/pdf', [])->assertForbidden();
        }
        foreach ([[[], 'program'], [['students.view'], null]] as [$permissions, $scope]) {
            $this->actingAs(Actors::actor(permissions: $permissions, scope: $scope), 'sanctum')->getJson($this->url)->assertForbidden();
        }
        $actor = Actors::actor(permissions: ['students.view']);
        $this->actingAs($actor, 'sanctum')->getJson('/api/v1/students/12/status-statement')->assertForbidden();
        $this->postJson('/api/v1/students/12/status-statement/pdf', [])->assertForbidden();
        DB::table('user_roles')->where('user_id', $actor->user_id)->update(['assigned_at' => now()->addDay()]);
        $this->getJson($this->url)->assertForbidden();
        DB::table('user_roles')->where('user_id', $actor->user_id)->update(['assigned_at' => null]);
        DB::table('users')->where('user_id', $actor->user_id)->update(['account_status_id' => 2]);
        $this->actingAs($actor->fresh(), 'sanctum')->getJson($this->url)->assertForbidden();
    }

    public function test_context_uses_explicit_links_and_damascus_day_without_writing(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum');
        $before = DB::table('students')->get()->toJson();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.fields.national_id', '00000000000')
            ->assertJsonPath('data.fields.birth_place', '')->assertJsonPath('data.fields.passport_number', '')
            ->assertJsonPath('data.fields.issue_number', '')->assertJsonPath('data.fields.issue_date', '2026-11-03')
            ->assertJsonPath('data.fields.study_level', 'الأولى')->assertJsonPath('data.fields.semester', 'الأول')
            ->assertJsonPath('data.fields.college', 'كلية اختبار 1')->assertJsonPath('data.fields.department', 'قسم تجريبي');
        self::assertSame($before, DB::table('students')->get()->toJson());
    }

    public function test_a_multirole_administrator_still_needs_the_student_affairs_scope(): void
    {
        $actor = Actors::actor(permissions: ['students.view']);
        $admin = Actors::actor('super_admin', [], 'university');
        $adminRole = DB::table('user_roles')->where('user_id', $admin->user_id)->value('role_id');
        DB::table('user_roles')->insert(['user_id' => $actor->user_id, 'role_id' => $adminRole, 'is_active' => 1]);
        $this->actingAs($actor, 'sanctum')->getJson($this->url)->assertOk();
        $this->getJson('/api/v1/students/12/status-statement')->assertForbidden();
        $this->postJson('/api/v1/students/12/status-statement/pdf', [])->assertForbidden();
    }

    public function test_missing_and_conflicting_ministry_context_and_ambiguous_student_terms_remain_blank(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum');
        DB::table('ministry_placement_records')->insert(['applicant_id' => 1, 'national_civil_id' => '11111111111']);
        DB::table('semesters')->insert(['semester_id' => 2, 'semester_name' => 'الثاني']);
        DB::table('student_academic_terms')->insert(['student_id' => 11, 'academic_year_id' => 1, 'semester_id' => 2]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.fields.national_id', '')->assertJsonPath('data.fields.semester', '');
        DB::table('students')->where('student_id', 11)->update(['admission_application_id' => null]);
        DB::table('student_academic_terms')->delete();
        DB::table('student_course_registrations')->delete();
        $this->getJson($this->url)->assertOk()->assertJsonPath('data.fields.national_id', '')->assertJsonPath('data.fields.semester', '');
    }

    public function test_edits_only_reach_pdf_and_original_number_controls_filename(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum');
        $fields = $this->getJson($this->url)->json('data.fields');
        $before = DB::table('students')->get()->toJson();
        $fields['first_name'] = '<b>اسم معدل</b>';
        $fields['student_number'] = 'EDITED';
        $fields['issue_number'] = 'تجربة-1';
        $response = $this->postJson($this->url.'/pdf', $fields)->assertOk();
        self::assertStringStartsWith('%PDF-', $response->getContent());
        if ($path = getenv('STUDENT_STATEMENT_SAMPLE')) {
            file_put_contents(str_replace('.pdf', '-edited.pdf', $path), $response->getContent());
        }
        self::assertStringContainsString(rawurlencode('بيان_وضع_SYN-11.pdf'), $response->headers->get('Content-Disposition'));
        self::assertSame($before, DB::table('students')->get()->toJson());
        $fields['first_name'] = ['invalid'];
        $this->postJson($this->url.'/pdf', $fields)->assertUnprocessable();
        $fields['first_name'] = str_repeat('ع', 101);
        $this->postJson($this->url.'/pdf', $fields)->assertUnprocessable();
    }

    public function test_real_a4_pdf_handles_long_arabic_and_blank_optional_values(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum');
        $fields = $this->getJson($this->url)->json('data.fields');
        $fields['first_name'] = 'طالب اصطناعي ذو اسم عربي طويل جدًا لاختبار التفاف النص داخل الخانات';
        $fields['last_name'] = 'عائلة تجريبية طويلة للاختبار دون بيانات حقيقية';
        $fields['issue_number'] = 'عينة-000';
        $response = $this->postJson($this->url.'/pdf', $fields)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $response->getContent());
        if ($path = getenv('STUDENT_STATEMENT_SAMPLE')) {
            file_put_contents($path, $response->getContent());
        }
    }

    public function test_allowed_cross_origin_pdf_exposes_its_original_arabic_filename(): void
    {
        $this->actingAs(Actors::actor(permissions: ['students.view']), 'sanctum');
        $fields = $this->getJson($this->url)->json('data.fields');
        $fields['issue_number'] = 'CORS-SYN';
        $fields['student_number'] = 'EDITED-DOCUMENT-ONLY';
        $response = $this->withHeaders(['Origin' => 'http://localhost:5173'])
            ->postJson($this->url.'/pdf', $fields)->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
        self::assertStringContainsString(rawurlencode('بيان_وضع_SYN-11.pdf'), $response->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', $response->getContent());
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function test_cors_preflight_allows_the_existing_origin_and_does_not_allow_an_unlisted_origin(): void
    {
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type'])
            ->options($this->url.'/pdf')->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->assertHeader('Access-Control-Allow-Headers', 'authorization,content-type');
        $this->withHeaders(['Origin' => 'https://unlisted.invalid'])
            ->options($this->url.'/pdf')->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
