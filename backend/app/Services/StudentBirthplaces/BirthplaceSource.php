<?php

namespace App\Services\StudentBirthplaces;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedMarkAuthority;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;

/** New demographic contract; never changes issued admissions/reconciliation artifacts. */
final class BirthplaceSource
{
    public const CONTRACT = 'student-birthplaces.source.v1';

    public const POLICY = 'student-affairs-first-transcript-for-blanks.2026-12-12.v1';

    public function __construct(private TranscriptWorkbookSource $reader) {}

    public function prepare(string $roster, string $rosterHash, string $transcript, string $transcriptHash): array
    {
        $excluded = [];
        $primary = $this->read($roster, $rosterHash, 'بيانات الطلاب', 3, 'A', 'H', true, $excluded);
        $secondary = $this->read($transcript, $transcriptHash, 'Data', 2, 'P', 'G', false, $excluded);
        $numbers = array_unique([...array_keys($primary), ...array_keys($secondary)]);
        sort($numbers, SORT_STRING);
        if (count($numbers) > 5000) {
            throw new \InvalidArgumentException('Birthplace source exceeds the bounded review size.');
        }
        $rows = [];
        foreach ($numbers as $number) {
            $a = $primary[$number] ?? [];
            $b = $secondary[$number] ?? [];
            $chosen = $a !== [] ? $a : $b;
            $values = array_values(array_unique(array_column($chosen, 'value')));
            $value = count($values) === 1 ? $values[0] : null;
            $rows[] = ['student_number' => $number, 'place_of_birth' => $value,
                'selected_source' => $a !== [] ? 'student_affairs' : 'transcript',
                'source_conflict' => count($values) !== 1,
                'secondary_disagrees' => $a !== [] && $b !== [] && array_values(array_unique(array_column($b, 'value'))) !== $values,
                'evidence' => ['student_affairs' => $a, 'transcript' => $b]];
        }

        return CompletionData::canonical(['contract' => self::CONTRACT, 'policy' => self::POLICY,
            'sources' => ['student_affairs' => $rosterHash, 'transcript' => $transcriptHash],
            'rows' => $rows, 'excluded_rows' => $excluded,
            'counts' => ['numbered_subjects' => count($rows), 'source_conflicts' => count(array_filter($rows, fn ($r) => $r['source_conflict'])),
                'primary_precedence_decisions' => count(array_filter($rows, fn ($r) => $r['secondary_disagrees'])),
                'transcript_fallbacks' => count(array_filter($rows, fn ($r) => $r['selected_source'] === 'transcript'))],
            'database_writes' => false, 'status' => 'PREPARED_NOT_LIVE_REVIEW']);
    }

    private function read(string $path, string $hash, string $sheet, int $header, string $numberColumn, string $birthColumn, bool $example, array &$excluded): array
    {
        return $this->reader->consumeSelectedSheets($path, $hash, [$sheet], function ($sheets) use ($hash, $sheet, $header, $numberColumn, $birthColumn, $example, &$excluded) {
            $rows = [];
            $seenHeader = false;
            foreach ($sheets[$sheet] as $n => $cells) {
                if ($n === $header) {
                    if (trim((string) ($cells[$numberColumn]['value'] ?? '')) !== 'الرقم الجامعي'
                        || trim((string) ($cells[$birthColumn]['value'] ?? '')) !== 'مكان الولادة') {
                        throw new \InvalidArgumentException('Birthplace source headers changed.');
                    }
                    $seenHeader = true;
                }
                if ($n <= $header) {
                    continue;
                }
                $reference = ['workbook_sha256' => $hash, 'sheet' => $sheet, 'row' => $n];
                if ($example && $n === 4) {
                    $excluded[] = $reference + ['reason' => 'documented_template_example'];

                    continue;
                }
                $raw = $cells[$birthColumn]['value'] ?? null;
                if ($raw === null || trim((string) $raw) === '') {
                    continue;
                }
                $number = SharedMarkAuthority::number($cells[$numberColumn]['value'] ?? null);
                if (! preg_match('/^R[0-9]{8}$/D', $number)) {
                    $excluded[] = $reference + ['reason' => 'missing_or_invalid_university_number', 'source_number' => $cells[$numberColumn] ?? null];

                    continue;
                }
                $value = trim((string) $raw);
                if (mb_strlen($value) > 255 || preg_match('/^[0-9.\-]+$/D', $value)) {
                    $excluded[] = $reference + ['reason' => 'invalid_birthplace_value', 'student_number' => $number];

                    continue;
                }
                $rows[$number][] = ['reference' => $reference, 'value' => $value,
                    'cells' => [$numberColumn => $cells[$numberColumn], $birthColumn => $cells[$birthColumn]]];
            }
            if (! $seenHeader) {
                throw new \InvalidArgumentException('Missing birthplace source header.');
            }

            return $rows;
        });
    }
}
