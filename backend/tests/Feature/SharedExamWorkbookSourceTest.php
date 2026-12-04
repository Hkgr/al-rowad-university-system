<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Tests\Support\TranscriptReplacementFixture;
use Tests\TestCase;

final class SharedExamWorkbookSourceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/shared-exam-source-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function reader(): SharedExamWorkbookSource
    {
        return new SharedExamWorkbookSource(new TranscriptWorkbookSource);
    }

    public function test_all_dated_years_include_retakes_without_collapsing_to_a_best_row(): void
    {
        $path = $this->directory.'/shared.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path);
        $r = $this->reader()->prepare($path, $hash);
        $this->assertSame(5, $r['counts']['observations']);
        $this->assertSame(3, $r['counts']['selected']);
        $this->assertSame(1, $r['counts']['included_2025_2026']);
        $this->assertSame(['2023-2024', '2025-2026', '2024-2025'], array_column($r['marks'], 'year'));
        $this->assertSame(['22', '50', '22'], array_column($r['marks'], 'total'));
        $this->assertSame([], $r['excluded_marks']);
        $this->assertSame([], $r['policy']['excluded_years']);
        $this->assertSame(2, $r['marks'][0]['study_period']['study_year']);
        $this->assertSame(1, $r['marks'][0]['actual_semester']);
        $this->assertSame(SharedExamWorkbookSource::CONTRACT, $r['contract']);
    }

    public function test_credit_authority_is_the_plan_not_observed_credits_or_a_component_sum(): void
    {
        $path = $this->directory.'/credits.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path, [2 => ['G' => '2', 'K' => '4', 'L' => '7', 'R' => '99']]);
        $r = $this->reader()->prepare($path, $hash);
        $this->assertSame('2', $r['marks'][0]['observed_credit_hours']);
        $this->assertSame('3', $r['curriculum'][0]['cells']['G']['value']);
        $this->assertSame('99', $r['marks'][0]['total']);
        $this->assertSame('الخطة_الدرسية.G_only_no_mark_credit_fallback', $r['policy']['credits']);
        $this->assertArrayNotHasKey('G', $r['incomplete_curriculum'][0]['cells']);
        $this->assertSame(1, $r['counts']['incomplete_curriculum_rows']);
    }

    public function test_regular_and_four_supplementary_fields_preserve_zero_null_and_formula_evidence(): void
    {
        $path = $this->directory.'/attempts.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path, [2 => ['Q' => ['formula' => 'DO_NOT_RUN()', 'value' => null], 'R' => '0']]);
        $r = $this->reader()->prepare($path, $hash);
        $this->assertSame(['regular' => '0', 'supplementary_1' => '11', 'supplementary_2' => '22', 'supplementary_3' => null, 'supplementary_4' => '0'], $r['marks'][0]['examinations']);
        $this->assertSame('0', $r['marks'][0]['total']);
        $this->assertNull($r['marks'][0]['selected_examination_cache']);
        $this->assertSame('DO_NOT_RUN()', $r['marks'][0]['cells']['Q']['formula']);
        $this->assertSame('not_invented_from_row_year_or_ordinal', $r['policy']['supplementary_periods']);
        $this->assertSame(CompletionData::hash($r['marks'][0]['cells']), $r['marks'][0]['row_hash']);
    }

    public function test_unknown_years_and_missing_identifiers_remain_explicit_without_filling_them(): void
    {
        $path = $this->directory.'/missing.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path, [2 => ['F' => null], 3 => ['I' => null]]);
        $r = $this->reader()->prepare($path, $hash);
        $this->assertSame([5, 6], array_column(array_column($r['held_marks'], 'reference'), 'row'));
        $this->assertSame('course_code_missing', $r['marks'][0]['blockers'][0]);
        $this->assertSame('student_number_missing', $r['marks'][1]['blockers'][0]);
        $this->assertNull($r['held_marks'][0]['year']);
        $this->assertSame($hash, hash_file('sha256', $path));
    }

    public function test_missing_selected_marks_never_falls_back_to_the_other_copy(): void
    {
        $path = $this->directory.'/alternate.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path, omitPrimary: true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(SharedExamWorkbookSource::MARKS_SHEET);
        $this->reader()->prepare($path, $hash);
    }

    public function test_changed_headers_and_fingerprints_are_rejected(): void
    {
        $path = $this->directory.'/changed.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path, [1 => ['G' => 'not approved credits']]);
        try {
            $this->reader()->prepare($path, str_repeat('0', 64));
            $this->fail('A wrong fingerprint was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SHA-256', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('G1');
        $this->reader()->prepare($path, $hash);
    }

    public function test_default_cli_uses_current_authority_without_queries_or_overwriting_artifacts(): void
    {
        Event::listen(QueryExecuted::class, fn () => throw new \LogicException('Offline preparation queried a DB.'));
        $path = $this->directory.'/current.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path);
        $output = $this->directory.'/current.json';
        $options = ['--workbook' => $path, '--workbook-hash' => $hash, '--output' => $output];
        $this->artisan('transcript-replacement:prepare', $options)->assertExitCode(0);
        $bytes = file_get_contents($output);
        $bundle = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(SharedExamWorkbookSource::AUTHORITY, $bundle['authority']);
        $this->assertSame(SharedExamWorkbookSource::MARKS_SHEET, $bundle['source']['marks_sheet']);
        $this->assertSame(SharedExamWorkbookSource::PLAN_SHEET, $bundle['source']['curriculum_sheet']);
        $this->assertFalse($bundle['database_writes']);
        $this->assertFalse($bundle['vba_executed']);
        $this->artisan('transcript-replacement:prepare', $options)->assertExitCode(1);
        $this->assertSame($bytes, file_get_contents($output));
        $this->artisan('transcript-replacement:prepare', $options + ['--profile' => 'invalid'])->assertExitCode(1);
        $this->assertSame($bytes, file_get_contents($output));
    }
}
