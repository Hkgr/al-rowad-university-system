<?php

namespace App\Services\TranscriptReplacement;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Support\HistoricalOutcomeGuard;
use App\Support\IncompleteOutcomeGuard;
use App\Support\SupplementaryExamTargetGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/** Shared internal mechanics. Each caller must first verify its own review under the catalogue lock. */
trait VoidsReviewedRegistrations
{
    private function voidReviewedRegistration(User $actor, array $action, int $dropId, string $id, string $hash, string $manifestHash, string $reason): array
    {
        $rid = $action['registration_id'];
        IncompleteOutcomeGuard::assertRegistrationTransition($rid, 'dropped');
        HistoricalOutcomeGuard::assertOrdinaryWrite($rid);
        SupplementaryExamTargetGuard::assertOrdinaryMutationAvailable($rid);
        SupplementaryExamTargetGuard::assertAvailable($rid);
        SupplementaryExamTargetGuard::assertFixedRosterAvailable($rid);
        // This dedicated, reviewed data-correction boundary supports empty completed entries.
        // It never invokes a student self-drop or changes an offering to manufacture cancellation authority.
        DB::table('student_course_registrations')->where('student_course_registration_id', $rid)->update([
            'registration_status_id' => $dropId, 'updated_at' => DB::raw('CURRENT_TIMESTAMP')]);
        $after = (array) DB::table('student_course_registrations')->where('student_course_registration_id', $rid)->first();
        $e = ['correction_operation_id' => $id, 'registration_id' => $rid, 'review_hash' => $hash, 'manifest_hash' => $manifestHash,
            'before' => $action['before'], 'after' => $after, 'components_hash' => $action['components_hash'], 'classification' => $action['classification'], 'reason' => $reason];
        if (CompletionData::hash(array_diff_key($action['before'], array_flip(['registration_status_id', 'updated_at']))) !== CompletionData::hash(array_diff_key($after, array_flip(['registration_status_id', 'updated_at'])))) {
            ExperimentalRegistrationReview::fail('unexpected_registration_write');
        }
        $this->receipts->put($actor, ExperimentalRegistrationCorrectionEvidence::ROW, (string) Uuid::uuid5($id, 'registration:'.$rid), $e);

        return $e;
    }

    private function dependencies(array $ids): array
    {
        $tables = [];
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::table('information_schema.KEY_COLUMN_USAGE')->where('REFERENCED_TABLE_SCHEMA', DB::getDatabaseName())
                ->where('REFERENCED_TABLE_NAME', 'student_course_registrations')->where('REFERENCED_COLUMN_NAME', 'student_course_registration_id')->get() as $fk) {
                if ($fk->TABLE_SCHEMA !== DB::getDatabaseName() || ! preg_match('/^[a-zA-Z0-9_]+$/D', $fk->TABLE_NAME.$fk->COLUMN_NAME)) {
                    ExperimentalRegistrationReview::fail('unknown_dependency_schema');
                }
                $tables[$fk->TABLE_NAME.'.'.$fk->COLUMN_NAME] = [$fk->TABLE_NAME, $fk->COLUMN_NAME];
            }
        }
        foreach (['student_course_results', 'student_course_incomplete_cases', 'historical_exam_work_items', 'historical_exam_outcomes', 'registration_credit_evidence', 'grade_appeals', 'student_exam_deferrals', 'supplementary_exam_registrations', 'supplementary_exam_materializations', 'supplementary_exam_results', 'supplementary_exam_grade_results', 'supplementary_exam_theoretical_deferrals', 'student_registration_request_items', 'student_registration_withdrawal_requests'] as $table) {
            if (Schema::hasColumn($table, 'student_course_registration_id')) {
                $tables[$table.'.student_course_registration_id'] = [$table, 'student_course_registration_id'];
            }
        }
        foreach (['student_registration_modification_items', 'student_registration_replacement_items'] as $table) {
            foreach (['source_student_course_registration_id', 'materialized_student_course_registration_id'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $tables[$table.'.'.$column] = [$table, $column];
                }
            }
        }
        unset($tables['student_grade_components.student_course_registration_id']);
        $out = [];
        foreach ($tables as $key => [$table, $column]) {
            foreach (array_chunk($ids, 200) as $chunk) {
                foreach (DB::table($table)->whereIn($column, $chunk)->select($column.' as registration_id')->selectRaw('COUNT(*) AS total')->groupBy($column)->get() as $row) {
                    $out[(int) $row->registration_id][$key] = (int) $row->total;
                }
            }
        }

        return $out;
    }
}
