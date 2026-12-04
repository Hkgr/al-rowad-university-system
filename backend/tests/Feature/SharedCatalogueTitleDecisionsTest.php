<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedCatalogueProjection;
use App\Services\TranscriptReplacement\SharedCatalogueService;
use App\Services\TranscriptReplacement\SharedCatalogueTitleDecisions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SharedCatalogueFixture;
use Tests\Support\SharedCatalogueTitleFixture as Fixture;
use Tests\TestCase;

final class SharedCatalogueTitleDecisionsTest extends TestCase
{
    public function test_exact_approved_titles_preserve_source_facts_hours_ids_and_already_correct_names(): void
    {
        $source = Fixture::source();
        $state = Fixture::state();
        $before = CompletionData::hash([$source, $state]);
        $result = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame(0, $result['blocked_rows']);
        $this->assertSame(SharedCatalogueTitleDecisions::PROFILE, $result['title_decisions_profile']);
        $this->assertCount(3, $result['title_decisions']);
        $this->assertCount(1, $result['changes']);
        $this->assertSame('864', $result['changes'][0]['target']['course_id']);
        $this->assertSame('منشآت بيتون مسلح (1)', $result['changes'][0]['after']['course_name']);
        $this->assertSame('منشأ تبيتون مسلح (1)', $result['changes'][0]['source_name']);
        foreach (array_slice($result['intents'], 1) as $i) {
            $this->assertSame(3, $i['after']['credit_hours']);
            $this->assertSame('2', $i['after']['theoretical_hours']);
            $this->assertSame('2', $i['after']['practical_hours']);
            $this->assertSame($i['target']['course_id'], $i['after']['course_id']);
            if ($i['source_code'] !== 'CE314') {
                $this->assertSame('UNCHANGED', $i['action']);
            }
        }
        $this->assertSame($before, CompletionData::hash([$source, $state]));
        $persist = fn ($v) => json_decode(CompletionData::json($v), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($result, (new SharedCatalogueProjection)->build($persist($source), $persist($state)));
    }

    public function test_known_source_spelling_variants_are_corrected_but_unexpected_target_changes_stay_blocked(): void
    {
        $source = Fixture::source();
        $state = Fixture::state();
        $p = new SharedCatalogueProjection;
        foreach (array_slice($source['curriculum'], 1) as $index => $row) {
            $state['courses'][$index + 1]['course_name'] = $row['cells']['D']['value'];
        }
        $r = $p->build($source, $state);
        $this->assertSame(0, $r['blocked_rows']);
        $this->assertCount(3, $r['changes']);
        $this->assertSame(['منشآت بيتون مسلح (1)', 'هندسة الأساسات (1)', 'هندسة الأساسات (2)'], array_column(array_column($r['changes'], 'after'), 'course_name'));
        foreach (['course_id' => '999', 'credit_hours' => '4', 'is_active' => '0', 'course_name' => 'Unexpected subject (1)'] as $key => $value) {
            $changed = $state;
            $changed['courses'][1][$key] = $value;
            if ($key === 'course_id') {
                $changed['course_departments'][1]['course_id'] = '999';
                $changed['program_courses'][1]['course_id'] = '999';
            }
            $this->assertSame('BLOCKED', $p->build($source, $changed)['intents'][1]['action']);
        }
    }

    public function test_changed_source_missing_origin_and_other_source_references_cannot_borrow_the_approval(): void
    {
        $source = Fixture::source();
        $row = $source['curriculum'][1];
        $titles = new SharedCatalogueTitleDecisions;
        $other = $row;
        $other['reference']['row'] = 140;
        $this->assertNull($titles->forRow($other));
        $other = $row;
        $other['reference']['workbook_sha256'] = str_repeat('b', 64);
        $this->assertNull($titles->forRow($other));
        $row['cells']['G']['value'] = '4';
        $row['row_hash'] = CompletionData::hash($row['cells']);
        $this->assertSame(['approved_title_source_changed'], $titles->forRow($row)['blockers']);
        $state = Fixture::state();
        $state['courses'] = array_values(array_filter($state['courses'], fn ($c) => $c['course_id'] !== '864'));
        $state['course_departments'] = array_values(array_filter($state['course_departments'], fn ($c) => $c['course_id'] !== '864'));
        $state['program_courses'] = array_values(array_filter($state['program_courses'], fn ($c) => $c['course_id'] !== '864'));
        $r = (new SharedCatalogueProjection)->build($source, $state);
        $this->assertSame('BLOCKED', $r['intents'][1]['action']);
        $this->assertContains('approved_title_target_missing_or_ambiguous', $r['intents'][1]['blockers']);
    }

    public function test_apply_audits_the_correct_title_and_does_not_write_the_two_no_ops_or_academic_history(): void
    {
        SharedCatalogueFixture::initialize();
        Fixture::seed();
        $source = Fixture::source();
        $actor = User::find(1);
        $s = app(SharedCatalogueService::class);
        $review = $s->preview($actor, $source);
        $id = (string) Str::uuid();
        $this->assertSame([], $review['blockers']);
        $result = $s->apply($actor, $source, $review, CompletionData::hash($review), $review['expected_revision'], $id);
        $this->assertCount(1, $result['changes']);
        $this->assertCount(3, $result['approved_title_decisions']);
        $this->assertSame(SharedCatalogueTitleDecisions::PROFILE, $result['changes'][0]['approved_title_decision']['profile']);
        $this->assertSame('منشأت بيتون مسلح (1)', $result['changes'][0]['before']['course_name']);
        $this->assertSame('منشآت بيتون مسلح (1)', $result['changes'][0]['after']['course_name']);
        $this->assertSame('هندسة الأساسات (1)', DB::table('courses')->where('course_id', 872)->value('course_name'));
        $this->assertSame('هندسة الأساسات (2)', DB::table('courses')->where('course_id', 875)->value('course_name'));
        $this->assertSame('73.00', DB::table('student_course_results')->value('final_mark'));
        $this->assertSame('0.00', DB::table('student_grade_components')->value('mark'));
        $count = DB::table('user_activity_logs')->count();
        $this->assertSame($result, $s->apply($actor, $source, $review, CompletionData::hash($review), $review['expected_revision'], $id));
        $this->assertSame($count, DB::table('user_activity_logs')->count());
        $this->assertSame('VERIFIED', $s->verify($actor, $id)['status']);
        $after = $s->preview($actor, $source);
        $this->assertSame([], $after['proposal']['changes']);
        $noOp = $s->apply($actor, $source, $after, CompletionData::hash($after), $after['expected_revision'], (string) Str::uuid());
        $this->assertFalse($noOp['changed']);
        $this->assertSame($after['expected_revision'], $noOp['revision_after']);
    }
}
