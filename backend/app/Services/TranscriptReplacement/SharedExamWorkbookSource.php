<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Current authority: curriculum credits and all dated examination observations, kept separate. */
final class SharedExamWorkbookSource
{
    public const CONTRACT = 'shared-exam-academic-replacement.source.v3';

    public const PROFILE = 'shared-exam-plan-v3';

    public const AUTHORITY = 'shared-exam-plan-credits-all-years.2026-12-04.v1';

    public const MARKS_SHEET = 'قاعدة_البيانات (2)';

    public const PLAN_SHEET = 'الخطة_الدرسية';

    public function __construct(private TranscriptWorkbookSource $reader) {}

    public function prepare(string $path, string $expectedHash): array
    {
        return $this->reader->consumeSelectedSheets($path, $expectedHash, [self::MARKS_SHEET, self::PLAN_SHEET],
            function (array $sheets) use ($path, $expectedHash): array {
                $marks = [];
                $held = [];
                $plans = [];
                $incomplete = [];
                $context = [];
                $counts = ['observations' => 0, 'selected' => 0, 'included_2025_2026' => 0, 'unresolved_year' => 0,
                    'missing_student_number' => 0, 'missing_course_code' => 0, 'invalid_ordinal_term' => 0];
                $headers = false;
                foreach ($sheets[self::MARKS_SHEET] as $row => $cells) {
                    if ($row === 1) {
                        $this->headers($cells, ['B' => 'العام الدراسي', 'D' => 'الكلية', 'E' => 'رقم الفصل',
                            'F' => 'رمز المقرر', 'G' => 'الساعات المعتمدة', 'H' => 'المادة', 'I' => 'الرقم الجامعي',
                            'K' => 'درجة اعمال(1)', 'L' => 'امتحان نهائي', 'M' => 'تكميلي (1)', 'N' => 'تكميلي (2)',
                            'O' => 'تكميلي (3)', 'P' => 'تكميلي (4)', 'Q' => 'اعلى علامة', 'R' => 'المجموع', 'S' => 'النتيجة']);
                        $headers = true;

                        continue;
                    }
                    if ($this->text($cells, 'I') === '' && $this->text($cells, 'J') === '') {
                        continue;
                    }
                    $counts['observations']++;
                    $record = $this->record(self::MARKS_SHEET, $row, $cells, $expectedHash);
                    $year = CompletionData::year($cells['B']['value'] ?? null);
                    $record['student_number'] = $this->identifier($cells['I']['value'] ?? null);
                    $record['course_code'] = $this->identifier($cells['F']['value'] ?? null);
                    $record['observed_credit_hours'] = $cells['G']['value'] ?? null;
                    $record['advisory_term'] = $cells['E']['value'] ?? null;
                    $record['study_period'] = TranscriptStudyPeriod::fromOrdinal($record['advisory_term']);
                    $record['actual_semester'] = $record['study_period']['semester_in_study_year'] ?? null;
                    $record['coursework'] = $cells['K']['value'] ?? null;
                    $record['examinations'] = ['regular' => $cells['L']['value'] ?? null];
                    foreach (['M', 'N', 'O', 'P'] as $i => $column) {
                        $record['examinations']['supplementary_'.($i + 1)] = $cells[$column]['value'] ?? null;
                    }
                    $record['selected_examination_cache'] = $cells['Q']['value'] ?? null;
                    $record['total'] = $cells['R']['value'] ?? null;
                    $record['display_outcome'] = $cells['S']['value'] ?? null;
                    $record['blockers'] = [];
                    foreach (['student_number' => 'missing_student_number', 'course_code' => 'missing_course_code'] as $field => $counter) {
                        if ($record[$field] === '') {
                            $record['blockers'][] = $field.'_missing';
                            $counts[$counter]++;
                        }
                    }
                    if ($record['study_period'] === null) {
                        $record['blockers'][] = 'ordinal_study_term_invalid';
                        $counts['invalid_ordinal_term']++;
                    }
                    if ($year === null) {
                        $record['year'] = null;
                        $held[] = $record + ['reason' => 'unresolved_year'];
                        $counts['unresolved_year']++;
                    } else {
                        $record['year'] = $year.'-'.($year + 1);
                        $marks[] = $record;
                        $counts['selected']++;
                        if ($year === 2025) {
                            $counts['included_2025_2026']++;
                        }
                    }
                }
                if (! $headers) {
                    throw new \InvalidArgumentException('Selected examination headers missing.');
                }
                $headers = false;
                foreach ($sheets[self::PLAN_SHEET] as $row => $cells) {
                    $cells = array_intersect_key($cells, array_flip(range('A', 'G')));
                    if ($row === 1) {
                        $this->headers($cells, ['A' => 'الكلية', 'B' => 'الفصل', 'C' => 'رمز المقرر', 'D' => 'اسم المقرر',
                            'E' => 'رمز المتطلب', 'F' => 'القسم', 'G' => 'عدد الساعات']);
                        $headers = true;

                        continue;
                    }
                    if (! array_filter($cells, fn ($c) => CompletionData::text($c['value'] ?? null) !== '')) {
                        continue;
                    }
                    $record = $this->record(self::PLAN_SHEET, $row, $cells, $expectedHash);
                    $record['study_period'] = TranscriptStudyPeriod::fromOrdinal($cells['B']['value'] ?? null);
                    $record['blockers'] = $record['study_period'] === null ? ['ordinal_study_term_invalid'] : [];
                    if ($this->text($cells, 'B') === '' && $this->text($cells, 'C') === '' && $this->text($cells, 'D') === '' && $this->text($cells, 'G') === '') {
                        $context[] = $record;
                    } elseif ($this->text($cells, 'C') === '' || $this->text($cells, 'D') === '' || $this->text($cells, 'G') === '') {
                        $incomplete[] = $record + ['reason' => 'incomplete_curriculum_row'];
                    } else {
                        $plans[] = $record;
                    }
                }
                if (! $headers) {
                    throw new \InvalidArgumentException('Selected curriculum headers missing.');
                }

                return ['contract' => self::CONTRACT, 'authority' => self::AUTHORITY,
                    'source' => ['path' => realpath($path), 'sha256' => $expectedHash, 'marks_sheet' => self::MARKS_SHEET, 'curriculum_sheet' => self::PLAN_SHEET],
                    'policy' => ['included_years' => 'all_explicit_source_years', 'excluded_years' => [], 'unknown_years' => 'held',
                        'credits' => 'الخطة_الدرسية.G_only_no_mark_credit_fallback',
                        'source_totals' => 'R_cached_no_recalculation', 'observations' => 'all_rows_and_all_five_examination_fields_preserved_no_best_row_collapse',
                        'supplementary_periods' => 'not_invented_from_row_year_or_ordinal',
                        'student_record_periods' => TranscriptStudyPeriod::POLICY, 'semesters_per_study_year' => 2,
                        'calendar_year' => 'source_B_preserved', 'alternate_sheets' => 'not_read_no_fallback',
                        'curriculum_identity' => 'explicit_unit_and_subject_required_no_global_code_substitution',
                        'legacy_artifacts' => 'unchanged_not_reinterpreted'],
                    'counts' => $counts + ['curriculum_rows' => count($plans), 'incomplete_curriculum_rows' => count($incomplete), 'curriculum_context_rows' => count($context)],
                    'marks' => $marks, 'held_marks' => $held, 'excluded_marks' => [],
                    'curriculum' => $plans, 'incomplete_curriculum' => $incomplete, 'curriculum_context' => $context,
                    'status' => 'PREPARED_NOT_APPLY_AUTHORIZATION', 'database_connected' => false, 'database_writes' => false,
                    'vba_executed' => false, 'formulas_calculated' => false];
            });
    }

    private function text(array $cells, string $column): string
    {
        return CompletionData::text($cells[$column]['value'] ?? null);
    }

    private function identifier(mixed $value): string
    {
        return mb_strtoupper(preg_replace('/[\s\x{200e}\x{200f}\x{202a}-\x{202e}\x{feff}]+/u', '', (string) $value));
    }

    private function headers(array $cells, array $expected): void
    {
        foreach ($expected as $column => $label) {
            if ($this->text($cells, $column) !== $label) {
                throw new \InvalidArgumentException('Selected worksheet layout changed: '.$column.'1');
            }
        }
    }

    private function record(string $sheet, int $row, array $cells, string $hash): array
    {
        return ['reference' => ['sheet' => $sheet, 'row' => $row, 'workbook_sha256' => $hash],
            'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
    }
}
