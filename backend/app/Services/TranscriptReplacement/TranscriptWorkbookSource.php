<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Fixed, offline source selection. Does not calculate cells, connect to a DB or authorize replacement. */
final class TranscriptWorkbookSource
{
    public const CONTRACT = 'transcript-workbook-replacement.source.v2';

    public const MARKS_SHEET = 'OutcomeofMater';

    public const PLAN_SHEET = 'DBMater';

    private const MAX_XML_BYTES = 67108864;

    private const MAX_ROWS = 100000;

    /** Share the bounded cached-cell decoder without changing issued v2 artifacts. */
    public function consumeSelectedSheets(string $path, string $expectedHash, array $selected, callable $consume): array
    {
        if ($selected === [] || count($selected) !== count(array_unique($selected))) {
            throw new \InvalidArgumentException('Selected workbook sheets must be explicit and unique.');
        }
        $this->fingerprint($path, $expectedHash);
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('Cannot open the selected academic workbook.');
        }
        try {
            $strings = $this->sharedStrings($zip);
            $paths = $this->sheetPaths($zip, $selected);
            $sheets = [];
            foreach ($selected as $name) {
                if (! isset($paths[$name])) {
                    throw new \InvalidArgumentException('Required source sheet missing: '.$name);
                }
                $sheets[$name] = $this->rows($zip, $paths[$name], $strings);
            }
            $result = $consume($sheets);
            $this->fingerprint($path, $expectedHash);

            return $result;
        } finally {
            $zip->close();
        }
    }

    public function prepare(string $path, string $expectedHash): array
    {
        $this->fingerprint($path, $expectedHash);
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('Cannot open the selected transcript workbook.');
        }

        try {
            $strings = $this->sharedStrings($zip);
            $sheets = $this->sheetPaths($zip);
            foreach ([self::MARKS_SHEET, self::PLAN_SHEET] as $required) {
                if (! isset($sheets[$required])) {
                    throw new \InvalidArgumentException('Required source sheet missing: '.$required);
                }
            }

            $marks = [];
            $held = [];
            $excluded = [];
            $planRows = [];
            $planIncomplete = [];
            $contextRows = [];
            $counts = ['observations' => 0, 'selected' => 0, 'excluded_2025_2026' => 0, 'unresolved_year' => 0,
                'unsupported_year' => 0, 'missing_student_number' => 0, 'missing_course_code' => 0,
                'invalid_ordinal_term' => 0];
            $headersSeen = false;
            foreach ($this->rows($zip, $sheets[self::MARKS_SHEET], $strings) as $row => $cells) {
                if ($row === 1) {
                    $this->headers($cells, ['D' => 'الفصل', 'E' => 'رمز المقرر', 'F' => 'اسم المقرر',
                        'H' => 'الرقم الجامعي', 'I' => 'الاسم', 'J' => 'درجة اعمال', 'K' => 'الامتحان النهائي',
                        'L' => 'نهائي الفصل', 'R' => 'العام الدراسي'], self::MARKS_SHEET);
                    $headersSeen = true;

                    continue;
                }
                if ($this->text($cells, 'H') === '' && $this->text($cells, 'I') === '') {
                    continue;
                }
                $counts['observations']++;
                $year = CompletionData::year($cells['R']['value'] ?? null);
                $record = $this->record(self::MARKS_SHEET, $row, $cells, $expectedHash);
                if ($year === 2025) {
                    $excluded[] = ['reference' => $record['reference'], 'row_hash' => $record['row_hash'], 'reason' => 'excluded_2025_2026'];
                    $counts['excluded_2025_2026']++;

                    continue;
                }
                if ($year === null || ! in_array($year, [2023, 2024], true)) {
                    $reason = $year === null ? 'unresolved_year' : 'unsupported_year';
                    $held[] = $record + ['reason' => $reason];
                    $counts[$reason]++;

                    continue;
                }
                $record['year'] = $year.'-'.($year + 1);
                $record['student_number'] = $this->identifier($cells['H']['value'] ?? null);
                $record['course_code'] = $this->identifier($cells['E']['value'] ?? null);
                $record['advisory_term'] = $cells['D']['value'] ?? null;
                $period = TranscriptStudyPeriod::fromOrdinal($record['advisory_term']);
                $record['study_period'] = $period;
                $record['actual_semester'] = $period['semester_in_study_year'] ?? null;
                $record['calendar_year_source'] = 'OutcomeofMater.R';
                $record['coursework'] = $cells['J']['value'] ?? null;
                $record['examination'] = $cells['K']['value'] ?? null;
                $record['total'] = $cells['L']['value'] ?? null;
                $record['display_outcome'] = $cells['M']['value'] ?? null;
                $record['blockers'] = [];
                if ($period === null) {
                    $record['blockers'][] = 'ordinal_study_term_invalid';
                    $counts['invalid_ordinal_term']++;
                }
                if ($record['student_number'] === '') {
                    $record['blockers'][] = 'student_number_missing';
                    $counts['missing_student_number']++;
                }
                if ($record['course_code'] === '') {
                    $record['blockers'][] = 'course_code_missing';
                    $counts['missing_course_code']++;
                }
                // A missing component/zero/aggregate is preserved, never recalculated or invented here.
                // The approved ordinal rule supplies the within-year semester. Calendar year remains R.
                $marks[] = $record;
                $counts['selected']++;
            }
            if (! $headersSeen) {
                throw new \InvalidArgumentException('Transcript marks headers missing.');
            }

            $planHeaders = false;
            foreach ($this->rows($zip, $sheets[self::PLAN_SHEET], $strings) as $row => $cells) {
                $cells = array_intersect_key($cells, array_flip(range('A', 'G')));
                if ($row === 1) {
                    $this->headers($cells, ['A' => 'رمز الكلية', 'B' => 'القسم', 'C' => 'الفصل',
                        'D' => 'رمز المقرر', 'E' => 'اسم المقرر', 'F' => 'الساعات المعتمدة', 'G' => 'المتطلب'], self::PLAN_SHEET);
                    $planHeaders = true;

                    continue;
                }
                if (! array_filter($cells, fn (array $c) => CompletionData::text($c['value'] ?? null) !== '')) {
                    continue;
                }
                $record = $this->record(self::PLAN_SHEET, $row, $cells, $expectedHash);
                if ($this->text($cells, 'C') === '' && $this->text($cells, 'D') === ''
                    && $this->text($cells, 'E') === '' && $this->text($cells, 'F') === '') {
                    $contextRows[] = $record;
                } elseif ($this->text($cells, 'D') === '' || $this->text($cells, 'E') === '' || $this->text($cells, 'F') === '') {
                    $planIncomplete[] = $record + ['reason' => 'incomplete_curriculum_row'];
                } else {
                    $record['study_period'] = TranscriptStudyPeriod::fromOrdinal($cells['C']['value'] ?? null);
                    $record['blockers'] = $record['study_period'] === null ? ['ordinal_study_term_invalid'] : [];
                    $planRows[] = $record;
                }
            }
            if (! $planHeaders) {
                throw new \InvalidArgumentException('Transcript curriculum headers missing.');
            }

            $this->fingerprint($path, $expectedHash);

            return ['contract' => self::CONTRACT, 'source' => ['path' => realpath($path), 'sha256' => $expectedHash,
                'marks_sheet' => self::MARKS_SHEET, 'curriculum_sheet' => self::PLAN_SHEET],
                'policy' => ['included_years' => ['2023-2024', '2024-2025'], 'excluded_years' => ['2025-2026'],
                    'unknown_years' => 'held', 'alternate_marks_sheet' => 'not_read_no_fallback',
                    'student_record_periods' => TranscriptStudyPeriod::POLICY,
                    'semesters_per_study_year' => 2,
                    'calendar_year' => 'source_R_preserved_not_derived_from_ordinal_or_cohort',
                    'source_totals' => 'L_cached_no_recalculation',
                    'previous_explicit_academic_decisions' => 'preserved_not_replaced_by_a_source_label'],
                'counts' => $counts + ['curriculum_rows' => count($planRows), 'incomplete_curriculum_rows' => count($planIncomplete),
                    'curriculum_context_rows' => count($contextRows)],
                'marks' => $marks, 'held_marks' => $held, 'excluded_marks' => $excluded,
                'curriculum' => $planRows, 'incomplete_curriculum' => $planIncomplete, 'curriculum_context' => $contextRows,
                'status' => 'PREPARED_NOT_APPLY_AUTHORIZATION', 'database_connected' => false,
                'database_writes' => false, 'vba_executed' => false, 'formulas_calculated' => false];
        } finally {
            $zip->close();
        }
    }

    private function fingerprint(string $path, string $hash): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($path) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Workbook is missing or its reviewed SHA-256 differs.');
        }
    }

    private function xml(string $text): \SimpleXMLElement
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text)) {
            throw new \InvalidArgumentException('Source XML declarations are not allowed.');
        }
        $xml = simplexml_load_string($text, options: LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        if ($xml === false) {
            throw new \InvalidArgumentException('Invalid source XML.');
        }

        return $xml;
    }

    private function entry(\ZipArchive $zip, string $name, bool $optional = false): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            if ($optional) {
                return null;
            }
            throw new \InvalidArgumentException('Required workbook part missing: '.$name);
        }
        if ($stat['size'] > self::MAX_XML_BYTES) {
            throw new \InvalidArgumentException('Workbook XML exceeds the bounded reader limit.');
        }
        $text = $zip->getFromName($name);
        if ($text === false || strlen($text) > self::MAX_XML_BYTES) {
            throw new \InvalidArgumentException('Workbook part is unreadable or oversized.');
        }

        return $text;
    }

    private function sharedStrings(\ZipArchive $zip): array
    {
        $strings = [];
        $text = $this->entry($zip, 'xl/sharedStrings.xml', true);
        if ($text === null) {
            return $strings;
        }
        foreach ($this->xml($text)->si as $item) {
            $value = '';
            foreach ($item->xpath('.//*[local-name()="t"]') as $part) {
                $value .= (string) $part;
            }
            $strings[] = $value;
        }

        return $strings;
    }

    private function sheetPaths(\ZipArchive $zip, array $selected = [self::MARKS_SHEET, self::PLAN_SHEET]): array
    {
        $rels = [];
        $paths = [];
        foreach ($this->xml($this->entry($zip, 'xl/_rels/workbook.xml.rels'))->Relationship as $rel) {
            if ((string) $rel['TargetMode'] === 'External') {
                continue;
            }
            $target = str_replace('\\', '/', (string) $rel['Target']);
            if (in_array('..', explode('/', $target), true)) {
                throw new \InvalidArgumentException('Workbook sheet relationship escapes its package.');
            }
            $rels[(string) $rel['Id']] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
        }
        foreach ($this->xml($this->entry($zip, 'xl/workbook.xml'))->sheets->sheet as $sheet) {
            $name = (string) $sheet['name'];
            if (! in_array($name, $selected, true)) {
                continue;
            }
            $id = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($paths[$name]) || ! isset($rels[$id])) {
                throw new \InvalidArgumentException('Duplicate or unresolved selected sheet.');
            }
            $paths[$name] = $rels[$id];
        }

        return $paths;
    }

    private function rows(\ZipArchive $zip, string $path, array $strings): \Generator
    {
        $text = $this->entry($zip, $path);
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text)) {
            throw new \InvalidArgumentException('Source XML declarations are not allowed.');
        }
        $reader = new \XMLReader;
        $reader->XML($text, null, LIBXML_NONET | LIBXML_COMPACT);
        $previous = 0;
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'row') {
                    continue;
                }
                $row = $this->xml($reader->readOuterXml());
                $number = (int) $row['r'];
                if ($number <= $previous || $number > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('Non-increasing or oversized source row index.');
                }
                $previous = $number;
                $cells = [];
                foreach ($row->c as $cell) {
                    $address = (string) $cell['r'];
                    if (! preg_match('/^([A-Z]+)(\d+)$/D', $address, $m) || (int) $m[2] !== $number) {
                        throw new \InvalidArgumentException('Source cell address disagrees with its row.');
                    }
                    $column = $m[1];
                    if (strlen($column) > 1 || $column > 'U') {
                        continue;
                    }
                    if (isset($cells[$column])) {
                        throw new \InvalidArgumentException('Duplicate source cell address.');
                    }
                    $type = (string) $cell['t'];
                    $raw = isset($cell->v) ? (string) $cell->v : null;
                    $value = match ($type) {
                        's' => $raw === null ? null : ($strings[(int) $raw] ?? throw new \InvalidArgumentException('Missing source shared string.')),
                        'inlineStr' => implode('', array_map(fn ($t) => (string) $t, $cell->xpath('.//*[local-name()="t"]'))),
                        'b' => $raw === null ? null : $raw === '1',
                        default => $raw,
                    };
                    if ($value !== null || isset($cell->f)) {
                        $cells[$column] = ['value' => $value];
                        if (isset($cell->f)) {
                            $cells[$column]['formula'] = (string) $cell->f;
                            $cells[$column]['formula_attributes'] = [];
                            foreach ($cell->f->attributes() as $key => $val) {
                                $cells[$column]['formula_attributes'][(string) $key] = (string) $val;
                            }
                        }
                    }
                }
                yield $number => $cells;
            }
        } finally {
            $reader->close();
        }
    }

    private function headers(array $cells, array $expected, string $sheet): void
    {
        foreach ($expected as $column => $label) {
            if ($this->text($cells, $column) !== $label) {
                throw new \InvalidArgumentException('Selected worksheet layout changed: '.$sheet.'/'.$column.'1');
            }
        }
    }

    private function text(array $cells, string $column): string
    {
        return CompletionData::text($cells[$column]['value'] ?? null);
    }

    private function identifier(mixed $value): string
    {
        return mb_strtoupper(preg_replace('/[\s\x{200e}\x{200f}\x{202a}-\x{202e}\x{feff}]+/u', '', (string) $value));
    }

    private function record(string $sheet, int $row, array $cells, string $hash): array
    {
        return ['reference' => ['sheet' => $sheet, 'row' => $row, 'workbook_sha256' => $hash],
            'row_hash' => CompletionData::hash($cells), 'cells' => $cells];
    }
}
