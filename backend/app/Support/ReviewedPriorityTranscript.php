<?php

namespace App\Support;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource as Source;
use App\Services\TranscriptReplacement\TranscriptStudyPeriod;
use InvalidArgumentException;

/** An explicit, reviewed fallback when there is no primary source row for this attempt. */
final class ReviewedPriorityTranscript
{
    public const SOURCE = 'reviewed-transcript-gap.source.v1';

    public const CONTRACT = 'reviewed-transcript-gap.outcome.v1';

    public const AUTHORITY = 'primary-first-reviewed-transcript-only.v1';

    public static function intent(array $context, array $proof): array
    {
        return self::build($context, $proof, false);
    }

    /** Validate a proposed creation without inventing a registration ID for its evidence. */
    public static function checkCreation(array $context, array $proof): void
    {
        if (($proof['action'] ?? null) !== 'create' || ($context['registration_id'] ?? null) !== null) {
            throw new InvalidArgumentException('unexpected_priority_creation');
        }
        self::build($context, $proof, true);
    }

    private static function build(array $context, array $proof, bool $unbound): array
    {
        $cells = $proof['source_cells'] ?? [];
        $value = static fn (string $column) => $cells[$column]['value'] ?? null;
        $cw = ExamProjection::cents($value('J'));
        $exam = ExamProjection::cents($value('K'));
        $total = ExamProjection::cents($value('L'));
        $outcome = Source::outcome($value('M'));
        $term = TranscriptStudyPeriod::fromOrdinal($value('D'));
        $year = Data::year($value('R'));
        $entry = Data::year($value('S'));
        $course = $proof['approved_course'] ?? [];
        $expected = $course['expected'] ?? [];
        $hours = $course['credit_hours'] ?? null;
        $link = $proof['link'] ?? [];
        $reference = $proof['source_row'] ?? null;
        $basis = $course['credit_basis'] ?? null;
        foreach (['workbook_sha256', 'primary_source_sha256', 'primary_authority_hash', 'primary_rows_hash',
            'approved_selection_hash', 'review_hash', 'context_hash', 'source_row_hash'] as $name) {
            if (! is_string($proof[$name] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $proof[$name])) {
                throw new InvalidArgumentException('missing_priority_fingerprint');
            }
        }
        foreach (['student_id', 'academic_program_id', 'course_id', 'academic_year_id', 'semester_id', 'registration_id'] as $key) {
            if ($unbound && $key === 'registration_id' && ($proof[$key] ?? null) === null) {
                continue;
            }
            if (! is_int($context[$key] ?? null) || $context[$key] < 1 || ($proof[$key] ?? null) !== $context[$key]) {
                throw new InvalidArgumentException('invalid_priority_identity');
            }
        }
        if (($proof['contract'] ?? null) !== self::SOURCE || ($proof['decision'] ?? null) !== self::AUTHORITY
            || ($proof['primary_rows_in_period'] ?? null) !== 0 || ($proof['primary_numeric_rows'] ?? null) !== 0
            || ! is_array($cells) || ! is_int($reference) || $reference < 2 || ! Source::ordinary($cells)
            || Data::hash($cells) !== $proof['source_row_hash'] || Data::hash($context) !== $proof['context_hash']
            || ! is_int($proof['offering_id'] ?? null) || $proof['offering_id'] < 1
            || ! in_array($proof['action'] ?? null, ['restore', 'create', 'existing'], true)
            || ! in_array($proof['approval'] ?? null, ['approved', 'returned_for_correction'], true)
            || ! is_int($proof['approval_id'] ?? null) || $proof['approval_id'] < 1
            || (! $unbound && ! preg_match('/^[a-f0-9]{64}$/D', $proof['registration_hash'] ?? ''))
            || ($proof['student_number'] ?? '') === '' || SharedMarkAuthority::number($value('H')) !== $proof['student_number']
            || ! $year || ! $term || ! $entry || $entry + intdiv($term['ordinal_term'] - 1, 2) !== $year
            || ($proof['year'] ?? null) !== $year || ($proof['semester_order'] ?? null) !== $term['semester_in_study_year']
            || Data::text($value('Q')) !== '' || Data::text($value('U')) !== ''
            || ($course['course_id'] ?? null) !== $context['course_id'] || ($expected['course_id'] ?? null) !== $context['course_id']
            || ($expected['is_active'] ?? null) !== 1 || ($expected['credit_hours'] ?? null) !== $hours
            || ! is_int($hours) || $hours < 1 || ExamProjection::cents($value('G')) !== 100 * $hours
            || ! in_array($basis, ['source_plan', 'historical_snapshot'], true)
            || ! is_array($course['plan_references'] ?? null) || ($basis === 'source_plan') !== (bool) $course['plan_references']
            || ($link['target'] ?? '') === '' || $link['target'] !== ($expected['course_code'] ?? null)
            || ($link['source'] ?? '') === '' || $link['source'] !== mb_strtoupper(Data::text($value('E')))
            || ! match ($link['kind'] ?? '') {
                'exact' => $link['source'] === $link['target'],
                'prior_alias' => is_int($link['witness_registration'] ?? null) && $link['witness_registration'] > 0
                    && is_int($link['witness_row'] ?? null) && $link['witness_row'] >= 2,
                default => false,
            }) {
            throw new InvalidArgumentException('invalid_priority_source');
        }
        foreach ($course['plan_references'] as $ref) {
            if (($ref['workbook_sha256'] ?? null) !== $proof['primary_source_sha256']
                || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
                || ! is_int($ref['row'] ?? null) || $ref['row'] < 2) {
                throw new InvalidArgumentException('invalid_priority_plan');
            }
        }
        $parts = match ($proof['mode'] ?? '') {
            'standard' => $cw !== null && $exam !== null && $cw <= 4000 && $exam <= 6000 && $cw + $exam === $total,
            'alternate' => $cw !== null && $exam !== null && $cw > 4000 && $cw <= 6000 && $exam <= 4000 && $cw + $exam === $total,
            'single' => ($cw !== null && Data::text($value('K')) === '-' && $cw === $total)
                || ($exam !== null && Data::text($value('J')) === '-' && $exam === $total),
            default => false,
        };
        if (! $parts || $total === null || $total < 0 || $total > 10000 || ($cw ?? 0) < 0 || ($exam ?? 0) < 0
            || Data::text($value('M')) !== ($total < 5000 ? 'راسب' : ($total < 6000 ? 'ناجح شرطي' : 'ناجح'))) {
            throw new InvalidArgumentException('invalid_priority_total');
        }
        $values = ['coursework' => $value('J'), 'examinations' => ['recorded_transcript' => $value('K')],
            'selected_examination_cache' => $value('K'), 'total' => $value('L'),
            'recorded_outcome_label' => $value('M'), 'outcome' => $outcome === 'passed' ? 'ناجح' : 'راسب'];

        return ['context' => $context, 'secondary_supplement' => $proof,
            'source_reference' => ['sheet' => Source::SHEET, 'row' => $reference, 'workbook_sha256' => $proof['workbook_sha256']],
            'source_row_hash' => $proof['source_row_hash'], 'source_values' => $values,
            'target' => ['course_id' => $course['course_id'], 'course_code' => $link['target'], 'credit_hours' => $hours,
                'credit_basis' => $basis, 'credit_source_sha256' => $proof['primary_source_sha256'], 'plan_references' => $course['plan_references']],
            'total_cents' => $total, 'coursework_cents' => $cw, 'examination_cents' => $exam, 'outcome' => $outcome,
            'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    }

    public static function valid(array $e): bool
    {
        try {
            if (! isset($e['secondary_supplement'], $e['context'], $e['result_status_id'])) {
                return false;
            }
            $p = $e['secondary_supplement'];
            $intent = self::intent($e['context'], $p);
            $rebuilt = SharedExaminationOutcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], $e['result_status_id']);

            return Data::hash($rebuilt) === Data::hash($e);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function eligibilitySql(callable $j, callable $type, string $binding, string $registration, string $status): string
    {
        $p = fn ($key) => $j('secondary_supplement.'.$key);
        $cw = $j('coursework_cents');
        $exam = $j('examination_cents');
        $total = $j('total_cents');
        $a = $type('coursework_cents');
        $b = $type('examination_cents');
        $basis = $j('target.credit_basis');
        $mode = $p('mode');

        return '('.$j('contract')."='".self::CONTRACT."' AND ".$j('authority')."='".self::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::AUTHORITY."' AND ".$p('contract')."='".self::SOURCE."'".$binding
            .' AND '.$p('decision')."='".self::AUTHORITY."'"
            .' AND '.$type('secondary_supplement.primary_numeric_rows')."='INTEGER' AND ".$p('primary_numeric_rows').'=0'
            .' AND '.$type('secondary_supplement.primary_rows_in_period')."='INTEGER' AND ".$p('primary_rows_in_period').'=0'
            .' AND '.$p('source_row_hash').'='.$j('source_row_hash').' AND '.$p('course_id').'='.$j('context.course_id')
            .' AND '.$p('academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$p('academic_year_id').'='.$j('context.academic_year_id').' AND '.$p('semester_id').'='.$j('context.semester_id')
            .' AND '.$p('link.target').'='.$j('target.course_code').' AND '.$p('link.source').'=UPPER(TRIM('.$p('source_cells.E.value').'))'
            .' AND '.$p('approved_course.credit_hours').'='.$j('target.credit_hours')
            .' AND ROUND('.$p('source_cells.G.value').'*100)='.$j('target.credit_hours').'*100'
            .' AND ROUND('.$p('source_cells.L.value')."*100)=$total AND ".$p('source_cells.M.value')
            ."=CASE WHEN $total<5000 THEN 'راسب' WHEN $total<6000 THEN 'ناجح شرطي' ELSE 'ناجح' END"
            ." AND $status=CASE WHEN $total<5000 THEN 'failed' ELSE 'passed' END"
            ." AND (($a='INTEGER' AND $cw BETWEEN 0 AND 10000 AND ROUND(".$p('source_cells.J.value')."*100)=$cw) OR ($a='NULL' AND ".$p('source_cells.J.value')."='-'))"
            ." AND (($b='INTEGER' AND $exam BETWEEN 0 AND 10000 AND ROUND(".$p('source_cells.K.value')."*100)=$exam) OR ($b='NULL' AND ".$p('source_cells.K.value')."='-'))"
            ." AND (($a='INTEGER' AND $b='INTEGER' AND $cw+$exam=$total AND (($mode='standard' AND $cw<=4000 AND $exam<=6000)"
            ." OR ($mode='alternate' AND $cw>4000 AND $cw<=6000 AND $exam<=4000)))"
            ." OR ($mode='single' AND (($a='INTEGER' AND $b='NULL' AND $cw=$total) OR ($a='NULL' AND $b='INTEGER' AND $exam=$total))))"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hc WHERE hc.student_course_registration_id=$registration"
            .' AND hc.revision=(SELECT MAX(latest_credit.revision) FROM '.HistoricalExamSchema::CREDITS." latest_credit WHERE latest_credit.student_course_registration_id=$registration)"
            .' AND hc.work_item_id=hso.work_item_id AND hc.credit_hours='.$j('target.credit_hours')
            .' AND hc.source_hash='.$j('source_reference.workbook_sha256')
            ." AND (($basis='source_plan' AND hc.basis='reviewed_shared_source_plan') OR ($basis='historical_snapshot' AND hc.basis='reviewed_shared_historical_snapshot'))))";
    }
}
