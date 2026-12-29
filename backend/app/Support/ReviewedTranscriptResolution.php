<?php

namespace App\Support;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use InvalidArgumentException;
use Throwable;

/** Separately reviewed existing attempts with no numeric primary total. Never infers a missing component. */
final class ReviewedTranscriptResolution
{
    public const SOURCE = 'reviewed-transcript-resolution.source.v1';

    public const CONTRACT = 'reviewed-transcript-resolution.outcome.v1';

    public const AUTHORITY = 'primary-missing-total-reviewed-attempt.v1';

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw new InvalidArgumentException('invalid_transcript_resolution');
        }
    }

    private static function mark(mixed $v): int
    {
        self::check(is_string($v) && preg_match('/^(?:0|[1-9][0-9]?|100)$/D', $v) === 1);

        return (int) $v;
    }

    private static function entry(array $entry): array
    {
        self::check(is_int($entry['row'] ?? null) && $entry['row'] >= 2 && is_array($entry['cells'] ?? null)
            && Data::hash($entry['cells']) === ($entry['digest'] ?? null));

        return $entry['cells'];
    }

    public static function intent(array $context, array $p): array
    {
        foreach (['student_id', 'registration_id', 'academic_program_id', 'course_id', 'academic_year_id', 'semester_id'] as $field) {
            self::check(is_int($context[$field] ?? null) && $context[$field] > 0 && ($p[$field] ?? null) === $context[$field]);
        }
        foreach (['review_hash', 'workbook_sha256', 'primary_source_sha256', 'primary_authority_hash', 'approved_selection_hash',
            'registration_hash', 'primary_rows_hash', 'context_hash', 'evidence_review_hash'] as $field) {
            self::check(is_string($p[$field] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $p[$field]) === 1);
        }
        $number = $p['student_number'] ?? '';
        $course = $p['approved_course'] ?? [];
        $target = $course['expected'] ?? [];
        $hours = $course['credit_hours'] ?? null;
        $mode = $p['mode'] ?? null;
        $state = $p['student_state'] ?? null;
        $reg = $p['registration_state'] ?? null;
        $year = Data::year($p['year'] ?? '');
        self::check(($p['contract'] ?? null) === self::SOURCE && ($p['decision'] ?? null) === self::AUTHORITY
            && $p['context_hash'] === Data::hash($context) && is_int($p['offering_id'] ?? null) && $p['offering_id'] > 0
            && is_int($p['approval_id'] ?? null) && $p['approval_id'] > 0 && ($p['preserve_status'] ?? null) === true
            && is_string($number) && trim($number) !== '' && $year && $p['year'] === $year.'-'.($year + 1)
            && in_array($p['semester_order'] ?? null, [1, 2], true)
            && ($course['course_id'] ?? null) === $context['course_id'] && ($target['course_id'] ?? null) === $context['course_id']
            && is_int($hours) && $hours > 0 && ($target['credit_hours'] ?? null) === $hours && ($target['is_active'] ?? null) === 1
            && ($course['credit_basis'] ?? null) === 'source_plan' && ($target['course_code'] ?? '') !== ''
            && is_array($course['plan_references'] ?? null) && $course['plan_references'] !== []
            && is_array($p['attempts'] ?? null) && array_is_list($p['attempts']) && count($p['attempts']) <= 2);
        $selected = $p['attempts'][0] ?? [];
        $cells = self::entry($selected);
        $code = $cells['E'] ?? '';
        $term = (string) $p['semester_order'];
        $mark = self::mark($cells['L'] ?? null);
        $expectedLabel = $mark < 50 ? 'راسب' : ($mark < 60 ? 'ناجح شرطي' : 'ناجح');
        self::check($selected['row'] === ($p['source_row'] ?? null) && $selected['digest'] === ($p['source_row_hash'] ?? null)
            && ($cells['M'] ?? null) === $expectedLabel && ($cells['P'] ?? null) === '1' && is_string($code) && $code !== ''
            && ($p['course_binding']['source'] ?? null) === $code && ($p['course_binding']['target'] ?? null) === $target['course_code']
            && is_int($p['course_binding']['authority_row'] ?? null) && $p['course_binding']['authority_row'] >= 2
            && ($p['course_binding']['course_hash'] ?? null) === Data::hash($course));
        $refs = [];
        foreach ($course['plan_references'] as $ref) {
            $row = $ref['row'] ?? null;
            self::check(is_int($row) && $row >= 2 && ! isset($refs[$row])
                && ($ref['sheet'] ?? null) === SharedExamWorkbookSource::PLAN_SHEET
                && ($ref['workbook_sha256'] ?? null) === $p['primary_source_sha256']
                && ($p['plan'][$row]['code'] ?? null) === $code && ($p['plan'][$row]['hours'] ?? null) === $hours);
            $refs[$row] = true;
        }
        self::check(count($p['plan']) === count($refs));
        foreach ($p['attempts'] as $index => $entry) {
            $a = self::entry($entry);
            self::check(($a['H'] ?? null) === $number && ($a['D'] ?? null) === $term && ($a['E'] ?? null) === $code
                && ($a['F'] ?? '') !== '' && ($a['G'] ?? null) === (string) $hours && ($a['R'] ?? null) === ($year + 1).'/'.$year
                && ($a['U'] ?? null) === null);
            if ($index > 0) {
                self::check($selected['row'] !== $entry['row'] && $a['F'] === $cells['F'] && ($a['P'] ?? null) === '2'
                    && in_array($mode, ['equivalence', 'supplementary_with_coursework'], true) && self::mark($a['L'] ?? null) < $mark);
            }
        }
        $primary = $p['primary'] ?? null;
        $main = $primary === null ? null : self::entry($primary);
        if ($main !== null) {
            self::check(($main['I'] ?? null) === $number && $main['B'] === $cells['R'] && $main['E'] === $term
                && $main['F'] === $code && $main['K'] === '-' && $main['R'] === 'غير متقدم');
            foreach (['N', 'O', 'P'] as $col) {
                self::check(($main[$col] ?? null) === null);
            }
        }
        $exam = $cw = null;
        $supplement = $p['supplementary'] ?? null;
        $blank = $main !== null && $main['L'] === '-' && ($main['M'] ?? null) === null;
        if ($mode === 'equivalence') {
            self::check($reg === 'registered' && $state === 'active' && $blank && $supplement === null
                && $cells['J'] === 'معادلة' && $cells['O'] === 'معادلة' && $cells['Q'] === null
                && $cells['K'] === $cells['L'] && $mark >= 50);
        } elseif ($mode === 'explicit_total') {
            self::check($reg === 'completed' && $state === 'dismissed' && $supplement === null && $cells['Q'] === null
                && $cells['J'] === '-' && $cells['K'] === $cells['L'] && $main !== null && $main['L'] === $cells['K']
                && ($main['M'] ?? null) === null && $mark < 50);
            $exam = $mark;
        } else {
            $s = self::entry($supplement ?? []);
            self::check($cells['Q'] === 'تكميلي' && $s['A'] === $term && $s['B'] === $code && $s['D'] === (string) $hours
                && $s['E'] === $cells['P'] && $s['F'] === $number && $s['C'] !== '');
            $exam = self::mark($s['J']);
            if ($mode === 'supplementary_total') {
                self::check($reg === 'registered' && $state === 'active' && $main !== null && $main['M'] === $s['J']
                    && $cells['J'] === '-' && $main['L'] === $cells['K'] && self::mark($cells['K']) < $exam && $exam === $mark);
            } elseif ($mode === 'supplementary_without_primary_row') {
                $cw = self::mark($cells['J']);
                self::check($reg === 'completed' && $state === 'active' && $main === null
                    && ($p['primary_rows_in_period'] ?? null) === 0 && ($p['primary_numeric_rows'] ?? null) === 0
                    && ($p['reconciliation'] ?? null) === SharedMarkImport::RECONCILIATION
                    && $s['C'] === $cells['F'] && $cw > 0 && self::mark($cells['K']) < $exam && $cw + $exam === $mark);
            } else {
                $cw = self::mark($cells['J']);
                self::check($mode === 'supplementary_with_coursework' && $reg === 'completed'
                    && (($state === 'frozen' && $main === null) || ($state === 'active' && $blank))
                    && ($cells['K'] === '-' || self::mark($cells['K']) <= $exam) && $cw + $exam === $mark);
            }
        }
        $values = ['coursework' => $cw, 'examinations' => $exam === null ? [] : [$supplement ? 'supplementary' : 'recorded_transcript' => $exam],
            'selected_examination_cache' => $exam, 'total' => $mark, 'recorded_outcome_label' => $expectedLabel,
            'outcome' => $mark < 50 ? 'راسب' : 'ناجح'];

        return ['context' => $context, 'secondary_supplement' => $p, 'source_reference' => ['sheet' => SharedMarkSupplementSource::SHEET,
            'row' => $p['source_row'], 'workbook_sha256' => $p['workbook_sha256']], 'source_row_hash' => $p['source_row_hash'],
            'source_values' => $values, 'target' => ['course_id' => $context['course_id'], 'course_code' => $target['course_code'],
                'credit_hours' => $hours, 'credit_basis' => 'source_plan', 'credit_source_sha256' => $p['primary_source_sha256'],
                'plan_references' => $course['plan_references']], 'coursework_cents' => $cw === null ? null : 100 * $cw,
            'examination_cents' => $exam === null ? null : 100 * $exam, 'total_cents' => 100 * $mark,
            'outcome' => $mark < 50 ? 'failed' : 'passed', 'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    }

    public static function valid(array $e): bool
    {
        try {
            $p = $e['secondary_supplement'] ?? [];
            $intent = self::intent($e['context'] ?? [], $p);
            $rebuilt = SharedExaminationOutcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], $e['result_status_id']);

            return Data::hash($e) === Data::hash($rebuilt);
        } catch (Throwable) {
            return false;
        }
    }

    public static function eligibilitySql(callable $j, callable $type, string $binding, string $rid, string $status): string
    {
        $p = fn ($key) => $j('secondary_supplement.'.$key);
        $cell = fn ($col) => $p('attempts[0].cells.'.$col);
        $mode = $p('mode');
        $cw = $j('coursework_cents');
        $exam = $j('examination_cents');
        $ct = $type('coursework_cents');
        $et = $type('examination_cents');
        $total = $j('total_cents');
        $sitting = $p('supplementary.cells.J');
        $state = $p('student_state');
        $main = fn ($col) => $p('primary.cells.'.$col);

        return '('.$j('contract')."='".self::CONTRACT."' AND ".$j('authority')."='".self::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::AUTHORITY."' AND ".$p('contract')."='".self::SOURCE."'".$binding
            .' AND '.$p('decision')."='".self::AUTHORITY."' AND ".$p('source_row_hash').'='.$j('source_row_hash')
            .' AND '.$p('attempts[0].digest').'='.$j('source_row_hash').' AND '.$p('attempts[0].row').'='.$p('source_row')
            .' AND '.$cell('H').'='.$p('student_number').' AND '.$cell('E').'='.$p('course_binding.source')
            .' AND '.$p('course_binding.target').'='.$j('target.course_code').' AND '.$cell('G').' = CAST('.$j('target.credit_hours').' AS CHAR)'
            .' AND '.$p('course_id').'='.$j('context.course_id').' AND '.$p('academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$p('academic_year_id').'='.$j('context.academic_year_id').' AND '.$p('semester_id').'='.$j('context.semester_id')
            .' AND '.$cell('D').' = CAST('.$p('semester_order').' AS CHAR)'.' AND '.$cell('P')."='1' AND ".$cell('L')."*100=$total"
            ." AND $status=CASE WHEN $total<5000 THEN 'failed' ELSE 'passed' END"
            .' AND '.$cell('M')."=CASE WHEN $total<5000 THEN 'راسب' WHEN $total<6000 THEN 'ناجح شرطي' ELSE 'ناجح' END"
            ." AND (($mode='equivalence' AND $state='active' AND $ct='NULL' AND $et='NULL' AND $total>=5000"
            .' AND '.$cell('J')."='معادلة' AND ".$cell('O')."='معادلة' AND ".$cell('K').'='.$cell('L').' AND '.$main('R')."='غير متقدم')"
            ." OR ($mode='explicit_total' AND $state='dismissed' AND $ct='NULL' AND $et='INTEGER' AND $total=$exam AND $total<5000"
            .' AND '.$cell('J')."='-' AND ".$cell('K').'='.$cell('L').' AND '.$main('L').'='.$cell('K').' AND '.$main('R')."='غير متقدم')"
            ." OR ($et='INTEGER' AND $exam BETWEEN 0 AND 10000 AND $sitting*100=$exam AND ".$cell('Q')."='تكميلي'"
            .' AND '.$p('supplementary.cells.F').'='.$cell('H').' AND '.$p('supplementary.cells.B').'='.$cell('E')
            .' AND '.$p('supplementary.cells.A').'='.$cell('D').' AND '.$p('supplementary.cells.E').'='.$cell('P')
            ." AND (($mode='supplementary_total' AND $state='active' AND $ct='NULL' AND $exam=$total"
            .' AND '.$cell('J')."='-' AND ".$main('M')."=$sitting AND ".$main('L').'='.$cell('K').' AND '.$main('R')."='غير متقدم')"
            ." OR ($mode='supplementary_without_primary_row' AND $state='active' AND $ct='INTEGER' AND $cw>0 AND $cw+$exam=$total"
            .' AND '.$p('registration_state')."='completed' AND ".$type('secondary_supplement.primary')."='NULL'"
            .' AND '.$p('reconciliation')."='".SharedMarkImport::RECONCILIATION."'"
            .' AND '.$p('primary_rows_in_period')."='0' AND ".$p('primary_numeric_rows')."='0'"
            .' AND '.$p('supplementary.cells.C').'='.$cell('F').' AND '.$cell('J')."*100=$cw AND ".$cell('K')."*100<$exam)"
            ." OR ($mode='supplementary_with_coursework' AND $ct='INTEGER' AND $cw BETWEEN 0 AND 10000 AND $cw+$exam=$total"
            .' AND '.$cell('J')."*100=$cw AND (($state='active' AND ".$main('R')."='غير متقدم') OR ($state='frozen' AND "
            .$type('secondary_supplement.primary')."='NULL'))))))"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hc WHERE hc.student_course_registration_id=$rid"
            .' AND hc.revision=(SELECT MAX(lc.revision) FROM '.HistoricalExamSchema::CREDITS." lc WHERE lc.student_course_registration_id=$rid)"
            .' AND hc.work_item_id=hso.work_item_id AND hc.credit_hours='.$j('target.credit_hours')
            .' AND hc.source_hash='.$j('source_reference.workbook_sha256')." AND hc.basis='reviewed_shared_source_plan'))";
    }
}
