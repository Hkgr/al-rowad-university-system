<?php

namespace Tests\Unit;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\FrozenTranscriptCreation;
use App\Services\TranscriptReplacement\ReconciledAttempt;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkImport;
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

    public function test_reconciliation_keeps_different_failed_attempts_in_their_years(): void
    {
        [$c, $p] = $this->fixture(['P' => '2', 'K' => 3, 'L' => 23, 'M' => 'راسب']);
        $p['approval'] = 'returned_for_correction';
        $p['action'] = 'existing';
        $p += ['context' => $c, 'reconciliation' => SharedMarkImport::RECONCILIATION,
            'student_state' => 'active', 'preserve_status' => true];
        $p['later_attempt'] = ['year' => 2022, 'id' => 11, 'mark' => 10, 'row' => 11,
            'cells' => array_map(fn ($value) => ['value' => $value], ['D' => '3', 'H' => 'SAMPLE',
                'R' => '2022-2023', 'E' => 'DEMO', 'L' => 10, 'P' => '1', 'M' => 'راسب'])];
        $intent = ReconciledAttempt::intent($p, 6, $p['registration_hash'], $p['review_hash']);
        $this->assertSame(2300, $intent['total_cents']);
        $this->assertSame($c, $intent['context']);
        foreach (['year' => 2021, 'mark' => 23, 'id' => 6, 'row' => 2] as $field => $value) {
            $bad = $p;
            $bad['later_attempt'][$field] = $value;
            try {
                ReconciledAttempt::intent($bad, 6, $p['registration_hash'], $p['review_hash']);
                $this->fail('Invalid repeat accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('invalid_reconciled_periods', $e->getMessage());
            }
        }
    }

    public function test_existing_zero_cannot_create_a_registration_or_be_redirected(): void
    {
        [$c, $p] = $this->fixture(['P' => '1', 'J' => 0, 'K' => '-', 'L' => 0, 'M' => 'راسب'], 'single');
        $p['approval'] = 'returned_for_correction';
        $p['action'] = 'existing';
        $p += ['context' => $c, 'reconciliation' => SharedMarkImport::RECONCILIATION,
            'student_state' => 'active', 'preserve_status' => true];
        $intent = ReconciledAttempt::intent($p, 6, $p['registration_hash'], $p['review_hash']);
        $this->assertSame(0, $intent['total_cents']);
        $this->assertNull($intent['examination_cents']);
        $this->expectException(InvalidArgumentException::class);
        ReconciledAttempt::intent($p, 9, $p['registration_hash'], $p['review_hash']);
    }

    public function test_new_equivalence_requires_agreement_of_both_sources_and_the_plan(): void
    {
        [$c, $p] = $this->fixture(['J' => 'معادلة', 'O' => 'معادلة', 'K' => '55', 'L' => '55', 'P' => '1']);
        $c['registration_id'] = null;
        $p['year'] = '2021-2022';
        $p['contract'] = Outcome::EQUIVALENCE_SOURCE;
        $p += ['context' => $c, 'reconciliation' => SharedMarkImport::RECONCILIATION,
            'registration_state' => 'completed', 'student_state' => 'active', 'preserve_status' => true];
        $plan = ['C' => ['value' => 'DEMO'], 'G' => ['value' => '3']];
        $p['plan_evidence'] = ['values' => $plan, 'row_hash' => Data::hash($plan),
            'reference' => $p['approved_course']['plan_references'][0]];
        $values = array_map(fn ($value) => ['value' => $value], ['B' => '2021-2022', 'I' => 'SAMPLE',
            'E' => '3', 'F' => 'DEMO', 'K' => 'معادلة', 'L' => '55', 'Q' => '55', 'R' => '55', 'S' => 'ناجح']);
        $p['primary_evidence'] = [['values' => $values, 'row_hash' => Data::hash($values),
            'reference' => ['sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'workbook_sha256' => $p['primary_source_sha256'], 'row' => 3]]];
        $intent = ReconciledAttempt::intent($p, 7, $p['registration_hash'], $p['review_hash']);
        $this->assertSame(7, $intent['context']['registration_id']);
        $this->assertSame(5500, $intent['total_cents']);
        $this->assertSame('passed', $intent['outcome']);
        $this->assertNull($intent['coursework_cents']);
        $this->assertNull($intent['examination_cents']);
        $p['primary_evidence'][0]['values']['R']['value'] = '56';
        $p['primary_evidence'][0]['row_hash'] = Data::hash($p['primary_evidence'][0]['values']);
        $this->expectException(InvalidArgumentException::class);
        ReconciledAttempt::intent($p, 7, $p['registration_hash'], $p['review_hash']);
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

    private function frozenProof(array $cells = [], string $mode = 'standard'): array
    {
        [$context, $proof] = $this->fixture($cells, $mode);
        $proof['action'] = 'create';
        $proof += ['student_state' => 'frozen', 'preserve_status' => true, 'plan' => 3, 'membership' => 7,
            'enrollment_date' => '2020-09-11', 'frozen_decision' => FrozenTranscriptCreation::DECISION];

        return [$context, $proof];
    }

    public function test_frozen_creation_is_bound_to_the_pre_allocation_review_and_keeps_missing_exam_null(): void
    {
        foreach ([0, 17] as $total) {
            [$context, $proof] = $this->frozenProof(['J' => $total, 'K' => '-', 'L' => $total, 'M' => 'راسب'], 'single');
            $before = array_replace($proof, ['registration_id' => null, 'registration_hash' => null,
                'context_hash' => Data::hash(array_replace($context, ['registration_id' => null]))]);
            Recovery::checkCreation(array_replace($context, ['registration_id' => null]), $before);
            $review = ['frozen_decision' => FrozenTranscriptCreation::DECISION, 'frozen_targets' => [2 => FrozenTranscriptCreation::binding($before)]];
            $proof['review_hash'] = Data::hash($review);
            $intent = Recovery::intent($context, $proof);
            $this->assertSame(100 * $total, $intent['total_cents']);
            $this->assertSame(100 * $total, $intent['coursework_cents']);
            $this->assertNull($intent['examination_cents']);
            $this->assertTrue(FrozenTranscriptCreation::matchesReview($proof, $review));
            $this->assertFalse(FrozenTranscriptCreation::matchesReview($proof, []));
            foreach (['source_row', 'student_id', 'offering_id', 'membership', 'academic_year_id'] as $field) {
                $changed = $proof;
                $changed[$field]++;
                $this->assertFalse(FrozenTranscriptCreation::matchesReview($changed, $review));
            }
        }
    }

    public function test_frozen_creation_keeps_the_reviewed_conditional_pass_and_does_not_authorize_an_existing_attempt(): void
    {
        [$context, $proof] = $this->frozenProof();
        $intent = Recovery::intent($context, $proof);
        $this->assertSame('passed', $intent['outcome']);
        $this->assertSame(3500, $intent['examination_cents']);
        $this->assertSame(5500, $intent['total_cents']);
        $this->assertSame('ناجح شرطي', $intent['source_values']['recorded_outcome_label']);
        $review = ['frozen_decision' => FrozenTranscriptCreation::DECISION, 'frozen_targets' => [2 => FrozenTranscriptCreation::binding($proof)]];
        $this->assertFalse(FrozenTranscriptCreation::matchesCreation($proof, $review,
            ['notes' => 'Existing attempt'], (object) [], 'other-operation', 1));
    }

    #[DataProvider('invalidFrozenEvidence')]
    public function test_frozen_exception_rejects_an_unreviewed_scope(array $changes): void
    {
        [, $proof] = $this->frozenProof();
        $this->expectException(InvalidArgumentException::class);
        FrozenTranscriptCreation::binding($changes + $proof);
    }

    public static function invalidFrozenEvidence(): array
    {
        return [
            [['action' => 'restore']], [['action' => 'existing']], [['frozen_decision' => 'ordinary']],
            [['student_state' => 'dismissed']], [['student_state' => 'active']], [['preserve_status' => false]],
            [['plan' => null]], [['membership' => 0]], [['mode' => 'single']], [['mode' => 'alternate']],
            [['enrollment_date' => '']], [['source_cells' => ['J' => ['value' => '-']]]],
        ];
    }
}
