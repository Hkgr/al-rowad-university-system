<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use App\Services\TranscriptReplacement\SharedMarkProjection;
use Tests\TestCase;

final class SharedMarkAuthorityTest extends TestCase
{
    public static function fixture(array $replacements = [[]]): array
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
        $source['marks'] = $source['held_marks'] = [];
        foreach ($replacements as $i => $replace) {
            $c = array_map(fn ($v) => ['value' => $v], array_replace(['B' => '2025/2026', 'D' => 'الهندسة المعلوماتية وتقاناتها',
                'E' => '3', 'F' => 'BR111', 'H' => 'برمجة (1) C++', 'I' => 'SYNTHETIC', 'K' => '30', 'L' => '45',
                'Q' => '45', 'R' => '75', 'S' => 'ناجح'], $replace));
            $row = ['reference' => ['sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'row' => $i + 2, 'workbook_sha256' => str_repeat('a', 64)],
                'row_hash' => CompletionData::hash($c), 'cells' => $c, 'student_number' => $c['I']['value'], 'course_code' => $c['F']['value'],
                'year' => CompletionData::year($c['B']['value']) ? '2025-2026' : null,
                'actual_semester' => 1, 'study_period' => ['ordinal_term' => 3, 'study_year' => 2, 'semester_in_study_year' => 1],
                'coursework' => $c['K']['value'], 'selected_examination_cache' => $c['Q']['value'], 'total' => $c['R']['value'],
                'display_outcome' => $c['S']['value'], 'examinations' => ['regular' => $c['L']['value'], 'supplementary_1' => null]];
            $source[$row['year'] === null ? 'held_marks' : 'marks'][] = $row;
        }
        $state = SharedCatalogueProjectionTest::state() + ['students' => [['student_id' => '1', 'student_number' => 'SYNTHETIC',
            'academic_program_id' => '1', 'enrollment_date' => '2024-10-01']],
            'academic_years' => [['academic_year_id' => '1', 'year_name' => '2025-2026'], ['academic_year_id' => '2', 'year_name' => '2024-2025']],
            'course_offerings' => [], 'student_course_registrations' => [],
            'registration_statuses' => [['registration_status_id' => '4', 'status_code' => 'completed']]];
        $decisions = ['contract' => SharedMarkAuthorityCompiler::DECISIONS, 'bundle_hash' => CompletionData::hash($source),
            'plan_is_authoritative' => true, 'allow_historical_snapshot_hours' => true, 'held_students' => [], 'missing_years' => []];

        return [$source, $state, $decisions];
    }

    private function authority(array $source, array $state, array $decisions): array
    {
        return app(SharedMarkAuthorityCompiler::class)->compile($source, $state, $decisions, str_repeat('b', 64));
    }

    public function test_new_profile_keeps_distinct_equal_total_attempts_without_mixing_values_or_changing_legacy_reviews(): void
    {
        [$source, $state, $d] = self::fixture([['K' => '39', 'L' => '31', 'Q' => '31', 'R' => '70', 'S' => 'راسب'],
            ['K' => '34', 'L' => '36', 'Q' => '36', 'R' => '70']]);
        $service = app(SharedMarkProjection::class);
        $old = $service->build($source, $state);
        $this->assertSame(2, $old['blocker_counts']['equal_highest_source_rows_disagree']);
        $authority = $this->authority($source, $state, $d);
        $r = $service->build($source, $state, $authority);
        $selected = array_values(array_filter($r['intents'], fn ($x) => $x['selection'] === 'SELECTED_WHOLE_SOURCE_ROW'));
        $this->assertCount(1, $selected);
        $this->assertSame('passed', $selected[0]['outcome']);
        $this->assertSame(3400, $selected[0]['coursework_cents']);
        $this->assertSame(3600, $selected[0]['examination_cents']);
        $this->assertCount(2, $selected[0]['source_attempts']);
        $this->assertSame($old, $service->build($source, $state));
        $persist = fn ($v) => json_decode(CompletionData::json($v), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($r, $service->build($persist($source), $persist($state), $persist($authority)));
    }

    public function test_number_only_identity_plan_labels_and_missing_year_decisions_preserve_source(): void
    {
        [$source, $state, $d] = self::fixture([['B' => '', 'D' => 'صياغة قديمة للكلية', 'H' => 'اسم مختلف في صف العلامة']]);
        $d['missing_years']['2'] = '2024-2025';
        $before = CompletionData::hash([$source, $state]);
        $a = $this->authority($source, $state, $d);
        $r = app(SharedMarkProjection::class)->build($source, $state, $a);
        $this->assertSame([], $r['intents'][0]['blockers']);
        $this->assertSame(2, $r['intents'][0]['context']['academic_year_id']);
        $this->assertNull($r['intents'][0]['source_year']);
        $this->assertSame(3, $r['intents'][0]['target']['credit_hours']);
        $this->assertSame($before, CompletionData::hash([$source, $state]));
        $state['students'][0]['enrollment_date'] = '2025-01-01';
        $this->assertContains('approved_enrollment_year_changed', app(SharedMarkProjection::class)->build($source, $state, $a)['intents'][0]['blockers']);
    }

    public function test_administrative_numbers_holds_and_blank_marks_never_create_contexts_or_zero_marks(): void
    {
        [$source, $state, $d] = self::fixture([['I' => ''], ['R' => 'غير متقدم', 'S' => 'غير متقدم'], ['R' => '0', 'K' => '0', 'L' => '0', 'Q' => '0', 'S' => 'راسب']]);
        $a = $this->authority($source, $state, $d);
        $r = app(SharedMarkProjection::class)->build($source, $state, $a);
        $this->assertSame('ADMINISTRATIVE_NUMBER_PENDING', $r['intents'][0]['selection']);
        $this->assertSame('RETAINED_SOURCE_WITHOUT_NUMERIC_MARK', $r['intents'][1]['selection']);
        $this->assertSame(0, $r['intents'][2]['total_cents']);
        $this->assertSame('SELECTED_WHOLE_SOURCE_ROW', $r['intents'][2]['selection']);
        $d['held_students']['SYNTHETIC'] = ['proposed_status_code' => 'frozen', 'reason' => 'Synthetic explicit administrative hold'];
        $r = app(SharedMarkProjection::class)->build($source, $state, $this->authority($source, $state, $d));
        $this->assertSame(0, $r['counts']['selected_contexts']);
        $this->assertSame(2, $r['counts']['excluded_student_observations']);
        $this->assertSame('EXCLUDED_STUDENT_HOLD', $r['intents'][2]['selection']);
    }

    public function test_changed_course_or_programme_and_changed_source_are_rejected(): void
    {
        [$source, $state, $d] = self::fixture();
        $a = $this->authority($source, $state, $d);
        $state['courses'][0]['credit_hours'] = '8';
        $this->assertContains('approved_course_or_programme_context_changed', app(SharedMarkProjection::class)->build($source, $state, $a)['intents'][0]['blockers']);
        $source['marks'][0]['row_hash'] = str_repeat('f', 64);
        $this->expectException(\InvalidArgumentException::class);
        app(SharedMarkProjection::class)->build($source, $state, $a);
    }

    public function test_source_subject_code_does_not_inherit_another_subjects_canonical_alias(): void
    {
        [$source, $state, $decisions] = self::fixture([['F' => 'RUS211', 'H' => 'أصول البحث العلمي']]);
        $source['curriculum'] = SharedCatalogueProjectionTest::bundle([
            ['C' => 'RUS111', 'D' => 'مدخل إلى الحياة الجامعية', 'G' => '2'],
            ['C' => 'RUS211', 'D' => 'أصول البحث العلمي', 'G' => '2'],
        ])['curriculum'];
        foreach ([409 => ['RUS211', 'مدخل إلى الحياة الجامعية'], 411 => ['RESEARCH', 'أصول البحث العلمي']] as $id => [$code, $name]) {
            $state['courses'][] = ['course_id' => (string) $id, 'course_code' => $code, 'course_name' => $name,
                'credit_hours' => '2', 'is_active' => '1'];
            $state['program_courses'][] = ['program_course_id' => (string) $id, 'course_id' => (string) $id,
                'academic_program_id' => '1', 'academic_plan_version_id' => null, 'academic_level_id' => '1', 'recommended_semester_id' => '1'];
            $state['course_departments'][] = ['course_id' => (string) $id, 'department_id' => '1'];
        }
        $decisions['bundle_hash'] = CompletionData::hash($source);
        $authority = $this->authority($source, $state, $decisions);
        $this->assertSame(411, $authority['rows'][2]['course']['course_id']);
        $this->assertSame([], app(SharedMarkProjection::class)->build($source, $state, $authority)['intents'][0]['blockers']);
    }

    public function test_missing_fifth_term_year_uses_third_study_year_from_the_approved_enrollment_anchor(): void
    {
        [$source, $state, $decisions] = self::fixture([['B' => '', 'E' => '5']]);
        $source['held_marks'][0]['study_period'] = ['ordinal_term' => 5, 'study_year' => 3, 'semester_in_study_year' => 1];
        $state['students'][0]['enrollment_date'] = '2023-12-10';
        $decisions['bundle_hash'] = CompletionData::hash($source);
        $decisions['enrollment_anchor_years'] = ['SYNTHETIC' => '2023-2024'];
        $decisions['missing_years'] = ['2' => '2025-2026'];
        $authority = $this->authority($source, $state, $decisions);
        $result = app(SharedMarkProjection::class)->build($source, $state, $authority);
        $this->assertSame(1, $result['intents'][0]['context']['academic_year_id']);
        $this->assertSame('2025-2026', $result['intents'][0]['approved_year']['year']);
        $this->assertNull($result['intents'][0]['source_year']);
        $authority['rows'][2]['missing_year']['year'] = '2023-2024';
        $this->assertContains('approved_enrollment_year_changed', app(SharedMarkProjection::class)->build($source, $state, $authority)['intents'][0]['blockers']);
        $decisions['missing_years']['2'] = '2023-2024';
        $this->expectException(\InvalidArgumentException::class);
        $this->authority($source, $state, $decisions);
    }
}
