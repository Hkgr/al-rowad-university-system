<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Decisions are separate from source facts. Source files must be reconstructed before a live review. */
final class SharedExamIdentityDecisions
{
    public const PROFILE = 'shared-exam-identities.2026-12-04.v2';

    private const WORKBOOK = '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b';

    private const RULES = [
        'BR111' => ['id' => 413, 'source_name' => 'مخبر برمجة 1', 'target_name' => 'برمجة (1) C++',
            'rows' => [3511, 3540, 9111, 9132, 10773, 13487]],
        'BR121' => ['id' => 414, 'source_name' => 'مختبر برمجة (2)', 'target_name' => 'برمجة (2) C++',
            'rows' => [1145, 2195, 2664, 6246, 9113, 9624, 10797]],
    ];

    /** User-authorized historical subject code, never a recoding of existing CES324. */
    public function forCurriculum(array $row): ?array
    {
        $ref = $row['reference'] ?? [];
        if (($ref['workbook_sha256'] ?? null) !== self::WORKBOOK || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
            || ($ref['row'] ?? null) !== 150) {
            return null;
        }
        $expected = 'e2fe38670b2ba445edb8beb9c493080f7b057ee08a434a7fa51e4efb0f985938';
        $intact = ($row['row_hash'] ?? null) === $expected && hash_equals($expected, CompletionData::hash($row['cells'] ?? []));

        return ['profile' => self::PROFILE, 'decision' => 'user_approved_distinct_historical_transportation_origin',
            'source_reference' => $ref, 'source_row_hash' => $row['row_hash'] ?? null,
            'original_plan_code' => 'CES32X', 'original_mark_code' => 'CES324',
            'target_code' => 'CE-TR324-LEGACY', 'target_name' => 'هندسة مواصلات(2)', 'credit_hours' => 3,
            'preserve_existing_ces324' => true, 'blockers' => $intact ? [] : ['approved_transportation_source_changed']];
    }

    public function review(array $bundle, array $state): array
    {
        $decisions = [];
        $blockers = [];
        $seen = [];
        if (($bundle['source']['sha256'] ?? null) !== self::WORKBOOK) {
            return ['profile' => self::PROFILE, 'decisions' => [], 'blockers' => [], 'scope' => 'exact_source_rows_only'];
        }
        foreach ([...($bundle['marks'] ?? []), ...($bundle['held_marks'] ?? [])] as $row) {
            foreach (self::RULES as $code => $rule) {
                $ref = $row['reference'] ?? [];
                $number = $ref['row'] ?? null;
                if (! in_array($number, $rule['rows'], true)) {
                    continue;
                }
                $key = SharedExamWorkbookSource::MARKS_SHEET.':'.$number;
                $cells = $row['cells'] ?? [];
                $valid = ! isset($seen[$key]) && ($ref['sheet'] ?? null) === SharedExamWorkbookSource::MARKS_SHEET
                    && ($ref['workbook_sha256'] ?? null) === self::WORKBOOK
                    && hash_equals((string) ($row['row_hash'] ?? ''), CompletionData::hash($cells))
                    && CompletionData::text($cells['D']['value'] ?? null) === 'الهندسة المعلوماتية وتقاناتها'
                    && CompletionData::text($cells['H']['value'] ?? null) === $rule['source_name']
                    && CompletionData::text($cells['F']['value'] ?? null) === '';
                $seen[$key] = true;
                $targets = array_values(array_filter($state['courses'], fn ($c) => ($c['course_code'] ?? null) === $code));
                $target = count($targets) === 1 ? $targets[0] : null;
                $departments = array_column($state['departments'], null, 'department_id');
                $colleges = array_column($state['colleges'], null, 'college_id');
                $owner = false;
                foreach ($state['course_departments'] ?? [] as $link) {
                    if ((string) $link['course_id'] !== (string) ($target['course_id'] ?? '')) {
                        continue;
                    }
                    $d = $departments[$link['department_id']] ?? null;
                    if (($colleges[$d['college_id'] ?? '']['college_code'] ?? null) === 'FIE') {
                        $owner = true;
                    }
                }
                $targetValid = $target && (int) $target['course_id'] === $rule['id'] && $owner
                    && CompletionData::text($target['course_name']) === $rule['target_name']
                    && preg_match('/^4(?:\.0+)?$/D', (string) $target['credit_hours'])
                    && (int) ($target['is_active'] ?? 0) === 1;
                $reasons = [];
                if (! $valid) {
                    $reasons[] = 'approved_lab_source_changed:'.$key;
                }
                if (! $targetValid) {
                    $reasons[] = 'approved_programming_target_changed:'.$code;
                }
                $blockers = [...$blockers, ...$reasons];
                $decisions[] = ['source_reference' => $ref, 'source_row_hash' => $row['row_hash'] ?? null,
                    'original_source_code' => $cells['F']['value'] ?? null, 'original_source_name' => $cells['H']['value'] ?? null,
                    'decision' => 'user_corrected_lab_is_same_programming_subject', 'target_code' => $code,
                    'target_course_id' => $targetValid ? $rule['id'] : null, 'target_hash' => $targetValid ? CompletionData::hash($target) : null,
                    'action' => $valid && $targetValid ? 'REUSE_ORIGIN' : 'BLOCKED', 'blockers' => $reasons,
                    'marks' => 'retain_all_observations_never_sum', 'student_eligibility' => 'independent_review_required'];
            }
        }
        if (count($decisions) !== 13) {
            $blockers[] = 'approved_lab_reference_missing_or_duplicated';
        }

        $curriculumDecisions = [];
        foreach ([...($bundle['curriculum'] ?? []), ...($bundle['incomplete_curriculum'] ?? [])] as $row) {
            if ($decision = $this->forCurriculum($row)) {
                $curriculumDecisions[] = $decision;
                $blockers = [...$blockers, ...$decision['blockers']];
            }
        }
        if (array_key_exists('curriculum', $bundle) && count($curriculumDecisions) !== 1) {
            $blockers[] = 'approved_transportation_reference_missing_or_duplicated';
        }

        return CompletionData::canonical(['profile' => self::PROFILE, 'decisions' => $decisions, 'curriculum_decisions' => $curriculumDecisions,
            'blockers' => array_values(array_unique($blockers)), 'scope' => 'exact_source_rows_only',
            'previous_artifacts' => 'unchanged', 'database_writes' => false]);
    }
}
