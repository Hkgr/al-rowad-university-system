<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedCatalogueProjection;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use Tests\TestCase;

final class SharedCatalogueProjectionTest extends TestCase
{
    public static function bundle(array $rows = []): array
    {
        $rows = $rows ?: [['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '4']];
        $records = [];
        foreach ($rows as $i => $values) {
            $cells = array_map(fn ($v) => ['value' => $v], array_replace(['A' => 'الهندسة المعلوماتية وتقاناتها',
                'B' => '1', 'C' => 'C1', 'D' => 'Synthetic subject', 'E' => '-', 'F' => null, 'G' => '3'], $values));
            $records[] = ['reference' => ['row' => $i + 2, 'sheet' => SharedExamWorkbookSource::PLAN_SHEET,
                'workbook_sha256' => str_repeat('a', 64)], 'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
        }

        return ['contract' => SharedExamWorkbookSource::CONTRACT, 'authority' => SharedExamWorkbookSource::AUTHORITY,
            'source' => ['sha256' => str_repeat('a', 64), 'marks_sheet' => SharedExamWorkbookSource::MARKS_SHEET,
                'curriculum_sheet' => SharedExamWorkbookSource::PLAN_SHEET],
            'policy' => ['credits' => 'الخطة_الدرسية.G_only_no_mark_credit_fallback'], 'curriculum' => $records];
    }

    public static function state(): array
    {
        return ['courses' => [['course_id' => '413', 'course_code' => 'BR111', 'course_name' => 'برمجة (1) C++',
            'credit_hours' => '3', 'theoretical_hours' => '3', 'practical_hours' => '2', 'description' => null, 'is_active' => '1']],
            'colleges' => [['college_id' => '1', 'college_code' => 'FIE']],
            'departments' => [['department_id' => '1', 'college_id' => '1', 'department_code' => 'SOFTWARE', 'department_name' => 'هندسة البرمجيات']],
            'academic_programs' => [['academic_program_id' => '1', 'department_id' => '1', 'plan_state' => 'legacy']],
            'course_departments' => [['course_id' => '413', 'department_id' => '1']],
            'program_courses' => [['program_course_id' => '1', 'academic_program_id' => '1', 'course_id' => '413',
                'academic_plan_version_id' => null, 'is_active' => '1', 'academic_level_id' => '1', 'recommended_semester_id' => '1']],
            'academic_levels' => [['academic_level_id' => '1', 'level_order' => '1']], 'semesters' => [['semester_id' => '1', 'semester_order' => '1']],
            'academic_requirement_groups' => [], 'program_course_requirement_groups' => []];
    }

    public function test_plan_hours_win_over_mark_hours_without_mutating_inputs_and_survive_persistence(): void
    {
        $source = self::bundle();
        $state = self::state();
        $source['marks'] = [['observed_credit_hours' => '9']];
        $before = CompletionData::hash([$source, $state]);
        $r = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame(0, $r['blocked_rows']);
        $this->assertSame('CORRECT_CREDITS', $r['changes'][0]['action']);
        $this->assertSame('413', $r['changes'][0]['target']['course_id']);
        $this->assertSame(4, $r['changes'][0]['after']['credit_hours']);
        $this->assertSame($before, CompletionData::hash([$source, $state]));
        $persist = fn ($v) => json_decode(CompletionData::json($v), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($r, (new SharedCatalogueProjection)->build($persist($source), $persist($state)));
    }

    public function test_missing_hours_require_consistent_plan_evidence_not_marks_or_database(): void
    {
        $source = self::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => null]]);
        $source['marks'] = [['observed_credit_hours' => '4']];
        $p = new SharedCatalogueProjection;
        $this->assertContains('plan_credit_missing_or_ambiguous', $p->build($source, self::state())['intents'][0]['blockers']);
        $source = self::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => null], ['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '4']]);
        $r = $p->build($source, self::state());
        $this->assertSame(0, $r['blocked_rows']);
        $this->assertCount(1, $r['changes']);
        $this->assertCount(2, $r['changes'][0]['source_references']);
        $this->assertSame(3, $r['intents'][0]['credit_evidence'][0]['row']);
        $source = self::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '4'], ['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '2']]);
        $this->assertSame(2, $p->build($source, self::state())['blocked_rows']);
    }

    public function test_placeholders_never_create_origins_and_missing_codes_need_qualified_corroboration(): void
    {
        $source = self::bundle([['C' => 'CES32X', 'D' => 'مادة اختيارية'], ['C' => 'CES32X', 'D' => 'هندسة مواصلات (2)']]);
        $p = new SharedCatalogueProjection;
        $r = $p->build($source, self::state());
        $this->assertCount(1, $r['choice_positions']);
        $this->assertSame('BLOCKED', $r['intents'][0]['action']);
        $cells = array_map(fn ($v) => ['value' => $v], ['D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => 'CES324', 'H' => 'هندسة مواصلات (2)', 'G' => '8']);
        $source['marks'] = [['reference' => ['sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'row' => 80,
            'workbook_sha256' => str_repeat('a', 64)], 'row_hash' => CompletionData::hash($cells), 'cells' => $cells]];
        $r = $p->build($source, self::state());
        $this->assertSame('CREATE_ORIGIN', $r['intents'][0]['action']);
        $this->assertSame('CES32X', $r['intents'][0]['source_code']);
        $this->assertSame('CES324', $r['intents'][0]['resolved_code']);
        $this->assertSame(3, $r['intents'][0]['credit_hours']);
        $this->assertSame('1', $r['intents'][0]['owner_department_id']);
        $source['marks'][0]['cells']['F']['value'] = 'ALTERED';
        $this->expectException(\InvalidArgumentException::class);
        $p->build($source, self::state());
    }

    public function test_colliding_code_can_only_alias_a_proven_subject_in_its_own_scope(): void
    {
        $state = self::state();
        $state['courses'][] = ['course_id' => '414', 'course_code' => 'OTHER', 'course_name' => 'برمجة (2) C++', 'credit_hours' => '4', 'is_active' => '1'];
        $state['course_departments'][] = ['course_id' => '414', 'department_id' => '1'];
        $source = self::bundle([['C' => 'BR111', 'D' => 'برمجة (2) C++', 'G' => '4']]);
        $r = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame('414', $r['intents'][0]['target']['course_id']);
        $this->assertTrue($r['intents'][0]['source_code_is_alias']);
        $this->assertSame('UNCHANGED', $r['intents'][0]['action']);
        $state['course_departments'][1]['department_id'] = '2';
        $state['departments'][] = ['department_id' => '2', 'college_id' => '2', 'department_code' => 'OTHER', 'department_name' => 'Other'];
        $this->assertSame('BLOCKED', (new SharedCatalogueProjection)->build($source, $state)['intents'][0]['action']);
    }

    public function test_source_rows_cannot_be_duplicated_or_changed(): void
    {
        $source = self::bundle();
        $source['curriculum'][] = $source['curriculum'][0];
        $this->expectException(\InvalidArgumentException::class);
        (new SharedCatalogueProjection)->build($source, self::state());
    }

    public function test_language_and_course_number_are_part_of_subject_identity(): void
    {
        $state = self::state();
        $state['courses'][] = ['course_id' => '414', 'course_code' => 'BR121', 'course_name' => 'برمجة (2) C++', 'credit_hours' => '4', 'is_active' => '1'];
        $state['course_departments'][] = ['course_id' => '414', 'department_id' => '1'];
        $source = self::bundle([['C' => 'NEW', 'D' => 'برمجة (1) C', 'G' => '4'], ['C' => 'NEW2', 'D' => 'برمجة (3) C++', 'G' => '4']]);
        $r = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame(['CREATE_ORIGIN', 'CREATE_ORIGIN'], array_column($r['intents'], 'action'));
        $this->assertSame([[], []], array_column($r['intents'], 'candidates'));
    }

    public function test_approved_transportation_origin_preserves_colliding_geophysical_course_and_rejects_new_target_collision(): void
    {
        $source = self::bundle();
        $source['source']['sha256'] = '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b';
        $source['curriculum'] = [SharedExamIdentityDecisionsTest::transportation()];
        $state = self::state();
        $state['colleges'][0]['college_code'] = 'FBER';
        $state['courses'][] = ['course_id' => '878', 'course_code' => 'CES324', 'course_name' => 'تطبيقات العناصر المحددة في الهندسة الجيوفيزيائية',
            'credit_hours' => '3', 'is_active' => '1'];
        $state['course_departments'][] = ['course_id' => '878', 'department_id' => '1'];
        $before = CompletionData::hash($state);
        $r = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame(0, $r['blocked_rows']);
        $this->assertSame('CREATE_ORIGIN', $r['changes'][0]['action']);
        $this->assertSame('CE-TR324-LEGACY', $r['changes'][0]['resolved_code']);
        $this->assertSame('CES32X', $r['changes'][0]['source_code']);
        $this->assertSame($before, CompletionData::hash($state));
        $state['courses'][] = ['course_id' => '999', 'course_code' => 'CE-TR324-LEGACY', 'course_name' => 'Different subject', 'credit_hours' => '3', 'is_active' => '1'];
        $state['course_departments'][] = ['course_id' => '999', 'department_id' => '1'];
        $this->assertSame(1, (new SharedCatalogueProjection)->build($source, $state)['blocked_rows']);
    }
}
