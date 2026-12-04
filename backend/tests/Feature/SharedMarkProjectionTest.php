<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkProjection;
use Tests\TestCase;

final class SharedMarkProjectionTest extends TestCase
{
    private function source(array $rows = []): array
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
        $source['marks'] = [];
        $source['held_marks'] = [];
        foreach ($rows ?: [[]] as $i => $replace) {
            $cells = array_map(fn ($v) => ['value' => $v], array_replace([
                'B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها', 'E' => '3', 'F' => 'BR111',
                'G' => '9', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '40',
                'M' => '45', 'N' => null, 'O' => null, 'P' => null, 'Q' => '45', 'R' => '75', 'S' => 'ناجح',
            ], $replace));
            if (! array_key_exists('L', $replace)) {
                $cells['L']['value'] = $cells['Q']['value'];
            }
            if (! array_key_exists('M', $replace)) {
                $cells['M']['value'] = null;
            }
            $source['marks'][] = ['reference' => ['sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'row' => $i + 2, 'workbook_sha256' => str_repeat('a', 64)],
                'row_hash' => CompletionData::hash($cells), 'cells' => $cells, 'student_number' => $cells['I']['value'], 'course_code' => $cells['F']['value'],
                'year' => '2025-2026', 'actual_semester' => 1, 'study_period' => ['ordinal_term' => 3, 'study_year' => 2, 'semester_in_study_year' => 1],
                'coursework' => $cells['K']['value'], 'selected_examination_cache' => $cells['Q']['value'], 'total' => $cells['R']['value'], 'display_outcome' => $cells['S']['value'],
                'examinations' => ['regular' => $cells['L']['value'], 'supplementary_1' => $cells['M']['value'], 'supplementary_2' => null, 'supplementary_3' => null, 'supplementary_4' => null]];
        }

        return $source;
    }

    private function state(): array
    {
        return SharedCatalogueProjectionTest::state() + ['students' => [['student_id' => '1', 'student_number' => 'SYNTHETIC', 'academic_program_id' => '1']],
            'academic_years' => [['academic_year_id' => '1', 'year_name' => '2025-2026'], ['academic_year_id' => '2', 'year_name' => '2024-2025']],
            'course_offerings' => [], 'student_course_registrations' => [], 'registration_statuses' => [['registration_status_id' => '4', 'status_code' => 'completed']]];
    }

    public function test_all_years_and_ordinal_are_preserved_credits_come_only_from_plan_and_no_components_are_invented(): void
    {
        $source = $this->source();
        $state = $this->state();
        $before = CompletionData::hash([$source, $state]);
        $r = app(SharedMarkProjection::class)->build($source, $state);
        $i = $r['intents'][0];
        $this->assertSame([], $i['blockers']);
        $this->assertSame(3, $i['target']['credit_hours']);
        $this->assertSame(1, $i['context']['academic_year_id']);
        $this->assertSame(1, $i['context']['semester_id']);
        $this->assertSame(2, $i['study_period']['study_year']);
        $this->assertSame(1, $r['counts']['new_historical_registrations_selected']);
        $this->assertFalse($r['writer_implemented']);
        $this->assertFalse($r['official_publication']);
        $this->assertSame($before, CompletionData::hash([$source, $state]));
        $persist = fn ($v) => json_decode(CompletionData::json($v), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($r, app(SharedMarkProjection::class)->build($persist($source), $persist($state)));
    }

    public function test_highest_whole_row_does_not_mix_components_or_remove_a_different_year(): void
    {
        $source = $this->source([['K' => '35', 'Q' => '25', 'R' => '60'], ['K' => '25', 'Q' => '50', 'R' => '75'], ['R' => '65']]);
        $source['marks'][2]['year'] = '2024-2025';
        $r = app(SharedMarkProjection::class)->build($source, $this->state());
        $this->assertSame(2, $r['counts']['selected_contexts']);
        $this->assertSame('RETAINED_SOURCE_OBSERVATION', $r['intents'][0]['selection']);
        $this->assertSame('SELECTED_WHOLE_SOURCE_ROW', $r['intents'][1]['selection']);
        $this->assertSame(2500, $r['intents'][1]['coursework_cents']);
        $this->assertSame(5000, $r['intents'][1]['examination_cents']);
        $this->assertSame(2, $r['intents'][2]['context']['academic_year_id']);
        $this->assertCount(3, $r['intents']);
    }

    public function test_zero_unknown_symbol_and_absence_remain_different_and_ties_with_different_values_are_held(): void
    {
        $source = $this->source([['K' => '0', 'R' => '0', 'Q' => '0', 'S' => 'راسب'], ['K' => '\\', 'R' => '\\'], ['K' => '-', 'R' => 'غير متقدم ', 'S' => 'غير متقدم']]);
        $r = app(SharedMarkProjection::class)->build($source, $this->state());
        $this->assertSame(0, $r['intents'][0]['coursework_cents']);
        $this->assertNull($r['intents'][1]['coursework_cents']);
        $this->assertNull($r['intents'][1]['total_cents']);
        $this->assertContains('explicit_absence_not_an_observed_zero', $r['intents'][2]['blockers']);
        $source = $this->source([['K' => '30', 'Q' => '45', 'R' => '75'], ['K' => '25', 'Q' => '50', 'R' => '75']]);
        $r = app(SharedMarkProjection::class)->build($source, $this->state());
        $this->assertSame(0, $r['counts']['selected_contexts']);
        $this->assertSame(2, $r['blocker_counts']['equal_highest_source_rows_disagree']);
    }

    public function test_exact_registration_is_reused_and_ambiguous_or_withdrawn_attempts_are_held(): void
    {
        $state = $this->state();
        $state['course_offerings'] = [['course_offering_id' => '7', 'course_id' => '413', 'academic_year_id' => '1', 'semester_id' => '1']];
        $state['student_course_registrations'] = [['student_course_registration_id' => '8', 'student_id' => '1', 'course_offering_id' => '7', 'registration_status_id' => '4']];
        $s = app(SharedMarkProjection::class);
        $r = $s->build($this->source(), $state);
        $this->assertSame(8, $r['intents'][0]['context']['registration_id']);
        $this->assertSame(0, $r['counts']['new_historical_registrations_selected']);
        $state['registration_statuses'][0]['status_code'] = 'withdrawn';
        $this->assertContains('existing_registration_status_protected', $s->build($this->source(), $state)['intents'][0]['blockers']);
        $state['student_course_registrations'][] = array_replace($state['student_course_registrations'][0], ['student_course_registration_id' => '9']);
        $this->assertContains('existing_registration_ambiguous', $s->build($this->source(), $state)['intents'][0]['blockers']);
    }

    public function test_unresolved_student_program_course_and_year_do_not_create_context_or_guess_a_transfer(): void
    {
        $source = $this->source([['D' => 'الحقوق', 'F' => 'NOT_A_COURSE']]);
        $source['marks'][0]['year'] = null;
        $state = $this->state();
        $r = app(SharedMarkProjection::class)->build($source, $state);
        $this->assertContains('source_and_student_program_context_unproven', $r['intents'][0]['blockers']);
        $this->assertContains('qualified_plan_course_not_resolved', $r['intents'][0]['blockers']);
        $this->assertContains('calendar_year_missing_or_ambiguous', $r['intents'][0]['blockers']);
        $this->assertNull($r['intents'][0]['context']);
        $this->assertSame(0, $r['counts']['selected_contexts']);
    }

    public function test_source_rows_cannot_be_duplicated_or_changed_without_detection(): void
    {
        $source = $this->source();
        $source['marks'][0]['cells']['R']['value'] = '100';
        $this->expectException(\InvalidArgumentException::class);
        app(SharedMarkProjection::class)->build($source, $this->state());
    }

    public function test_cached_zero_without_a_numeric_sitting_stays_missing_while_an_observed_zero_stays_zero(): void
    {
        $missing = $this->source([['K' => '6', 'L' => '-', 'M' => null, 'Q' => '0', 'R' => '6', 'S' => 'راسب']]);
        $r = app(SharedMarkProjection::class)->build($missing, $this->state());
        $this->assertSame(600, $r['intents'][0]['total_cents']);
        $this->assertNull($r['intents'][0]['examination_cents']);
        $this->assertSame('0', $r['intents'][0]['source_values']['selected_examination_cache']);
        $this->assertSame('SELECTED_WHOLE_SOURCE_ROW', $r['intents'][0]['selection']);
        $observed = $this->source([['K' => '6', 'L' => '0', 'M' => null, 'Q' => '0', 'R' => '6', 'S' => 'راسب']]);
        $this->assertSame(0, app(SharedMarkProjection::class)->build($observed, $this->state())['intents'][0]['examination_cents']);
    }
}
