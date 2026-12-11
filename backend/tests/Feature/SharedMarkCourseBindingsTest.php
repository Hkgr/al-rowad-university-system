<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkCourseBindings;
use App\Services\TranscriptReplacement\SharedMarkProjection;
use Tests\TestCase;

final class SharedMarkCourseBindingsTest extends TestCase
{
    private function fixture(): array
    {
        [$source, $state, $decisions] = SharedMarkAuthorityTest::fixture([['F' => 'OLD-ALIAS']]);
        $decisions['contract'] = SharedMarkAuthorityCompiler::BINDING_DECISIONS;
        $decisions['source_holds'] = [];
        $decisions['course_bindings'] = [2 => ['action' => 'REUSE_ORIGIN', 'source_reference' => $source['marks'][0]['reference'],
            'source_row_hash' => $source['marks'][0]['row_hash'], 'student_id' => 1, 'academic_program_id' => 1,
            'program_context' => ['academic_program_id' => 1, 'department_id' => 1, 'college_id' => 1],
            'target' => SharedMarkAuthority::course($state['courses'][0]), 'target_contexts' => SharedMarkCourseBindings::contexts($state, 413)]];

        return [$source, $state, $decisions];
    }

    private function compile(array $source, array $state, array $decisions): array
    {
        return app(SharedMarkAuthorityCompiler::class)->compile($source, $state, $decisions, str_repeat('b', 64));
    }

    public function test_explicit_alias_is_read_only_survives_real_persistence_and_rechecks_every_reference(): void
    {
        [$source, $state, $d] = $this->fixture();
        $before = CompletionData::hash([$source, $state, $d]);
        $a = $this->compile($source, $state, $d);
        $r = app(SharedMarkProjection::class)->build($source, $state, $a);
        $this->assertSame(413, $r['intents'][0]['target']['course_id']);
        $this->assertSame([], $r['intents'][0]['blockers']);
        $this->assertSame($before, CompletionData::hash([$source, $state, $d]));
        $path = sys_get_temp_dir().'/shared-bindings-'.bin2hex(random_bytes(6)).'.json';
        try {
            CompletionFiles::write($path, $a);
            $persisted = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($r, app(SharedMarkProjection::class)->build($source, $state, $persisted));
            $state['course_departments'] = [];
            $this->assertContains('approved_course_binding_target_context_changed', app(SharedMarkProjection::class)->build($source, $state, $persisted)['intents'][0]['blockers']);
        } finally {
            @unlink($path);
        }
    }

    public function test_additional_contexts_are_allowed_but_changed_program_and_origin_are_not(): void
    {
        [$s, $state, $d] = $this->fixture();
        $a = $this->compile($s, $state, $d);
        $state['departments'][] = ['department_id' => '2', 'college_id' => '1', 'department_code' => 'SECOND', 'department_name' => 'Synthetic second'];
        $state['course_departments'][] = ['course_id' => '413', 'department_id' => '2'];
        $this->assertSame([], app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
        $state['courses'][0]['credit_hours'] = '4';
        $this->assertContains('approved_course_binding_target_changed', app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
        $state['courses'][0]['credit_hours'] = '3';
        $state['colleges'][] = ['college_id' => '2', 'college_code' => 'OTHER'];
        $state['departments'][0]['college_id'] = '2';
        $this->assertContains('approved_course_binding_student_or_program_changed', app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
    }

    public function test_pending_origin_cannot_be_created_or_reused_by_compilation_or_a_later_code_collision(): void
    {
        [$s, $state, $d] = $this->fixture();
        $d['course_bindings'][2]['action'] = 'PENDING_ORIGIN';
        $d['course_bindings'][2]['target'] = ['course_code' => 'PENDING-NEW', 'course_name' => $state['courses'][0]['course_name'], 'credit_hours' => 3];
        unset($d['course_bindings'][2]['target_contexts']);
        $a = $this->compile($s, $state, $d);
        $this->assertArrayNotHasKey('course', $a['rows'][2]);
        $this->assertContains('approved_course_binding_origin_not_created', app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
        $state['courses'][] = ['course_id' => '900', 'course_code' => 'PENDING-NEW', 'course_name' => $state['courses'][0]['course_name'], 'credit_hours' => '3', 'is_active' => '1'];
        $this->assertContains('approved_course_binding_origin_requires_fresh_identity_review', app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
    }

    public function test_explicit_hold_keeps_proposal_blocked_without_changing_source_or_result(): void
    {
        [$s, $state, $d] = $this->fixture();
        $d['course_bindings'] = [];
        $d['source_holds'][2] = ['source_row_hash' => $s['marks'][0]['row_hash'], 'reason' => 'Explicit synthetic review hold'];
        $r = app(SharedMarkProjection::class)->build($s, $state, $this->compile($s, $state, $d));
        $this->assertSame('HELD', $r['intents'][0]['selection']);
        $this->assertContains('explicit_approved_source_hold', $r['intents'][0]['blockers']);
        $this->assertSame(7500, $r['intents'][0]['total_cents']);
    }

    public function test_existing_v1_contract_does_not_silently_interpret_new_decisions(): void
    {
        [$s, $state, $d] = $this->fixture();
        $d['contract'] = SharedMarkAuthorityCompiler::DECISIONS;
        $this->expectException(\InvalidArgumentException::class);
        $this->compile($s, $state, $d);
    }

    public function test_v2_authority_cannot_be_downgraded_to_silently_skip_new_validation(): void
    {
        [$s, $state, $d] = $this->fixture();
        $a = $this->compile($s, $state, $d);
        $this->assertSame(SharedMarkAuthority::BINDING_CONTRACT, $a['contract']);
        $a['contract'] = SharedMarkAuthority::CONTRACT;
        $this->expectException(\InvalidArgumentException::class);
        app(SharedMarkProjection::class)->build($s, $state, $a);
    }

    public function test_corrupt_source_reference_or_compiled_target_is_rejected(): void
    {
        [$s, $state, $d] = $this->fixture();
        $a = $this->compile($s, $state, $d);
        $a['rows'][2]['course']['credit_hours'] = 7;
        $this->expectException(\InvalidArgumentException::class);
        app(SharedMarkProjection::class)->build($s, $state, $a);
    }

    public function test_a_binding_cannot_rename_a_different_subject_or_select_a_changed_source_row(): void
    {
        [$s, $state, $d] = $this->fixture();
        $d['course_bindings'][2]['target']['course_name'] = 'Another subject';
        $this->expectException(\InvalidArgumentException::class);
        $this->compile($s, $state, $d);
    }

    public function test_changed_source_row_reference_is_not_a_global_alias(): void
    {
        [$s, $state, $d] = $this->fixture();
        $d['course_bindings'][2]['source_reference']['row'] = 3;
        $this->expectException(\InvalidArgumentException::class);
        $this->compile($s, $state, $d);
    }

    public function test_a_changed_requirement_reference_remains_a_blocker_after_persistence(): void
    {
        [$s, $state, $d] = $this->fixture();
        $state['academic_requirement_groups'] = [['requirement_group_id' => '1', 'academic_program_id' => '1', 'requirement_scope' => 'university', 'requirement_type' => 'mandatory']];
        $state['program_course_requirement_groups'] = [['program_course_id' => '1', 'requirement_group_id' => '1']];
        $d['course_bindings'][2]['target_contexts'] = SharedMarkCourseBindings::contexts($state, 413);
        $a = $this->compile($s, $state, $d);
        $state['program_course_requirement_groups'] = [];
        $this->assertContains('approved_course_binding_target_context_changed', app(SharedMarkProjection::class)->build($s, $state, $a)['intents'][0]['blockers']);
    }

    public function test_research_and_university_life_retain_distinct_identities_despite_source_code_collision(): void
    {
        [$s, $state, $d] = SharedMarkAuthorityTest::fixture([
            ['F' => 'RUS211', 'H' => 'أصول البحث العلمي'], ['F' => 'RUS111', 'H' => 'مدخل إلى الحياة الجامعية'],
        ]);
        $d['contract'] = SharedMarkAuthorityCompiler::BINDING_DECISIONS;
        $d['source_holds'] = [];
        foreach ([411 => ['RUS221', 'أصول البحث العلمي'], 409 => ['RUS211', 'مدخل إلى الحياة الجامعية']] as $id => [$code, $name]) {
            $course = ['course_id' => (string) $id, 'course_code' => $code, 'course_name' => $name, 'credit_hours' => '2', 'is_active' => '1'];
            $state['courses'][] = $course;
            $state['course_departments'][] = ['course_id' => (string) $id, 'department_id' => '1'];
            $index = $id === 411 ? 0 : 1;
            $row = $s['marks'][$index];
            $d['course_bindings'][$row['reference']['row']] = ['action' => 'REUSE_ORIGIN', 'source_reference' => $row['reference'],
                'source_row_hash' => $row['row_hash'], 'student_id' => 1, 'academic_program_id' => 1,
                'program_context' => ['academic_program_id' => 1, 'department_id' => 1, 'college_id' => 1],
                'target' => SharedMarkAuthority::course($course), 'target_contexts' => SharedMarkCourseBindings::contexts($state, $id)];
        }
        $before = CompletionData::hash([$s, $state]);
        $r = app(SharedMarkProjection::class)->build($s, $state, $this->compile($s, $state, $d));
        $this->assertSame([411, 409], array_column(array_column($r['intents'], 'target'), 'course_id'));
        $this->assertSame(['RUS211', 'RUS111'], array_column($r['intents'], 'source_code'));
        $this->assertSame($before, CompletionData::hash([$s, $state]));
    }
}
