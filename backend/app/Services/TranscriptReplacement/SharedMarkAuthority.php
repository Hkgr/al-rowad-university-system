<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Versioned, private, explicitly reviewed decisions. Never edits the issued source bundle. */
final class SharedMarkAuthority
{
    public const CONTRACT = 'shared-mark-approved-authority.v1';

    public const BINDING_CONTRACT = 'shared-mark-approved-authority.v2';

    public const PROFILE = 'shared-mark-approved-projection.2026-12-05.v1';

    public static function course(array $course): array
    {
        $result = [];
        foreach (['course_id', 'course_code', 'course_name', 'credit_hours', 'theoretical_hours', 'practical_hours', 'is_active'] as $field) {
            $value = $course[$field] ?? null;
            $result[$field] = $value === null || in_array($field, ['course_code', 'course_name'], true) ? $value : (int) $value;
        }

        return $result;
    }

    public static function number(mixed $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', CompletionData::text($value)));
    }

    public function validate(array $bundle, array $authority): void
    {
        if (! in_array($authority['contract'] ?? null, [self::CONTRACT, self::BINDING_CONTRACT], true)
            || ($authority['bundle_hash'] ?? null) !== CompletionData::hash($bundle)
            || ! is_array($authority['students'] ?? null) || ! is_array($authority['rows'] ?? null)
            || ! is_array($authority['held_students'] ?? null)) {
            throw new \InvalidArgumentException('Approved mark authority does not match the immutable source.');
        }
        if (($authority['contract'] === self::BINDING_CONTRACT) !== isset($authority['binding_profile'])) {
            throw new \InvalidArgumentException('Source binding semantics require their explicit v2 authority contract.');
        }
        $source = [];
        foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $row) {
            $source[(string) $row['reference']['row']] = $row;
        }
        foreach ($authority['rows'] as $key => $decision) {
            if (! isset($source[$key]) || ($decision['source_row_hash'] ?? null) !== $source[$key]['row_hash']) {
                throw new \InvalidArgumentException('Approved source row changed.');
            }
            if (isset($decision['approved_binding']) || isset($decision['source_hold'])) {
                if (($authority['binding_profile'] ?? null) !== SharedMarkCourseBindings::PROFILE) {
                    throw new \InvalidArgumentException('New row approvals require their explicit binding profile.');
                }
            }
            if (isset($decision['source_hold']) && (($decision['source_hold']['source_row_hash'] ?? null) !== $source[$key]['row_hash']
                || trim($decision['source_hold']['reason'] ?? '') === '')) {
                throw new \InvalidArgumentException('Explicit source hold changed.');
            }
            if (isset($decision['approved_binding'], $decision['course'])
                && (($decision['approved_binding']['action'] ?? null) !== 'REUSE_ORIGIN'
                    || CompletionData::hash($decision['course']['expected']) !== CompletionData::hash($decision['approved_binding']['target'])
                    || $decision['course']['course_id'] !== $decision['approved_binding']['target']['course_id']
                    || $decision['course']['credit_hours'] !== $decision['approved_binding']['target']['credit_hours'])) {
                throw new \InvalidArgumentException('Compiled course does not match the reviewed binding.');
            }
        }
        if (isset($authority['binding_profile']) && $authority['binding_profile'] !== SharedMarkCourseBindings::PROFILE) {
            throw new \InvalidArgumentException('Unknown course binding profile.');
        }
    }

    public function project(array $proposal, array $bundle, array $state, array $authority): array
    {
        $this->validate($bundle, $authority);
        $authorityHash = CompletionData::hash($authority);
        $bindings = [];
        foreach ($authority['rows'] as $key => $row) {
            if (isset($row['approved_binding'])) {
                $bindings[$key] = $row['approved_binding'];
            }
        }
        $bindingStates = $bindings === [] ? [] : (new SharedMarkCourseBindings(new SharedCatalogueProjection))->review($bundle, $state, $bindings);
        $students = [];
        foreach ($state['students'] as $student) {
            $students[self::number($student['student_number'])][] = $student;
        }
        $courses = array_column($state['courses'], null, 'course_id');
        $programmes = array_column($state['academic_programs'], null, 'academic_program_id');
        $departments = array_column($state['departments'], null, 'department_id');
        $colleges = array_column($state['colleges'], null, 'college_id');
        $years = [];
        foreach ($state['academic_years'] as $year) {
            if ($start = CompletionData::year($year['year_name'] ?? null)) {
                $years[$start.'-'.($start + 1)][] = (int) $year['academic_year_id'];
            }
        }
        $statuses = array_column($state['registration_statuses'], 'status_code', 'registration_status_id');
        $offerings = array_column($state['course_offerings'], null, 'course_offering_id');
        $registrations = [];
        foreach ($state['student_course_registrations'] as $registration) {
            $offering = $offerings[$registration['course_offering_id']] ?? null;
            if ($offering) {
                $key = implode(':', [$registration['student_id'], $offering['course_id'], $offering['academic_year_id'], $offering['semester_id']]);
                $registrations[$key][] = $registration;
            }
        }
        $plans = [];
        foreach ([...$bundle['curriculum'], ...($bundle['incomplete_curriculum'] ?? [])] as $row) {
            $plans[(string) $row['reference']['row']] = $row;
        }
        $groups = [];
        foreach ($proposal['intents'] as $index => &$intent) {
            unset($intent['selected_reference']);
            $intent['selection'] = 'HELD';
            $number = self::number($intent['student_number']);
            if (in_array($number, ['', '-', 'بلا', 'بلارقمجامعي'], true)) {
                $intent['selection'] = 'ADMINISTRATIVE_NUMBER_PENDING';
                $intent['display_student_number'] = 'بلا رقم جامعي';
                $intent['source_diagnostics'] = $intent['blockers'];
                $intent['blockers'] = [];
                $intent['context'] = null;

                continue;
            }
            $matches = $students[$number] ?? [];
            $student = count($matches) === 1 ? $matches[0] : null;
            $expected = $authority['students'][$number] ?? null;
            if (! $student || ! $expected || (int) $student['student_id'] !== ($expected['student_id'] ?? null)
                || (int) $student['academic_program_id'] !== ($expected['academic_program_id'] ?? null)) {
                $intent['blockers'][] = 'approved_student_number_or_programme_changed';

                continue;
            }
            if (isset($authority['held_students'][$number])) {
                $intent['selection'] = 'EXCLUDED_STUDENT_HOLD';
                $intent['student_hold'] = $authority['held_students'][$number];
                $intent['source_diagnostics'] = $intent['blockers'];
                $intent['blockers'] = [];
                $intent['context'] = null;

                continue;
            }
            $row = $authority['rows'][(string) $intent['source_reference']['row']] ?? [];
            if (isset($row['source_hold'])) {
                $intent['blockers'][] = 'explicit_approved_source_hold';

                continue;
            }
            $bindingState = $bindingStates[(string) $intent['source_reference']['row']] ?? null;
            if ($bindingState !== null && $bindingState !== 'ready') {
                $intent['blockers'][] = 'approved_course_binding_'.$bindingState;

                continue;
            }
            // A source absence or blank total is evidence, never a zero or an invented registration.
            if ($intent['total_cents'] === null) {
                $intent['selection'] = 'RETAINED_SOURCE_WITHOUT_NUMERIC_MARK';
                $intent['source_diagnostics'] = $intent['blockers'];
                $intent['blockers'] = [];
                $intent['context'] = null;

                continue;
            }
            $row = $authority['rows'][(string) $intent['source_reference']['row']] ?? [];
            $decision = $row['course'] ?? null;
            if ($decision === null) {
                $intent['blockers'][] = 'approved_course_not_resolved';

                continue;
            }
            $target = $decision ? ($courses[$decision['course_id'] ?? ''] ?? null) : null;
            $programme = $programmes[$student['academic_program_id']] ?? null;
            $department = $departments[$programme['department_id'] ?? ''] ?? null;
            $college = $colleges[$department['college_id'] ?? ''] ?? null;
            if (! $target || ! $programme || ! $department || ! $college
                || CompletionData::hash(self::course($target)) !== CompletionData::hash($decision['expected'] ?? [])) {
                $intent['blockers'][] = 'approved_course_or_programme_context_changed';

                continue;
            }
            $credits = $decision['credit_hours'] ?? null;
            $references = $decision['plan_references'] ?? [];
            $basis = $decision['credit_basis'] ?? null;
            $validCredit = is_int($credits) && $credits >= 1 && $credits <= 30;
            if ($basis === 'source_plan') {
                $validCredit = $validCredit && $references !== [];
                foreach ($references as $ref) {
                    $plan = $plans[(string) ($ref['row'] ?? '')] ?? null;
                    $validCredit = $validCredit && $plan && CompletionData::hash($plan['reference']) === CompletionData::hash($ref)
                        && preg_match('/^'.preg_quote((string) $credits, '/').'(?:\.0+)?$/D', trim((string) ($plan['cells']['G']['value'] ?? ''))) === 1;
                }
            } elseif ($basis === 'historical_snapshot') {
                $validCredit = $validCredit && (int) ($decision['expected']['credit_hours'] ?? 0) === $credits
                    && preg_match('/^[a-f0-9]{64}$/D', $authority['snapshot_hash'] ?? '') === 1;
            } else {
                $validCredit = false;
            }
            if (! $validCredit) {
                $intent['blockers'][] = 'approved_credit_evidence_changed';

                continue;
            }
            $intent['target'] = ['course_id' => (int) $target['course_id'], 'course_code' => $target['course_code'],
                'credit_hours' => $credits, 'plan_references' => $references, 'credit_basis' => $basis];
            $clear = ['source_and_student_program_context_unproven', 'qualified_plan_course_not_resolved', 'course_identity_ambiguous',
                'equal_highest_source_rows_disagree', 'existing_registration_ambiguous', 'existing_registration_status_protected',
                'existing_registration_program_requires_separate_review'];
            $intent['blockers'] = array_values(array_diff($intent['blockers'], $clear));
            $yearIds = $years[$intent['source_year'] ?? ''] ?? [];
            if ($intent['source_year'] === null && isset($row['missing_year'])) {
                $year = $row['missing_year'];
                $anchorMatches = true;
                if (isset($year['enrollment_anchor_year'])) {
                    $start = is_string($year['enrollment_anchor_year']) ? CompletionData::year($year['enrollment_anchor_year']) : null;
                    $studyYear = $intent['study_period']['study_year'] ?? null;
                    $anchorMatches = $start !== null && is_int($studyYear) && $studyYear >= 1
                        && $year['year'] === ($start + $studyYear - 1).'-'.($start + $studyYear);
                }
                if (! $anchorMatches || ($student['enrollment_date'] ?? null) !== ($year['expected_enrollment_date'] ?? null)) {
                    $intent['blockers'][] = 'approved_enrollment_year_changed';
                } else {
                    $yearIds = $years[$year['year']] ?? [];
                    $intent['approved_year'] = $year;
                }
            }
            if (count($yearIds) === 1) {
                $intent['blockers'] = array_values(array_diff($intent['blockers'], ['calendar_year_missing_or_ambiguous']));
            }
            $semester = $intent['context']['semester_id'] ?? null;
            if ($semester === null && $intent['study_period'] !== null) {
                $terms = array_values(array_filter($state['semesters'], fn ($s) => (int) $s['semester_order'] === (int) $intent['study_period']['semester_in_study_year']));
                $semester = count($terms) === 1 ? (int) $terms[0]['semester_id'] : null;
            }
            $intent['context'] = null;
            if (count($yearIds) !== 1 || $semester === null) {
                continue;
            }
            $key = implode(':', [$student['student_id'], $target['course_id'], $yearIds[0], $semester]);
            $attempts = $registrations[$key] ?? [];
            if (count($attempts) > 1) {
                $intent['blockers'][] = 'existing_registration_ambiguous';

                continue;
            }
            $registration = $attempts[0] ?? null;
            if ($registration && ! in_array($statuses[$registration['registration_status_id']] ?? null, ['registered', 'completed'], true)) {
                $intent['blockers'][] = 'existing_registration_status_protected';
            }
            if ($registration && (int) ($offerings[$registration['course_offering_id']]['academic_program_id'] ?? 0) !== (int) $student['academic_program_id']) {
                $intent['blockers'][] = 'existing_registration_program_requires_separate_review';
            }
            $intent['context'] = ['student_id' => (int) $student['student_id'], 'academic_program_id' => (int) $student['academic_program_id'],
                'course_id' => (int) $target['course_id'], 'academic_year_id' => $yearIds[0], 'semester_id' => $semester,
                'registration_id' => $registration ? (int) $registration['student_course_registration_id'] : null,
                'registration_action' => $registration ? 'REUSE_EXACT_HISTORICAL_REGISTRATION' : 'CREATE_HISTORICAL_REGISTRATION_AFTER_CANONICAL_CONTEXT_REVIEW'];
            $groups[$key][] = $index;
        }
        unset($intent);
        foreach ($groups as $indices) {
            $valid = array_values(array_filter($indices, fn ($i) => $proposal['intents'][$i]['blockers'] === []));
            if ($valid === []) {
                continue;
            }
            // Existing best-attempt semantics: a passed equal-total attempt outranks a failed one.
            // Choose a WHOLE row; never combine another attempt's coursework/examination.
            usort($valid, function ($a, $b) use ($proposal) {
                $x = $proposal['intents'][$a];
                $y = $proposal['intents'][$b];

                return [$y['total_cents'], (int) ($y['outcome'] === 'passed'), -$y['source_reference']['row']]
                    <=> [$x['total_cents'], (int) ($x['outcome'] === 'passed'), -$x['source_reference']['row']];
            });
            $chosen = $valid[0];
            $attempts = [];
            foreach ($valid as $i) {
                $x = $proposal['intents'][$i];
                $attempts[] = array_intersect_key($x, array_flip(['source_reference', 'source_row_hash', 'source_values', 'total_cents', 'coursework_cents', 'examination_cents', 'outcome']));
                $proposal['intents'][$i]['selection'] = $i === $chosen ? 'SELECTED_WHOLE_SOURCE_ROW' : 'RETAINED_DISTINCT_SOURCE_ATTEMPT';
                $proposal['intents'][$i]['selected_reference'] = $proposal['intents'][$chosen]['source_reference'];
            }
            $proposal['intents'][$chosen]['source_attempts'] = $attempts;
        }
        $reasons = [];
        $selections = [];
        foreach ($proposal['intents'] as &$intent) {
            $intent['approved_authority_hash'] = $authorityHash;
            $intent['blockers'] = array_values(array_unique($intent['blockers']));
            foreach ($intent['blockers'] as $reason) {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
            $selections[$intent['selection']] = ($selections[$intent['selection']] ?? 0) + 1;
        }
        unset($intent);
        $proposal['profile'] = self::PROFILE;
        $proposal['approved_authority_hash'] = $authorityHash;
        $proposal['blocker_counts'] = $reasons;
        $selected = array_filter($proposal['intents'], fn ($x) => $x['selection'] === 'SELECTED_WHOLE_SOURCE_ROW');
        $proposal['counts'] = ['observations' => count($proposal['intents']), 'selected_contexts' => count($selected),
            'held_observations' => $selections['HELD'] ?? 0,
            'new_historical_registrations_selected' => count(array_filter($selected, fn ($x) => $x['context']['registration_id'] === null)),
            'administrative_number_pending' => $selections['ADMINISTRATIVE_NUMBER_PENDING'] ?? 0,
            'excluded_student_observations' => $selections['EXCLUDED_STUDENT_HOLD'] ?? 0,
            'source_without_numeric_mark' => $selections['RETAINED_SOURCE_WITHOUT_NUMERIC_MARK'] ?? 0,
            'retained_source_attempts' => $selections['RETAINED_DISTINCT_SOURCE_ATTEMPT'] ?? 0];
        $proposal['credits'] = 'reviewed_source_plan_or_explicitly_approved_historical_snapshot';
        $proposal['selection_policy'] = 'highest_whole_source_attempt_then_passed_at_equal_total_preserve_every_source_attempt';

        return CompletionData::canonical($proposal);
    }
}
