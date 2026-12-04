<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Approved spelling exceptions; never edit source cells or use them as global title aliases. */
final class SharedCatalogueTitleDecisions
{
    public const PROFILE = 'shared-plan-approved-titles.2026-12-04.v1';

    private const WORKBOOK = '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b';

    private const RULES = [
        141 => ['code' => 'CE314', 'id' => 864, 'title' => 'منشآت بيتون مسلح (1)',
            'row_hash' => '7e9db1cf024c8fbbc57e77be40fbaf03063dfec3227cbbc52ba804c05da3d415',
            'known_titles' => ['منشأت بيتون مسلح (1)', 'منشأ تبيتون مسلح (1)', 'منشآت بيتون مسلح (1)']],
        152 => ['code' => 'CE411', 'id' => 872, 'title' => 'هندسة الأساسات (1)',
            'row_hash' => '931ceeedfc0b94500c8516e4219a878312d2130009e5563c53030673d9a8a9b5',
            'known_titles' => ['هندسة الأساسات (1)', 'هندسة الأساسيات(1)']],
        159 => ['code' => 'CE421', 'id' => 875, 'title' => 'هندسة الأساسات (2)',
            'row_hash' => 'b10689e33643bf20b144a07cf3fd6b82523219895286d4583dc13bff7b94ecb8',
            'known_titles' => ['هندسة الأساسات (2)', 'هندسة الأساسيات(2)']],
    ];

    public function forRow(array $row): ?array
    {
        $ref = $row['reference'] ?? [];
        if (($ref['workbook_sha256'] ?? null) !== self::WORKBOOK || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
            || ! isset(self::RULES[$ref['row'] ?? ''])) {
            return null;
        }
        $rule = self::RULES[$ref['row']];
        $intact = ($row['row_hash'] ?? null) === $rule['row_hash']
            && hash_equals($rule['row_hash'], CompletionData::hash($row['cells'] ?? []));

        return ['profile' => self::PROFILE, 'decision' => 'user_approved_spelling_exception',
            'source_reference' => $ref, 'source_row_hash' => $row['row_hash'] ?? null,
            'original_source_title' => $row['cells']['D']['value'] ?? null,
            'target_course_id' => $rule['id'], 'target_code' => $rule['code'], 'approved_title' => $rule['title'],
            'blockers' => $intact ? [] : ['approved_title_source_changed']];
    }

    public function resolve(array $row, array $course): array
    {
        $decision = $this->forRow($row);
        if ($decision === null) {
            throw new \InvalidArgumentException('No title approval exists for this exact source reference.');
        }
        $rule = self::RULES[$row['reference']['row']];
        if ((string) ($course['course_id'] ?? '') !== (string) $rule['id']
            || ($course['course_code'] ?? null) !== $rule['code']
            || ! in_array($course['course_name'] ?? null, $rule['known_titles'], true)
            || ! preg_match('/^3(?:\.0+)?$/D', (string) ($course['credit_hours'] ?? ''))
            || (int) ($course['is_active'] ?? 0) !== 1) {
            $decision['blockers'][] = 'approved_title_target_changed';
        }

        return $decision;
    }
}
