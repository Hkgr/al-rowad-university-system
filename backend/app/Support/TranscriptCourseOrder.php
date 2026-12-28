<?php

namespace App\Support;

/** Display order only. The workbook never supplies transcript rows or grades at request time. */
final class TranscriptCourseOrder
{
    public const SOURCE_SHA256 = '8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10';

    public const INDEX_SHA256 = '65e25ac35b28d99d6ca0ee701684479f584882a14c7afd067b51c1e2ee50429e';

    public const INDEX_PATH = 'app/transcript-order/outcome-v1.json';

    public function __construct(
        private readonly ?string $path = null,
        private readonly string $expectedHash = self::INDEX_SHA256,
    ) {}

    /** Offline only. OutcomeofMater rows come in worksheet order from TranscriptWorkbookSource. */
    public static function compile(iterable $rows): string
    {
        $orders = [];
        foreach ($rows as $row => $cells) {
            if ($row < 2) {
                continue;
            }
            $number = trim((string) ($cells['H']['value'] ?? ''));
            $code = self::code($cells['E']['value'] ?? '');
            if ($number === '' || $code === '') {
                continue;
            }

            // Repeated attempts must not move the code from its first position.
            $orders[hash('sha256', $number)][$code] = true;
        }

        ksort($orders, SORT_STRING);

        return json_encode(array_map('array_keys', $orders), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
    }

    /** @return array<string,int> Position of each displayed code for this student only. */
    public function ranks(?string $studentNumber): array
    {
        $number = trim((string) $studentNumber);
        $path = $this->path ?? storage_path(self::INDEX_PATH);
        if ($number === '' || ! is_file($path)) {
            return [];
        }

        // Bound the read and authenticate the exact bytes before decoding any private data.
        $bytes = @file_get_contents($path, false, null, 0, 524288);
        if ($bytes === false || ! hash_equals($this->expectedHash, hash('sha256', $bytes))) {
            report(new \RuntimeException('Transcript order index unavailable or changed. Using course codes.'));

            return [];
        }
        $orders = json_decode($bytes, true, 4, JSON_THROW_ON_ERROR);

        return array_flip($orders[hash('sha256', $number)] ?? []);
    }

    public static function sortKey(array $ranks, ?string $code): array
    {
        return [$ranks[self::code($code ?? '')] ?? PHP_INT_MAX, $code ?? ''];
    }

    private static function code(string $value): string
    {
        return strtoupper(trim($value));
    }
}
