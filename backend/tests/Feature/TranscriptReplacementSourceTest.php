<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\TranscriptStudyPeriod;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Tests\Support\TranscriptReplacementFixture;
use Tests\TestCase;

final class TranscriptReplacementSourceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/transcript-source-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_primary_sheet_and_year_filter_are_explicit_and_no_alternate_can_supply_marks(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path);
        $result = (new TranscriptWorkbookSource)->prepare($path, $hash);
        $this->assertSame(4, $result['counts']['selected']);
        $this->assertSame(1, $result['counts']['excluded_2025_2026']);
        $this->assertSame(2, $result['counts']['unresolved_year']);
        $this->assertSame(['2023-2024', '2024-2025'], array_values(array_unique(array_column($result['marks'], 'year'))));
        $this->assertNotContains('Wrong source', array_column($result['marks'], 'student_number'));
        $this->assertNotContains('99', array_column($result['marks'], 'total'));
        $this->assertSame($hash, hash_file('sha256', $path));
    }

    public function test_zero_missing_cache_and_approved_period_are_preserved_without_mark_calculation(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path);
        $result = (new TranscriptWorkbookSource)->prepare($path, $hash);
        $this->assertSame('0', $result['marks'][0]['total']);
        $this->assertNull($result['marks'][1]['total']);
        $this->assertSame('THIS_MUST_NOT_BE_EXECUTED()', $result['marks'][1]['cells']['L']['formula']);
        $this->assertSame(1, $result['marks'][0]['actual_semester']);
        $this->assertSame(1, $result['marks'][0]['study_period']['study_year']);
        $this->assertSame('1', $result['marks'][0]['advisory_term']);
        $this->assertFalse($result['formulas_calculated']);
        $this->assertFalse($result['vba_executed']);
    }

    public function test_each_pair_belongs_to_one_student_study_year_without_shifting_the_source_calendar_year(): void
    {
        foreach (range(1, 10) as $term) {
            $period = TranscriptStudyPeriod::fromOrdinal((string) $term);
            $this->assertSame(intdiv($term - 1, 2) + 1, $period['study_year']);
            $this->assertSame(($term % 2) === 1 ? 1 : 2, $period['semester_in_study_year']);
        }
        $this->assertSame(2, TranscriptStudyPeriod::fromOrdinal('٤')['study_year']);
        foreach (['', '0', '-1', '1.5', '3x', null, false] as $invalid) {
            $this->assertNull(TranscriptStudyPeriod::fromOrdinal($invalid));
        }
        $path = $this->directory.'/periods.xlsm';
        $hash = TranscriptReplacementFixture::write($path, [2 => ['D' => '3'], 3 => ['D' => '4'], 7 => ['D' => '0']]);
        $r = (new TranscriptWorkbookSource)->prepare($path, $hash);
        $this->assertSame(2, $r['marks'][0]['study_period']['study_year']);
        $this->assertSame(1, $r['marks'][0]['actual_semester']);
        $this->assertSame('2023-2024', $r['marks'][0]['year']);
        $this->assertSame(2, $r['marks'][1]['actual_semester']);
        $this->assertSame('2024-2025', $r['marks'][1]['year']);
        $this->assertContains('ordinal_study_term_invalid', $r['marks'][2]['blockers']);
        $this->assertSame(1, $r['counts']['invalid_ordinal_term']);
        $this->assertSame('transcript-workbook-replacement.source.v2', $r['contract']);
    }

    public function test_unknown_year_is_not_filled_from_cohort_and_identity_gaps_remain_blocked(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path);
        $r = (new TranscriptWorkbookSource)->prepare($path, $hash);
        $this->assertSame([5, 6], array_column(array_column($r['held_marks'], 'reference'), 'row'));
        $this->assertSame(1, $r['counts']['missing_student_number']);
        $this->assertSame(1, $r['counts']['missing_course_code']);
        $this->assertSame(['course_code_missing'], $r['marks'][2]['blockers']);
        $this->assertSame(['student_number_missing'], $r['marks'][3]['blockers']);
    }

    public function test_incomplete_plan_row_and_explicit_zero_are_not_repaired(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path);
        $r = (new TranscriptWorkbookSource)->prepare($path, $hash);
        $this->assertSame('0', $r['curriculum'][0]['cells']['F']['value']);
        $this->assertSame(3, $r['incomplete_curriculum'][0]['reference']['row']);
        $this->assertSame(4, $r['curriculum_context'][0]['reference']['row']);
        $this->assertArrayNotHasKey('D', $r['incomplete_curriculum'][0]['cells']);
    }

    public function test_missing_primary_sheet_is_not_replaced_by_the_copy(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path, omitPrimary: true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('OutcomeofMater');
        (new TranscriptWorkbookSource)->prepare($path, $hash);
    }

    public function test_source_fingerprint_and_headers_must_match(): void
    {
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path, [1 => ['R' => 'cohort is not academic year']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('R1');
        (new TranscriptWorkbookSource)->prepare($path, $hash);
    }

    public function test_different_bytes_are_rejected_before_output(): void
    {
        $path = $this->directory.'/source.xlsm';
        TranscriptReplacementFixture::write($path);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SHA-256');
        (new TranscriptWorkbookSource)->prepare($path, str_repeat('0', 64));
    }

    public function test_actual_command_is_offline_and_private_artifacts_are_immutable(): void
    {
        $this->assertSame(realpath(app_path('Services/TranscriptReplacement/TranscriptWorkbookSource.php')),
            realpath((new \ReflectionClass(TranscriptWorkbookSource::class))->getFileName()));
        Event::listen(QueryExecuted::class, fn () => throw new \LogicException('Preparation must not query a database.'));
        $path = $this->directory.'/source.xlsm';
        $hash = TranscriptReplacementFixture::write($path);
        $output = $this->directory.'/prepared.json';
        $options = ['--workbook' => $path, '--workbook-hash' => $hash, '--output' => $output, '--profile' => 'transcript-v2'];
        $this->artisan('transcript-replacement:prepare', $options)->assertExitCode(0);
        $saved = file_get_contents($output);
        $r = json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($r['database_connected']);
        $this->assertFalse($r['database_writes']);
        $this->assertSame('PREPARED_NOT_APPLY_AUTHORIZATION', $r['status']);
        $this->assertSame(CompletionData::hash($r), CompletionData::hash((new TranscriptWorkbookSource)->prepare($path, $hash)));
        $this->artisan('transcript-replacement:prepare', $options)->assertExitCode(1);
        $this->assertSame($saved, file_get_contents($output));
    }
}
