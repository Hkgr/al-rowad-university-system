<?php

namespace App\Services\TranscriptReplacement;

use App\Models\UserActivityLog;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Exact, committed before/after proof for ungraded registrations only. Not a general evidence bypass. */
final class ExperimentalRegistrationCorrectionEvidence
{
    public const ROW = 'experimental_registration_voided';

    public const RESULT = 'experimental_registration_result';

    public static function hasCorrection(int $id): bool
    {
        if (! Schema::hasTable('user_activity_logs')) {
            return false;
        }

        return UserActivityLog::where('action_code', 'student_completion.'.self::ROW)->where('description->value->registration_id', $id)->exists();
    }

    /** Bulk-read row events; a potentially chunked operation receipt is reconstructed once per operation. */
    public static function explanations(array $ids, array $state): array
    {
        if ($ids === [] || ! Schema::hasTable('user_activity_logs')) {
            return [];
        }
        $events = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (UserActivityLog::where('action_code', 'student_completion.'.self::ROW)
                ->whereIn('description->value->registration_id', $chunk)->orderBy('activity_log_id')->get(['description']) as $log) {
                $event = json_decode($log->description, true, flags: JSON_THROW_ON_ERROR);
                $events[(int) ($event['value']['registration_id'] ?? 0)][] = $event;
            }
        }
        $current = array_column($state['student_course_registrations'], null, 'student_course_registration_id');
        $statuses = array_column($state['registration_statuses'], 'status_code', 'registration_status_id');
        $marks = collect($state['student_grade_components'] ?? [])->groupBy('student_course_registration_id');
        $protected = [];
        foreach (['student_course_results', 'student_course_incomplete_cases', 'historical_exam_work_items', 'historical_exam_outcomes', 'registration_credit_evidence'] as $table) {
            foreach ($state[$table] ?? [] as $row) {
                if (isset($row['student_course_registration_id'])) {
                    $protected[(int) $row['student_course_registration_id']] = true;
                }
            }
        }
        $operations = [];
        $out = [];
        foreach ($events as $id => $items) {
            if (count($items) !== 1 || ! isset($current[$id]) || isset($protected[$id])) {
                continue;
            }
            $envelope = $items[0];
            $e = $envelope['value'];
            $operation = $e['correction_operation_id'] ?? '';
            if (! Str::isUuid($operation)) {
                continue;
            }
            if (! array_key_exists($operation, $operations)) {
                $operations[$operation] = app(CompletionReceipts::class)->find(self::RESULT, $operation);
            }
            $saved = $operations[$operation];
            $before = $e['before'] ?? [];
            $after = $e['after'] ?? [];
            if (! $saved || $saved['actor_id'] !== ($envelope['actor_id'] ?? null)
                || ($saved['value']['intent']['actor_id'] ?? null) !== $saved['actor_id']
                || ($envelope['operation_id'] ?? null) !== (string) Uuid::uuid5($operation, 'registration:'.$id)
                || ($saved['value']['intent']['review_hash'] ?? null) !== ($e['review_hash'] ?? null)
                || ($saved['value']['intent']['manifest_hash'] ?? null) !== ($e['manifest_hash'] ?? null)
                || ($saved['value']['result']['row_event_hashes'][(string) $id] ?? null) !== CompletionData::hash($e)
                || ($saved['value']['result']['operation_id'] ?? null) !== $operation
                || ($saved['value']['result']['status'] ?? null) !== 'EXPERIMENTAL_REGISTRATIONS_VOIDED'
                || (int) ($before['student_course_registration_id'] ?? 0) !== $id || (int) ($after['student_course_registration_id'] ?? 0) !== $id
                || ! in_array($statuses[$before['registration_status_id'] ?? ''] ?? '', ['registered', 'completed'], true)
                || ($statuses[$after['registration_status_id'] ?? ''] ?? '') !== 'dropped'
                || ($before['result_status_id'] ?? null) !== null || ($after['result_status_id'] ?? null) !== null
                || CompletionData::hash(array_diff_key($before, array_flip(['registration_status_id', 'updated_at']))) !== CompletionData::hash(array_diff_key($after, array_flip(['registration_status_id', 'updated_at'])))
                || CompletionData::hash($after) !== CompletionData::hash($current[$id])) {
                continue;
            }
            $components = $marks->get($id, collect())->sortBy('student_grade_component_id')->values()->all();
            if (collect($components)->contains(fn ($m) => $m['mark'] !== null) || ($e['components_hash'] ?? null) !== CompletionData::hash($components)) {
                continue;
            }
            $out[$id] = ['before' => CompletionData::hash($before), 'after' => CompletionData::hash($after)];
        }

        return $out;
    }
}
