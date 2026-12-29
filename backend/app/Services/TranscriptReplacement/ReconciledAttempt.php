<?php

namespace App\Services\TranscriptReplacement;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData as Data;
use App\Support\ReviewedPriorityTranscript;
use App\Support\ReviewedTranscriptResolution;
use App\Support\SharedExaminationOutcome as Outcome;
use InvalidArgumentException;

final class ReconciledAttempt
{
    /** Bind the generated registration ID only after the parent review has been verified. */
    public static function intent(array $p, int $registration, string $rowHash, string $reviewHash): array
    {
        $c = $p['context'];
        $create = $c['registration_id'] === null;
        $equivalence = $p['contract'] === Outcome::EQUIVALENCE_SOURCE;
        if ($registration < 1 || $p['reconciliation'] !== SharedMarkImport::RECONCILIATION
            || ($p['student_state'] ?? null) !== 'active' || ($p['preserve_status'] ?? null) !== true
            || ($create && (! $equivalence || $p['registration_state'] !== 'completed' || $p['approval'] !== 'approved'))
            || (! $create && ($c['registration_id'] !== $registration || $p['registration_hash'] !== $rowHash
                || $p['approval'] !== 'returned_for_correction'))
            || ! preg_match('/^[a-f0-9]{64}$/D', $rowHash) || ! preg_match('/^[a-f0-9]{64}$/D', $reviewHash)) {
            throw new InvalidArgumentException('invalid_reconciled_attempt');
        }
        unset($p['context']);
        $c['registration_id'] = $registration;
        $p = array_merge($p, $c, ['context_hash' => Data::hash($c), 'registration_hash' => $rowHash, 'review_hash' => $reviewHash]);
        if ($equivalence) {
            return self::equivalence($c, $p);
        }
        if ($p['contract'] === ReviewedTranscriptResolution::SOURCE && $p['mode'] === 'supplementary_without_primary_row') {
            return ReviewedTranscriptResolution::intent($c, $p);
        }
        if ($p['contract'] !== ReviewedPriorityTranscript::SOURCE || $p['action'] !== 'existing' || $p['link']['kind'] !== 'exact') {
            throw new InvalidArgumentException('invalid_reconciled_source');
        }
        $intent = ReviewedPriorityTranscript::intent($c, $p);
        $later = $p['later_attempt'] ?? null;
        $cells = $p['source_cells'];
        if ($later !== null) {
            $other = $later['cells'];
            $next = static fn ($col) => $other[$col]['value'] ?? null;
            if ($later['year'] <= $p['year'] || $later['year'] !== Data::year($next('R'))
                || $later['id'] === $registration || $later['row'] === $p['source_row']
                || $next('H') !== $p['student_number'] || $next('E') !== $p['link']['source']
                || $next('D') !== $cells['D']['value'] || Data::text($next('P')) !== '1' || Data::text($cells['P']['value']) !== '2'
                || ExamProjection::cents($next('L')) !== 100 * $later['mark'] || $later['mark'] < 0
                || $intent['total_cents'] <= $later['mark'] * 100 || $intent['outcome'] !== 'failed'
                || Data::text($next('M')) !== 'راسب') {
                throw new InvalidArgumentException('invalid_reconciled_periods');
            }
        } elseif (Data::text($cells['P']['value']) !== '1') {
            throw new InvalidArgumentException('missing_reconciled_period');
        }

        return $intent;
    }

    private static function equivalence(array $context, array $p): array
    {
        $link = $p['approved_course'];
        $value = static fn ($column) => $p['source_cells'][$column]['value'] ?? null;
        $values = ['coursework' => null, 'examinations' => [], 'selected_examination_cache' => null,
            'total' => $value('L'), 'outcome' => 'ناجح', 'recorded_outcome_label' => $value('M')];
        $intent = ['context' => $context, 'secondary_supplement' => $p,
            'source_reference' => ['sheet' => SharedMarkSupplementSource::SHEET, 'row' => $p['source_row'], 'workbook_sha256' => $p['workbook_sha256']],
            'source_row_hash' => $p['source_row_hash'], 'source_values' => $values,
            'target' => ['course_id' => $context['course_id'], 'course_code' => $link['expected']['course_code'],
                'credit_hours' => $link['credit_hours'], 'credit_basis' => 'source_plan', 'credit_source_sha256' => $p['primary_source_sha256'],
                'plan_references' => $link['plan_references']],
            'coursework_cents' => null, 'examination_cents' => null, 'total_cents' => ExamProjection::cents($value('L')),
            'outcome' => 'passed', 'examination_evidence' => Outcome::inspectExamination($values)['basis']];
        if (! Outcome::validEquivalenceSource(Outcome::evidence($intent, $p['approved_selection_hash'], $p['review_hash'], 1))) {
            throw new InvalidArgumentException('invalid_reconciled_equivalence');
        }

        return $intent;
    }
}
