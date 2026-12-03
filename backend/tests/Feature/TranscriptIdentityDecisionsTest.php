<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\TranscriptIdentityDecisions;
use Tests\TestCase;

final class TranscriptIdentityDecisionsTest extends TestCase
{
    private const WORKBOOK = '8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10';

    private function source(int $row): array
    {
        $values = $row === 30
            ? ['A' => 'RU-FIE', 'B' => ' هندسة الحواسيب والذكاء الصنعي', 'C' => '4', 'D' => 'FIE221',
                'E' => 'معادلات تفاضلية ', 'F' => '3', 'G' => '-']
            : ['A' => 'RU-FIE', 'B' => 'هندسة البرمجيات', 'C' => '4', 'D' => 'FIE221',
                'E' => 'تحليل رياضي (4)', 'F' => '3', 'G' => 'FIE211'];
        $cells = array_map(fn ($value) => ['value' => $value], $values);

        return ['reference' => ['row' => $row, 'sheet' => 'DBMater', 'workbook_sha256' => self::WORKBOOK],
            'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
    }

    public function test_same_source_code_has_two_approved_subjects_with_original_evidence_unchanged(): void
    {
        $source = ['source' => ['sha256' => self::WORKBOOK], 'curriculum' => [$this->source(30), $this->source(85)]];
        $before = CompletionData::hash($source);
        $r = (new TranscriptIdentityDecisions)->review($source);
        $this->assertSame([], $r['blockers']);
        $this->assertSame(['ceai_differential_equations', 'software_mathematical_analysis_4'],
            array_column($r['decisions'], 'subject_identity'));
        $this->assertSame(['FIE221', 'FIE221'], array_column($r['decisions'], 'source_code'));
        $this->assertSame(['CEAI-DE221', 'FIE221'], array_column($r['decisions'], 'target_code'));
        foreach ($r['decisions'] as $decision) {
            $this->assertSame([], $decision['blockers']);
            $this->assertNull($decision['target_course_id']);
            $this->assertFalse($decision['target_identity_verified']);
        }
        $this->assertSame($before, CompletionData::hash($source));
        $persisted = json_decode(CompletionData::json($source), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($r, (new TranscriptIdentityDecisions)->review($persisted));
    }

    public function test_changed_values_cannot_reuse_a_hash_or_an_approved_reference(): void
    {
        $rules = new TranscriptIdentityDecisions;
        foreach (['B', 'D', 'E', 'F', 'G'] as $column) {
            $changed = $this->source(30);
            $changed['cells'][$column]['value'] = 'changed';
            $this->assertSame(['approved_curriculum_source_changed'], $rules->forCurriculum($changed)['blockers']);
            $changed['row_hash'] = CompletionData::hash($changed['cells']);
            $this->assertSame(['approved_curriculum_source_changed'], $rules->forCurriculum($changed)['blockers']);
            $this->assertNull($rules->forCurriculum($changed)['subject_identity']);
        }
    }

    public function test_decision_is_not_a_global_fie221_substitution_or_an_inference_about_grade_rows(): void
    {
        $rules = new TranscriptIdentityDecisions;
        foreach (['workbook_sha256' => str_repeat('a', 64), 'row' => 31, 'sheet' => 'OutcomeofMater'] as $key => $value) {
            $other = $this->source(30);
            $other['reference'][$key] = $value;
            $this->assertNull($rules->forCurriculum($other));
        }
        $source = ['source' => ['sha256' => self::WORKBOOK], 'curriculum' => [$this->source(30)]];
        $this->assertSame(['approved_curriculum_reference_missing_or_duplicated'], $rules->review($source)['blockers']);
        $source['curriculum'][] = $this->source(30);
        $this->assertSame(['approved_curriculum_reference_missing_or_duplicated'], $rules->review($source)['blockers']);
    }

    private function catalogue(): array
    {
        return ['academic_programs' => [
            ['academic_program_id' => '7', 'program_code' => 'RU-FIE-CEAI', 'department_id' => '5', 'is_active' => '1',
                'plan_state' => 'legacy', 'default_academic_plan_version_id' => null],
            ['academic_program_id' => '8', 'program_code' => 'RU2-FIE-BR', 'department_id' => '6', 'is_active' => '1',
                'plan_state' => 'ready', 'default_academic_plan_version_id' => '3'],
        ], 'departments' => [['department_id' => '5', 'college_id' => '2'], ['department_id' => '6', 'college_id' => '2']],
            'colleges' => [['college_id' => '2', 'college_code' => 'FIE']],
            'courses' => [['course_id' => '31', 'course_code' => 'FIE221', 'course_name' => 'تحليل رياضي (4)', 'credit_hours' => '3', 'is_active' => '1']],
            'academic_plan_versions' => [['academic_plan_version_id' => '3', 'academic_program_id' => '8', 'status' => 'approved', 'fixed_at' => '2026-01-01']],
            'program_courses' => [['program_course_id' => '4', 'academic_program_id' => '8', 'course_id' => '31', 'is_active' => '1', 'academic_plan_version_id' => '3']]];
    }

    public function test_approved_new_origin_is_distinct_and_existing_analysis_origin_is_preserved_in_projection(): void
    {
        $rules = new TranscriptIdentityDecisions;
        $bundle = ['source' => ['sha256' => self::WORKBOOK], 'curriculum' => [$this->source(30), $this->source(85)]];
        $catalogue = $this->catalogue();
        $before = CompletionData::hash($catalogue);
        $r = $rules->review($bundle, $catalogue);
        $this->assertSame('NEW_ORIGIN_REQUIRED', $r['decisions'][0]['target_projection']['action']);
        $this->assertSame('CEAI-DE221', $r['decisions'][0]['target_projection']['target_code']);
        $this->assertSame('-', $r['decisions'][0]['target_projection']['prerequisites']);
        $this->assertNull($r['decisions'][0]['target_projection']['contact_hours']);
        $this->assertSame('MATCHES_REVIEWED_PROJECTION', $r['decisions'][1]['target_projection']['action']);
        $this->assertSame('31', $r['decisions'][1]['target_projection']['target_course_id']);
        $this->assertSame('FIE211', $r['decisions'][1]['source_prerequisite_text']);
        $this->assertSame($before, CompletionData::hash($catalogue));
    }

    public function test_collisions_credit_changes_and_wrong_or_historical_contexts_stay_blocked(): void
    {
        $rules = new TranscriptIdentityDecisions;
        $bundle = ['source' => ['sha256' => self::WORKBOOK], 'curriculum' => [$this->source(30), $this->source(85)]];
        $catalogue = $this->catalogue();
        $catalogue['courses'][] = ['course_id' => '32', 'course_code' => 'CEAI-DE221', 'course_name' => 'Different subject', 'credit_hours' => '3', 'is_active' => '1'];
        $this->assertSame(['approved_target_code_collision_or_identity_changed'], $rules->review($bundle, $catalogue)['decisions'][0]['target_projection']['blockers']);
        $catalogue = $this->catalogue();
        $catalogue['courses'][0]['credit_hours'] = '4';
        $this->assertSame(['approved_target_code_collision_or_identity_changed'], $rules->review($bundle, $catalogue)['decisions'][1]['target_projection']['blockers']);
        $catalogue = $this->catalogue();
        $catalogue['program_courses'][0]['academic_plan_version_id'] = '2';
        $this->assertSame(['approved_target_current_membership_missing_or_ambiguous'], $rules->review($bundle, $catalogue)['decisions'][1]['target_projection']['blockers']);
        $catalogue = $this->catalogue();
        $catalogue['academic_plan_versions'][0]['academic_program_id'] = '7';
        $this->assertSame(['approved_target_plan_context_missing'], $rules->review($bundle, $catalogue)['decisions'][1]['target_projection']['blockers']);
        $catalogue = $this->catalogue();
        $catalogue['colleges'][0]['college_code'] = 'OTHER';
        $this->assertSame(['approved_target_program_context_changed'], $rules->review($bundle, $catalogue)['decisions'][1]['target_projection']['blockers']);
    }
}
