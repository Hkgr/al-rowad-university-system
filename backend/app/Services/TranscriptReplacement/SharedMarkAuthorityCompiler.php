<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Local preparation only. A compiled authority still needs a fresh authorized live review. */
final class SharedMarkAuthorityCompiler
{
    public const DECISIONS = 'shared-mark-operator-decisions.v1';

    public const BINDING_DECISIONS = 'shared-mark-operator-decisions.v2';

    public function __construct(private SharedCatalogueProjection $catalogue, private SharedExamIdentityDecisions $identities) {}

    public function compile(array $bundle, array $state, array $decisions, string $snapshotHash): array
    {
        if (! in_array($decisions['contract'] ?? null, [self::DECISIONS, self::BINDING_DECISIONS], true)
            || ($decisions['bundle_hash'] ?? null) !== CompletionData::hash($bundle)
            || ! preg_match('/^[a-f0-9]{64}$/D', $snapshotHash)
            || ($decisions['plan_is_authoritative'] ?? null) !== true
            || ($decisions['allow_historical_snapshot_hours'] ?? null) !== true
            || ! is_array($decisions['held_students'] ?? null) || ! is_array($decisions['missing_years'] ?? null)) {
            throw new \InvalidArgumentException('Explicit source-bound operator decisions are required.');
        }
        $bindingMode = $decisions['contract'] === self::BINDING_DECISIONS;
        if ($bindingMode && (! is_array($decisions['course_bindings'] ?? null) || ! is_array($decisions['source_holds'] ?? null))) {
            throw new \InvalidArgumentException('The new decision revision requires explicit course bindings and source holds.');
        }
        if (! $bindingMode && (isset($decisions['course_bindings']) || isset($decisions['source_holds']))) {
            throw new \InvalidArgumentException('New decisions require their explicit v2 contract; issued v1 artifacts are unchanged.');
        }
        $bindingStates = $bindingMode ? (new SharedMarkCourseBindings($this->catalogue))->review($bundle, $state, $decisions['course_bindings']) : [];
        if ($bindingMode) {
            $sourceRows = [];
            foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $source) {
                $sourceRows[(string) $source['reference']['row']] = $source;
            }
            foreach ($decisions['source_holds'] as $key => $hold) {
                if (! is_array($hold) || ! isset($sourceRows[$key]) || isset($decisions['course_bindings'][$key])
                    || ($hold['source_row_hash'] ?? null) !== $sourceRows[$key]['row_hash'] || trim($hold['reason'] ?? '') === '') {
                    throw new \InvalidArgumentException('Malformed, overlapping or changed source hold.');
                }
            }
        }
        $catalogue = $this->catalogue->build($bundle, $state);
        $courses = array_column($state['courses'], null, 'course_id');
        $courseCodes = [];
        foreach ($state['courses'] as $course) {
            $courseCodes[SharedMarkAuthority::number($course['course_code'])][] = $course;
        }
        $nameCache = [];
        $sameName = function ($a, $b) use (&$nameCache): bool {
            $a = (string) $a;
            $b = (string) $b;

            return $nameCache[$a][$b] ??= $this->catalogue->sameSourceSubject($a, $b);
        };
        $programmes = array_column($state['academic_programs'], null, 'academic_program_id');
        $departments = array_column($state['departments'], null, 'department_id');
        $colleges = array_column($state['colleges'], null, 'college_id');
        $students = [];
        $bindings = [];
        foreach ($state['students'] as $s) {
            $number = SharedMarkAuthority::number($s['student_number']);
            if (isset($students[$number])) {
                throw new \InvalidArgumentException('Ambiguous snapshot student number.');
            }
            $students[$number] = $s;
            $bindings[$number] = ['student_id' => (int) $s['student_id'], 'academic_program_id' => (int) $s['academic_program_id']];
        }
        $relationships = [];
        $members = [];
        foreach ($state['program_courses'] as $pc) {
            $relationships[(int) $pc['academic_program_id']][(int) $pc['course_id']] = true;
            $members[$pc['program_course_id']] = $pc;
        }
        $offerings = array_column($state['course_offerings'], null, 'course_offering_id');
        foreach ($state['student_course_registrations'] as $r) {
            $o = $offerings[$r['course_offering_id']] ?? null;
            if ($o) {
                $relationships[(int) $o['academic_program_id']][(int) $o['course_id']] = true;
            }
        }
        $university = [];
        $ownerColleges = [];
        foreach ($state['course_departments'] as $owner) {
            if ($dept = $departments[$owner['department_id']] ?? null) {
                $ownerColleges[$owner['course_id']][$dept['college_id']] = true;
            }
        }
        foreach ($state['program_courses'] as $member) {
            $program = $programmes[$member['academic_program_id']] ?? null;
            if ($dept = $departments[$program['department_id'] ?? ''] ?? null) {
                $ownerColleges[$member['course_id']][$dept['college_id']] = true;
            }
        }
        $groups = array_column($state['academic_requirement_groups'], null, 'requirement_group_id');
        foreach ($state['program_course_requirement_groups'] as $link) {
            $pc = $members[$link['program_course_id']] ?? null;
            if ($pc && ($groups[$link['requirement_group_id']]['requirement_scope'] ?? null) === 'university'
                && count($ownerColleges[$pc['course_id']] ?? []) > 1) {
                $university[$pc['course_id']] = true;
            }
        }
        $identity = $this->identities->review($bundle, $state);
        $exact = array_column($identity['decisions'], null, 'source_row_hash');
        $rows = [];
        $unresolved = [];
        foreach ([...$bundle['marks'], ...$bundle['held_marks']] as $source) {
            $number = SharedMarkAuthority::number($source['student_number']);
            $student = $students[$number] ?? null;
            $row = ['source_row_hash' => $source['row_hash']];
            $key = (string) $source['reference']['row'];
            if ($student && isset($decisions['missing_years'][$key])) {
                $year = $decisions['missing_years'][$key];
                if ($source['year'] !== null || ! is_string($year) || CompletionData::year($year) === null || empty($student['enrollment_date'])) {
                    throw new \InvalidArgumentException('Missing-year decision is not supported by the recorded enrollment.');
                }
                $row['missing_year'] = ['year' => $year, 'expected_enrollment_date' => $student['enrollment_date'],
                    'basis' => 'explicit_user_enrollment_academic_year'];
                if (isset($decisions['enrollment_anchor_years'][$number])) {
                    $anchor = $decisions['enrollment_anchor_years'][$number];
                    $start = is_string($anchor) ? CompletionData::year($anchor) : null;
                    $studyYear = $source['study_period']['study_year'] ?? null;
                    if ($start === null || ! is_int($studyYear) || $studyYear < 1
                        || $year !== ($start + $studyYear - 1).'-'.($start + $studyYear)) {
                        throw new \InvalidArgumentException('Missing year conflicts with the approved enrollment anchor and ordinal study year.');
                    }
                    $row['missing_year']['enrollment_anchor_year'] = $anchor;
                }
            }
            if (! $student || isset($decisions['held_students'][$number])) {
                $rows[$key] = $row;

                continue;
            }
            if ($bindingMode && isset($decisions['source_holds'][$key])) {
                $hold = $decisions['source_holds'][$key];
                if (($hold['source_row_hash'] ?? null) !== $source['row_hash'] || trim($hold['reason'] ?? '') === '') {
                    throw new \InvalidArgumentException('Explicit source hold changed.');
                }
                $row['source_hold'] = $hold;
                $rows[$key] = $row;

                continue;
            }
            if ($bindingMode && isset($decisions['course_bindings'][$key])) {
                $binding = $decisions['course_bindings'][$key];
                $row['approved_binding'] = $binding;
                if ($bindingStates[$key] === 'ready') {
                    $target = $binding['target'];
                    $row['course'] = ['course_id' => $target['course_id'], 'credit_hours' => $target['credit_hours'],
                        'credit_basis' => 'historical_snapshot', 'plan_references' => [], 'expected' => $target];
                } else {
                    $unresolved[] = (int) $key;
                }
                $rows[$key] = $row;

                continue;
            }
            $pid = (int) $student['academic_program_id'];
            $programme = $programmes[$pid] ?? null;
            $department = $departments[$programme['department_id'] ?? ''] ?? null;
            $college = $colleges[$department['college_id'] ?? ''] ?? null;
            $candidates = [];
            $sourceCode = SharedMarkAuthority::number($source['course_code']);
            $approved = $exact[$source['row_hash']] ?? null;
            foreach ($catalogue['intents'] as $plan) {
                $target = $plan['target'] ?? null;
                if (! $target || $plan['blockers'] !== [] || $plan['action'] !== 'UNCHANGED'
                    || ! isset($relationships[$pid][(int) $target['course_id']])) {
                    continue;
                }
                $own = ($plan['unit'][0] ?? null) === ($college['college_code'] ?? null)
                    && (($plan['unit'][1] ?? null) === null || $plan['unit'][1] === ($department['department_code'] ?? null));
                if (! $own && ! isset($university[$target['course_id']])) {
                    continue;
                }
                // A source code takes precedence over another subject's canonical
                // alias. RUS111 life -> existing RUS211 must not consume source
                // RUS211 research merely because the canonical codes collide.
                $codes = [$plan['source_code'], $plan['approved_identity']['original_mark_code'] ?? null, $plan['resolved_code']];
                $codeRank = $sourceCode === '' ? false : array_search($sourceCode, $codes, true);
                $byCode = $codeRank !== false;
                $byName = $sameName($source['cells']['H']['value'] ?? null, $plan['source_name']);
                if ($approved !== null) {
                    $byCode = $approved['action'] === 'REUSE_ORIGIN' && $approved['target_course_id'] === (int) $target['course_id'];
                    $byName = false;
                }
                if (! $byCode && ! $byName) {
                    continue;
                }
                $rank = ($approved !== null ? 0 : ($byCode ? $codeRank * 10 : 30)) + ($own ? 0 : 4) + (($plan['unit'][1] ?? null) !== null ? 0 : 1);
                $candidates[$rank][] = ['course_id' => (int) $target['course_id'], 'credit_hours' => (int) $plan['credit_hours'],
                    'credit_basis' => 'source_plan', 'plan_references' => $plan['credit_evidence']];
            }
            $choice = null;
            if ($candidates !== []) {
                ksort($candidates);
                $best = array_values($candidates)[0];
                $ids = array_unique(array_map(fn ($c) => $c['course_id'].':'.$c['credit_hours'], $best));
                if (count($ids) === 1) {
                    $choice = $best[0];
                }
            } else {
                // This is a historical credit fallback, never an origin/course recoding.
                $legacy = array_values(array_filter($courseCodes[$sourceCode] ?? [], fn ($c) => isset($relationships[$pid][(int) $c['course_id']])
                    && $sameName($source['cells']['H']['value'] ?? null, $c['course_name'])
                    && (int) $c['credit_hours'] >= 1 && (int) $c['credit_hours'] <= 30));
                if (count($legacy) === 1) {
                    // A matching plan subject with unresolved identity/hours must not be bypassed.
                    $presentInPlan = array_filter($catalogue['intents'], fn ($p) => ($p['unit'][0] ?? null) === ($college['college_code'] ?? null)
                        && ($sameName($p['source_name'], $source['cells']['H']['value'] ?? null)
                            || ($sourceCode !== '' && $p['source_code'] === $sourceCode)));
                    if ($presentInPlan === []) {
                        $choice = ['course_id' => (int) $legacy[0]['course_id'], 'credit_hours' => (int) $legacy[0]['credit_hours'],
                            'credit_basis' => 'historical_snapshot', 'plan_references' => []];
                    }
                }
            }
            if ($choice !== null) {
                $row['course'] = $choice + ['expected' => SharedMarkAuthority::course($courses[$choice['course_id']])];
            } else {
                $unresolved[] = (int) $key;
            }
            $rows[$key] = $row;
        }
        foreach ($decisions['held_students'] as $number => $hold) {
            if (! isset($bindings[$number]) || ($hold['proposed_status_code'] ?? null) !== 'frozen' || trim($hold['reason'] ?? '') === '') {
                throw new \InvalidArgumentException('An explicit numbered student freeze/hold decision is required.');
            }
        }

        $extra = $bindingMode ? ['binding_profile' => SharedMarkCourseBindings::PROFILE] : [];

        return CompletionData::canonical($extra + ['contract' => $bindingMode ? SharedMarkAuthority::BINDING_CONTRACT : SharedMarkAuthority::CONTRACT, 'bundle_hash' => CompletionData::hash($bundle),
            'snapshot_hash' => $snapshotHash, 'operator_decisions_hash' => CompletionData::hash($decisions),
            'students' => $bindings, 'held_students' => $decisions['held_students'], 'rows' => $rows,
            'unresolved_course_source_rows' => $unresolved, 'database_writes' => false, 'status' => 'LIVE_REVIEW_REQUIRED']);
    }
}
