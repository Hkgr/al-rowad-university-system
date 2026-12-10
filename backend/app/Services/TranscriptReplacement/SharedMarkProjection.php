<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;
use App\Support\SharedExaminationOutcome;

/** Read-only replacement review. Source aggregates are NEVER allocated to fictional activities. */
final class SharedMarkProjection
{
    public const CONTRACT = 'shared-examination-marks.intent.v1';

    public const PROFILE = 'shared-exam-historical-registrations.2026-12-04.v2';

    public function __construct(private SharedCatalogueProjection $catalogue, private SharedExamIdentityDecisions $identities) {}

    public function build(array $bundle, array $state, ?array $approvedAuthority = null): array
    {
        foreach (['students', 'academic_years', 'semesters', 'course_offerings', 'student_course_registrations', 'registration_statuses'] as $table) {
            if (! isset($state[$table]) || ! array_is_list($state[$table])) {
                throw new \InvalidArgumentException('Missing mark context: '.$table);
            }
        }
        $catalogue = $this->catalogue->build($bundle, $state);
        $programs = array_column($state['academic_programs'], null, 'academic_program_id');
        $departments = array_column($state['departments'], null, 'department_id');
        $colleges = array_column($state['colleges'], null, 'college_id');
        $statuses = array_column($state['registration_statuses'], 'status_code', 'registration_status_id');
        $students = [];
        $years = [];
        $semesters = [];
        foreach ($state['students'] as $s) {
            $students[$this->code($s['student_number'])][] = $s;
        }
        foreach ($state['academic_years'] as $y) {
            if ($year = CompletionData::year($y['year_name'] ?? null)) {
                $years[$year.'-'.($year + 1)][] = (int) $y['academic_year_id'];
            }
        }
        foreach ($state['semesters'] as $s) {
            if (in_array((int) $s['semester_order'], [1, 2], true)) {
                $semesters[(int) $s['semester_order']][] = (int) $s['semester_id'];
            }
        }
        $offerings = array_column($state['course_offerings'], null, 'course_offering_id');
        $registrations = [];
        foreach ($state['student_course_registrations'] as $r) {
            $o = $offerings[$r['course_offering_id']] ?? null;
            if ($o) {
                $key = implode(':', [$r['student_id'], $o['course_id'], $o['academic_year_id'], $o['semester_id']]);
                $registrations[$key][] = $r;
            }
        }
        $approved = $this->identities->review($bundle, $state);
        $decisions = array_column($approved['decisions'], null, 'source_row_hash');
        $codePlans = [];
        $unitPlans = [];
        $idPlans = [];
        foreach ($catalogue['intents'] as $plan) {
            if ($plan['blockers'] !== [] || ! isset($plan['target']) || $plan['action'] !== 'UNCHANGED' || ! $plan['unit']) {
                continue;
            }
            $unitPlans[$plan['unit'][0]][] = $plan;
            $idPlans[$plan['target']['course_id']][] = $plan;
            foreach (array_unique(array_filter([$plan['source_code'], $plan['resolved_code'], $plan['approved_identity']['original_mark_code'] ?? null])) as $code) {
                $codePlans[$plan['unit'][0]][$code][] = $plan;
            }
        }
        $intents = [];
        $groups = [];
        $seen = [];
        foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $row) {
            $ref = $row['reference'];
            if (($ref['workbook_sha256'] ?? null) !== $bundle['source']['sha256'] || ($ref['sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET
                || ! hash_equals($row['row_hash'], CompletionData::hash($row['cells'])) || isset($seen[$ref['row']])) {
                throw new \InvalidArgumentException('Source mark evidence changed or repeated.');
            }
            $seen[$ref['row']] = true;
            $b = [];
            $cells = $row['cells'];
            $unit = $this->catalogue->examinationUnit($cells['D']['value'] ?? null);
            $matches = $students[$row['student_number']] ?? [];
            $student = count($matches) === 1 ? $matches[0] : null;
            if (! $student) {
                $b[] = count($matches) > 1 ? 'student_identity_ambiguous' : 'student_not_found';
            }
            $program = $programs[$student['academic_program_id'] ?? ''] ?? null;
            $department = $departments[$program['department_id'] ?? ''] ?? null;
            $college = $colleges[$department['college_id'] ?? ''] ?? null;
            if (! $unit || ! $program || ($college['college_code'] ?? null) !== $unit[0]
                || ($unit[1] !== null && ($department['department_code'] ?? null) !== $unit[1])) {
                $b[] = 'source_and_student_program_context_unproven';
            }
            $targets = [];
            $decision = $decisions[$row['row_hash']] ?? null;
            $plans = $decision ? ($idPlans[$decision['target_course_id'] ?? ''] ?? [])
                : ($row['course_code'] === '' ? ($unitPlans[$unit[0] ?? ''] ?? []) : ($codePlans[$unit[0] ?? ''][$row['course_code']] ?? []));
            foreach ($plans as $plan) {
                if ($plan['blockers'] !== [] || ! isset($plan['target']) || $plan['action'] !== 'UNCHANGED' || ! $unit
                    || $plan['unit'][0] !== $unit[0] || ($plan['unit'][1] !== null && $plan['unit'][1] !== ($department['department_code'] ?? null))) {
                    continue;
                }
                if ($decision !== null) {
                    $match = $decision['action'] === 'REUSE_ORIGIN' && $decision['target_course_id'] === (int) $plan['target']['course_id'];
                } else {
                    $match = $this->catalogue->sameSourceSubject($cells['H']['value'] ?? null, $plan['source_name'])
                        && ($row['course_code'] === '' || in_array($row['course_code'], [$plan['source_code'], $plan['resolved_code']], true)
                            || ($plan['approved_identity']['original_mark_code'] ?? null) === $row['course_code']);
                }
                if ($match) {
                    $targets[(string) $plan['target']['course_id']] = [
                        'course_id' => (int) $plan['target']['course_id'], 'course_code' => $plan['target']['course_code'],
                        'credit_hours' => $plan['credit_hours'], 'plan_references' => $plan['credit_evidence'],
                    ];
                }
            }
            $target = count($targets) === 1 ? array_values($targets)[0] : null;
            if (! $target) {
                $b[] = count($targets) > 1 ? 'course_identity_ambiguous' : 'qualified_plan_course_not_resolved';
            }
            if ($bundle['source']['sha256'] === '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b' && $ref['row'] === 1151) {
                $b[] = 'physics2_explicit_exam_affairs_hold';
            }
            $yearIds = $years[$row['year'] ?? ''] ?? [];
            $semesterIds = $semesters[$row['actual_semester'] ?? ''] ?? [];
            if (count($yearIds) !== 1) {
                $b[] = 'calendar_year_missing_or_ambiguous';
            }
            if (count($semesterIds) !== 1 || ($row['study_period'] ?? null) === null) {
                $b[] = 'source_ordinal_term_missing_or_ambiguous';
            }
            $total = $this->number($row['total'], 10000);
            // These are approved source values, not a new global 40/60 grading policy.
            $cw = $this->number($row['coursework'], 10000);
            $examination = SharedExaminationOutcome::inspectExamination(['examinations' => $row['examinations'], 'selected_examination_cache' => $row['selected_examination_cache']]);
            $exam = $examination['mark_cents'];
            if ($examination['blocker'] !== null) {
                $b[] = $examination['blocker'];
            }
            $outcome = match (CompletionData::text($row['display_outcome'])) {
                'ناجح' => 'passed', 'راسب' => 'failed', 'غير متقدم' => 'not_attended', default => null,
            };
            if (CompletionData::text($row['coursework']) === 'معادلة') {
                $b[] = 'equivalence_requires_existing_equivalence_workflow';
            }
            if ($outcome === 'not_attended' || CompletionData::text($row['total']) === 'غير متقدم') {
                $b[] = 'explicit_absence_not_an_observed_zero';
            }
            if ($total === null && $outcome !== 'not_attended') {
                $b[] = 'source_numeric_total_missing';
            }
            if (! in_array($outcome, ['passed', 'failed', 'not_attended'], true)) {
                $b[] = 'source_outcome_missing_or_unsupported';
            }
            $context = null;
            if ($student && $target && count($yearIds) === 1 && count($semesterIds) === 1) {
                $key = implode(':', [$student['student_id'], $target['course_id'], $yearIds[0], $semesterIds[0]]);
                $attempts = $registrations[$key] ?? [];
                $registration = count($attempts) === 1 ? $attempts[0] : null;
                if (count($attempts) > 1) {
                    $b[] = 'existing_registration_ambiguous';
                } elseif ($registration && ! in_array($statuses[$registration['registration_status_id']] ?? null, ['registered', 'completed'], true)) {
                    $b[] = 'existing_registration_status_protected';
                }
                if ($registration && isset($offerings[$registration['course_offering_id']]['academic_program_id'])
                    && (int) $offerings[$registration['course_offering_id']]['academic_program_id'] !== (int) $student['academic_program_id']) {
                    $b[] = 'existing_registration_program_requires_separate_review';
                }
                $context = ['student_id' => (int) $student['student_id'], 'academic_program_id' => (int) $student['academic_program_id'],
                    'course_id' => $target['course_id'], 'academic_year_id' => $yearIds[0], 'semester_id' => $semesterIds[0],
                    'registration_id' => $registration ? (int) $registration['student_course_registration_id'] : null,
                    'registration_action' => $registration ? 'REUSE_EXACT_HISTORICAL_REGISTRATION' : 'CREATE_HISTORICAL_REGISTRATION_AFTER_CANONICAL_CONTEXT_REVIEW'];
                $groups[$key][] = count($intents);
            }
            $intents[] = ['source_reference' => $ref, 'source_row_hash' => $row['row_hash'], 'student_number' => $row['student_number'],
                'source_name' => $cells['H']['value'] ?? null, 'source_code' => $row['course_code'],
                'source_year' => $row['year'], 'study_period' => $row['study_period'], 'target' => $target, 'context' => $context,
                'source_values' => ['coursework' => $row['coursework'], 'examinations' => $row['examinations'],
                    'selected_examination_cache' => $row['selected_examination_cache'], 'total' => $row['total'], 'outcome' => $row['display_outcome']],
                'total_cents' => $total, 'coursework_cents' => $cw, 'examination_cents' => $exam, 'outcome' => $outcome,
                'examination_evidence' => $examination['basis'],
                'assessment' => 'source_aggregates_not_individual_component_marks', 'blockers' => array_values(array_unique($b)),
                'selection' => $context ? 'PENDING_CONTEXT_GROUP' : 'HELD', 'decision' => $decision];
        }
        foreach ($groups as $indices) {
            $valid = array_values(array_filter($indices, fn ($i) => $intents[$i]['blockers'] === []));
            if ($valid === []) {
                continue;
            }
            $highest = max(array_map(fn ($i) => $intents[$i]['total_cents'], $valid));
            $best = array_values(array_filter($valid, fn ($i) => $intents[$i]['total_cents'] === $highest));
            $signatures = array_unique(array_map(fn ($i) => CompletionData::hash(array_intersect_key($intents[$i],
                array_flip(['total_cents', 'coursework_cents', 'examination_cents', 'outcome']))), $best));
            if (count($signatures) !== 1) {
                foreach ($valid as $i) {
                    $intents[$i]['blockers'][] = 'equal_highest_source_rows_disagree';
                }

                continue;
            }
            $chosen = $best[0]; // Identical academic values only; every contributing reference is retained.
            foreach ($indices as $i) {
                $intents[$i]['selection'] = $i === $chosen ? 'SELECTED_WHOLE_SOURCE_ROW' : 'RETAINED_SOURCE_OBSERVATION';
                $intents[$i]['selected_reference'] = $intents[$chosen]['source_reference'];
            }
        }
        $reasons = [];
        foreach ($intents as &$intent) {
            if ($intent['blockers'] !== []) {
                $intent['selection'] = 'HELD';
            }
            foreach ($intent['blockers'] as $reason) {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }
        unset($intent);
        ksort($reasons);

        $proposal = CompletionData::canonical(['contract' => self::CONTRACT, 'profile' => self::PROFILE, 'bundle_hash' => CompletionData::hash($bundle),
            'counts' => ['observations' => count($intents), 'selected_contexts' => count(array_filter($intents, fn ($i) => $i['selection'] === 'SELECTED_WHOLE_SOURCE_ROW')),
                'held_observations' => count(array_filter($intents, fn ($i) => $i['selection'] === 'HELD')),
                'new_historical_registrations_selected' => count(array_filter($intents, fn ($i) => $i['selection'] === 'SELECTED_WHOLE_SOURCE_ROW' && $i['context']['registration_id'] === null))],
            'blocker_counts' => $reasons, 'intents' => $intents, 'catalogue_pending_changes' => count($catalogue['changes']),
            'status' => 'IMPORT_REVIEW_NOT_WRITE_AUTHORIZATION', 'database_writes' => false,
            'writer_implemented' => false, 'official_publication' => false,
            'registration_authority' => 'user_approved_necessary_historical_registrations_separate_from_current_enrollment',
            'unknown_supplementary_dates' => 'preserve_evidence_do_not_invent_additional_periods',
            'source_exceptions' => 'must_use_audited_source_representation_not_ordinary_recalculation',
            'current_enrollment' => 'unchanged', 'credits' => 'qualified_source_plan_only_never_marks_G',
            'selection_policy' => 'highest_whole_numeric_source_row_within_student_subject_calendar_year_and_semester_not_across_years']);

        return $approvedAuthority === null ? $proposal : app(SharedMarkAuthority::class)->project($proposal, $bundle, $state, $approvedAuthority);
    }

    private function code(mixed $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', CompletionData::text($value)));
    }

    private function number(mixed $value, int $cap): ?int
    {
        $v = CompletionData::text($value);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2})0*)?$/D', $v, $m)) {
            return null;
        }
        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $cents <= $cap ? $cents : null;
    }
}
