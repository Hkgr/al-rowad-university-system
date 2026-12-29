<?php

namespace Tests\Unit;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Support\ReviewedExamMaximum as Maximum;
use App\Support\SharedExaminationOutcome as Outcome;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReviewedExamMaximumTest extends TestCase
{
    private function fixture(array $changes = []): array
    {
        $context = ['student_id' => 1, 'academic_program_id' => 2, 'course_id' => 3,
            'academic_year_id' => 4, 'semester_id' => 5, 'registration_id' => 6];
        $hash = hash('sha256', 'fixture');
        $course = ['course_id' => 3, 'credit_hours' => 3, 'credit_basis' => 'source_plan',
            'expected' => ['course_code' => 'DEMO', 'course_id' => 3, 'credit_hours' => 3, 'is_active' => 1],
            'plan_references' => [['sheet' => SharedExamWorkbookSource::PLAN_SHEET, 'workbook_sha256' => $hash, 'row' => 2]]];
        $cells = $changes + ['B' => '2021/2020', 'D' => 'Example', 'E' => '1', 'F' => 'DEMO', 'G' => '3', 'H' => 'Course',
            'I' => 'SAMPLE', 'K' => '-', 'L' => '12', 'M' => null, 'N' => null, 'O' => null, 'P' => null,
            'Q' => '12', 'R' => 'غير متقدم', 'S' => 'غير متقدم'];
        $p = $context + ['contract' => Maximum::SOURCE, 'decision' => Maximum::AUTHORITY, 'cells' => $cells,
            'approved_course' => $course, 'plan' => [2 => ['code' => 'DEMO', 'hours' => 3]],
            'course_binding' => ['source' => 'DEMO', 'target' => 'DEMO', 'authority_row' => 2, 'course_hash' => Data::hash($course)],
            'student_state' => 'active', 'registration_state' => 'registered', 'preserve_status' => true,
            'student_number' => 'SAMPLE', 'year' => '2020-2021', 'semester_order' => 1,
            'source_row' => 3, 'source_row_hash' => Data::hash($cells), 'offering_id' => 7, 'approval_id' => 8,
            'review_hash' => $hash, 'evidence_review_hash' => $hash, 'registration_hash' => $hash, 'primary_source_sha256' => $hash,
            'primary_rows_hash' => $hash, 'primary_authority_hash' => $hash, 'context_hash' => Data::hash($context),
            'approved_selection_hash' => $hash, 'workbook_sha256' => $hash];

        return [$context, $p];
    }

    public static function examples(): array
    {
        return [
            ['0', null, 0], ['-', '0', 0], ['-', '21', 21], ['39', '28', 39],
            ['18', '45', 45], ['49', '49', 49],
        ];
    }

    #[DataProvider('examples')]
    public function test_maximum_is_counted_once_and_visible_with_null_coursework(string $regular, ?string $supplement, int $mark): void
    {
        [$c, $p] = $this->fixture(['L' => $regular, 'M' => $supplement, 'Q' => (string) $mark]);
        $p['student_state'] = 'frozen';
        $p['registration_state'] = 'completed';
        $intent = Maximum::intent($c, $p);
        $e = Outcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], 2);
        $this->assertTrue(Maximum::valid($e));
        $this->assertSame(SharedExamWorkbookSource::MARKS_SHEET, $e['source_reference']['sheet']);
        $this->assertSame('غير متقدم', $e['source_values']['recorded_total']);
        $this->assertSame('failed', $e['canonical_outcome']);
        $this->assertSame($mark * 100, $e['total_cents']);
        $this->assertNull(Outcome::summary($e)['coursework_mark']);
        $this->assertSame($mark, Outcome::summary($e)['examination_mark']);
        $this->assertArrayNotHasKey('secondary_supplement', Outcome::summary($e));
        $this->assertFalse(Maximum::valid(['coursework_cents' => 0] + $e));

        DB::statement('CREATE TEMP TABLE historical_exam_outcomes (student_course_registration_id INTEGER, revision INTEGER, work_item_id TEXT, after_values TEXT)');
        DB::statement('CREATE TEMP TABLE registration_credit_evidence (student_course_registration_id INTEGER, revision INTEGER, work_item_id TEXT, source_hash TEXT, credit_hours INTEGER, basis TEXT)');
        DB::statement('CREATE TEMP TABLE student_course_registrations (student_course_registration_id INTEGER, course_offering_id INTEGER, student_id INTEGER)');
        DB::statement('CREATE TEMP TABLE course_offerings (course_offering_id INTEGER, course_id INTEGER, academic_program_id INTEGER, academic_year_id INTEGER, semester_id INTEGER)');
        DB::statement('CREATE TEMP TABLE student_grade_components (student_course_registration_id INTEGER, mark INTEGER)');
        DB::insert("INSERT INTO historical_exam_outcomes VALUES (6,1,'work',?)", [Data::json(['shared_source_outcome' => $e])]);
        DB::insert("INSERT INTO registration_credit_evidence VALUES (6,1,'work',?,3,'reviewed_shared_source_plan')", [$p['workbook_sha256']]);
        DB::insert('INSERT INTO student_course_registrations VALUES (6,7,1)');
        DB::insert('INSERT INTO course_offerings VALUES (7,3,2,4,5)');
        $sql = Outcome::eligibilitySql('6', (string) $mark, "'failed'");
        $this->assertSame(1, DB::selectOne("SELECT $sql AS eligible")->eligible);
        $e['secondary_supplement']['cells']['L'] = '-';
        $e['secondary_supplement']['cells']['M'] = null;
        DB::update('UPDATE historical_exam_outcomes SET after_values = ?', [Data::json(['shared_source_outcome' => $e])]);
        $this->assertSame(0, DB::selectOne("SELECT $sql AS eligible")->eligible);
    }

    public static function invalid(): array
    {
        return [
            [['L' => '-', 'Q' => '0']], [['L' => '']], [['K' => '0']], [['M' => '14']],
            [['L' => '50', 'Q' => '50']], [['L' => '01', 'Q' => '1']], [['R' => '12']], [['S' => 'ناجح']],
            [['N' => '1']], [['B' => '2020/2019']], [['F' => 'OTHER']], [['I' => 'OTHER']], [['G' => '4']],
            [[], ['student_state' => 'frozen']], [[], ['preserve_status' => false]], [[], ['decision' => 'automatic']],
        ];
    }

    #[DataProvider('invalid')]
    public function test_out_of_scope_proof_is_rejected_even_when_rehashed(array $cells, array $overrides = []): void
    {
        [$c, $p] = $this->fixture($cells);
        $this->expectException(InvalidArgumentException::class);
        Maximum::intent($c, $overrides + $p);
    }
}
