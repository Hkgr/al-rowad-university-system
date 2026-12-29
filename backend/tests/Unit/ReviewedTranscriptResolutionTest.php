<?php

namespace Tests\Unit;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Support\ReviewedTranscriptResolution as Resolution;
use App\Support\SharedExaminationOutcome as Outcome;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReviewedTranscriptResolutionTest extends TestCase
{
    private function entry(int $row, array $cells): array
    {
        return compact('row', 'cells') + ['digest' => Data::hash($cells)];
    }

    private function fixture(string $mode, bool $frozen = false): array
    {
        $context = ['student_id' => 1, 'academic_program_id' => 2, 'course_id' => 3,
            'academic_year_id' => 4, 'semester_id' => 5, 'registration_id' => 6];
        $hash = hash('sha256', 'fixture');
        $course = ['course_id' => 3, 'credit_hours' => 3, 'credit_basis' => 'source_plan',
            'expected' => ['course_code' => 'DEMO', 'course_id' => 3, 'credit_hours' => 3, 'is_active' => 1],
            'plan_references' => [['sheet' => SharedExamWorkbookSource::PLAN_SHEET, 'workbook_sha256' => $hash, 'row' => 2]]];
        $supplement = str_starts_with($mode, 'supplementary');
        [$cw, $exam, $total, $label] = match ($mode) {
            'equivalence' => ['معادلة', '84', '84', 'ناجح'],
            'supplementary_with_coursework' => ['12', '28', '55', 'ناجح شرطي'],
            'supplementary_total' => ['-', '29', '43', 'راسب'],
            'explicit_total' => ['-', '26', '26', 'راسب'],
        };
        $cells = ['D' => '1', 'E' => 'DEMO', 'F' => 'Demo', 'G' => '3', 'H' => 'SAMPLE',
            'J' => $cw, 'K' => $exam, 'L' => $total, 'M' => $label, 'O' => $cw === 'معادلة' ? $cw : 'F',
            'P' => '1', 'Q' => $supplement ? 'تكميلي' : null, 'R' => '2021/2020'];
        $primary = ['B' => '2021/2020', 'E' => '1', 'F' => 'DEMO', 'I' => 'SAMPLE', 'K' => '-',
            'L' => in_array($mode, ['equivalence', 'supplementary_with_coursework']) ? '-' : $exam,
            'M' => $mode === 'supplementary_total' ? $total : null, 'R' => 'غير متقدم'];
        $p = $context + ['contract' => Resolution::SOURCE, 'decision' => Resolution::AUTHORITY, 'mode' => $mode,
            'approved_course' => $course, 'plan' => [2 => ['code' => 'DEMO', 'hours' => 3]],
            'course_binding' => ['source' => 'DEMO', 'target' => 'DEMO', 'authority_row' => 2, 'course_hash' => Data::hash($course)],
            'student_state' => $frozen ? 'frozen' : ($mode === 'explicit_total' ? 'dismissed' : 'active'),
            'registration_state' => in_array($mode, ['explicit_total', 'supplementary_with_coursework']) ? 'completed' : 'registered',
            'preserve_status' => true, 'student_number' => 'SAMPLE', 'year' => '2020-2021', 'semester_order' => 1,
            'source_row' => 3, 'source_row_hash' => Data::hash($cells), 'offering_id' => 7, 'approval_id' => 8,
            'review_hash' => $hash, 'evidence_review_hash' => $hash, 'registration_hash' => $hash, 'primary_source_sha256' => $hash,
            'primary_rows_hash' => $hash, 'primary_authority_hash' => $hash, 'context_hash' => Data::hash($context),
            'approved_selection_hash' => $hash, 'workbook_sha256' => $hash, 'attempts' => [$this->entry(3, $cells)],
            'primary' => $frozen ? null : $this->entry(4, $primary),
            'supplementary' => $supplement ? $this->entry(5, ['A' => '1', 'B' => 'DEMO', 'C' => 'Demo',
                'D' => '3', 'E' => '1', 'F' => 'SAMPLE', 'J' => '43']) : null];

        return [$context, $p];
    }

    public function test_completed_supplement_needs_matching_sitting_and_checked_primary_absence(): void
    {
        [$c, $p] = $this->fixture('supplementary_with_coursework');
        $p['primary'] = null;
        $p['mode'] = 'supplementary_without_primary_row';
        $p['reconciliation'] = SharedMarkImport::RECONCILIATION;
        $p['primary_rows_in_period'] = $p['primary_numeric_rows'] = 0;
        $intent = Resolution::intent($c, $p);
        $this->assertSame(5500, $intent['total_cents']);
        $this->assertSame(4300, $intent['examination_cents']);
        $p['primary_rows_in_period'] = 1;
        $this->expectException(InvalidArgumentException::class);
        Resolution::intent($c, $p);
    }

    public static function supported(): array
    {
        return [
            ['equivalence', false, null, null, 'passed'],
            ['supplementary_with_coursework', false, 12, 43, 'passed'],
            ['supplementary_with_coursework', true, 12, 43, 'passed'],
            ['supplementary_total', false, null, 43, 'failed'],
            ['explicit_total', false, null, 26, 'failed'],
        ];
    }

    #[DataProvider('supported')]
    public function test_private_evidence_and_official_eligibility(string $mode, bool $frozen, ?int $cw, ?int $exam, string $status): void
    {
        [$c, $p] = $this->fixture($mode, $frozen);
        $intent = Resolution::intent($c, $p);
        $e = Outcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], 1);
        $this->assertTrue(Resolution::valid($e));
        $summary = Outcome::summary($e);
        $this->assertSame($cw, $summary['coursework_mark']);
        $this->assertSame($exam, $summary['examination_mark']);
        $this->assertSame($mode === 'equivalence', $summary['kind'] === Outcome::EQUIVALENCE);
        $this->assertArrayNotHasKey('secondary_supplement', $summary);
        $this->assertSame($status, $e['canonical_outcome']);
        $bad = $e;
        $bad['total_cents']++;
        $this->assertFalse(Resolution::valid($bad));
        DB::statement('CREATE TEMP TABLE historical_exam_outcomes (student_course_registration_id INTEGER, revision INTEGER, work_item_id TEXT, after_values TEXT)');
        DB::statement('CREATE TEMP TABLE registration_credit_evidence (student_course_registration_id INTEGER, revision INTEGER, work_item_id TEXT, source_hash TEXT, credit_hours INTEGER, basis TEXT)');
        DB::statement('CREATE TEMP TABLE student_course_registrations (student_course_registration_id INTEGER, course_offering_id INTEGER, student_id INTEGER)');
        DB::statement('CREATE TEMP TABLE course_offerings (course_offering_id INTEGER, course_id INTEGER, academic_program_id INTEGER, academic_year_id INTEGER, semester_id INTEGER)');
        DB::statement('CREATE TEMP TABLE student_grade_components (student_course_registration_id INTEGER, mark INTEGER)');
        DB::insert("INSERT INTO historical_exam_outcomes VALUES (6,1,'work',?)", [Data::json(['shared_source_outcome' => $e])]);
        DB::insert("INSERT INTO registration_credit_evidence VALUES (6,1,'work',?,3,'reviewed_shared_source_plan')", [$p['workbook_sha256']]);
        DB::insert('INSERT INTO student_course_registrations VALUES (6,7,1)');
        DB::insert('INSERT INTO course_offerings VALUES (7,3,2,4,5)');
        $sql = Outcome::eligibilitySql('6', (string) ($intent['total_cents'] / 100), "'".$status."'");
        $this->assertSame(1, DB::selectOne("SELECT $sql AS eligible")->eligible);
        DB::insert("INSERT INTO registration_credit_evidence VALUES (6,2,'work',?,2,'reviewed_shared_source_plan')", [$p['workbook_sha256']]);
        $this->assertSame(0, DB::selectOne("SELECT $sql AS eligible")->eligible);
    }

    public static function invalid(): array
    {
        return [
            ['primary', 'R', '80'], ['primary', 'I', 'OTHER'], ['primary', 'E', '2'],
            ['supplementary', 'F', 'OTHER'], ['supplementary', 'B', 'ALT'], ['supplementary', 'J', '44'],
            ['supplementary', 'A', '2'], ['supplementary', 'E', '2'], ['supplementary', 'D', '4'],
            ['attempts', 'M', 'راسب'], ['attempts', 'J', '-'], ['attempts', 'P', '2'], ['attempts', 'Q', ''],
            ['attempts', 'K', '48'], ['attempts', 'L', '0'], ['attempts', 'H', 'OTHER'], ['attempts', 'R', '2022/2021'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_changed_input_rejected_even_when_rehashed(string $source, string $key, string $value): void
    {
        [$c, $p] = $this->fixture('supplementary_with_coursework');
        if ($source === 'attempts') {
            $p['attempts'][0] = $this->entry(3, [$key => $value] + $p['attempts'][0]['cells']);
            $p['source_row_hash'] = $p['attempts'][0]['digest'];
        } else {
            $p[$source] = $this->entry($p[$source]['row'], [$key => $value] + $p[$source]['cells']);
        }
        $this->expectException(InvalidArgumentException::class);
        Resolution::intent($c, $p);
    }

    public function test_lower_alternative_retained_but_not_summed(): void
    {
        [$c, $p] = $this->fixture('equivalence');
        $second = ['P' => '2', 'J' => '15', 'K' => '15', 'O' => 'F', 'L' => '30', 'M' => 'راسب'] + $p['attempts'][0]['cells'];
        $p['attempts'][] = $this->entry(6, $second);
        $this->assertSame(8400, Resolution::intent($c, $p)['total_cents']);
        $p['attempts'][1] = $this->entry(6, ['L' => '98'] + $second);
        $this->expectException(InvalidArgumentException::class);
        Resolution::intent($c, $p);
    }
}
