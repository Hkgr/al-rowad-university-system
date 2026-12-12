<?php

namespace App\Services\TranscriptReplacement;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData;

/** Explicit, bounded whole-row supplements; issued primary bundles are never edited. */
final class SharedMarkSupplementSource
{
    public const CONTRACT = 'shared-secondary-whole-attempts.source.v1';

    public const SELECTION = 'approved-secondary-whole-attempt-supplement.proposal.v1';

    public const IDENTITIES = 'missing-secondary-student-identity-crosscheck.v1';

    public const AUTHORITY = 'approved-secondary-complete-whole-attempts.2026-12-12.v1';

    public const SHEET = 'OutcomeofMater';

    public const MAX_ROWS = 100;

    public function __construct(private SharedExamWorkbookSource $primary, private TranscriptWorkbookSource $reader) {}

    public function prepare(string $primaryPath, string $secondaryPath, array $selection, array $identities, array $authority, array $primaryBundle): array
    {
        if (($selection['contract'] ?? null) !== self::SELECTION || ($identities['contract'] ?? null) !== self::IDENTITIES
            || ! is_array($selection['rows'] ?? null) || $selection['rows'] === [] || count($selection['rows']) > self::MAX_ROWS
            || ! is_array($identities['rows'] ?? null) || count($identities['rows']) > 500) {
            throw new \InvalidArgumentException('Explicit bounded approved supplement and identity decisions are required.');
        }
        $primaryHash = $selection['source_workbook_hashes']['primary'] ?? '';
        $secondaryHash = $selection['source_workbook_hashes']['secondary'] ?? '';
        $rebuilt = $this->primary->prepare($primaryPath, $primaryHash);
        $original = $primaryBundle;
        unset($rebuilt['source']['path'], $primaryBundle['source']['path']);
        if (! hash_equals(CompletionData::hash($rebuilt), CompletionData::hash($primaryBundle))) {
            throw new \InvalidArgumentException('The immutable original primary bundle no longer reconstructs.');
        }
        unset($rebuilt, $primaryBundle);
        (new SharedMarkAuthority)->validate($original, $authority);
        $primaryRows = array_column([...$original['marks'], ...$original['held_marks']], null, 'row_hash');

        return $this->reader->consumeSelectedSheets($secondaryPath, $secondaryHash, [self::SHEET], function (array $sheets) use ($selection, $identities, $authority, $primaryRows, $primaryHash, $secondaryHash, $original) {
            $wanted = [];
            foreach ($selection['rows'] as $s) {
                $row = $s['approved_supplement']['row'] ?? null;
                if (! is_int($row) || $row < 2 || isset($wanted[$row])) {
                    throw new \InvalidArgumentException('Supplement row identities must be explicit and unique.');
                }
                $wanted[$row] = $s;
            }
            $prepared = [];
            $headers = false;
            foreach ($sheets[self::SHEET] as $n => $cells) {
                if ($n === 1) {
                    foreach (['D' => 'الفصل', 'E' => 'رمز المقرر', 'F' => 'اسم المقرر', 'H' => 'الرقم الجامعي', 'J' => 'درجة اعمال', 'K' => 'الامتحان النهائي', 'L' => 'نهائي الفصل', 'R' => 'العام الدراسي'] as $c => $label) {
                        if (CompletionData::text($cells[$c]['value'] ?? null) !== $label) {
                            throw new \InvalidArgumentException('Supplement worksheet headers changed.');
                        }
                    }
                    $headers = true;
                }
                if (! isset($wanted[$n])) {
                    continue;
                }
                $s = $wanted[$n];
                $approved = $s['approved_supplement'];
                foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'J', 'K', 'L', 'M', 'O', 'P', 'Q', 'R'] as $c) {
                    $typed = $approved['source_cells'][$c] ?? [];
                    $value = ($typed['type'] ?? null) === 'f' ? ($typed['cached'] ?? null) : ($typed['value'] ?? null);
                    if ((string) ($cells[$c]['value'] ?? '') !== (string) ($value ?? '')) {
                        throw new \InvalidArgumentException('Approved whole source row changed: '.$n.':'.$c);
                    }
                }
                $number = SharedMarkAuthority::number($cells['H']['value'] ?? null);
                $binding = $authority['students'][$number] ?? null;
                $year = CompletionData::year($cells['R']['value'] ?? null);
                $period = TranscriptStudyPeriod::fromOrdinal($cells['D']['value'] ?? null);
                $cw = ExamProjection::cents($cells['J']['value'] ?? null);
                $exam = ExamProjection::cents($cells['K']['value'] ?? null);
                $total = ExamProjection::cents($cells['L']['value'] ?? null);
                $outcome = self::outcome($cells['M']['value'] ?? null);
                if ($number === '' || $number !== ($s['student_number'] ?? null) || ! $binding
                    || $binding['student_id'] !== ($s['student_id'] ?? null) || $binding['academic_program_id'] !== ($s['academic_program_id'] ?? null)
                    || $year === null || $year.'-'.($year + 1) !== ($s['academic_year'] ?? null)
                    || $period === null || $period['semester_in_study_year'] !== ($s['semester_order'] ?? null)
                    || $cw === null || $exam === null || $total === null || $cw < 0 || $exam < 0 || $total > 10000 || $cw + $exam !== $total || $outcome === null
                    || ! self::ordinary($cells)) {
                    throw new \InvalidArgumentException('Supplement requires an exact number-bound, dated, complete whole attempt.');
                }
                $primaryEvidence = [];
                $target = null;
                foreach ($s['primary_source_rows_preserved'] ?? [] as $p) {
                    $src = $primaryRows[$p['original_source_row_hash'] ?? ''] ?? null;
                    $a = $src ? ($authority['rows'][(string) $src['reference']['row']]['course'] ?? null) : null;
                    if (! $src || ! $a || $a['course_id'] !== ($s['course_id'] ?? null) || $src['student_number'] !== $number
                        || $src['reference']['row'] !== ($p['row'] ?? null) || $src['reference']['workbook_sha256'] !== $primaryHash
                        || $src['year'] !== $s['academic_year'] || $src['actual_semester'] !== $s['semester_order']
                        || ($src['study_period']['ordinal_term'] ?? null) !== $period['ordinal_term']
                        || ExamProjection::cents($src['total']) !== null || isset($authority['held_students'][$number])
                        || isset($authority['rows'][(string) ($src['reference']['row'] ?? '')]['source_hold'])
                        || ! self::ordinary(['J' => ['value' => $src['coursework']], 'L' => ['value' => $src['total']], 'M' => ['value' => $src['display_outcome']]])) {
                        throw new \InvalidArgumentException('The primary missing-total identity or its approved target changed.');
                    }
                    if ($target !== null && CompletionData::hash($target) !== CompletionData::hash($a)) {
                        throw new \InvalidArgumentException('Approved primary target is ambiguous.');
                    }
                    $target = $a;
                    $primaryEvidence[] = ['reference' => $src['reference'], 'row_hash' => $src['row_hash'], 'values' => $src['cells']];
                }
                if ($target === null || ! is_int($s['registration_id'] ?? null) || ! is_int($s['offering_id'] ?? null)) {
                    throw new \InvalidArgumentException('An existing exact registration and primary target are required.');
                }
                if (($target['credit_basis'] ?? null) !== 'source_plan' || $target['credit_hours'] !== ($target['expected']['credit_hours'] ?? null)) {
                    throw new \InvalidArgumentException('This marks-only supplement cannot change the approved primary course credits.');
                }
                $prepared[] = ['source_reference' => ['sheet' => self::SHEET, 'row' => $n, 'workbook_sha256' => $secondaryHash],
                    'source_row_hash' => CompletionData::hash($cells), 'source_cells' => $cells, 'student_number' => $number,
                    'student_id' => $s['student_id'], 'academic_program_id' => $s['academic_program_id'], 'course_id' => $s['course_id'],
                    'registration_id' => $s['registration_id'], 'offering_id' => $s['offering_id'], 'year' => $s['academic_year'],
                    'ordinal_term' => $period['ordinal_term'], 'semester_order' => $s['semester_order'], 'target' => $target,
                    'primary_evidence' => $primaryEvidence, 'coursework_cents' => $cw, 'examination_cents' => $exam, 'total_cents' => $total,
                    'outcome' => $outcome, 'recorded_outcome_label' => $cells['M']['value'] ?? null];
                unset($wanted[$n]);
            }
            if (! $headers || $wanted !== []) {
                throw new \InvalidArgumentException('Approved supplement rows are missing.');
            }
            $identityChecks = [];
            $seen = [];
            foreach ($identities['rows'] as $i) {
                $number = $i['student_number'] ?? '';
                $binding = $authority['students'][$number] ?? null;
                if (isset($seen[$number]) || ! $binding || $binding['student_id'] !== ($i['student_id'] ?? null)
                    || $binding['academic_program_id'] !== ($i['academic_program_id'] ?? null)) {
                    throw new \InvalidArgumentException('Resolved university-number identity changed.');
                }
                $seen[$number] = true;
                $identityChecks[] = ['student_number' => $number, 'student_id' => $i['student_id'], 'academic_program_id' => $i['academic_program_id']];
            }
            usort($prepared, fn ($a, $b) => $a['registration_id'] <=> $b['registration_id']);
            usort($identityChecks, fn ($a, $b) => strcmp($a['student_number'], $b['student_number']));

            return CompletionData::canonical(['contract' => self::CONTRACT, 'authority' => self::AUTHORITY,
                'source' => ['sha256' => $secondaryHash, 'sheet' => self::SHEET], 'primary_source_sha256' => $primaryHash,
                'primary_bundle_hash' => CompletionData::hash($original), 'primary_authority_hash' => CompletionData::hash($authority),
                'approved_selection_hash' => CompletionData::hash($selection), 'resolved_identities_hash' => CompletionData::hash($identities),
                'rows' => $prepared, 'resolved_identities' => $identityChecks, 'counts' => ['selected' => count($prepared), 'resolved_students' => count($identityChecks)],
                'database_writes' => false, 'status' => 'PREPARED_NOT_LIVE_REVIEW', 'primary_source_unchanged' => true]);
        });
    }

    public static function outcome(mixed $label): ?string
    {
        return match (CompletionData::text($label)) {
            'ناجح', 'ناجح شرطي' => 'passed', 'راسب' => 'failed', default => null,
        };
    }

    public static function ordinary(array $cells): bool
    {
        foreach (['J', 'K', 'L', 'M', 'O', 'Q'] as $column) {
            $value = CompletionData::text($cells[$column]['value'] ?? null);
            if (str_contains($value, 'معادل') || in_array(mb_strtoupper($value), ['TC', 'I', 'W', 'Z'], true)) {
                return false;
            }
        }

        return true;
    }
}
