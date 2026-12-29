<?php

namespace Tests\Unit;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Support\ReviewedPriorityTranscript as Recovery;
use App\Support\SharedExaminationOutcome as Outcome;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReviewedPriorityTranscriptTest extends TestCase
{
    private function fixture(array $changes = [], string $mode = 'standard'): array
    {
        $context = ['student_id' => 1, 'academic_program_id' => 2, 'course_id' => 3,
            'academic_year_id' => 4, 'semester_id' => 5, 'registration_id' => 6];
        $cells = array_map(fn ($value) => ['value' => $value], $changes + [
            'D' => '3', 'E' => 'DEMO', 'G' => 3, 'H' => 'SAMPLE',
            'J' => 20, 'K' => 35, 'L' => 55, 'M' => 'ناجح شرطي', 'R' => '2021-2022', 'S' => '2020-2021',
        ]);
        $hash = hash('sha256', 'fixture');
        $proof = $context + ['contract' => Recovery::SOURCE, 'decision' => Recovery::AUTHORITY,
            'primary_rows_in_period' => 0, 'primary_numeric_rows' => 0, 'source_cells' => $cells, 'source_row' => 2,
            'workbook_sha256' => $hash, 'primary_source_sha256' => $hash, 'primary_authority_hash' => $hash,
            'primary_rows_hash' => $hash, 'approved_selection_hash' => $hash, 'review_hash' => $hash,
            'context_hash' => Data::hash($context), 'source_row_hash' => Data::hash($cells), 'registration_hash' => $hash,
            'offering_id' => 7, 'approval_id' => 8, 'action' => 'restore', 'approval' => 'approved', 'mode' => $mode,
            'student_number' => 'SAMPLE', 'year' => 2021, 'semester_order' => 1,
            'approved_course' => ['course_id' => 3, 'credit_hours' => 3, 'credit_basis' => 'source_plan',
                'expected' => ['course_id' => 3, 'is_active' => 1, 'credit_hours' => 3, 'course_code' => 'DEMO'],
                'plan_references' => [['workbook_sha256' => $hash, 'sheet' => SharedExamWorkbookSource::PLAN_SHEET, 'row' => 2]]],
            'link' => ['kind' => 'exact', 'source' => 'DEMO', 'target' => 'DEMO']];

        return [$context, $proof];
    }

    public static function supported(): array
    {
        return [
            'standard' => [[], 'standard', 20, 35, 'passed'],
            'alternate' => [['J' => 45, 'K' => 25, 'L' => 70, 'M' => 'ناجح'], 'alternate', 45, 25, 'passed'],
            'unknown exam' => [['J' => 55, 'K' => '-'], 'single', 55, null, 'passed'],
            'recorded zero' => [['J' => '-', 'K' => 0, 'L' => 0, 'M' => 'راسب'], 'single', null, 0, 'failed'],
        ];
    }

    #[DataProvider('supported')]
    public function test_private_source_and_public_summary(array $cells, string $mode, ?int $cw, ?int $exam, string $status): void
    {
        [$c, $p] = $this->fixture($cells, $mode);
        $intent = Recovery::intent($c, $p);
        $e = Outcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], 1);
        $this->assertTrue(Recovery::valid($e));
        $this->assertSame($status, $e['canonical_outcome']);
        $summary = Outcome::summary($e);
        $this->assertSame($cw, $summary['coursework_mark']);
        $this->assertSame($exam, $summary['examination_mark']);
        $this->assertNull($summary['examination_max']);
        $this->assertArrayNotHasKey('secondary_supplement', $summary);
        $e['secondary_supplement']['primary_numeric_rows'] = 1;
        $this->assertFalse(Recovery::valid($e));
    }

    public static function rejected(): array
    {
        return [
            'a primary row exists' => [[], ['primary_rows_in_period' => 1]],
            'a primary mark exists' => [[], ['primary_numeric_rows' => 1]],
            'wrong student' => [['H' => 'OTHER']],
            'wrong hours' => [['G' => 2]],
            'wrong term' => [['D' => 2]],
            'unreviewed alias' => [['E' => 'OTHER'], ['link' => ['kind' => 'prior_alias', 'source' => 'OTHER', 'target' => 'DEMO']]],
            'conflicting sum' => [['L' => 56]],
            'pass conflict' => [['M' => 'راسب']],
            'unreviewed split' => [['J' => 45, 'K' => 10]],
            'zero alone' => [['J' => '-', 'K' => '-', 'L' => 0, 'M' => 'راسب'], ['mode' => 'single']],
            'unknown token' => [['J' => '?', 'K' => 55], ['mode' => 'single']],
            'supplementary' => [['Q' => 50]],
            'different binding' => [[], ['registration_id' => 8]],
        ];
    }

    #[DataProvider('rejected')]
    public function test_unreviewed_evidence_fails_closed(array $cells, array $overrides = []): void
    {
        [$c, $p] = $this->fixture($cells);
        $this->expectException(InvalidArgumentException::class);
        Recovery::intent($c, $overrides + $p);
    }

    public function test_creation_check_cannot_make_a_writable_intent(): void
    {
        [$c, $p] = $this->fixture();
        $p['action'] = 'create';
        $p['registration_id'] = $c['registration_id'] = null;
        $p['registration_hash'] = null;
        $p['context_hash'] = Data::hash($c);
        Recovery::checkCreation($c, $p);
        $this->expectException(InvalidArgumentException::class);
        Recovery::intent($c, $p);
    }

    #[DataProvider('supported')]
    public function test_sql_reader_checks_the_exact_credits_and_outcome(array $cells, string $mode, ?int $cw, ?int $exam, string $status): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses isolated SQLite temporary tables.');
        }
        [$c, $p] = $this->fixture($cells, $mode);
        $intent = Recovery::intent($c, $p);
        $e = Outcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], 1);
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
}
