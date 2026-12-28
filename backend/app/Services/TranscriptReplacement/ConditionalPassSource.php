<?php

namespace App\Services\TranscriptReplacement;

use App\Services\HistoricalExams\ExamProjection;
use App\Services\StudentCompletion\CompletionData as D;

/** Read cached evidence only. A matching band by itself is never authority to pass. */
final class ConditionalPassSource
{
    public function __construct(private TranscriptWorkbookSource $reader) {}

    public function load(string $workbook, string $hash, array $scope): array
    {
        if (! $scope || ! array_is_list($scope) || count($scope) > 200) {
            throw new \InvalidArgumentException('Invalid conditional pass scope.');
        }
        $sheet = TranscriptWorkbookSource::MARKS_SHEET;

        return $this->reader->consumeSelectedSheets($workbook, $hash, [$sheet], function ($sheets) use ($scope, $sheet) {
            $targets = $highest = $selected = $rows = [];
            $wanted = array_flip(array_column($scope, 'row'));
            foreach ($sheets[$sheet] as $i => $cells) {
                if (isset($wanted[$i])) {
                    $rows[$i] = $cells;
                }
                $key = self::key($cells);
                $mark = ExamProjection::cents($cells['L']['value'] ?? null);
                if ($key && $mark !== null) {
                    $highest[$key][] = $mark;
                }
            }
            foreach ($scope as $link) {
                $rid = $link['registration_id'] ?? null;
                $row = $link['row'] ?? null;
                $cells = $rows[$row] ?? [];
                $value = static fn ($column) => D::text($cells[$column]['value'] ?? null);
                $mark = ExamProjection::cents($value('L'));
                $key = self::key($cells);
                if (! is_int($row) || $row < 2 || ! is_int($rid) || $rid < 1 || isset($selected[$rid])
                    || ! $key || isset($targets[$key]) || D::hash($cells) !== ($link['row_hash'] ?? null)
                    || $value('M') !== 'ناجح شرطي' || $mark < 5000 || $mark >= 6000
                    || ! ctype_digit($value('G')) || (int) $value('G') <= 0
                    || $value('F') === '' || $value('A') === '') {
                    throw new \InvalidArgumentException('Conditional pass row not supported.');
                }
                $targets[$key] = $rid;
                $selected[$rid] = [
                    'number' => SharedMarkAuthority::number($value('H')), 'code' => $value('E'),
                    'title' => $value('F'), 'faculty' => $value('A'), 'credits' => (int) $value('G'),
                    'year' => D::year($value('R')), 'semester' => self::semester($value('D')),
                    'mark' => $mark, 'row' => $row, 'row_hash' => D::hash($cells),
                ];
            }
            foreach ($targets as $key => $rid) {
                $mark = $selected[$rid]['mark'];
                if (count(array_filter($highest[$key] ?? [], fn ($m) => $m >= $mark)) !== 1) {
                    throw new \InvalidArgumentException('Conflicting or ambiguous highest transcript total.');
                }
            }

            return $selected;
        });
    }

    private static function semester(string $term): ?int
    {
        return ctype_digit($term) && (int) $term > 0 ? 1 + ((int) $term - 1) % 2 : null;
    }

    private static function key(array $cells): ?string
    {
        $number = SharedMarkAuthority::number($cells['H']['value'] ?? null);
        $code = D::text($cells['E']['value'] ?? null);
        $year = D::year($cells['R']['value'] ?? null);
        $semester = self::semester(D::text($cells['D']['value'] ?? null));

        return $number && $code && $year && $semester ? D::hash([$number, $code, $year, $semester]) : null;
    }
}
