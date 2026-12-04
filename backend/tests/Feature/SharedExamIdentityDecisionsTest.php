<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamIdentityDecisions;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use Tests\TestCase;

final class SharedExamIdentityDecisionsTest extends TestCase
{
    private function source(): array
    {
        $marks = [];
        foreach (['مخبر برمجة 1' => [3511, 3540, 9111, 9132, 10773, 13487], 'مختبر برمجة (2)' => [1145, 2195, 2664, 6246, 9113, 9624, 10797]] as $name => $rows) {
            foreach ($rows as $row) {
                $cells = array_map(fn ($v) => ['value' => $v], ['D' => 'الهندسة المعلوماتية وتقاناتها', 'F' => null,
                    'H' => $name, 'I' => 'SYNTHETIC', 'R' => (string) ($row % 100)]);
                $marks[] = ['reference' => ['row' => $row, 'sheet' => SharedExamWorkbookSource::MARKS_SHEET,
                    'workbook_sha256' => '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b'],
                    'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
            }
        }

        return ['source' => ['sha256' => '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b'], 'marks' => $marks];
    }

    private function state(): array
    {
        $s = SharedCatalogueProjectionTest::state();
        $s['courses'][0]['credit_hours'] = '4';
        $s['courses'][] = array_replace($s['courses'][0], ['course_id' => '414', 'course_code' => 'BR121', 'course_name' => 'برمجة (2) C++']);
        $s['course_departments'][] = ['course_id' => '414', 'department_id' => '1'];

        return $s;
    }

    public static function transportation(): array
    {
        $cells = array_map(fn ($v) => ['value' => $v], ['A' => 'هندسة البناء وإعادة الإعمار', 'B' => '6',
            'C' => 'CES32X', 'D' => 'هندسة مواصلات(2)', 'G' => '3']);

        return ['reference' => ['row' => 150, 'sheet' => SharedExamWorkbookSource::PLAN_SHEET,
            'workbook_sha256' => '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b'],
            'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
    }

    public function test_historical_transportation_decision_is_bound_to_the_exact_plan_subject_not_global_ces324(): void
    {
        $r = self::transportation();
        $service = new SharedExamIdentityDecisions;
        $decision = $service->forCurriculum($r);
        $this->assertSame([], $decision['blockers']);
        $this->assertSame('CE-TR324-LEGACY', $decision['target_code']);
        $this->assertTrue($decision['preserve_existing_ces324']);
        $this->assertSame(3, $decision['credit_hours']);
        $changed = $r;
        $changed['cells']['G']['value'] = '4';
        $changed['row_hash'] = CompletionData::hash($changed['cells']);
        $this->assertSame(['approved_transportation_source_changed'], $service->forCurriculum($changed)['blockers']);
        $r['reference']['row'] = 151;
        $this->assertNull($service->forCurriculum($r));
    }

    public function test_all_thirteen_observations_reuse_two_origins_without_summing_or_rewriting_marks(): void
    {
        $source = $this->source();
        $state = $this->state();
        $before = CompletionData::hash([$source, $state]);
        $r = (new SharedExamIdentityDecisions)->review($source, $state);
        $this->assertSame([], $r['blockers']);
        $this->assertCount(13, $r['decisions']);
        $this->assertSame([413 => 6, 414 => 7], array_count_values(array_column($r['decisions'], 'target_course_id')));
        $this->assertSame(['REUSE_ORIGIN'], array_values(array_unique(array_column($r['decisions'], 'action'))));
        $this->assertSame($before, CompletionData::hash([$source, $state]));
        $persist = json_decode(CompletionData::json($source), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($r, (new SharedExamIdentityDecisions)->review($persist, $state));
    }

    public function test_decision_is_not_a_global_alias_and_changed_sources_or_targets_stay_blocked(): void
    {
        $source = $this->source();
        $state = $this->state();
        $service = new SharedExamIdentityDecisions;
        $source['marks'][0]['reference']['row'] = 1;
        $r = $service->review($source, $state);
        $this->assertCount(12, $r['decisions']);
        $this->assertContains('approved_lab_reference_missing_or_duplicated', $r['blockers']);
        $source = $this->source();
        $source['marks'][0]['cells']['F']['value'] = 'UNAPPROVED';
        $source['marks'][0]['row_hash'] = CompletionData::hash($source['marks'][0]['cells']);
        $this->assertSame('BLOCKED', $service->review($source, $state)['decisions'][0]['action']);
        foreach (['credit_hours' => '3', 'is_active' => '0', 'course_name' => 'Different subject', 'course_id' => '999'] as $key => $value) {
            $changed = $state;
            $changed['courses'][0][$key] = $value;
            $this->assertContains('approved_programming_target_changed:BR111', $service->review($this->source(), $changed)['blockers']);
        }
        $state['course_departments'] = [];
        $this->assertContains('approved_programming_target_changed:BR121', $service->review($this->source(), $state)['blockers']);
    }
}
