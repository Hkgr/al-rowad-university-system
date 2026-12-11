<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Explicit, private, per-observation approvals. Never an alias registry or a relationship writer. */
final class SharedMarkCourseBindings
{
    public const PROFILE = 'shared-mark-course-bindings.2026-12-11.v1';

    public function __construct(private SharedCatalogueProjection $catalogue) {}

    public static function contexts(array $state, int $courseId): array
    {
        $contexts = [];
        $members = [];
        foreach ($state['course_departments'] as $row) {
            if ((int) $row['course_id'] === $courseId) {
                $contexts[] = ['kind' => 'department', 'department_id' => (int) $row['department_id']];
            }
        }
        foreach ($state['program_courses'] as $row) {
            if ((int) $row['course_id'] === $courseId) {
                $members[(int) $row['program_course_id']] = true;
                $contexts[] = ['kind' => 'membership', 'program_course_id' => (int) $row['program_course_id'],
                    'academic_program_id' => (int) $row['academic_program_id'],
                    'academic_plan_version_id' => isset($row['academic_plan_version_id']) ? (int) $row['academic_plan_version_id'] : null];
            }
        }
        $groups = array_column($state['academic_requirement_groups'], null, 'requirement_group_id');
        foreach ($state['program_course_requirement_groups'] as $row) {
            if (isset($members[(int) $row['program_course_id']])) {
                $group = $groups[$row['requirement_group_id']] ?? null;
                $contexts[] = ['kind' => 'requirement_group', 'program_course_id' => (int) $row['program_course_id'],
                    'requirement_group_id' => (int) $row['requirement_group_id'],
                    'academic_program_id' => $group ? (int) $group['academic_program_id'] : null,
                    'requirement_scope' => $group['requirement_scope'] ?? null, 'requirement_type' => $group['requirement_type'] ?? null];
            }
        }
        usort($contexts, fn ($a, $b) => strcmp(CompletionData::hash($a), CompletionData::hash($b)));

        return $contexts;
    }

    public function review(array $bundle, array $state, array $bindings): array
    {
        $sources = [];
        foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $source) {
            $sources[(string) $source['reference']['row']] = $source;
        }
        $courses = array_column($state['courses'], null, 'course_id');
        $programs = array_column($state['academic_programs'], null, 'academic_program_id');
        $departments = array_column($state['departments'], null, 'department_id');
        $students = [];
        foreach ($state['students'] as $student) {
            $students[SharedMarkAuthority::number($student['student_number'])][] = $student;
        }
        $reviews = [];
        foreach ($bindings as $key => $binding) {
            $source = $sources[(string) $key] ?? null;
            if (! is_array($binding) || ! $source
                || ($binding['source_row_hash'] ?? null) !== $source['row_hash']
                || CompletionData::hash($source['cells']) !== $source['row_hash']
                || CompletionData::hash($binding['source_reference'] ?? null) !== CompletionData::hash($source['reference'])
                || ! is_int($binding['student_id'] ?? null) || ! is_int($binding['academic_program_id'] ?? null)
                || ! is_array($binding['program_context'] ?? null)
                || ! in_array($binding['action'] ?? null, ['REUSE_ORIGIN', 'PENDING_ORIGIN'], true)
                || ! is_array($binding['target'] ?? null)) {
                throw new \InvalidArgumentException('Malformed or changed source-bound course approval.');
            }
            $target = $binding['target'];
            if (! is_string($target['course_code'] ?? null) || trim($target['course_code']) === ''
                || ! is_string($target['course_name'] ?? null) || ! is_int($target['credit_hours'] ?? null)
                || $target['credit_hours'] < 1 || $target['credit_hours'] > 30
                || ! $this->catalogue->sameSourceSubject($source['cells']['H']['value'] ?? null, $target['course_name'])) {
                throw new \InvalidArgumentException('A source approval must identify the same subject and explicit credits.');
            }
            $matches = $students[SharedMarkAuthority::number($source['student_number'])] ?? [];
            $student = count($matches) === 1 ? $matches[0] : null;
            $program = $programs[$binding['academic_program_id']] ?? null;
            $department = $departments[$program['department_id'] ?? ''] ?? null;
            $context = $program && $department ? ['academic_program_id' => (int) $program['academic_program_id'],
                'department_id' => (int) $department['department_id'], 'college_id' => (int) $department['college_id']] : null;
            if (! $student || (int) $student['student_id'] !== $binding['student_id']
                || (int) $student['academic_program_id'] !== $binding['academic_program_id']
                || CompletionData::hash($context) !== CompletionData::hash($binding['program_context'])) {
                $reviews[$key] = 'student_or_program_changed';

                continue;
            }
            if ($binding['action'] === 'PENDING_ORIGIN') {
                // A later matching code is NOT permission to substitute its new identity.
                $collision = array_filter($courses, fn ($c) => $c['course_code'] === $target['course_code']);
                $reviews[$key] = $collision === [] ? 'origin_not_created' : 'origin_requires_fresh_identity_review';

                continue;
            }
            if (! is_int($target['course_id'] ?? null) || ! is_array($binding['target_contexts'] ?? null)
                || $binding['target_contexts'] === [] || ($target['is_active'] ?? null) !== 1) {
                throw new \InvalidArgumentException('Existing origin approval requires its complete identity and reviewed contexts.');
            }
            $course = $courses[$target['course_id']] ?? null;
            if (! $course || CompletionData::hash(SharedMarkAuthority::course($course)) !== CompletionData::hash($target)) {
                $reviews[$key] = 'target_changed';

                continue;
            }
            $live = array_fill_keys(array_map(CompletionData::hash(...), self::contexts($state, $target['course_id'])), true);
            $missing = array_filter($binding['target_contexts'], fn ($ref) => ! isset($live[CompletionData::hash($ref)]));
            $reviews[$key] = $missing === [] ? 'ready' : 'target_context_changed';
        }

        return $reviews;
    }
}
