<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicPlanContext;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Explicit catalogue correction only. Never imports/deletes marks or rewrites fixed memberships. */
final class SharedCatalogueService
{
    public const REVIEW = 'shared-plan-catalogue.review.v1';

    private const TABLES = ['courses' => 'course_id', 'colleges' => 'college_id', 'departments' => 'department_id',
        'course_departments' => 'course_department_id', 'program_courses' => 'program_course_id',
        'academic_programs' => 'academic_program_id', 'academic_requirement_groups' => 'requirement_group_id',
        'program_course_requirement_groups' => 'program_course_requirement_group_id',
        'academic_levels' => 'academic_level_id', 'semesters' => 'semester_id'];

    private const HISTORY = ['students', 'student_course_registrations', 'student_course_results', 'student_grade_components',
        'course_offerings', 'course_prerequisites', 'academic_programs', 'academic_plan_versions', 'program_courses',
        'academic_requirement_groups', 'program_course_requirement_groups', 'student_academic_plan_assignments',
        'grade_approvals', 'grade_part_approvals', 'grade_audit_logs', 'grade_part_approval_events',
        'student_course_incomplete_cases', 'student_course_incomplete_events', 'historical_exam_work_items',
        'historical_exam_outcomes', 'registration_credit_evidence', 'plan_course_credit_evidence'];

    public function __construct(private AcademicCatalogTransaction $catalogue, private SharedCatalogueProjection $projection,
        private SharedCatalogueProtection $protection, private CompletionReceipts $receipts) {}

    public function preview(User $actor, array $bundle): array
    {
        $this->authorize($actor);

        return $this->catalogue->snapshot(function () use ($actor, $bundle) {
            $this->authorize($actor);
            $proposal = $this->projection->build($bundle, $this->state());
            $blockers = $this->blockers($proposal);

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(),
                'authority' => SharedExamWorkbookSource::AUTHORITY, 'profile' => SharedCatalogueProjection::PROFILE,
                'title_decisions_profile' => SharedCatalogueTitleDecisions::PROFILE,
                'bundle_hash' => CompletionData::hash($bundle), 'expected_revision' => $this->catalogue->revision(),
                'proposal' => $proposal, 'history' => $this->history(), 'blockers' => $blockers,
                'status' => $blockers === [] ? 'REVIEW_REQUIRED' : 'BLOCKED', 'database_writes' => false,
                'effect' => 'approved_origin_credits_and_text_only_no_grade_or_plan_membership_replacement']);
        });
    }

    public function apply(User $actor, array $bundle, array $review, string $reviewHash, string $expected, string $id): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ! preg_match('/^[a-f0-9]{64}$/D', $reviewHash)
            || ! hash_equals($reviewHash, CompletionData::hash($review)) || ($review['contract'] ?? null) !== self::REVIEW
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey()
            || ($review['expected_revision'] ?? null) !== $expected
            || ($review['bundle_hash'] ?? null) !== CompletionData::hash($bundle)) {
            $this->fail('shared_catalogue_review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'bundle_hash' => CompletionData::hash($bundle),
            'review_hash' => $reviewHash, 'expected_revision' => $expected];

        // The global epoch is acquired first; saved-result lookup precedes the stale revision check.
        return $this->catalogue->run(function () use ($actor, $bundle, $reviewHash, $expected, $id, $intent) {
            $this->authorize($actor);
            if ($saved = $this->receipts->find('shared_catalogue_result', $id)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('shared_catalogue_operation_content_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->receipts->find('shared_catalogue_start', $id)) {
                $this->fail('shared_catalogue_partial_receipt_requires_inspection');
            }
            if (! hash_equals($expected, $this->catalogue->revision())) {
                $this->fail('academic_catalog_stale');
            }
            AcademicPlanContext::assertReady();
            DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
            $current = $this->preview($actor, $bundle);
            if ($current['blockers'] !== [] || ! hash_equals($reviewHash, CompletionData::hash($current))) {
                $this->fail('shared_catalogue_review_changed');
            }
            $ids = array_values(array_unique(array_filter(array_map(fn ($c) => $c['target']['course_id'] ?? null, $current['proposal']['changes']))));
            sort($ids, SORT_NUMERIC);
            DB::table('courses')->whereIn('course_id', $ids)->orderBy('course_id')->lockForUpdate()->get();
            $this->receipts->put($actor, 'shared_catalogue_start', $id, $intent);
            $start = $this->log($actor, 'started', $intent + ['operation_id' => $id,
                'authority' => SharedExamWorkbookSource::AUTHORITY, 'profile' => SharedCatalogueProjection::PROFILE,
                'title_decisions_profile' => SharedCatalogueTitleDecisions::PROFILE]);
            $changes = [];
            foreach ($current['proposal']['changes'] as $change) {
                if ($change['action'] === 'CREATE_ORIGIN') {
                    // Unknown contact hours stay NULL, not a fictional zero. No new prerequisite edges.
                    $courseId = DB::table('courses')->insertGetId(['course_code' => $change['resolved_code'],
                        'course_name' => $change['source_name'], 'credit_hours' => $change['credit_hours'],
                        'theoretical_hours' => null, 'practical_hours' => null, 'description' => null,
                        'is_active' => true, 'created_at' => now(), 'updated_at' => now()], 'course_id');
                    DB::table('course_departments')->insert(['course_id' => $courseId, 'department_id' => $change['owner_department_id'],
                        'is_primary' => true, 'created_at' => now()]);
                } else {
                    $courseId = (int) $change['target']['course_id'];
                    if ((int) $change['target']['credit_hours'] !== (int) $change['credit_hours']) {
                        $this->protection->assertReady();
                        $permit = $this->log($actor, 'credit_permit', $intent + ['operation_id' => $id, 'start_log_id' => $start,
                            'connection_id' => (int) DB::selectOne('SELECT CONNECTION_ID() id')->id, 'course_id' => $courseId,
                            'course_code' => $change['target']['course_code'], 'before_credit' => (int) $change['target']['credit_hours'],
                            'after_credit' => $change['credit_hours']]);
                        DB::statement('SET @shared_catalogue_credit_permit = ?', [$permit]);
                        try {
                            DB::table('courses')->where('course_id', $courseId)->update(['credit_hours' => $change['credit_hours']]);
                            $this->log($actor, 'credit_applied', ['operation_id' => $id, 'permit_log_id' => $permit]);
                        } finally {
                            DB::statement('SET @shared_catalogue_credit_permit = NULL');
                        }
                    }
                    if ($change['after']['course_name'] !== $change['target']['course_name']) {
                        DB::table('courses')->where('course_id', $courseId)->update(['course_name' => $change['after']['course_name']]);
                    }
                }
                $changes[] = ['course_id' => $courseId, 'before' => $change['target'] ?? null,
                    'after' => $this->projection->fields((array) DB::table('courses')->where('course_id', $courseId)->first()),
                    'source_references' => $change['source_references'], 'source_code' => $change['source_code'],
                    'source_row_hash' => $change['source_row_hash'], 'action' => $change['action'],
                    'approved_title_decision' => $change['approved_title_decision'] ?? null];
            }
            $afterHistory = $this->history();
            if (! hash_equals(CompletionData::hash($current['history']), CompletionData::hash($afterHistory))) {
                $this->fail('shared_catalogue_history_changed');
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'changed' => $changes !== [], 'changes' => $changes, 'history' => $afterHistory,
                'title_decisions_profile' => SharedCatalogueTitleDecisions::PROFILE,
                'approved_title_decisions' => $current['proposal']['title_decisions'],
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(), 'status' => 'CATALOGUE_CORRECTED',
                'marks_imported' => false, 'memberships_replaced' => false]);
            $this->log($actor, 'result', ['operation_id' => $id, 'bundle_hash' => $intent['bundle_hash'], 'review_hash' => $reviewHash]);
            $this->receipts->put($actor, 'shared_catalogue_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        });
    }

    public function status(User $actor, string $id): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id)) {
            $this->fail('shared_catalogue_operation_invalid');
        }
        $saved = $this->receipts->find('shared_catalogue_result', $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('shared_catalogue_result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        $this->authorize($actor);

        return $this->catalogue->snapshot(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $blockers = [];
            foreach ($saved['changes'] as $change) {
                $course = DB::table('courses')->where('course_id', $change['course_id'])->first();
                if (! $course || CompletionData::hash($change['after']) !== CompletionData::hash($this->projection->fields((array) $course))) {
                    $blockers[] = 'course_changed:'.$change['course_id'];
                }
            }
            if (CompletionData::hash($saved['history']) !== CompletionData::hash($this->history())) {
                $blockers[] = 'academic_history_changed_since_correction';
            }

            return ['operation_id' => $id, 'status' => $blockers === [] ? 'VERIFIED' : 'CHANGED', 'blockers' => $blockers, 'database_writes' => false];
        });
    }

    private function blockers(array $proposal): array
    {
        $b = [];
        if ($proposal['blocked_rows'] > 0) {
            $b[] = 'source_subjects_blocked';
        }
        $creditChanges = array_filter($proposal['changes'], fn ($c) => isset($c['target']) && (int) $c['target']['credit_hours'] !== (int) $c['credit_hours']);
        if ($creditChanges !== []) {
            try {
                $this->protection->assertReady();
            } catch (AcademicCatalogException $e) {
                $b[] = 'shared_catalogue_protection_not_ready';
            }
            // This catalogue-only increment cannot reinterpret authoritative per-attempt/fixed-plan evidence.
            foreach (['student_course_incomplete_cases', 'historical_exam_outcomes', 'registration_credit_evidence', 'plan_course_credit_evidence'] as $table) {
                if (! Schema::hasTable($table)) {
                    $b[] = 'protected_schema_missing:'.$table;
                } elseif (DB::table($table)->exists()) {
                    $b[] = 'protected_history_requires_separate_review:'.$table;
                }
            }
        }

        return $b;
    }

    private function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $pk) {
            $state[$table] = DB::table($table)->orderBy($pk)->get()->map(fn ($r) => array_map(fn ($v) => is_int($v) ? (string) $v : $v, (array) $r))->all();
        }

        return $state;
    }

    /** Content fingerprints, not copies of marks in operational receipts. Stable across PDO numeric types. */
    private function history(): array
    {
        $result = [];
        foreach (self::HISTORY as $table) {
            if (! Schema::hasTable($table)) {
                $result[$table] = ['schema' => 'absent'];

                continue;
            }
            $primary = collect(Schema::getIndexes($table))->first(fn ($i) => $i['primary']);
            if (! $primary || count($primary['columns']) !== 1) {
                $this->fail('shared_catalogue_history_identity_missing');
            }
            $hash = hash_init('sha256');
            $count = 0;
            foreach (DB::table($table)->orderBy($primary['columns'][0])->cursor() as $row) {
                hash_update($hash, CompletionData::json(array_map(fn ($v) => is_int($v) ? (string) $v : $v, (array) $row))."\n");
                $count++;
            }
            $result[$table] = ['rows' => $count, 'sha256' => hash_final($hash)];
        }

        return $result;
    }

    private function log(User $actor, string $action, array $data): int
    {
        return (int) UserActivityLog::create(['user_id' => $actor->getKey(), 'module_code' => 'students',
            'action_code' => 'shared_catalogue.'.$action, 'description' => CompletionData::json($data)])->getKey();
    }

    private function authorize(User $actor): void
    {
        $current = User::find($actor->getKey());
        abort_unless($current && $current->isSuperAdmin(), 403, 'An active existing super_admin is required for this source replacement.');
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Catalogue correction stopped. Preserve the artifacts and obtain a fresh authorized review; no automatic retry.', $code);
    }
}
