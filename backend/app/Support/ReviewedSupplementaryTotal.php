<?php

namespace App\Support;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Services\TranscriptReplacement\TranscriptStudyPeriod;

/** Historical transcript only. K is the ordinary sitting, L the separately attested supplementary total. */
final class ReviewedSupplementaryTotal
{
    public const SOURCE = 'reviewed-supplementary-transcript.source.v1';
    public const CONTRACT = 'shared-supplementary-transcript.v1';
    public const AUTHORITY = 'explicit-supplementary-total-and-transcript-outcome.v1';

    public static function intent(array $context, array $proof): array
    {
        $course = $proof['approved_course'];
        $cell = fn (string $key) => $proof['source_cells'][$key]['value'] ?? null;
        $outcome = SharedMarkSupplementSource::outcome($cell('M'));
        $values = ['coursework' => $cell('J'), 'examinations' => ['recorded_transcript' => $cell('K')],
            'selected_examination_cache' => $cell('K'), 'supplementary_total' => $cell('L'),
            'total' => $cell('L'), 'recorded_outcome_label' => $cell('M'), 'outcome' => $outcome === 'passed' ? 'ناجح' : 'راسب'];

        return ['context' => $context, 'secondary_supplement' => $proof,
            'source_reference' => ['sheet' => SharedMarkSupplementSource::SHEET, 'row' => $proof['source_row'],
                'workbook_sha256' => $proof['workbook_sha256']],
            'source_row_hash' => Data::hash($proof['source_cells']), 'source_values' => $values,
            'target' => ['course_id' => $course['course_id'], 'course_code' => $course['expected']['course_code'],
                'credit_hours' => $course['credit_hours'], 'credit_basis' => 'source_plan',
                'credit_source_sha256' => $proof['primary_source_sha256'], 'plan_references' => $course['plan_references']],
            'coursework_cents' => null, 'examination_cents' => ExamProjection::cents($cell('K')),
            'total_cents' => ExamProjection::cents($cell('L')), 'outcome' => $outcome,
            'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    }

    /** Rebuild from both immutable rows. Never infer coursework from the difference. */
    public static function valid(array $e): bool
    {
        $p = $e['secondary_supplement'] ?? [];
        $context = $e['context'] ?? [];
        $course = $p['approved_course'] ?? [];
        $expected = $course['expected'] ?? [];
        $hours = $course['credit_hours'] ?? null;
        $code = $expected['course_code'] ?? null;
        if (($e['contract'] ?? null) !== self::CONTRACT || ($p['contract'] ?? null) !== self::SOURCE
            || ($p['decision'] ?? null) !== self::AUTHORITY || ($p['registration_status'] ?? null) !== 'registered'
            || ($p['student_status'] ?? null) !== 'active' || !is_string($p['student_number'] ?? null) || $p['student_number'] === ''
            || !is_int($p['offering_id'] ?? null) || $p['offering_id'] < 1 || !is_array($context)
            || !is_int($p['source_row'] ?? null) || $p['source_row'] < 2 || !is_array($p['source_cells'] ?? null)
            || !is_int($hours) || $hours < 1 || ($expected['credit_hours'] ?? null) !== $hours
            || ($expected['is_active'] ?? null) !== 1 || ($course['credit_basis'] ?? null) !== 'source_plan'
            || !is_string($code) || $code === '' || ($expected['course_id'] ?? null) !== ($context['course_id'] ?? null)
            || ($course['course_id'] ?? null) !== ($context['course_id'] ?? null)
            || !is_int($e['result_status_id'] ?? null) || $e['result_status_id'] < 1) {
            return false;
        }
        foreach (['registration_id', 'student_id', 'course_id', 'academic_program_id', 'academic_year_id', 'semester_id'] as $field) {
            if (!is_int($p[$field] ?? null) || $p[$field] < 1 || $p[$field] !== ($context[$field] ?? null)) {
                return false;
            }
        }
        foreach (['workbook_sha256', 'primary_source_sha256', 'primary_authority_hash', 'review_hash', 'approved_selection_hash'] as $field) {
            if (!is_string($p[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $p[$field])) {
                return false;
            }
        }
        $binding = Data::hash(['context' => $context, 'course_offering_id' => $p['offering_id'],
            'registration_status' => 'registered', 'student_status' => 'active', 'course' => $expected]);
        if (($p['existing_attempt_evidence_hash'] ?? null) !== $binding || $p['workbook_sha256'] === $p['primary_source_sha256']
            || !self::matchingSources($p, $code, $hours)) {
            return false;
        }
        $rebuilt = SharedExaminationOutcome::evidence(self::intent($context, $p),
            $p['approved_selection_hash'], $p['review_hash'], $e['result_status_id']);

        return Data::hash($rebuilt) === Data::hash($e);
    }

    private static function matchingSources(array $p, string $code, int $hours): bool
    {
        foreach (['primary_evidence' => SharedExamWorkbookSource::MARKS_SHEET, 'plan_evidence' => SharedExamWorkbookSource::PLAN_SHEET] as $key => $sheet) {
            $row = $p[$key] ?? [];
            $ref = $row['reference'] ?? [];
            if (($ref['sheet'] ?? null) !== $sheet || ($ref['workbook_sha256'] ?? null) !== $p['primary_source_sha256']
                || !is_int($ref['row'] ?? null) || $ref['row'] < 2 || !is_array($row['values'] ?? null)
                || Data::hash($row['values']) !== ($row['row_hash'] ?? null)) {
                return false;
            }
        }
        $plan = $p['plan_evidence'];
        $a = fn ($key) => $p['primary_evidence']['values'][$key]['value'] ?? null;
        $t = fn ($key) => $p['source_cells'][$key]['value'] ?? null;
        $year = Data::year($t('R'));
        $period = TranscriptStudyPeriod::fromOrdinal($t('D'));
        $ordinary = ExamProjection::cents($t('K'));
        $total = ExamProjection::cents($t('L'));
        $name = Data::text($p['approved_course']['expected']['course_name'] ?? null);
        if (Data::hash($p['approved_course']['plan_references'] ?? []) !== Data::hash([$plan['reference']])
            || SharedMarkAuthority::number($plan['values']['C']['value'] ?? null) !== $code
            || ExamProjection::cents($plan['values']['G']['value'] ?? null) !== $hours * 100
            || $year === null || Data::year($a('B')) !== $year || $year.'-'.($year + 1) !== ($p['year'] ?? null)
            || $period === null || $period !== TranscriptStudyPeriod::fromOrdinal($a('E'))
            || $period['semester_in_study_year'] !== ($p['semester_order'] ?? null)
            || $a('I') !== $p['student_number'] || $t('H') !== $p['student_number']
            || SharedMarkAuthority::number($p['student_number']) !== $p['student_number']
            || $a('F') !== $code || $t('E') !== $code
            || $name === '' || Data::text($t('F')) !== $name || Data::text($a('H')) !== $name
            || ExamProjection::cents($a('G')) !== $hours * 100 || ExamProjection::cents($t('G')) !== $hours * 100) {
            return false;
        }

        return $a('K') === '-' && $t('J') === '-' && Data::text($a('R')) === 'غير متقدم' && Data::text($a('S')) === 'ناجح'
            && $t('Q') === 'تكميلي' && $t('O') === 'T' && $t('P') === '1'
            && $ordinary !== null && $ordinary >= 0 && $total !== null && $total > $ordinary && $total <= 10000
            && ExamProjection::cents($a('L')) === $ordinary && ExamProjection::cents($a('M')) === $total
            && ExamProjection::cents($a('Q')) === $total && $a('N') === null && $a('O') === null && $a('P') === null
            && $t('M') === ($total < 5000 ? 'راسب' : ($total < 6000 ? 'ناجح شرطي' : 'ناجح'));
    }

    /** Mirror the two distinct marks and the credited attempt in official read projections. */
    public static function eligibilitySql(callable $j, callable $type, string $binding, string $registration, string $status): string
    {
        $p = fn ($key) => $j('secondary_supplement.'.$key);
        $t = fn ($key) => $p("source_cells.$key.value");
        $a = fn ($key) => $p("primary_evidence.values.$key.value");
        $total = $j('total_cents');
        $regular = $j('examination_cents');

        return '('.$j('contract')."='".self::CONTRACT."' AND ".$j('authority')."='".self::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::AUTHORITY."' AND ".$p('contract')."='".self::SOURCE."'"
            .$binding.' AND '.$p('decision')."='".self::AUTHORITY."'"
            .' AND '.$p('registration_status')."='registered' AND ".$p('student_status')."='active'"
            .' AND '.$p('course_id').'='.$j('context.course_id').' AND '.$p('academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$p('academic_year_id').'='.$j('context.academic_year_id').' AND '.$p('semester_id').'='.$j('context.semester_id')
            .' AND '.$p('approved_course.course_id').'='.$j('context.course_id')
            .' AND '.$p('approved_course.expected.course_code').'='.$j('target.course_code')
            .' AND '.$j('target.credit_hours').'>0 AND '.$j('target.credit_hours').'='.$p('approved_course.credit_hours')
            .' AND '.$type('coursework_cents')."='NULL' AND ".$type('examination_cents')."='INTEGER'"
            ." AND $regular>=0 AND CAST($regular AS DECIMAL(12,0))<CAST($total AS DECIMAL(12,0))"
            .' AND '.$t('J')."='-' AND ".$a('K')."='-' AND ".$t('Q')."='تكميلي' AND ".$t('O')."='T' AND ".$t('P')."='1'"
            .' AND '.$a('F').'='.$t('E').' AND '.$t('E').'='.$j('target.course_code')
            .' AND '.$a('I').'='.$t('H').' AND '.$t('H').'='.$p('student_number')
            .' AND TRIM('.$a('R').")='غير متقدم' AND TRIM(".$a('S').")='ناجح'"
            .' AND '.$p('primary_evidence.reference.sheet')."='".SharedExamWorkbookSource::MARKS_SHEET."'"
            .' AND '.$p('primary_evidence.reference.workbook_sha256').'='.$p('primary_source_sha256')
            .' AND '.$p('plan_evidence.reference.sheet')."='".SharedExamWorkbookSource::PLAN_SHEET."'"
            .' AND '.$p('plan_evidence.reference.workbook_sha256').'='.$p('primary_source_sha256')
            .' AND '.$p('plan_evidence.values.C.value').'='.$j('target.course_code')
            .' AND CAST('.$p('plan_evidence.values.G.value').' AS DECIMAL(12,2))='.$j('target.credit_hours')
            .' AND '.$j('source_values.coursework')."='-' AND ".$j('source_values.selected_examination_cache').'='.$t('K')
            .' AND '.$j('source_values.total').'='.$t('L')
            .' AND '.$t('K')." NOT IN ('','-','null') AND ".$a('L')." NOT IN ('','-','null')"
            .' AND ROUND('.$a('L')."*100)=$regular AND ROUND(".$t('K')."*100)=$regular"
            .' AND ROUND('.$a('M')."*100)=$total AND ROUND(".$a('Q')."*100)=$total AND ROUND(".$t('L')."*100)=$total"
            .' AND ROUND('.$j('source_values.supplementary_total')."*100)=$total"
            .' AND '.$t('M').'='.$j('source_values.recorded_outcome_label')
            ." AND (($status='failed' AND $total<5000 AND ".$t('M')."='راسب')"
            ." OR ($status='passed' AND $total BETWEEN 5000 AND 5999 AND ".$t('M')."='ناجح شرطي')"
            ." OR ($status='passed' AND $total>=6000 AND ".$t('M')."='ناجح'))"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hec WHERE hec.student_course_registration_id=$registration"
            .' AND hec.revision=(SELECT MAX(lc.revision) FROM '.HistoricalExamSchema::CREDITS." lc WHERE lc.student_course_registration_id=$registration)"
            ." AND hec.basis='reviewed_shared_source_plan' AND hec.work_item_id=hso.work_item_id"
            .' AND hec.credit_hours='.$j('target.credit_hours').' AND hec.source_hash='.$j('source_reference.workbook_sha256').'))';
    }
}
