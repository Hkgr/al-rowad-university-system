<?php

namespace App\Support;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Services\TranscriptReplacement\TranscriptStudyPeriod;

/** A reviewed enrolment-year attempt. Status is evidence at review, never a claim about exam day. */
final class ReviewedTranscriptHistory
{
    public const SOURCE = 'reviewed-nonactive-transcript.source.v1';
    public const CONTRACT = 'shared-nonactive-transcript.v1';
    public const AUTHORITY = 'explicit-historical-transcript-preserve-student-status.v1';
    public const STATES = ['frozen', 'dismissed', 'deceased'];

    /** Only the reviewed transcript provides marks. The primary workbook supplies plan credits. */
    public static function intent(array $context, array $proof): array
    {
        $course = $proof['approved_course'];
        $cells = $proof['attempts'][$proof['source_row']]['cells'];
        $value = fn (string $key) => $cells[$key]['value'] ?? null;
        $outcome = SharedMarkSupplementSource::outcome($value('M'));
        $values = ['coursework' => $value('J'), 'examinations' => ['recorded_transcript' => $value('K')],
            'selected_examination_cache' => $value('K'), 'total' => $value('L'), 'recorded_outcome_label' => $value('M'),
            'outcome' => $outcome === 'passed' ? 'ناجح' : 'راسب'];

        return ['context' => $context, 'secondary_supplement' => $proof,
            'source_reference' => ['sheet' => SharedMarkSupplementSource::SHEET, 'row' => $proof['source_row'],
                'workbook_sha256' => $proof['workbook_sha256']],
            'source_row_hash' => Data::hash($cells), 'source_values' => $values,
            'target' => ['course_id' => $course['course_id'], 'course_code' => $course['expected']['course_code'],
                'credit_hours' => $course['credit_hours'], 'credit_basis' => 'source_plan',
                'credit_source_sha256' => $proof['primary_source_sha256'], 'plan_references' => $course['plan_references']],
            'coursework_cents' => ExamProjection::cents($value('J')), 'examination_cents' => ExamProjection::cents($value('K')),
            'total_cents' => ExamProjection::cents($value('L')), 'outcome' => $outcome,
            'examination_evidence' => SharedExaminationOutcome::inspectExamination($values)['basis']];
    }

    /** Validate the same evidence before insert and on subsequent reads, independent of today's student status. */
    public static function valid(array $e): bool
    {
        $p = $e['secondary_supplement'] ?? [];
        $context = $e['context'] ?? [];
        $course = $p['approved_course'] ?? [];
        $expected = $course['expected'] ?? [];
        $hours = $course['credit_hours'] ?? null;
        $row = $p['source_row'] ?? null;
        if (($e['contract'] ?? null) !== self::CONTRACT || ($p['contract'] ?? null) !== self::SOURCE
            || ($p['decision'] ?? null) !== self::AUTHORITY || !in_array($p['student_status'] ?? null, self::STATES, true)
            || ($p['registration_status'] ?? null) !== 'completed' || ($p['preserve_status'] ?? null) !== true
            || !is_string($p['student_number'] ?? null) || $p['student_number'] === ''
            || !is_int($p['offering_id'] ?? null) || $p['offering_id'] < 1
            || !is_int($row) || $row < 2 || !is_array($p['attempts'][$row]['cells'] ?? null)
            || !is_int($hours) || $hours < 1 || ($expected['credit_hours'] ?? null) !== $hours
            || ($expected['is_active'] ?? null) !== 1 || ($course['credit_basis'] ?? null) !== 'source_plan'
            || ($expected['course_code'] ?? '') === '' || ($expected['course_id'] ?? null) !== ($context['course_id'] ?? null)
            || ($course['course_id'] ?? null) !== ($context['course_id'] ?? null)
            || !is_array($context) || !is_array($p['attempts'] ?? null) || !is_array($p['plan_evidence'] ?? null)
            || !is_array($course['plan_references'] ?? null) || $course['plan_references'] === []
            || ($p['review_hash'] ?? null) !== ($e['review_hash'] ?? null)
            || ($p['approved_selection_hash'] ?? null) !== ($e['bundle_hash'] ?? null)) {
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
            'registration_status' => $p['registration_status'], 'student_status' => $p['student_status'], 'course' => $expected]);
        if (($p['existing_attempt_evidence_hash'] ?? null) !== $binding
            || !is_string($p['enrollment_date'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $p['enrollment_date'])) {
            return false;
        }
        $code = $p['source_code'] ?? '';
        if (!is_string($code) || $code === '' || !self::planMatches($p, $code, $hours)) {
            return false;
        }
        $top = ExamProjection::cents($p['attempts'][$row]['cells']['L']['value'] ?? null);
        if ($top === null || $top < 0 || $top > 10000) {
            return false;
        }
        foreach ($p['attempts'] as $n => $attempt) {
            $cells = $attempt['cells'] ?? [];
            if (!is_int($n) || $n < 2 || !is_array($cells) || Data::hash($cells) !== ($attempt['row_hash'] ?? null)
                || !self::attemptMatches($cells, $p, $n === $row, $top)) {
                return false;
            }
        }
        $intent = self::intent($context, $p);
        foreach (['target', 'source_reference', 'source_row_hash', 'source_values', 'coursework_cents', 'examination_cents',
            'examination_evidence', 'total_cents'] as $field) {
            if (!array_key_exists($field, $e) || Data::hash($intent[$field]) !== Data::hash($e[$field])) {
                return false;
            }
        }

        return $intent['outcome'] !== null && $intent['outcome'] === ($e['canonical_outcome'] ?? null);
    }

    private static function planMatches(array $p, string $code, int $hours): bool
    {
        $seen = [];
        foreach ($p['approved_course']['plan_references'] as $ref) {
            $n = $ref['row'] ?? null;
            if (!is_int($n) || $n < 2 || isset($seen[$n]) || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
                || ($ref['workbook_sha256'] ?? null) !== $p['primary_source_sha256']) {
                return false;
            }
            $seen[$n] = true;
            $plan = $p['plan_evidence'][$n] ?? [];
            $cells = $plan['cells'] ?? [];
            if (Data::hash($cells) !== ($plan['row_hash'] ?? null)
                || SharedMarkAuthority::number($cells['C']['value'] ?? null) !== $code
                || ExamProjection::cents($cells['G']['value'] ?? null) !== 100 * $hours) {
                return false;
            }
        }

        return count($seen) === count($p['plan_evidence']);
    }

    private static function attemptMatches(array $cells, array $p, bool $selected, int $top): bool
    {
        $v = fn (string $col) => $cells[$col]['value'] ?? null;
        $year = Data::year($v('R'));
        $period = TranscriptStudyPeriod::fromOrdinal($v('D'));
        if ($year === null || $year.'-'.($year + 1) !== ($p['year'] ?? null)
            || $period === null || $period['study_year'] !== 1 || $period['ordinal_term'] !== ($p['semester_order'] ?? null)
            || SharedMarkAuthority::number($v('H')) !== $p['student_number']
            || SharedMarkAuthority::number($v('E')) !== $p['source_code'] || Data::text($v('F')) === ''
            || ExamProjection::cents($v('G')) !== 100 * $p['approved_course']['credit_hours']
            || Data::text($v('Q')) !== '' || !SharedMarkSupplementSource::ordinary($cells)) {
            return false;
        }
        if (!$selected && $v('L') === '-') {
            return $v('J') === '-' && $v('K') === '-' && $v('M') === '-';
        }
        $cw = ExamProjection::cents($v('J'));
        $exam = ExamProjection::cents($v('K'));
        $total = ExamProjection::cents($v('L'));
        $outcome = SharedMarkSupplementSource::outcome($v('M'));
        if ($cw === null || $cw < 0 || $total === null || $total < 0 || (!$selected && $total >= $top) || !$outcome) {
            return false;
        }

        // A dash preserves an unknown exam. Even zero must be separately recorded in the total column.
        return $v('K') === '-'
            ? $exam === null && $cw === $total && $outcome === 'failed'
            : $exam !== null && $exam >= 0 && $cw + $exam === $total;
    }
}
