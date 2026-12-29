<?php

namespace App\Support;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Services\TranscriptReplacement\TranscriptStudyPeriod;
use Illuminate\Support\Facades\DB;

/** Explicit, individually evidenced source exceptions. Does not change the default grading policy. */
final class SharedExaminationOutcome
{
    public const CONTRACT = 'shared-examination-approved-outcome.v2';

    public const REVIEWED_CONTRACT = 'shared-examination-approved-outcome.v3';

    public const AUTHORITY = 'user-approved-database2-outcomes-with-source-exceptions.2026-12-04.v1';

    public const SUPPLEMENT_CONTRACT = 'shared-secondary-complete-outcome.v1';

    public const TRANSCRIPT_TOTAL = 'shared-secondary-transcript-total.v1';

    public const TOTAL_SOURCE = 'reviewed-transcript-total.source.v1';

    public const TOTAL_AUTHORITY = 'explicit-transcript-final-total-and-outcome.v1';

    public const EQUIVALENCE = 'shared-reviewed-equivalence.v1';

    public const EQUIVALENCE_SOURCE = 'reviewed-equivalence.source.v1';

    public const EQUIVALENCE_AUTHORITY = 'explicit-equivalence-with-numeric-grade-and-plan-credits.v1';

    public static function evidence(array $intent, string $bundleHash, string $reviewHash, int $status): array
    {
        if (isset($intent['secondary_supplement'])) {
            [$contract, $authority] = match ($intent['secondary_supplement']['contract'] ?? null) {
                ReviewedExamMaximum::SOURCE => [ReviewedExamMaximum::CONTRACT, ReviewedExamMaximum::AUTHORITY],
                ReviewedTranscriptResolution::SOURCE => [ReviewedTranscriptResolution::CONTRACT, ReviewedTranscriptResolution::AUTHORITY],
                ReviewedPriorityTranscript::SOURCE => [ReviewedPriorityTranscript::CONTRACT, ReviewedPriorityTranscript::AUTHORITY],
                ReviewedSupplementaryTotal::SOURCE => [ReviewedSupplementaryTotal::CONTRACT, ReviewedSupplementaryTotal::AUTHORITY],
                ReviewedTranscriptHistory::SOURCE => [ReviewedTranscriptHistory::CONTRACT, ReviewedTranscriptHistory::AUTHORITY],
                self::EQUIVALENCE_SOURCE => [self::EQUIVALENCE, self::EQUIVALENCE_AUTHORITY],
                self::TOTAL_SOURCE => [self::TRANSCRIPT_TOTAL, self::TOTAL_AUTHORITY],
                default => [self::SUPPLEMENT_CONTRACT, SharedMarkSupplementSource::AUTHORITY],
            };
            $ordinary = $intent;
            unset($ordinary['secondary_supplement'], $ordinary['approved_authority_hash'], $ordinary['source_attempts']);

            return CompletionData::canonical(array_replace(self::evidence($ordinary, $bundleHash, $reviewHash, $status), [
                'contract' => $contract,
                'authority' => $authority, 'source_authority' => $authority, 'secondary_supplement' => $intent['secondary_supplement'],
                ...($contract === ReviewedExamMaximum::CONTRACT ? ['source_exception' => ReviewedExamMaximum::AUTHORITY] : []),
            ]));
        }
        $extra = isset($intent['approved_authority_hash']) ? ['approved_authority_hash' => $intent['approved_authority_hash'],
            'credit_basis' => $intent['target']['credit_basis'], 'source_attempts' => $intent['source_attempts']] : [];

        return CompletionData::canonical($extra + ['contract' => $extra === [] ? self::CONTRACT : self::REVIEWED_CONTRACT, 'authority' => self::AUTHORITY,
            'source_authority' => SharedExamWorkbookSource::AUTHORITY, 'bundle_hash' => $bundleHash, 'review_hash' => $reviewHash,
            'source_reference' => $intent['source_reference'], 'source_row_hash' => $intent['source_row_hash'],
            'source_values' => $intent['source_values'], 'context' => $intent['context'], 'target' => $intent['target'],
            'total_cents' => $intent['total_cents'], 'coursework_cents' => $intent['coursework_cents'],
            'examination_cents' => $intent['examination_cents'], 'canonical_outcome' => $intent['outcome'], 'result_status_id' => $status,
            'examination_evidence' => $intent['examination_evidence'],
            'ordinary_policy_recalculation' => false, 'activities_invented' => false,
            'legacy_coursework_total' => 'required_legacy_metadata_not_missing_source_coursework',
            'source_exception' => 'retain_source_total_and_pass_fail_without_changing_global_minima']);
    }

    public static function valid(array $e, array $snapshot, array $offering): bool
    {
        $aggregate = ($e['contract'] ?? null) === self::TRANSCRIPT_TOTAL;
        $equivalence = ($e['contract'] ?? null) === self::EQUIVALENCE;
        $history = ($e['contract'] ?? null) === ReviewedTranscriptHistory::CONTRACT;
        $supplementary = ($e['contract'] ?? null) === ReviewedSupplementaryTotal::CONTRACT;
        $priority = ($e['contract'] ?? null) === ReviewedPriorityTranscript::CONTRACT;
        $resolution = ($e['contract'] ?? null) === ReviewedTranscriptResolution::CONTRACT;
        $examMaximum = ($e['contract'] ?? null) === ReviewedExamMaximum::CONTRACT;
        $supplement = $examMaximum || $resolution || $priority || $supplementary || $history || $equivalence || $aggregate || ($e['contract'] ?? null) === self::SUPPLEMENT_CONTRACT;
        $authority = match (true) {
            $examMaximum => ReviewedExamMaximum::AUTHORITY,
            $resolution => ReviewedTranscriptResolution::AUTHORITY,
            $priority => ReviewedPriorityTranscript::AUTHORITY,
            $supplementary => ReviewedSupplementaryTotal::AUTHORITY,
            $history => ReviewedTranscriptHistory::AUTHORITY,
            $equivalence => self::EQUIVALENCE_AUTHORITY,
            $aggregate => self::TOTAL_AUTHORITY,
            default => SharedMarkSupplementSource::AUTHORITY,
        };
        if (! in_array($e['contract'] ?? null, [self::CONTRACT, self::REVIEWED_CONTRACT, self::SUPPLEMENT_CONTRACT, self::TRANSCRIPT_TOTAL, self::EQUIVALENCE, ReviewedTranscriptHistory::CONTRACT, ReviewedSupplementaryTotal::CONTRACT, ReviewedPriorityTranscript::CONTRACT, ReviewedTranscriptResolution::CONTRACT, ReviewedExamMaximum::CONTRACT], true)
            || ($e['authority'] ?? null) !== ($supplement ? $authority : self::AUTHORITY)
            || ($e['source_authority'] ?? null) !== ($supplement ? $authority : SharedExamWorkbookSource::AUTHORITY)
            || ($e['ordinary_policy_recalculation'] ?? null) !== false || ($e['activities_invented'] ?? null) !== false
            || ! in_array($e['canonical_outcome'] ?? null, ['passed', 'failed'], true)
            || ! is_int($e['total_cents'] ?? null) || $e['total_cents'] < 0 || $e['total_cents'] > 10000
            || count($snapshot['results'] ?? []) !== 1) {
            return false;
        }
        if ($supplement && ! match (true) {
            $examMaximum => ReviewedExamMaximum::valid($e),
            $resolution => ReviewedTranscriptResolution::valid($e),
            $priority => ReviewedPriorityTranscript::valid($e),
            $supplementary => ReviewedSupplementaryTotal::valid($e),
            $history => ReviewedTranscriptHistory::valid($e),
            $equivalence => self::validEquivalenceSource($e),
            default => self::validSupplement($e, $aggregate),
        }) {
            return false;
        }
        if (($examMaximum || $resolution || $priority || $supplementary || $history || $equivalence || $aggregate) && (($e['context']['registration_id'] ?? null) !== (int) ($snapshot['registration']['student_course_registration_id'] ?? 0)
            || ($e['secondary_supplement']['offering_id'] ?? null) !== (int) ($snapshot['registration']['course_offering_id'] ?? 0)
            || ($e['secondary_supplement']['offering_id'] ?? null) !== (int) ($offering['course_offering_id'] ?? 0))) {
            return false;
        }
        foreach (['bundle_hash', 'review_hash', 'source_row_hash'] as $field) {
            if (! preg_match('/^[a-f0-9]{64}$/D', $e[$field] ?? '')) {
                return false;
            }
        }
        $creditBasis = $priority && $e['target']['credit_basis'] === 'historical_snapshot'
            ? 'reviewed_shared_historical_snapshot' : 'reviewed_shared_source_plan';
        if ($e['contract'] === self::REVIEWED_CONTRACT) {
            if (! preg_match('/^[a-f0-9]{64}$/D', $e['approved_authority_hash'] ?? '')
                || ! in_array($e['credit_basis'] ?? null, ['source_plan', 'historical_snapshot'], true)
                || ! is_array($e['source_attempts'] ?? null) || $e['source_attempts'] === []) {
                return false;
            }
            $max = -1;
            $selected = false;
            $passedAtMaximum = false;
            $seen = [];
            foreach ($e['source_attempts'] as $attempt) {
                $ref = $attempt['source_reference'] ?? [];
                $values = $attempt['source_values'] ?? [];
                $examination = self::inspectExamination($values);
                $outcome = match (CompletionData::text($values['outcome'] ?? null)) {
                    'ناجح' => 'passed', 'راسب' => 'failed', default => null,
                };
                if (! is_int($attempt['total_cents'] ?? null) || $attempt['total_cents'] < 0 || $attempt['total_cents'] > 10000
                    || ! in_array($attempt['outcome'] ?? null, ['passed', 'failed'], true)
                    || ExamProjection::cents($values['total'] ?? null) !== $attempt['total_cents']
                    || $outcome !== $attempt['outcome']
                    || ! array_key_exists('coursework_cents', $attempt) || ! array_key_exists('examination_cents', $attempt)
                    || ExamProjection::cents($values['coursework'] ?? null) !== $attempt['coursework_cents']
                    || ($attempt['coursework_cents'] !== null && ($attempt['coursework_cents'] < 0 || $attempt['coursework_cents'] > 10000))
                    || $examination['blocker'] !== null || $examination['mark_cents'] !== $attempt['examination_cents']
                    || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET || ! is_int($ref['row'] ?? null) || $ref['row'] < 2
                    || ($ref['workbook_sha256'] ?? null) !== ($e['source_reference']['workbook_sha256'] ?? null)
                    || ! preg_match('/^[a-f0-9]{64}$/D', $attempt['source_row_hash'] ?? '') || isset($seen[$ref['row']])) {
                    return false;
                }
                $seen[$ref['row']] = true;
                if ($attempt['total_cents'] > $max) {
                    $max = $attempt['total_cents'];
                    $passedAtMaximum = $attempt['outcome'] === 'passed';
                } elseif ($attempt['total_cents'] === $max && $attempt['outcome'] === 'passed') {
                    $passedAtMaximum = true;
                }
                if (($attempt['source_row_hash'] ?? null) === $e['source_row_hash']) {
                    $selected = CompletionData::hash($attempt['source_reference']) === CompletionData::hash($e['source_reference'])
                        && CompletionData::hash($attempt['source_values']) === CompletionData::hash($e['source_values'])
                        && $attempt['total_cents'] === $e['total_cents'] && $attempt['outcome'] === $e['canonical_outcome']
                        && $attempt['coursework_cents'] === $e['coursework_cents'] && $attempt['examination_cents'] === $e['examination_cents'];
                }
            }
            if (! $selected || $max !== $e['total_cents'] || ($passedAtMaximum && $e['canonical_outcome'] !== 'passed')) {
                return false;
            }
            $creditBasis = $e['credit_basis'] === 'historical_snapshot' ? 'reviewed_shared_historical_snapshot' : $creditBasis;
        }
        $ref = $e['source_reference'] ?? [];
        if (($ref['sheet'] ?? null) !== ($supplement && ! $examMaximum ? SharedMarkSupplementSource::SHEET : SharedExamWorkbookSource::MARKS_SHEET) || ! is_int($ref['row'] ?? null) || $ref['row'] < 2
            || ! preg_match('/^[a-f0-9]{64}$/D', $ref['workbook_sha256'] ?? '')) {
            return false;
        }
        foreach ($snapshot['marks'] ?? [] as $mark) {
            if ($mark['mark'] !== null) {
                return false;
            }
        }
        $number = fn ($v) => ExamProjection::cents($v);
        if ($number($e['source_values']['total'] ?? null) !== $e['total_cents']) {
            return false;
        }
        $status = match (CompletionData::text($e['source_values']['outcome'] ?? null)) {
            'ناجح' => 'passed', 'راسب' => 'failed', default => null,
        };
        if ($status !== $e['canonical_outcome']) {
            return false;
        }
        foreach (['coursework_cents' => 'coursework'] as $key => $field) {
            if (! array_key_exists($key, $e) || $number($e['source_values'][$field] ?? null) !== $e[$key]
                || ($e[$key] !== null && (! is_int($e[$key]) || $e[$key] > 10000))) {
                return false;
            }
        }
        $examination = self::inspectExamination($e['source_values']);
        if ($examination['blocker'] !== null || $examination['mark_cents'] !== ($e['examination_cents'] ?? null)
            || $examination['basis'] !== ($e['examination_evidence'] ?? null)) {
            return false;
        }
        $r = $snapshot['results'][0];
        $registration = $snapshot['registration'];
        foreach (['course_id', 'academic_program_id', 'academic_year_id', 'semester_id'] as $field) {
            if (! isset($offering[$field], $e['context'][$field]) || (int) $offering[$field] !== $e['context'][$field]) {
                return false;
            }
        }

        return $number($r['final_mark']) === $e['total_cents'] && ! (bool) $r['is_deprived']
            && (int) $r['result_status_id'] === $e['result_status_id'] && $r['theoretical_total'] === null && $r['practical_total'] === null
            && (int) $registration['student_id'] === $e['context']['student_id']
            && (int) $registration['result_status_id'] === $e['result_status_id']
            && ($snapshot['applicable_credit_evidence']['credit_hours'] ?? null) !== null
            && (int) $snapshot['applicable_credit_evidence']['credit_hours'] === $e['target']['credit_hours']
            && $snapshot['applicable_credit_evidence']['basis'] === $creditBasis
            && $snapshot['applicable_credit_evidence']['source_hash'] === $ref['workbook_sha256'];
    }

    public static function summary(array $e): array
    {
        $equivalence = ($e['contract'] ?? null) === self::EQUIVALENCE
            || (($e['contract'] ?? null) === ReviewedTranscriptResolution::CONTRACT && ($e['secondary_supplement']['mode'] ?? null) === 'equivalence');

        return ['kind' => $equivalence ? self::EQUIVALENCE : self::CONTRACT,
            'coursework_mark' => $e['coursework_cents'] === null ? null : $e['coursework_cents'] / 100,
            'coursework_max' => null, 'examination_mark' => $e['examination_cents'] === null ? null : $e['examination_cents'] / 100,
            'examination_max' => null]; // Source maxima are not invented as 40/60, and private provenance is excluded.
    }

    private static function validSupplement(array $e, bool $aggregate, bool $equivalence = false): bool
    {
        $proof = $e['secondary_supplement'] ?? [];
        $cells = $proof['source_cells'] ?? [];
        $c = fn ($key) => $cells[$key]['value'] ?? null;
        $cw = ExamProjection::cents($c('J'));
        $exam = ExamProjection::cents($c('K'));
        $total = ExamProjection::cents($c('L'));
        $year = CompletionData::year($c('R'));
        $period = TranscriptStudyPeriod::fromOrdinal($c('D'));
        if (! is_array($cells) || CompletionData::hash($cells) !== ($e['source_row_hash'] ?? null)
            || $total === null || $total !== ($e['total_cents'] ?? null)
            || (! $equivalence && (($proof['contract'] ?? null) !== ($aggregate ? self::TOTAL_SOURCE : SharedMarkSupplementSource::CONTRACT)
                || ! SharedMarkSupplementSource::ordinary($cells)
                || ($aggregate ? ! self::validTranscriptTotal($e, $proof, $cells, $total)
                    : ($cw === null || $exam === null || $cw + $exam !== $total))
                || $cw !== ($e['coursework_cents'] ?? null) || $exam !== ($e['examination_cents'] ?? null)
                || SharedMarkSupplementSource::outcome($c('M')) !== ($e['canonical_outcome'] ?? null)))
            || SharedMarkAuthority::number($c('H')) !== ($proof['student_number'] ?? null)
            || ($proof['student_id'] ?? null) !== ($e['context']['student_id'] ?? null)
            || ($proof['registration_id'] ?? null) !== ($e['context']['registration_id'] ?? null)
            || ($e['target']['credit_source_sha256'] ?? null) !== ($proof['primary_source_sha256'] ?? null)
            || ($e['target']['credit_basis'] ?? null) !== 'source_plan' || ! is_array($e['target']['plan_references'] ?? null)
            || $e['target']['plan_references'] === []
            || $year === null || $year.'-'.($year + 1) !== ($proof['year'] ?? null)
            || $period === null || $period['semester_in_study_year'] !== ($proof['semester_order'] ?? null)
            || ! is_array($proof['primary_evidence'] ?? null) || $proof['primary_evidence'] === []) {
            return false;
        }
        foreach (['primary_source_sha256', 'approved_selection_hash', 'primary_authority_hash'] as $field) {
            if (! preg_match('/^[a-f0-9]{64}$/D', $proof[$field] ?? '')) {
                return false;
            }
        }
        foreach ($proof['primary_evidence'] as $p) {
            $primaryPeriod = TranscriptStudyPeriod::fromOrdinal($p['values']['E']['value'] ?? null);
            if (($p['reference']['sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET
                || ($p['reference']['workbook_sha256'] ?? null) !== $proof['primary_source_sha256']
                || ! is_int($p['reference']['row'] ?? null) || $p['reference']['row'] < 2
                || CompletionData::hash($p['values'] ?? []) !== ($p['row_hash'] ?? null)
                || SharedMarkAuthority::number($p['values']['I']['value'] ?? null) !== $proof['student_number']
                || CompletionData::year($p['values']['B']['value'] ?? null) !== $year
                || $primaryPeriod === null || $primaryPeriod['ordinal_term'] !== $period['ordinal_term']
                || (! $equivalence && (ExamProjection::cents($p['values']['R']['value'] ?? null) !== null
                || ! SharedMarkSupplementSource::ordinary(['J' => $p['values']['K'] ?? [], 'L' => $p['values']['R'] ?? [], 'M' => $p['values']['S'] ?? []])))) {
                return false;
            }
        }
        foreach ($e['target']['plan_references'] as $ref) {
            if (($ref['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET || ($ref['workbook_sha256'] ?? null) !== $proof['primary_source_sha256']
                || ! is_int($ref['row'] ?? null) || $ref['row'] < 2) {
                return false;
            }
        }

        return true;
    }

    /** Both workbooks must attest the same numeric transfer. Neither supplies a grade split. */
    public static function validEquivalenceSource(array $e): bool
    {
        $proof = $e['secondary_supplement'] ?? [];
        $cells = $proof['source_cells'] ?? [];
        $v = fn ($key) => $cells[$key]['value'] ?? null;
        $context = $e['context'] ?? [];
        $target = $e['target'] ?? [];
        $values = $e['source_values'] ?? [];
        $ref = $e['source_reference'] ?? [];
        $mark = $e['total_cents'] ?? null;
        $code = SharedMarkAuthority::number($v('E'));
        $plan = $proof['plan_evidence'] ?? [];
        $link = $proof['approved_course'] ?? [];
        if (($e['contract'] ?? null) !== self::EQUIVALENCE || ($proof['contract'] ?? null) !== self::EQUIVALENCE_SOURCE
            || ($e['canonical_outcome'] ?? null) !== 'passed' || ! is_int($mark) || $mark < 5000 || $mark > 10000
            || ! self::validSupplement($e, false, true)
            || ($proof['review_hash'] ?? null) !== ($e['review_hash'] ?? null)
            || ($proof['approved_selection_hash'] ?? null) !== ($e['bundle_hash'] ?? null)
            || ($proof['source_row'] ?? null) !== ($ref['row'] ?? null)
            || ($proof['workbook_sha256'] ?? null) !== ($ref['workbook_sha256'] ?? null)
            || ($proof['registration_id'] ?? 0) <= 0 || ($proof['offering_id'] ?? 0) <= 0
            || ($proof['student_id'] ?? 0) <= 0 || ($proof['student_number'] ?? '') === ''
            || ($proof['academic_program_id'] ?? null) !== ($context['academic_program_id'] ?? null)
            || ($target['course_id'] ?? null) !== ($context['course_id'] ?? null)
            || ($link['course_id'] ?? null) !== ($target['course_id'] ?? null)
            || ($link['expected']['course_id'] ?? null) !== ($target['course_id'] ?? null)
            || ($link['expected']['course_code'] ?? null) !== ($target['course_code'] ?? null)
            || ($link['credit_basis'] ?? null) !== 'source_plan'
            || ($link['credit_hours'] ?? null) !== ($target['credit_hours'] ?? null)
            || ($link['expected']['credit_hours'] ?? null) !== ($target['credit_hours'] ?? null)
            || ! is_int($target['credit_hours'] ?? null) || $target['credit_hours'] <= 0
            || CompletionData::hash($link['plan_references'] ?? []) !== CompletionData::hash($target['plan_references'])
            || CompletionData::hash($target['plan_references']) !== CompletionData::hash([$plan['reference'] ?? null])
            || CompletionData::hash($plan['values'] ?? []) !== ($plan['row_hash'] ?? null)
            || $code === '' || $code !== SharedMarkAuthority::number($plan['values']['C']['value'] ?? null)
            || ExamProjection::cents($plan['values']['G']['value'] ?? null) !== 100 * $target['credit_hours']
            || ExamProjection::cents($v('G')) !== 100 * $target['credit_hours']
            || CompletionData::text($v('J')) !== 'معادلة' || CompletionData::text($v('O')) !== 'معادلة'
            || CompletionData::text($v('P')) !== '1' || CompletionData::text($v('Q')) !== ''
            || ExamProjection::cents($v('K')) !== $mark
            || CompletionData::text($v('M')) !== ($mark < 6000 ? 'ناجح شرطي' : 'ناجح')
            || ($values['recorded_outcome_label'] ?? null) !== $v('M') || ($values['total'] ?? null) !== $v('L')
            || ($values['examinations'] ?? null) !== []
            || ! array_is_list($proof['primary_evidence'])) {
            return false;
        }
        foreach (['coursework_cents' => 'coursework', 'examination_cents' => 'selected_examination_cache'] as $key => $field) {
            if (! array_key_exists($key, $e) || $e[$key] !== null || ! array_key_exists($field, $values) || $values[$field] !== null) {
                return false;
            }
        }
        $seen = [];
        foreach ($proof['primary_evidence'] as $i => $primary) {
            $row = $primary['reference']['row'];
            $cell = fn ($key) => $primary['values'][$key]['value'] ?? null;
            $numbers = array_filter(array_map(fn ($key) => ExamProjection::cents($cell($key)), ['L', 'M', 'N', 'O', 'P']), fn ($n) => $n !== null);
            if (isset($seen[$row]) || SharedMarkAuthority::number($cell('F')) !== $code) {
                return false;
            }
            $seen[$row] = true;
            if ($i === 0) {
                if (CompletionData::text($cell('K')) !== 'معادلة' || CompletionData::text($cell('S')) !== 'ناجح'
                    || ! $numbers || max($numbers) !== $mark || ExamProjection::cents($cell('Q')) !== $mark
                    || ExamProjection::cents($cell('R')) !== $mark) {
                    return false;
                }
            } elseif ($numbers || CompletionData::text($cell('K')) !== '-' || CompletionData::text($cell('R')) !== 'غير متقدم') {
                return false;
            }
        }

        return true;
    }

    /** Keep a recorded total distinct from a complete split, including when L contains an explicit zero. */
    private static function validTranscriptTotal(array $e, array $proof, array $cells, int $total): bool
    {
        $values = $e['source_values'] ?? [];
        $ref = $e['source_reference'] ?? [];
        $target = $e['target'] ?? [];
        $cw = $cells['J']['value'] ?? null;
        $exam = $cells['K']['value'] ?? null;
        $missing = 0;
        foreach ([$cw, $exam] as $part) {
            if (in_array($part, [null, '', '-'], true)) {
                $missing++;
            } elseif (ExamProjection::cents($part) !== $total) {
                return false;
            }
        }

        return $missing > 0 && $total <= 10000
            && ($proof['review_hash'] ?? null) === ($e['review_hash'] ?? null)
            && ($proof['registration_id'] ?? 0) > 0 && ($proof['offering_id'] ?? 0) > 0
            && is_int($proof['student_id'] ?? null) && $proof['student_id'] > 0
            && ($proof['approved_selection_hash'] ?? null) === ($e['bundle_hash'] ?? null)
            && ($proof['source_row'] ?? null) === ($ref['row'] ?? null)
            && ($proof['workbook_sha256'] ?? null) === ($ref['workbook_sha256'] ?? null)
            && ($target['course_id'] ?? null) === ($e['context']['course_id'] ?? null)
            && SharedMarkAuthority::number($cells['E']['value'] ?? null) === ($target['course_code'] ?? null)
            && ($target['course_code'] ?? '') !== ''
            && ExamProjection::cents($cells['G']['value'] ?? null) === 100 * ($target['credit_hours'] ?? 0)
            && ($target['credit_hours'] ?? 0) > 0
            && ($proof['student_number'] ?? '') !== ''
            && array_key_exists('coursework', $values) && $values['coursework'] === $cw
            && array_key_exists('selected_examination_cache', $values) && $values['selected_examination_cache'] === $exam
            && ($values['examinations'] ?? null) === ['recorded_transcript' => $exam]
            && ($values['total'] ?? null) === ($cells['L']['value'] ?? null)
            && ($values['recorded_outcome_label'] ?? null) === ($cells['M']['value'] ?? null)
            && array_key_exists('examination_cents', $e);
    }

    /** A MAX cache of zero is not an observed zero when every source sitting is blank or symbolic. */
    public static function inspectExamination(array $values): array
    {
        $marks = [];
        foreach ($values['examinations'] ?? [] as $value) {
            $number = ExamProjection::cents($value);
            if ($number !== null && $number > 10000) {
                return ['mark_cents' => null, 'basis' => 'invalid_source_sitting', 'blocker' => 'source_examination_mark_out_of_range'];
            }
            if ($number !== null) {
                $marks[] = $number;
            }
        }
        if ($marks === []) {
            return ['mark_cents' => null, 'basis' => 'no_numeric_sitting_cache_not_an_observed_mark', 'blocker' => null];
        }
        $cache = ExamProjection::cents($values['selected_examination_cache'] ?? null);
        if ($cache !== max($marks)) {
            return ['mark_cents' => null, 'basis' => 'source_cache_conflicts_with_sittings', 'blocker' => 'source_selected_examination_cache_conflicts_with_sittings'];
        }

        return ['mark_cents' => $cache, 'basis' => 'recorded_numeric_sitting_matches_selected_cache', 'blocker' => null];
    }

    public static function eligibilitySql(string $registration, string $final, string $status): string
    {
        $j = fn ($path) => DB::getDriverName() === 'sqlite' ? "json_extract(hso.after_values,'$.shared_source_outcome.$path')"
            : "JSON_UNQUOTE(JSON_EXTRACT(hso.after_values,'$.shared_source_outcome.$path'))";

        // SQL NULL and JSON null differ on MariaDB. Never cast a missing component to zero.
        $type = fn ($key) => DB::getDriverName() === 'sqlite'
            ? "UPPER(json_type(hso.after_values,'$.shared_source_outcome.$key'))"
            : "JSON_TYPE(JSON_EXTRACT(hso.after_values,'$.shared_source_outcome.$key'))";
        $cw = $type('coursework_cents');
        $exam = $type('examination_cents');
        $total = $j('total_cents');
        $binding = ' AND '.$j('context.registration_id')."=$registration AND ".$j('secondary_supplement.registration_id')."=$registration"
            .' AND '.$j('secondary_supplement.student_id').'='.$j('context.student_id')
            .' AND '.$j('target.course_id').'='.$j('context.course_id')
            .' AND '.$j('review_hash').'='.$j('secondary_supplement.review_hash')
            .' AND '.$j('bundle_hash').'='.$j('secondary_supplement.approved_selection_hash')
            .' AND '.$j('source_reference.workbook_sha256').'='.$j('secondary_supplement.workbook_sha256')
            .' AND '.$j('source_reference.row').'='.$j('secondary_supplement.source_row')
            .' AND '.$type('total_cents')."='INTEGER'";
        $maximum = ReviewedExamMaximum::eligibilitySql($j, $type, $binding, $registration, $status);
        $binding .= ' AND '.$j('source_reference.sheet')."='".SharedMarkSupplementSource::SHEET."'";
        $resolution = ReviewedTranscriptResolution::eligibilitySql($j, $type, $binding, $registration, $status);
        $priority = ReviewedPriorityTranscript::eligibilitySql($j, $type, $binding, $registration, $status);
        $supplementary = ReviewedSupplementaryTotal::eligibilitySql($j, $type, $binding, $registration, $status);
        $preserved = DB::getDriverName() === 'sqlite' ? "='TRUE'" : "='BOOLEAN' AND ".$j('secondary_supplement.preserve_status')."='true'";
        $history = '('.$j('contract')."='".ReviewedTranscriptHistory::CONTRACT."' AND ".$j('authority')."='".ReviewedTranscriptHistory::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".ReviewedTranscriptHistory::AUTHORITY."' AND ".$j('secondary_supplement.contract')."='".ReviewedTranscriptHistory::SOURCE."'"
            .$binding.' AND '.$j('secondary_supplement.decision')."='".ReviewedTranscriptHistory::AUTHORITY."'"
            .' AND '.$type('secondary_supplement.preserve_status').$preserved
            .' AND '.$j('secondary_supplement.course_id').'='.$j('context.course_id')
            .' AND '.$j('secondary_supplement.student_status')." IN ('frozen','dismissed','deceased')"
            .' AND '.$j('secondary_supplement.registration_status')."='completed'"
            .' AND '.$j('secondary_supplement.academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$j('secondary_supplement.academic_year_id').'='.$j('context.academic_year_id')
            .' AND '.$j('secondary_supplement.semester_id').'='.$j('context.semester_id')
            .' AND '.$j('secondary_supplement.approved_course.course_id').'='.$j('context.course_id')
            .' AND '.$j('secondary_supplement.approved_course.expected.course_code').'='.$j('target.course_code')
            .' AND '.$j('target.credit_hours').'>0 AND '.$j('target.credit_hours').'='.$j('secondary_supplement.approved_course.credit_hours')
            ." AND $cw='INTEGER' AND ".$j('coursework_cents').'>=0'
            ." AND (($exam='NULL' AND $status='failed' AND ".$j('source_values.selected_examination_cache')."='-' AND ".$j('coursework_cents')."=$total)"
            ." OR ($exam='INTEGER' AND ".$j('examination_cents').'>=0 AND '.$j('coursework_cents').'+'.$j('examination_cents')."=$total))"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hec WHERE hec.student_course_registration_id=$registration"
            ." AND hec.basis='reviewed_shared_source_plan' AND hec.work_item_id=hso.work_item_id"
            .' AND hec.credit_hours='.$j('target.credit_hours').' AND hec.source_hash='.$j('source_reference.workbook_sha256').'))';
        $equivalence = '('.$j('contract')."='".self::EQUIVALENCE."' AND ".$j('authority')."='".self::EQUIVALENCE_AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::EQUIVALENCE_AUTHORITY."' AND ".$j('secondary_supplement.contract')."='".self::EQUIVALENCE_SOURCE."'"
            .$binding." AND $cw='NULL' AND $exam='NULL' AND $status='passed' AND $total>=5000"
            .' AND '.$j('secondary_supplement.academic_program_id').'='.$j('context.academic_program_id')
            .' AND '.$j('secondary_supplement.approved_course.course_id').'='.$j('context.course_id')
            .' AND '.$j('secondary_supplement.approved_course.expected.course_code').'='.$j('target.course_code')
            .' AND '.$j('secondary_supplement.source_cells.J.value')."='معادلة'"
            .' AND '.$j('secondary_supplement.source_cells.O.value')."='معادلة'"
            .' AND '.$j('secondary_supplement.primary_evidence[0].values.K.value')."='معادلة'"
            .' AND CAST('.$j('secondary_supplement.source_cells.G.value').' AS DECIMAL(12,2))='.$j('target.credit_hours')
            .' AND '.$j('target.credit_hours').'>0'
            .' AND ROUND('.$j('secondary_supplement.source_cells.L.value')."*100)=$total"
            .' AND ROUND('.$j('secondary_supplement.primary_evidence[0].values.R.value')."*100)=$total"
            .' AND EXISTS(SELECT 1 FROM '.HistoricalExamSchema::CREDITS." hec WHERE hec.student_course_registration_id=$registration"
            .' AND hec.revision=(SELECT MAX(latest_credit.revision) FROM '.HistoricalExamSchema::CREDITS." latest_credit WHERE latest_credit.student_course_registration_id=$registration)"
            ." AND hec.basis='reviewed_shared_source_plan' AND hec.work_item_id=hso.work_item_id"
            .' AND hec.credit_hours='.$j('target.credit_hours').' AND hec.source_hash='.$j('source_reference.workbook_sha256').'))';
        $aggregate = '('.$j('contract')."='".self::TRANSCRIPT_TOTAL."' AND ".$j('authority')."='".self::TOTAL_AUTHORITY."'"
            .' AND '.$j('source_authority')."='".self::TOTAL_AUTHORITY."' AND ".$j('secondary_supplement.contract')."='".self::TOTAL_SOURCE."'"
            .$binding." AND ($cw='NULL' OR $exam='NULL')"
            ." AND ($cw='NULL' OR ($cw='INTEGER' AND ".$j('coursework_cents')."=$total))"
            ." AND ($exam='NULL' OR ($exam='INTEGER' AND ".$j('examination_cents')."=$total)))";

        return 'EXISTS (SELECT 1 FROM '.HistoricalExamSchema::OUTCOMES." hso WHERE hso.student_course_registration_id=$registration"
            .' AND hso.revision=(SELECT MAX(last_hso.revision) FROM '.HistoricalExamSchema::OUTCOMES." last_hso WHERE last_hso.student_course_registration_id=$registration)"
            .' AND ('.$maximum.' OR '.$resolution.' OR '.$priority.' OR '.$supplementary.' OR '.$history.' OR '.$equivalence.' OR '.$aggregate.' OR ('.$j('contract')." IN ('".self::CONTRACT."','".self::REVIEWED_CONTRACT."') AND ".$j('authority')."='".self::AUTHORITY."'"
            .' AND '.$j('source_authority')."='".SharedExamWorkbookSource::AUTHORITY."') OR (".$j('contract')."='".self::SUPPLEMENT_CONTRACT."'"
            .' AND '.$j('authority')."='".SharedMarkSupplementSource::AUTHORITY."' AND ".$j('source_authority')."='".SharedMarkSupplementSource::AUTHORITY."'"
            .' AND '.$j('secondary_supplement.contract')."='".SharedMarkSupplementSource::CONTRACT."' AND ".$j('source_reference.sheet')."='".SharedMarkSupplementSource::SHEET."'"
            .' AND CAST('.$j('coursework_cents').' AS DECIMAL(12,0)) BETWEEN 0 AND 10000'
            .' AND CAST('.$j('examination_cents').' AS DECIMAL(12,0)) BETWEEN 0 AND 10000'
            .' AND CAST('.$j('coursework_cents').' AS DECIMAL(12,0))+CAST('.$j('examination_cents').' AS DECIMAL(12,0))=CAST('.$j('total_cents').' AS DECIMAL(12,0))))'
            .' AND '.$j('canonical_outcome')."=$status AND $status IN ('passed','failed')"
            .' AND CAST('.$j('total_cents')." AS DECIMAL(12,0))=ROUND($final*100)"
            .' AND CAST('.$j('total_cents').' AS DECIMAL(12,0)) BETWEEN 0 AND 10000'
            ." AND EXISTS(SELECT 1 FROM student_course_registrations hsr JOIN course_offerings hsoff ON hsoff.course_offering_id=hsr.course_offering_id WHERE hsr.student_course_registration_id=$registration"
            .' AND ('.$j('contract')." NOT IN ('".self::TRANSCRIPT_TOTAL."','".self::EQUIVALENCE."','".ReviewedTranscriptHistory::CONTRACT."','".ReviewedSupplementaryTotal::CONTRACT."','".ReviewedPriorityTranscript::CONTRACT."','".ReviewedTranscriptResolution::CONTRACT."','".ReviewedExamMaximum::CONTRACT."') OR (hsr.course_offering_id=".$j('secondary_supplement.offering_id')
            .' AND hsr.student_id='.$j('context.student_id').'))'
            .' AND hsoff.course_id=CAST('.$j('context.course_id').' AS DECIMAL(12,0))'
            .' AND hsoff.academic_program_id=CAST('.$j('context.academic_program_id').' AS DECIMAL(12,0))'
            .' AND hsoff.academic_year_id=CAST('.$j('context.academic_year_id').' AS DECIMAL(12,0))'
            .' AND hsoff.semester_id=CAST('.$j('context.semester_id').' AS DECIMAL(12,0)))'
            ." AND NOT EXISTS(SELECT 1 FROM student_grade_components hsm WHERE hsm.student_course_registration_id=$registration AND hsm.mark IS NOT NULL))";
    }
}
