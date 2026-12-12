<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Services\AcademicCatalogTransaction;
use App\Services\StudentCompletion\CompletionData;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/** Source-qualified correction of empty experimental registrations, never an ordinary withdrawal. */
final class ExperimentalRegistrationReview
{
    public const MANIFEST = 'experimental-registration-correction.targets.v1';

    public const MAX_TARGETS = 500;

    /** Sub-readers own their snapshots. Do not turn a nested read-only verification into a catalog locking read. */
    public static function read(AcademicCatalogTransaction $catalogue, callable $work): mixed
    {
        $before = $catalogue->revision();
        $result = $work();
        if ($before !== $catalogue->revision()) {
            self::fail('read_context_changed');
        }

        return $result;
    }

    public static function fail(string $code): never
    {
        throw new AcademicCatalogException('Experimental registration correction stopped; preserve its source, review and UUID.', 'experimental_registration_'.$code);
    }

    public static function scalarRow(array $row): array
    {
        foreach ($row as &$v) {
            if ($v !== null) {
                $v = is_bool($v) ? (string) (int) $v : (string) $v;
            }
        }
        unset($v);
        ksort($row, SORT_STRING);

        return $row;
    }

    public static function utcEpoch(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (! $date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d H:i:s') !== $value) {
            self::fail('baseline_timestamp_invalid');
        }

        return $date->format('U');
    }

    /** TIMESTAMP instants, not session-specific wall-clock strings. DATE/DATETIME remain literal. */
    public static function matchesRegistration(array $expected, array $actual, array $epochs): bool
    {
        foreach (['created_at', 'updated_at'] as $field) {
            if (! is_string($expected[$field] ?? null) || (string) ($epochs[$field] ?? '') !== self::utcEpoch($expected[$field])) {
                return false;
            }
            unset($expected[$field], $actual[$field]);
        }

        return self::scalarRow($expected) === self::scalarRow($actual);
    }

    public static function timestampEpochs(array $ids): array
    {
        if (DB::getDriverName() === 'mysql') {
            $definitions = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'student_course_registrations')->whereIn('COLUMN_NAME', ['created_at', 'updated_at'])->get();
            if ($definitions->count() !== 2 || $definitions->contains(fn ($c) => strtolower($c->DATA_TYPE) !== 'timestamp'
                || (int) $c->DATETIME_PRECISION !== 0 || $c->IS_NULLABLE !== 'NO')) {
                self::fail('timestamp_schema_changed');
            }
        } elseif (DB::getDriverName() !== 'sqlite' || ! app()->environment('testing')) {
            self::fail('unsupported_database');
        }
        $out = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $q = DB::table('student_course_registrations')->whereIn('student_course_registration_id', $chunk);
            if (DB::getDriverName() === 'mysql') {
                $q->selectRaw('student_course_registration_id, UNIX_TIMESTAMP(created_at) AS created_epoch, UNIX_TIMESTAMP(updated_at) AS updated_epoch');
            }
            foreach ($q->get() as $row) {
                $out[(int) $row->student_course_registration_id] = DB::getDriverName() === 'mysql'
                    ? ['created_at' => (string) $row->created_epoch, 'updated_at' => (string) $row->updated_epoch]
                    : ['created_at' => self::utcEpoch($row->created_at), 'updated_at' => self::utcEpoch($row->updated_at)];
            }
        }

        return $out;
    }

    public function currentEnrollment(string $workbook, string $sha): array
    {
        if (! is_file($workbook) || ! hash_equals($sha, hash_file('sha256', $workbook))) {
            self::fail('workbook_changed');
        }
        $reader = new Xlsx;
        $reader->setReadDataOnly(true)->setLoadSheetsOnly('سجل_التسجيلات');
        $book = $reader->load($workbook);
        try {
            $sheet = $book->getSheetByName('سجل_التسجيلات');
            if (! $sheet || $sheet->getHighestDataRow() > 10000 || CompletionData::text($sheet->getCell('A1')->getValue()) !== 'الرقم الجامعي'
                || CompletionData::text($sheet->getCell('F1')->getValue()) !== 'رمز المقرر') {
                self::fail('current_enrollment_unproven');
            }
            $rows = [];
            for ($n = 2; $n <= $sheet->getHighestDataRow(); $n++) {
                $number = SharedMarkAuthority::number($sheet->getCell('A'.$n)->getOldCalculatedValue() ?? $sheet->getCell('A'.$n)->getValue());
                if ($number === '') {
                    continue;
                }
                $code = CompletionData::text($sheet->getCell('F'.$n)->getOldCalculatedValue() ?? $sheet->getCell('F'.$n)->getValue());
                $start = CompletionData::year($sheet->getCell('E'.$n)->getOldCalculatedValue() ?? $sheet->getCell('E'.$n)->getValue());
                if ($code === '' || $start === null) {
                    self::fail('current_enrollment_unproven');
                }
                $rows[] = ['row' => $n, 'student_number' => $number, 'course_code' => $code, 'year' => $start.'-'.($start + 1)];
            }

            return $rows;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** A missing mark, equivalence, unresolved identity or exact source context is never cleanup authority. */
    public function classify(array $student, array $course, string $year, int $semester, array $bundle, array $authority, array $current): ?string
    {
        $number = SharedMarkAuthority::number($student['student_number']);
        if ($number === '') {
            return null;
        }
        foreach ($current as $row) {
            if ($row['student_number'] === $number && $row['course_code'] === $course['course_code'] && $row['year'] === $year) {
                return null;
            }
        }
        if (isset($authority['held_students'][$number])) {
            return null;
        }
        $rows = array_values(array_filter([...$bundle['marks'], ...$bundle['held_marks']], fn ($r) => SharedMarkAuthority::number($r['student_number']) === $number));
        if ($rows === []) {
            return 'STUDENT_ABSENT_FROM_SOURCE';
        }
        $expected = $authority['students'][$number] ?? null;
        if (! $expected || $expected['student_id'] !== (int) $student['student_id'] || $expected['academic_program_id'] !== (int) $student['academic_program_id']) {
            return null;
        }
        $otherPeriod = false;
        $differentSubject = false;
        foreach ($rows as $source) {
            $decision = $authority['rows'][(string) $source['reference']['row']] ?? [];
            $target = $decision['course'] ?? null;
            if (! $target) {
                if ($source['course_code'] === $course['course_code'] || (new SharedCatalogueProjection)->sameSourceSubject($source['cells']['H']['value'] ?? null, $course['course_name'])) {
                    return null;
                }

                continue;
            }
            if ((int) $target['course_id'] !== (int) $course['course_id']) {
                $differentSubject = $differentSubject || $source['course_code'] === $course['course_code'];

                continue;
            }
            $sourceYear = $source['year'];
            if ($sourceYear === null && isset($decision['missing_year'])) {
                if (($student['enrollment_date'] ?? null) !== ($decision['missing_year']['expected_enrollment_date'] ?? null)) {
                    return null;
                }
                $sourceYear = $decision['missing_year']['year'];
            }
            if ($sourceYear === null || ! in_array($source['actual_semester'], [1, 2], true)) {
                return null;
            }
            if ($sourceYear === $year && $source['actual_semester'] === $semester) {
                return null;
            }
            $otherPeriod = true;
        }

        return $otherPeriod ? 'SOURCE_ONLY_IN_OTHER_PERIOD' : ($differentSubject ? 'SOURCE_CODE_MAPS_TO_DIFFERENT_APPROVED_SUBJECT' : 'SUBJECT_ABSENT_FROM_STUDENT_SOURCE');
    }
}
