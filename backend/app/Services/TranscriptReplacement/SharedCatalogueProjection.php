<?php

namespace App\Services\TranscriptReplacement;

use App\Services\StudentCompletion\CompletionData;

/** Pure catalogue intent: source-plan credits, qualified subjects and immutable source evidence. */
final class SharedCatalogueProjection
{
    public const CONTRACT = 'shared-plan-catalogue.intent.v1';

    public const PROFILE = 'source-plan-resolution.2026-12-04.v4';

    private const UNITS = [
        'التربية والتنمية المجتمعية' => ['FED', null],
        'التربية والتنمية المجتمعية (معلم صف)' => ['FED', 'FED-TCH'],
        'العلوم الادارية والمالية' => ['FMF', null],
        'كلية العلوم الإدارية والمالية (قسم المحاسبة)' => ['FMF', 'FMF-ACC'],
        'كلية العلوم الإدارية والمالية (الادارة )' => ['FMF', 'FMF-MAN'],
        'هندسة البناء وإعادة الإعمار' => ['FBER', null],
        'الهندسة المعلوماتية وتقاناتها' => ['FIE', null],
        'التربية البدنية والرياضية' => ['ES', null],
        'الحقوق' => ['FL', null],
        'الإعلام والاتصال' => ['FM', null],
        'معهد التنمية المجتمعية' => ['INST-CD', null],
        'المعهد التقاني للعلوم الإدارية والمالية' => ['INST-AF', null],
        'المعهد التقاني الهندسي(المساحة)' => ['INST-ENG', 'INST-ENG-SUR'],
        'المعهد التقاني الهندسي (المدني والانشاءات العامة)' => ['INST-ENG', 'INST-ENG-CIV'],
        'المعهد التقاني الهندسي(الرسم الهندسي)' => ['INST-ENG', 'INST-ENG-ARC'],
    ];

    public function build(array $bundle, array $state): array
    {
        if (($bundle['contract'] ?? null) !== SharedExamWorkbookSource::CONTRACT
            || ($bundle['authority'] ?? null) !== SharedExamWorkbookSource::AUTHORITY
            || ($bundle['source']['marks_sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET
            || ($bundle['source']['curriculum_sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
            || ($bundle['policy']['credits'] ?? null) !== 'الخطة_الدرسية.G_only_no_mark_credit_fallback') {
            throw new \InvalidArgumentException('The approved shared-workbook plan-credit authority is required.');
        }
        foreach (['courses', 'colleges', 'departments', 'course_departments', 'program_courses', 'academic_programs',
            'academic_requirement_groups', 'program_course_requirement_groups'] as $table) {
            if (! isset($state[$table]) || ! array_is_list($state[$table])) {
                throw new \InvalidArgumentException('Missing catalogue evidence: '.$table);
            }
        }
        $courses = array_column($state['courses'], null, 'course_id');
        $codes = [];
        foreach ($courses as $course) {
            $code = $this->code($course['course_code']);
            if (isset($codes[$code])) {
                throw new \InvalidArgumentException('Duplicate catalogue code.');
            }
            $codes[$code] = $course;
        }
        $colleges = array_column($state['colleges'], null, 'college_id');
        $collegeCodes = array_column($state['colleges'], 'college_id', 'college_code');
        $departments = array_column($state['departments'], null, 'department_id');
        $departmentCodes = array_column($state['departments'], 'department_id', 'department_code');
        $programs = array_column($state['academic_programs'], null, 'academic_program_id');
        $owners = [];
        $links = [];
        $university = [];
        $coursePrograms = [];
        $placements = [];
        $levels = array_column($state['academic_levels'] ?? [], 'level_order', 'academic_level_id');
        $semesters = array_column($state['semesters'] ?? [], 'semester_order', 'semester_id');
        foreach ($state['course_departments'] as $link) {
            $owners[$link['course_id']][$link['department_id']] = true;
        }
        foreach ($state['program_courses'] as $member) {
            $owners[$member['course_id']][$programs[$member['academic_program_id']]['department_id']] = true;
            $links[$member['program_course_id']] = $member;
            $program = $programs[$member['academic_program_id']];
            $version = ($program['plan_state'] ?? 'legacy') === 'legacy' ? null : ($program['default_academic_plan_version_id'] ?? null);
            if ((int) ($member['is_active'] ?? 1) === 1 && ($member['academic_plan_version_id'] ?? null) === $version) {
                $coursePrograms[$member['course_id']][(string) $member['academic_program_id']] = true;
                $year = $levels[$member['academic_level_id'] ?? ''] ?? null;
                $term = $semesters[$member['recommended_semester_id'] ?? ''] ?? null;
                if ($year && in_array((int) $term, [1, 2], true)) {
                    $placements[$member['course_id']][(string) $member['academic_program_id']][((int) $year - 1) * 2 + (int) $term] = true;
                }
            }
        }
        $groups = array_column($state['academic_requirement_groups'], null, 'requirement_group_id');
        foreach ($state['program_course_requirement_groups'] as $link) {
            if ($groups[$link['requirement_group_id']]['requirement_scope'] === 'university') {
                $university[$links[$link['program_course_id']]['course_id']] = true;
            }
        }
        $scope = function (array $course, array $unit) use ($owners, $departments, $collegeCodes, $departmentCodes, $university): bool {
            [$college, $department] = $unit;
            $ids = array_map('strval', array_keys($owners[$course['course_id']] ?? []));
            $collegeIds = array_unique(array_map(fn ($id) => $departments[$id]['college_id'], $ids));
            // A university-classified institute-specific origin is NOT a global alias.
            if (isset($university[$course['course_id']]) && count($collegeIds) > 1) {
                return true;
            }
            if (! in_array($collegeCodes[$college] ?? null, $collegeIds, true)) {
                return false;
            }

            return $department === null || in_array($departmentCodes[$department] ?? null, $ids, true);
        };
        $sourceUnit = function (array $cells) use ($departments, $collegeCodes): ?array {
            $unit = $this->unit($cells);
            $name = CompletionData::text($cells['F']['value'] ?? null);
            if ($unit === null || $name === '') {
                return $unit;
            }
            $short = fn ($v) => $this->plain(preg_replace('/^قسم\s+/u', '', CompletionData::text($v)));
            $matching = array_values(array_filter($departments, fn ($d) => (string) $d['college_id'] === (string) ($collegeCodes[$unit[0]] ?? '')
                && ($this->plain($d['department_code']) === $this->plain($name) || $short($d['department_name']) === $short($name))));
            if (count($matching) !== 1 || ($unit[1] !== null && $unit[1] !== $matching[0]['department_code'])) {
                return null;
            }

            return [$unit[0], $matching[0]['department_code']];
        };
        $rows = [...($bundle['curriculum'] ?? []), ...($bundle['incomplete_curriculum'] ?? [])];
        $credits = [];
        $seen = [];
        foreach ($rows as $row) {
            $this->assertRow($row, $bundle);
            $reference = $row['reference']['row'];
            if (isset($seen[$reference])) {
                throw new \InvalidArgumentException('Duplicate curriculum source reference.');
            }
            $seen[$reference] = true;
            $cells = $row['cells'];
            $unit = $sourceUnit($cells);
            $hours = $this->hours($cells['G']['value'] ?? null);
            if ($unit && $hours !== null) {
                $credits[$this->creditKey($cells, $unit)][$hours][] = $row['reference'];
            }
        }
        // Qualified, exact-code/name anchors can narrow a generic faculty label.
        // This is a read projection only; it never creates or changes a programme relation.
        $anchorSets = [];
        $anchorEvidence = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $unit = $sourceUnit($cells);
            $course = $codes[$this->code($cells['C']['value'] ?? null)] ?? null;
            if (! $unit || ! $course || ! $scope($course, $unit) || ! $this->namesMatch($course['course_name'], $cells['D']['value'] ?? null)) {
                continue;
            }
            $group = $this->sourceGroup($cells);
            $pids = array_values(array_filter(array_map('strval', array_keys($coursePrograms[$course['course_id']] ?? [])),
                fn ($pid) => (string) $departments[$programs[$pid]['department_id']]['college_id'] === (string) ($collegeCodes[$unit[0]] ?? '')));
            if ($pids === []) {
                continue;
            }
            $anchorSets[$group] = isset($anchorSets[$group]) ? array_values(array_intersect($anchorSets[$group], $pids)) : $pids;
            $anchorEvidence[$group][] = ['source_reference' => $row['reference'], 'course' => $this->fields($course), 'program_ids' => $pids];
        }
        $intents = [];
        $placeholders = [];
        $targets = [];
        $targetNames = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $unit = $sourceUnit($cells);
            $code = $this->code($cells['C']['value'] ?? null);
            $name = CompletionData::text($cells['D']['value'] ?? null);
            $result = ['source_reference' => $row['reference'], 'source_row_hash' => $row['row_hash'],
                'source_code' => $code, 'source_name' => $name, 'source_credit_hours' => $cells['G']['value'] ?? null,
                'source_unit' => $cells['A']['value'] ?? null, 'source_prerequisite' => $cells['E']['value'] ?? null,
                'unit' => $unit, 'credit_hours' => null, 'credit_evidence' => [], 'action' => 'BLOCKED', 'blockers' => [], 'candidates' => []];
            if (preg_match('/^(?:(مادة|مقرر)\s+اختيار|اختياري(?:\s|$))/u', $name)) {
                $placeholders[] = $result + ['meaning' => 'choice_position_not_a_course_origin'];

                continue;
            }
            $resolvedCode = $code;
            $result['code_evidence'] = [];
            if ($unit && ($code === '' || preg_match('/X$|CHOICE_SLOT/i', $code))) {
                $corroboration = [];
                foreach ([...($bundle['marks'] ?? []), ...($bundle['held_marks'] ?? [])] as $mark) {
                    $mc = $mark['cells'] ?? [];
                    $mu = $this->unit(['A' => $mc['D'] ?? []]);
                    $candidate = $this->code($mc['F']['value'] ?? null);
                    if ($mu && $mu[0] === $unit[0] && $candidate !== '' && ! preg_match('/X$|CHOICE_SLOT/i', $candidate)
                        && $this->namesMatch($name, $mc['H']['value'] ?? null)) {
                        if (($mark['reference']['sheet'] ?? null) !== SharedExamWorkbookSource::MARKS_SHEET
                            || ($mark['reference']['workbook_sha256'] ?? null) !== $bundle['source']['sha256']
                            || ! hash_equals((string) ($mark['row_hash'] ?? ''), CompletionData::hash($mc))) {
                            throw new \InvalidArgumentException('Corroborating identity evidence changed.');
                        }
                        $corroboration[$candidate][] = ['reference' => $mark['reference'], 'row_hash' => $mark['row_hash']];
                    }
                }
                if (count($corroboration) === 1) {
                    $resolvedCode = (string) array_key_first($corroboration);
                    $result['code_evidence'] = array_values($corroboration)[0];
                }
            }
            $approvedIdentity = (new SharedExamIdentityDecisions)->forCurriculum($row);
            if ($approvedIdentity !== null) {
                $result['approved_identity'] = $approvedIdentity;
                $result['corroborated_mark_code'] = $resolvedCode;
                $resolvedCode = $approvedIdentity['target_code'];
                $result['blockers'] = [...$result['blockers'], ...$approvedIdentity['blockers']];
            }
            $result['resolved_code'] = $resolvedCode;
            if (! $unit || ! isset($collegeCodes[$unit[0]]) || ($unit[1] !== null && ! isset($departmentCodes[$unit[1]]))) {
                $result['blockers'][] = 'source_unit_missing_or_unproven';
            }
            $hours = $this->hours($cells['G']['value'] ?? null);
            if ($hours === null && $unit) {
                $proofs = $credits[$this->creditKey($cells, $unit)] ?? [];
                if (count($proofs) === 1) {
                    $hours = (int) array_key_first($proofs);
                    $result['credit_evidence'] = array_values($proofs)[0];
                }
            } elseif ($hours !== null) {
                $result['credit_evidence'] = [$row['reference']];
            }
            $result['credit_hours'] = $hours;
            if ($hours === null) {
                $result['blockers'][] = 'plan_credit_missing_or_ambiguous';
            }
            $exact = $codes[$resolvedCode] ?? null;
            $named = $unit ? array_values(array_filter($courses, fn ($c) => $scope($c, $unit) && $this->namesMatch($c['course_name'], $name))) : [];
            $group = $this->sourceGroup($cells);
            $programme = count($anchorSets[$group] ?? []) === 1 ? $anchorSets[$group][0] : null;
            $result['programme_anchor'] = $programme === null ? null : ['program_id' => $programme, 'source_group' => $group];
            $textCorrection = false;
            if ($exact && $unit && $scope($exact, $unit) && $this->namesMatch($exact['course_name'], $name)) {
                $named = [$exact];
            } elseif (count($named) > 1 && $unit && $unit[1] !== null) {
                $local = array_values(array_filter($named, fn ($c) => isset($owners[$c['course_id']][$departmentCodes[$unit[1]]])));
                if (count($local) === 1) {
                    $named = $local;
                }
            }
            if (count($named) > 1 && $programme !== null) {
                $local = array_values(array_filter($named, fn ($c) => isset($coursePrograms[$c['course_id']][$programme])));
                if ($local !== []) {
                    $named = $local;
                }
                $ordinal = TranscriptStudyPeriod::fromOrdinal($cells['B']['value'] ?? null);
                $sourceOrdinal = $ordinal ? ($ordinal['study_year'] - 1) * 2 + $ordinal['semester_in_study_year'] : null;
                $placed = $sourceOrdinal === null ? [] : array_values(array_filter($named, fn ($c) => isset($placements[$c['course_id']][$programme][$sourceOrdinal])));
                if (count($placed) === 1) {
                    $named = $placed;
                }
            }
            if ($approvedIdentity !== null) {
                // This new code cannot silently reuse a different preexisting origin or a generic alias.
                $named = $exact && $unit && $scope($exact, $unit) && $this->namesMatch($exact['course_name'], $name)
                    && (int) $exact['credit_hours'] === $hours && (int) $exact['is_active'] === 1 ? [$exact] : [];
            }
            if ($approvedIdentity === null && $named === [] && $exact && $unit && $scope($exact, $unit)) {
                $claimedElsewhere = false;
                foreach ($rows as $other) {
                    $otherUnit = $sourceUnit($other['cells']);
                    if ($otherUnit && $scope($exact, $otherUnit) && $this->code($other['cells']['C']['value'] ?? null) !== $code
                        && $this->namesMatch($exact['course_name'], $other['cells']['D']['value'] ?? null)) {
                        $claimedElsewhere = true;
                        break;
                    }
                }
                // The user approved authoritative source titles. A competing source
                // subject claiming this origin still blocks any semantic overwrite.
                preg_match_all('/[0-9]+/', $name, $newNumbers);
                preg_match_all('/[0-9]+/', $exact['course_name'], $oldNumbers);
                $technical = fn ($v) => preg_match_all('/C\+\+|C#/i', $v, $m) ? $m[0] : [];
                if (! $claimedElsewhere && $newNumbers[0] === $oldNumbers[0]
                    && $technical($name) === $technical($exact['course_name'])) {
                    $named = [$exact];
                    $textCorrection = true;
                }
            }
            $result['candidates'] = array_map(fn ($c) => $this->fields($c), $named);
            $titles = new SharedCatalogueTitleDecisions;
            if ($title = $titles->forRow($row)) {
                $result['approved_title_decision'] = count($named) === 1 ? $titles->resolve($row, $named[0]) : $title;
                $result['blockers'] = [...$result['blockers'], ...$result['approved_title_decision']['blockers']];
                if (count($named) !== 1) {
                    $result['blockers'][] = 'approved_title_target_missing_or_ambiguous';
                }
            }
            if (count($named) === 1) {
                $course = $named[0];
                $result['target'] = $this->fields($course);
                $result['after'] = $result['target'];
                $result['after']['credit_hours'] = $hours;
                if ($textCorrection) {
                    $result['after']['course_name'] = $name;
                }
                if (isset($result['approved_title_decision']) && $result['approved_title_decision']['blockers'] === []) {
                    $result['after']['course_name'] = $result['approved_title_decision']['approved_title'];
                }
                if ((int) $course['is_active'] !== 1) {
                    $result['blockers'][] = 'target_course_inactive';
                }
                $textChanged = isset($result['approved_title_decision'])
                    ? $result['after']['course_name'] !== $result['target']['course_name'] : $textCorrection;
                $result['action'] = $hours === (int) $course['credit_hours'] ? ($textChanged ? 'CORRECT_TEXT' : 'UNCHANGED') : ($textChanged ? 'CORRECT_COURSE' : 'CORRECT_CREDITS');
                $result['source_code_is_alias'] = $code !== $this->code($course['course_code']);
                $targets[(string) $course['course_id']][$hours ?? 'missing'][] = count($intents);
                $targetNames[(string) $course['course_id']][$this->label($result['after']['course_name'])][] = count($intents);
            } elseif (count($named) > 1) {
                $result['blockers'][] = 'subject_identity_ambiguous';
            } elseif ($exact) {
                $result['blockers'][] = 'source_code_has_a_different_subject_or_scope';
            } elseif ($resolvedCode === '' || $name === '' || preg_match('/X$|CHOICE_SLOT/i', $resolvedCode)) {
                $result['blockers'][] = 'source_identity_not_a_real_course_code';
            } else {
                // Creation needs an explicit owner; never distribute an origin to all departments.
                $eligible = $unit ? array_values(array_filter($departments, fn ($d) => (string) $d['college_id'] === (string) ($collegeCodes[$unit[0]] ?? ''))) : [];
                $owner = $unit && $unit[1] ? ($departmentCodes[$unit[1]] ?? null) : (count($eligible) === 1 ? $eligible[0]['department_id'] : null);
                if ($owner === null && $programme !== null) {
                    $proposedOwner = $programs[$programme]['department_id'];
                    if ((string) $departments[$proposedOwner]['college_id'] === (string) ($collegeCodes[$unit[0]] ?? '')) {
                        $owner = $proposedOwner;
                    }
                }
                if ($owner === null) {
                    $result['blockers'][] = 'new_origin_owner_not_proven';
                }
                $result['action'] = 'CREATE_ORIGIN';
                $result['owner_department_id'] = $owner;
                if (CompletionData::text($cells['E']['value'] ?? null) !== '' && CompletionData::text($cells['E']['value']) !== '-') {
                    $result['blockers'][] = 'new_origin_prerequisites_require_identity_review';
                }
            }
            if ($result['blockers'] !== []) {
                $result['action'] = 'BLOCKED';
            }
            $intents[] = $result;
        }
        foreach ($targets as $id => $values) {
            if (count($values) > 1) {
                foreach ($values as $indices) {
                    foreach ($indices as $index) {
                        $intents[$index]['action'] = 'BLOCKED';
                        $intents[$index]['blockers'][] = 'one_origin_has_conflicting_plan_credit_targets';
                    }
                }
            }
        }
        foreach ($targetNames as $values) {
            if (count($values) > 1) {
                foreach ($values as $indices) {
                    foreach ($indices as $index) {
                        $intents[$index]['action'] = 'BLOCKED';
                        $intents[$index]['blockers'][] = 'one_origin_has_conflicting_plan_names';
                    }
                }
            }
        }
        $proposed = [];
        foreach ($intents as $index => $i) {
            if ($i['action'] !== 'CREATE_ORIGIN') {
                continue;
            }
            $proposed[$i['resolved_code']][$this->label($i['source_name']).'|'.$i['credit_hours']][] = $index;
        }
        foreach ($proposed as $groups) {
            if (count($groups) > 1) {
                foreach ($groups as $indices) {
                    foreach ($indices as $index) {
                        $intents[$index]['action'] = 'BLOCKED';
                        $intents[$index]['blockers'][] = 'proposed_origin_collision';
                    }
                }
            }
        }
        $changes = [];
        foreach ($intents as $i) {
            if (! in_array($i['action'], ['CORRECT_CREDITS', 'CORRECT_TEXT', 'CORRECT_COURSE', 'CREATE_ORIGIN'], true)) {
                continue;
            }
            $key = isset($i['target']) ? 'id:'.$i['target']['course_id'] : 'new:'.$i['resolved_code'];
            if (! isset($changes[$key])) {
                $changes[$key] = $i + ['source_references' => []];
            }
            $changes[$key]['source_references'][] = $i['source_reference'];
        }

        return CompletionData::canonical(['contract' => self::CONTRACT, 'profile' => self::PROFILE, 'source_authority' => SharedExamWorkbookSource::AUTHORITY,
            'title_decisions_profile' => SharedCatalogueTitleDecisions::PROFILE,
            'title_decisions' => array_values(array_filter(array_column($intents, 'approved_title_decision'))),
            'bundle_content_hash' => CompletionData::hash($bundle), 'source_sha256' => $bundle['source']['sha256'],
            'source_rows' => count($rows), 'intents' => $intents, 'choice_positions' => $placeholders,
            'changes' => array_values($changes), 'blocked_rows' => count(array_filter($intents, fn ($i) => $i['action'] === 'BLOCKED')),
            'context_anchors' => array_map(fn ($group) => ['program_ids' => $anchorSets[$group], 'evidence' => $anchorEvidence[$group]], array_combine(array_keys($anchorSets), array_keys($anchorSets))),
            'status' => 'PLANNED_NOT_LIVE_REVIEW', 'database_writes' => false,
            'graduation_budgets' => 'not_inferred_from_course_sums', 'existing_origins' => 'preserve_ids_codes_and_prerequisite_graph',
            'ordinary_history_guards' => 'remain_effective_until_an_audited_source_correction_is_installed']);
    }

    public function fields(array $c): array
    {
        return array_intersect_key($c, array_flip(['course_id', 'course_code', 'course_name', 'credit_hours', 'theoretical_hours', 'practical_hours', 'description', 'is_active', 'updated_at']));
    }

    /** Same qualified source vocabulary as the reviewed catalogue; not fuzzy programme assignment. */
    public function examinationUnit(mixed $label): ?array
    {
        return $this->unit(['A' => ['value' => $label]]);
    }

    public function sameSourceSubject(mixed $a, mixed $b): bool
    {
        return $this->namesMatch($a, $b);
    }

    private function assertRow(array $row, array $bundle): void
    {
        if (($row['reference']['sheet'] ?? null) !== SharedExamWorkbookSource::PLAN_SHEET
            || ! is_int($row['reference']['row'] ?? null) || $row['reference']['row'] < 2
            || ($row['reference']['workbook_sha256'] ?? null) !== ($bundle['source']['sha256'] ?? null)
            || ! hash_equals((string) ($row['row_hash'] ?? ''), CompletionData::hash($row['cells'] ?? []))) {
            throw new \InvalidArgumentException('Curriculum source evidence changed.');
        }
    }

    private function unit(array $cells): ?array
    {
        $raw = CompletionData::text($cells['A']['value'] ?? null);
        foreach (self::UNITS as $label => $unit) {
            if ($this->plain($raw) === $this->plain($label)) {
                return $unit;
            }
        }

        return null;
    }

    private function creditKey(array $cells, array $unit): string
    {
        return $unit[0].'|'.$this->code($cells['C']['value'] ?? null).'|'.$this->label($cells['D']['value'] ?? null);
    }

    private function sourceGroup(array $cells): string
    {
        return $this->plain($cells['A']['value'] ?? null).'|'.$this->plain($cells['F']['value'] ?? null);
    }

    private function hours(mixed $v): ?int
    {
        $v = CompletionData::text($v);

        return preg_match('/^([1-9]|[12][0-9]|30)(?:\.0+)?$/D', $v) ? (int) $v : null;
    }

    private function plain(mixed $v): string
    {
        return preg_replace('/[^\pL\pN]+/u', '', strtr(mb_strtolower(CompletionData::text($v)), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']));
    }

    private function code(mixed $v): string
    {
        return mb_strtoupper(preg_replace('/[\s\x{200e}\x{200f}\x{202a}-\x{202e}\x{feff}]+/u', '', CompletionData::text($v)));
    }

    private function label(mixed $v): string
    {
        $v = strtr(mb_strtoupper(CompletionData::text($v)), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        $v = preg_replace('/[\x{064b}-\x{065f}\x{0670}ـ]/u', '', $v);
        preg_match_all('/C\+\+|C#|[A-Z]+|[0-9]+|[\p{Arabic}]+/u', str_replace('++C', 'C++', $v), $m);
        $tokens = [];
        foreach ($m[0] as $word) {
            if ($word === 'و') {
                continue;
            }
            if (mb_strpos($word, 'وال') === 0 && mb_strlen($word) > 4) {
                $word = mb_substr($word, 3);
            } elseif (mb_strpos($word, 'ال') === 0 && mb_strlen($word) > 3) {
                $word = mb_substr($word, 2);
            }
            if (mb_substr($word, -1) === 'ه') {
                $word = mb_substr($word, 0, -1).'ة';
            }
            $word = ['انكليزي' => 'انكليزية', 'احتمال' => 'احتمالات'][$word] ?? $word;
            $tokens[] = $word;
        }
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }

    private function namesMatch(mixed $a, mixed $b): bool
    {
        $left = explode(' ', $this->label($a));
        $right = explode(' ', $this->label($b));
        if ($left === [''] || $right === ['']) {
            return false;
        }
        foreach ($left as &$word) {
            if (mb_strpos($word, 'و') === 0 && in_array(mb_substr($word, 1), $right, true)) {
                $word = mb_substr($word, 1);
            }
        }
        unset($word);
        foreach ($right as &$word) {
            if (mb_strpos($word, 'و') === 0 && in_array(mb_substr($word, 1), $left, true)) {
                $word = mb_substr($word, 1);
            }
        }
        unset($word);
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);
        if ($left === $right) {
            return true;
        }
        // Bounded numbered-subject wording: retain language tokens, C vs C++, and
        // all course numbers; do not extend this to unnumbered generic subjects.
        $numbers = fn ($words) => array_values(array_filter($words, fn ($w) => ctype_digit($w)));
        if ($numbers($left) === [] || $numbers($left) !== $numbers($right)) {
            return false;
        }
        if (array_intersect(['برمجة', 'فيزياء'], $left, $right) === []) {
            return false;
        }
        if (in_array('C++', $left, true) !== in_array('C++', $right, true) || in_array('C#', $left, true) !== in_array('C#', $right, true)) {
            return false;
        }

        return array_diff($left, $right) === [] || array_diff($right, $left) === [];
    }
}
