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

    public static function evidence(array $intent, string $bundleHash, string $reviewHash, int $status): array
    {
        if (isset($intent['secondary_supplement'])) {
            $ordinary = $intent;
            unset($ordinary['secondary_supplement'], $ordinary['approved_authority_hash'], $ordinary['source_attempts']);

            return CompletionData::canonical(array_replace(self::evidence($ordinary, $bundleHash, $reviewHash, $status), [
                'contract' => self::SUPPLEMENT_CONTRACT, 'authority' => SharedMarkSupplementSource::AUTHORITY,
                'source_authority' => SharedMarkSupplementSource::AUTHORITY, 'secondary_supplement' => $intent['secondary_supplement'],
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
        $supplement = ($e['contract'] ?? null) === self::SUPPLEMENT_CONTRACT;
        if (! in_array($e['contract'] ?? null, [self::CONTRACT, self::REVIEWED_CONTRACT, self::SUPPLEMENT_CONTRACT], true)
            || ($e['authority'] ?? null) !== ($supplement ? SharedMarkSupplementSource::AUTHORITY : self::AUTHORITY)
            || ($e['source_authority'] ?? null) !== ($supplement ? SharedMarkSupplementSource::AUTHORITY : SharedExamWorkbookSource::AUTHORITY)
            || ($e['ordinary_policy_recalculation'] ?? null) !== false || ($e['activities_invented'] ?? null) !== false
            || ! in_array($e['canonical_outcome'] ?? null, ['passed', 'failed'], true)
            || ! is_int($e['total_cents'] ?? null) || $e['total_cents'] < 0 || $e['total_cents'] > 10000
            || count($snapshot['results'] ?? []) !== 1) {
            return false;
        }
        if ($supplement && ! self::validSupplement($e)) {
            return false;
        }
        foreach (['bundle_hash', 'review_hash', 'source_row_hash'] as $field) {
            if (! preg_match('/^[a-f0-9]{64}$/D', $e[$field] ?? '')) {
                return false;
            }
        }
        $creditBasis = 'reviewed_shared_source_plan';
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
        if (($ref['sheet'] ?? null) !== ($supplement ? SharedMarkSupplementSource::SHEET : SharedExamWorkbookSource::MARKS_SHEET) || ! is_int($ref['row'] ?? null) || $ref['row'] < 2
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
        return ['kind' => self::CONTRACT, 'coursework_mark' => $e['coursework_cents'] === null ? null : $e['coursework_cents'] / 100,
            'coursework_max' => null, 'examination_mark' => $e['examination_cents'] === null ? null : $e['examination_cents'] / 100,
            'examination_max' => null]; // Source maxima are not invented as 40/60, and private provenance is excluded.
    }

    private static function validSupplement(array $e): bool
    {
        $proof = $e['secondary_supplement'] ?? [];
        $cells = $proof['source_cells'] ?? [];
        $c = fn ($key) => $cells[$key]['value'] ?? null;
        $cw = ExamProjection::cents($c('J'));
        $exam = ExamProjection::cents($c('K'));
        $total = ExamProjection::cents($c('L'));
        $year = CompletionData::year($c('R'));
        $period = TranscriptStudyPeriod::fromOrdinal($c('D'));
        if (($proof['contract'] ?? null) !== SharedMarkSupplementSource::CONTRACT
            || ! is_array($cells) || ! SharedMarkSupplementSource::ordinary($cells) || CompletionData::hash($cells) !== ($e['source_row_hash'] ?? null)
            || $cw === null || $exam === null || $total === null || $cw + $exam !== $total
            || $cw !== ($e['coursework_cents'] ?? null) || $exam !== ($e['examination_cents'] ?? null) || $total !== ($e['total_cents'] ?? null)
            || SharedMarkSupplementSource::outcome($c('M')) !== ($e['canonical_outcome'] ?? null)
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
                || ExamProjection::cents($p['values']['R']['value'] ?? null) !== null
                || ! SharedMarkSupplementSource::ordinary(['J' => $p['values']['K'] ?? [], 'L' => $p['values']['R'] ?? [], 'M' => $p['values']['S'] ?? []])) {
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

        return 'EXISTS (SELECT 1 FROM '.HistoricalExamSchema::OUTCOMES." hso WHERE hso.student_course_registration_id=$registration"
            .' AND hso.revision=(SELECT MAX(last_hso.revision) FROM '.HistoricalExamSchema::OUTCOMES." last_hso WHERE last_hso.student_course_registration_id=$registration)"
            .' AND (('.$j('contract')." IN ('".self::CONTRACT."','".self::REVIEWED_CONTRACT."') AND ".$j('authority')."='".self::AUTHORITY."'"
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
            .' AND hsoff.course_id=CAST('.$j('context.course_id').' AS DECIMAL(12,0))'
            .' AND hsoff.academic_program_id=CAST('.$j('context.academic_program_id').' AS DECIMAL(12,0))'
            .' AND hsoff.academic_year_id=CAST('.$j('context.academic_year_id').' AS DECIMAL(12,0))'
            .' AND hsoff.semester_id=CAST('.$j('context.semester_id').' AS DECIMAL(12,0)))'
            ." AND NOT EXISTS(SELECT 1 FROM student_grade_components hsm WHERE hsm.student_course_registration_id=$registration AND hsm.mark IS NOT NULL))";
    }
}
