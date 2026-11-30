<?php

namespace Tests\Feature;

use App\Models\FacultyMember;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use ReflectionProperty;
use Tests\Support\AdministrativeGovernanceSchema;
use Tests\TestCase;

/**
 * Teacher contract type (كلي / جزئي / بالساعات): recorded by the administrative
 * VP, shown to the dean, and harmless before the column exists.
 */
final class FacultyContractTypeTest extends TestCase
{
    use AdministrativeGovernanceSchema;

    private const API = '/api/v1/vice-presidency/administrative';

    private const VP = 2;

    private const DEAN_A = 6;

    private const COLLEGE_A = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdministrativeGovernanceSchema();
        $this->seedAdministrativeGovernanceFixture();
        $this->forgetColumnCache();
    }

    protected function tearDown(): void
    {
        $this->forgetColumnCache();
        parent::tearDown();
    }

    public function test_vp_records_contract_type_and_the_dean_sees_it(): void
    {
        $this->addContractTypeColumn();
        Sanctum::actingAs(User::query()->findOrFail(self::VP));

        $memberId = (int) $this->postJson(self::API.'/faculty', $this->newTeacher(['contract_type' => 'hourly', 'college_id' => self::COLLEGE_A]))
            ->assertCreated()
            ->assertJsonPath('data.contract_type', 'hourly')
            ->assertJsonPath('data.contract_type_available', true)
            ->json('data.faculty_member_id');
        self::assertSame('hourly', DB::table('faculty_members')->where('faculty_member_id', $memberId)->value('contract_type'));

        $this->patchJson(self::API."/faculty/{$memberId}", ['contract_type' => 'part_time'])
            ->assertOk()->assertJsonPath('data.contract_type', 'part_time');

        Sanctum::actingAs(User::query()->findOrFail(self::DEAN_A));
        $teacher = collect($this->getJson('/api/v1/teaching-staff?per_page=100')->assertOk()->json('data.data'))
            ->firstWhere('faculty_member_id', $memberId);
        self::assertSame('part_time', $teacher['contract_type'] ?? null);

        Sanctum::actingAs(User::query()->findOrFail(self::VP));
        $this->patchJson(self::API."/faculty/{$memberId}", ['contract_type' => null])
            ->assertOk()->assertJsonPath('data.contract_type', null);
    }

    public function test_unknown_contract_type_is_rejected(): void
    {
        $this->addContractTypeColumn();
        Sanctum::actingAs(User::query()->findOrFail(self::VP));

        $this->postJson(self::API.'/faculty', $this->newTeacher(['contract_type' => 'freelance']))
            ->assertStatus(422)->assertJsonValidationErrors('contract_type');
        $this->patchJson(self::API.'/faculty/1', ['contract_type' => 'freelance'])
            ->assertStatus(422)->assertJsonValidationErrors('contract_type');
        self::assertNull(DB::table('faculty_members')->where('faculty_member_id', 1)->value('contract_type'));
    }

    public function test_before_the_column_exists_contract_type_is_ignored_not_an_error(): void
    {
        self::assertFalse(Schema::hasColumn('faculty_members', 'contract_type'));
        Sanctum::actingAs(User::query()->findOrFail(self::VP));

        $this->postJson(self::API.'/faculty', $this->newTeacher(['contract_type' => 'full_time']))
            ->assertCreated()
            ->assertJsonPath('data.contract_type', null)
            ->assertJsonPath('data.contract_type_available', false);
        $this->patchJson(self::API.'/faculty/1', ['contract_type' => 'full_time', 'specialization' => 'محاسبة'])
            ->assertOk()->assertJsonPath('data.specialization', 'محاسبة');
    }

    private function addContractTypeColumn(): void
    {
        Schema::table('faculty_members', function (Blueprint $table): void {
            $table->string('contract_type', 20)->nullable();
        });
        $this->forgetColumnCache();
    }

    private function forgetColumnCache(): void
    {
        (new ReflectionProperty(FacultyMember::class, 'contractTypeColumn'))->setValue(null, null);
    }

    private function newTeacher(array $overrides = []): array
    {
        return array_merge([
            'mode' => 'new',
            'employee_number' => 'E-600',
            'first_name' => 'ليلى',
            'last_name' => 'خوري',
            'academic_rank' => 'Assistant Professor',
            'specialization' => 'إدارة',
        ], $overrides);
    }
}
