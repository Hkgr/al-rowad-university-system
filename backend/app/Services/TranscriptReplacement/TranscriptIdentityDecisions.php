<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Explicit user decisions, separate from immutable workbook facts and old import profiles. */
final class TranscriptIdentityDecisions
{
    public const PROFILE = 'transcript-identities.2026-12-03.v2';

    private const WORKBOOK = '8fbe45fa22280da854af08da8efe556dc7a6d9a33b3590e93b100696cd832f10';

    private const FIE221 = [
        30 => ['subject' => 'ceai_differential_equations',
            'target_code' => 'CEAI-DE221', 'program_code' => 'RU-FIE-CEAI', 'can_create' => true,
            'row_hash' => '235ed4a416f259ec736814d3fd9ff4ec4ffe507b5522ea11c4f2f3dccfb73456'],
        85 => ['subject' => 'software_mathematical_analysis_4',
            'target_code' => 'FIE221', 'program_code' => 'RU2-FIE-BR', 'can_create' => false,
            'row_hash' => 'f1e51aa6b760634d5e6301ca79a1c1e4de67a9b4d6f7a054fc596d86df7497ec'],
    ];

    public function forCurriculum(array $row): ?array
    {
        $reference = $row['reference'] ?? [];
        if (($reference['workbook_sha256'] ?? null) !== self::WORKBOOK
            || ($reference['sheet'] ?? null) !== TranscriptWorkbookSource::PLAN_SHEET
            || ! isset(self::FIE221[$reference['row'] ?? ''])) {
            return null;
        }
        $decision = self::FIE221[$reference['row']];
        $intact = is_array($row['cells'] ?? null)
            && ($row['row_hash'] ?? null) === $decision['row_hash']
            && hash_equals($decision['row_hash'], CompletionData::hash($row['cells']));

        return [
            'profile' => self::PROFILE,
            'decision' => 'user_approved_distinct_subjects',
            'source_reference' => $reference,
            'expected_source_row_hash' => $decision['row_hash'],
            'subject_identity' => $intact ? $decision['subject'] : null,
            'source_code' => 'FIE221',
            'origin_matching' => 'separate_origins_never_code_only',
            'prerequisite_matching' => 'program_qualified_subject_identity',
            'target_course_id' => null,
            'target_code' => $intact ? $decision['target_code'] : null,
            'target_program_code' => $intact ? $decision['program_code'] : null,
            'source_prerequisite_text' => $intact ? $row['cells']['G']['value'] : null,
            'target_identity_verified' => false,
            'blockers' => $intact ? [] : ['approved_curriculum_source_changed'],
        ];
    }

    public function review(array $bundle, ?array $state = null): array
    {
        $decisions = [];
        foreach ($bundle['curriculum'] ?? [] as $row) {
            if ($decision = $this->forCurriculum($row)) {
                if ($state !== null && $decision['blockers'] === []) {
                    $decision['target_projection'] = $this->target($row, $state);
                }
                $decisions[] = $decision;
            }
        }
        $blockers = [];
        if (($bundle['source']['sha256'] ?? null) === self::WORKBOOK && count($decisions) !== count(self::FIE221)) {
            $blockers[] = 'approved_curriculum_reference_missing_or_duplicated';
        }
        $references = array_column(array_column($decisions, 'source_reference'), 'row');
        if (count($references) !== count(array_unique($references))) {
            $blockers[] = 'approved_curriculum_reference_missing_or_duplicated';
        }
        foreach ($decisions as $decision) {
            foreach ([...$decision['blockers'], ...($decision['target_projection']['blockers'] ?? [])] as $code) {
                $blockers[] = $code.':DBMater:'.$decision['source_reference']['row'];
            }
        }

        return ['profile' => self::PROFILE, 'decisions' => $decisions, 'blockers' => array_values(array_unique($blockers)),
            'scope' => 'exact_workbook_and_curriculum_rows_not_a_global_code_substitution',
            'target_identity_verification' => 'still_required',
            'marks_mapping' => 'not_inferred_from_a_code_or_a_generic_faculty_label',
            'database_writes' => false];
    }

    private function target(array $row, array $state): array
    {
        $rule = self::FIE221[$row['reference']['row']];
        $programs = array_values(array_filter($state['academic_programs'], fn ($p) => $p['program_code'] === $rule['program_code']));
        if (count($programs) !== 1) {
            return ['action' => 'BLOCKED', 'blockers' => ['approved_target_program_missing_or_ambiguous']];
        }
        $program = $programs[0];
        $departments = array_values(array_filter($state['departments'], fn ($d) => (string) $d['department_id'] === (string) $program['department_id']));
        $colleges = count($departments) === 1 ? array_values(array_filter($state['colleges'], fn ($c) => (string) $c['college_id'] === (string) $departments[0]['college_id'])) : [];
        if (count($colleges) !== 1 || $colleges[0]['college_code'] !== 'FIE'
            || (int) ($program['is_active'] ?? 0) !== 1 || ! empty($program['archived_at'])) {
            return ['action' => 'BLOCKED', 'blockers' => ['approved_target_program_context_changed']];
        }
        $courses = array_values(array_filter($state['courses'], fn ($c) => $c['course_code'] === $rule['target_code']));
        $context = ['program_id' => $program['academic_program_id'], 'program_hash' => CompletionData::hash($program),
            'department_hash' => CompletionData::hash($departments[0]), 'college_hash' => CompletionData::hash($colleges[0])];
        if ($courses === []) {
            return ['action' => $rule['can_create'] ? 'NEW_ORIGIN_REQUIRED' : 'BLOCKED',
                'target_code' => $rule['target_code'], 'target_name' => CompletionData::text($row['cells']['E']['value']),
                'credit_hours' => '3', 'contact_hours' => null, 'prerequisites' => $row['cells']['G']['value'],
                'context' => $context, 'blockers' => $rule['can_create'] ? [] : ['approved_existing_target_missing']];
        }
        if (count($courses) !== 1 || CompletionData::text($courses[0]['course_name']) !== CompletionData::text($row['cells']['E']['value'])
            || ! preg_match('/^3(?:\.0+)?$/D', (string) $courses[0]['credit_hours'])
            || (int) ($courses[0]['is_active'] ?? 0) !== 1) {
            return ['action' => 'BLOCKED', 'blockers' => ['approved_target_code_collision_or_identity_changed']];
        }
        $course = $courses[0];
        $version = $program['plan_state'] === 'legacy' ? null : $program['default_academic_plan_version_id'];
        if ($version === null && $program['plan_state'] !== 'legacy') {
            return ['action' => 'BLOCKED', 'blockers' => ['approved_target_plan_context_missing']];
        }
        if ($version !== null) {
            $fixed = array_values(array_filter($state['academic_plan_versions'], fn ($v) => (string) $v['academic_plan_version_id'] === (string) $version
                && (string) $v['academic_program_id'] === (string) $program['academic_program_id']
                && in_array($v['status'], ['approved', 'transitional'], true) && ! empty($v['fixed_at'])));
            if (count($fixed) !== 1) {
                return ['action' => 'BLOCKED', 'blockers' => ['approved_target_plan_context_missing']];
            }
        }
        $memberships = array_values(array_filter($state['program_courses'], fn ($m) => (string) $m['academic_program_id'] === (string) $program['academic_program_id']
            && (string) $m['course_id'] === (string) $course['course_id'] && (int) $m['is_active'] === 1
            && ($version === null ? $m['academic_plan_version_id'] === null : (string) $m['academic_plan_version_id'] === (string) $version)));
        if (count($memberships) !== 1) {
            return ['action' => 'BLOCKED', 'blockers' => ['approved_target_current_membership_missing_or_ambiguous']];
        }

        return ['action' => 'MATCHES_REVIEWED_PROJECTION', 'target_course_id' => $course['course_id'], 'target_code' => $rule['target_code'],
            'course_hash' => CompletionData::hash($course), 'membership_hash' => CompletionData::hash($memberships[0]),
            'context' => $context, 'blockers' => []];
    }
}
