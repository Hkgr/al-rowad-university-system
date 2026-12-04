<?php

namespace App\Services\TranscriptReplacement;

/** Explicit user-approved ordering; it does not infer a calendar year or exam date. */
final class TranscriptStudyPeriod
{
    public const POLICY = 'student-record.two-semesters-per-study-year.2026-12-03.v1';

    public static function fromOrdinal(mixed $value): ?array
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $text = trim(strtr((string) $value, array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789')
        )));
        if (! preg_match('/^[0-9]{1,3}$/D', $text) || (int) $text < 1) {
            return null;
        }
        $ordinal = (int) $text;

        return [
            'ordinal_term' => $ordinal,
            'study_year' => intdiv($ordinal - 1, 2) + 1,
            'semester_in_study_year' => (($ordinal - 1) % 2) + 1,
            'authority' => self::POLICY,
        ];
    }
}
