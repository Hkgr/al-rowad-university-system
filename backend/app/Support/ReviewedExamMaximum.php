<?php

namespace App\Support;

use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use InvalidArgumentException;
use Throwable;

/**
 * An explicit decision on an existing historical attempt, never an import fallback.
 * A MAX cache of zero is not a sitting. Keep the unmodified label and cells in the proof.
 */
final class ReviewedExamMaximum
{
    public const SOURCE = 'reviewed-primary-exam-maximum.source.v1';

    public const CONTRACT = 'reviewed-primary-exam-maximum.outcome.v1';

    public const AUTHORITY = 'confirmed-highest-recorded-exam-without-coursework.v1';

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw new InvalidArgumentException('invalid_reviewed_exam_maximum');
        }
    }

    public static function intent(array $context, array $p): array
    {
        foreach (['student_id', 'registration_id', 'course_id', 'academic_program_id', 'academic_year_id', 'semester_id'] as $key) {
            self::check(is_int($context[$key] ?? null) && $context[$key] > 0 && ($p[$key] ?? null) === $context[$key]);
        }
        foreach (['workbook_sha256', 'primary_source_sha256', 'primary_authority_hash', 'registration_hash', 'review_hash',
            'approved_selection_hash', 'source_row_hash', 'evidence_review_hash', 'primary_rows_hash'] as $key) {
            self::check(is_string($p[$key] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $p[$key]) === 1);
        }
        $year = Data::year($p['year'] ?? '');
        self::check(($p['contract'] ?? null) === self::SOURCE && ($p['decision'] ?? null) === self::AUTHORITY
            && ($p['context_hash'] ?? null) === Data::hash($context) && ($p['preserve_status'] ?? null) === true
            && (in_array($p['student_state'] ?? null, ['active', 'frozen'], true))
            && in_array($p['registration_state'] ?? null, ['registered', 'completed'], true)
            && ($p['student_state'] === 'active' || $p['registration_state'] === 'completed')
            && is_int($p['offering_id'] ?? null) && $p['offering_id'] > 0 && is_int($p['approval_id'] ?? null) && $p['approval_id'] > 0
            && $year && $p['year'] === $year.'-'.($year + 1) && in_array($p['semester_order'] ?? null, [1, 2], true)
            && is_string($p['student_number'] ?? null) && trim($p['student_number']) !== '');

        $cells = $p['cells'] ?? [];
        $course = $p['approved_course'] ?? [];
        $target = $course['expected'] ?? [];
        $hours = $course['credit_hours'] ?? null;
        $binding = $p['course_binding'] ?? [];
        self::check(is_int($p['source_row'] ?? null) && $p['source_row'] >= 2 && Data::hash($cells) === $p['source_row_hash']
            && ($cells['I'] ?? null) === $p['student_number'] && ($cells['B'] ?? null) === ($year + 1).'/'.$year
            && ($cells['E'] ?? null) === (string) $p['semester_order'] && ($cells['G'] ?? null) === (string) $hours
            && ($cells['D'] ?? '') !== '' && ($cells['H'] ?? '') !== '' && ($cells['F'] ?? '') !== ''
            && ($cells['K'] ?? null) === '-' && ($cells['R'] ?? null) === 'غير متقدم'
            && in_array($cells['S'] ?? null, ['غير متقدم', 'راسب'], true)
            && ($course['course_id'] ?? null) === $context['course_id'] && ($target['course_id'] ?? null) === $context['course_id']
            && ($course['credit_basis'] ?? null) === 'source_plan' && ($target['is_active'] ?? null) === 1
            && is_int($hours) && $hours > 0 && ($target['credit_hours'] ?? null) === $hours
            && ($binding['source'] ?? null) === $cells['F'] && ($target['course_code'] ?? '') !== ''
            && ($binding['target'] ?? null) === $target['course_code'] && ($binding['course_hash'] ?? null) === Data::hash($course)
            && is_int($binding['authority_row'] ?? null) && $binding['authority_row'] >= 2
            && is_array($course['plan_references'] ?? null) && $course['plan_references'] !== []);
        $seen = [];
        foreach ($course['plan_references'] as $ref) {
            $r = $ref['row'] ?? null;
            self::check(is_int($r) && $r >= 2 && ! isset($seen[$r]) && ($ref['sheet'] ?? null) === SharedExamWorkbookSource::PLAN_SHEET
                && ($ref['workbook_sha256'] ?? null) === $p['primary_source_sha256']
                && ($p['plan'][$r]['code'] ?? null) === $cells['F'] && ($p['plan'][$r]['hours'] ?? null) === $hours);
            $seen[$r] = true;
        }
        self::check(count($seen) === count($p['plan']));

        // This contract covers only reviewed below-pass marks with no further sitting.
        $sittings = [];
        foreach (['L' => 'regular', 'M' => 'supplementary'] as $col => $name) {
            self::check(array_key_exists($col, $cells));
            $value = $cells[$col];
            if ($value === ($col === 'L' ? '-' : null)) {
                continue;
            }
            self::check(is_string($value) && preg_match('/^(?:0|[1-9]|[1-4][0-9])$/D', $value) === 1);
            $sittings[$name] = (int) $value;
        }
        foreach (['N', 'O', 'P'] as $col) {
            self::check(array_key_exists($col, $cells) && $cells[$col] === null);
        }
        self::check($sittings !== [] && ($cells['Q'] ?? null) === (string) max($sittings));
        $mark = max($sittings);
        $values = ['coursework' => null, 'examinations' => $sittings, 'selected_examination_cache' => $mark,
            'total' => $mark, 'outcome' => 'راسب', 'recorded_outcome_label' => $cells['S'], 'recorded_total' => $cells['R']];

        return ['context' => $context, 'secondary_supplement' => $p, 'source_reference' => ['sheet' => SharedExamWorkbookSource::MARKS_SHEET,
            'row' => $p['source_row'], 'workbook_sha256' => $p['workbook_sha256']], 'source_row_hash' => $p['source_row_hash'],
            'source_values' => $values, 'target' => ['course_id' => $context['course_id'], 'course_code' => $target['course_code'],
                'credit_hours' => $hours, 'credit_basis' => 'source_plan', 'credit_source_sha256' => $p['primary_source_sha256'],
                'plan_references' => $course['plan_references']], 'coursework_cents' => null,
            'examination_cents' => 100 * $mark, 'total_cents' => 100 * $mark, 'outcome' => 'failed',
            'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    }

    public static function valid(array $e): bool
    {
        try {
            $p = $e['secondary_supplement'] ?? [];
            $intent = self::intent($e['context'] ?? [], $p);
            $proof = SharedExaminationOutcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], $e['result_status_id']);

            return Data::hash($proof) === Data::hash($e);
        } catch (Throwable) {
            return false;
        }
    }

    public static function eligibilitySql(callable $j, callable $type, string $binding, string $rid, string $status): string
    {
        $p = fn ($key) => $j('secondary_supplement.'.$key);
        $cell = fn ($key) => $p('cells.'.$key);
        $cellType = fn ($key) => $type('secondary_supplement.cells.'.$key);
        $total = $j('total_cents');
        $valid = fn ($x) => "($x IN (".implode(',', array_map(fn ($v) => "'$v'", range(0, 49))).'))';
        $regular = $cell('L');
        $extra = $cell('M');
        $maximum = $cell('Q');
        $none = $cellType('M')."='NULL'";

        return '('.$j('contract')."='".self::CONTRACT."' AND ".$j('authority')."='".self::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::AUTHORITY."' AND ".$j('source_exception')."='".self::AUTHORITY."'"
            .' AND '.$j('source_reference.sheet')."='".SharedExamWorkbookSource::MARKS_SHEET."'".$binding
            .' AND '.$p('contract')."='".self::SOURCE."' AND ".$p('decision')."='".self::AUTHORITY."'"
            .' AND '.$p('source_row_hash').'='.$j('source_row_hash').' AND '.$p('student_number').'='.$cell('I')
            .' AND '.$cell('F').'='.$p('course_binding.source').' AND '.$p('course_binding.target').'='.$j('target.course_code')
            .' AND '.$cell('E').' = CAST('.$p('semester_order').' AS CHAR) AND '.$cell('G').' = CAST('.$j('target.credit_hours').' AS CHAR)'
            .' AND '.$p('course_id').'='.$j('context.course_id').' AND '.$p('academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$p('academic_year_id').'='.$j('context.academic_year_id').' AND '.$p('semester_id').'='.$j('context.semester_id')
            .' AND '.$type('coursework_cents')."='NULL' AND ".$type('examination_cents')."='INTEGER'"
            .' AND '.$j('examination_cents')."=$total AND $status='failed' AND $total BETWEEN 0 AND 4900"
            .' AND '.$cell('K')."='-' AND ".$cell('R')."='غير متقدم' AND ".$cell('S')." IN ('راسب','غير متقدم')"
            .' AND '.$cellType('N')."='NULL' AND ".$cellType('O')."='NULL' AND ".$cellType('P')."='NULL'"
            ." AND ($regular='-' OR ".$valid($regular).") AND ($none OR ".$valid($extra).')'
            .' AND '.$valid($maximum)." AND $maximum*100=$total"
            ." AND (($regular=$maximum AND ($none OR $extra*1<=$maximum*1))"
            ." OR ($extra=$maximum AND ($regular='-' OR $regular*1<=$maximum*1)))"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hc WHERE hc.student_course_registration_id=$rid"
            .' AND hc.revision=(SELECT MAX(lc.revision) FROM '.HistoricalExamSchema::CREDITS." lc WHERE lc.student_course_registration_id=$rid)"
            .' AND hc.work_item_id=hso.work_item_id AND hc.credit_hours='.$j('target.credit_hours')
            .' AND hc.source_hash='.$j('source_reference.workbook_sha256')." AND hc.basis='reviewed_shared_source_plan'))";
    }
}
