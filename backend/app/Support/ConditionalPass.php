<?php

namespace App\Support;

use App\Models\ResultStatus;
use App\Models\StudentCourseRegistration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** A reviewed interpretation of one imported outcome. Never a publication grant. */
final class ConditionalPass
{
    public const TABLE = 'historical_conditional_passes';

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public static function matches(): Builder
    {
        return PublishedHistoricalResult::withPins(PublishedHistoricalResult::versions(), self::TABLE)
            ->where('ps.status_code', 'failed')
            ->where('pm.final_mark', '>=', 50)->where('pm.final_mark', '<', 60)
            ->select('grant_row.student_course_registration_id');
    }

    /** Existing official scopes still decide which rows are visible. */
    public static function joinStatus(Builder|\Illuminate\Database\Eloquent\Builder $query, string $table, string $alias, bool $left = false): void
    {
        $join = $left ? 'leftJoin' : 'join';
        if (! self::installed()) {
            $query->$join("result_statuses as $alias", "$alias.result_status_id", '=', "$table.result_status_id");

            return;
        }
        $query->leftJoinSub(self::matches()->select('grant_row.student_course_registration_id as conditional_registration_id'), 'cp', 'cp.conditional_registration_id', '=', "$table.student_course_registration_id")
            ->$join("result_statuses as $alias", fn ($on) => $on->whereRaw(
                "$alias.result_status_id = CASE WHEN cp.conditional_registration_id IS NULL THEN $table.result_status_id ELSE (SELECT result_status_id FROM result_statuses WHERE status_code = 'passed' AND is_active = 1) END"
            ));
    }

    public static function displayStatus(int $registrationId): ?ResultStatus
    {
        if (! self::installed() || ! self::matches()->where('grant_row.student_course_registration_id', $registrationId)->exists()) {
            return null;
        }
        $status = ResultStatus::query()->where('status_code', 'passed')->where('is_active', 1)->firstOrFail();
        $status->status_name = 'ناجح شرطي';

        return $status;
    }

    public static function attach(Collection $registrations): void
    {
        if ($registrations->isEmpty()) {
            return;
        }

        $ids = self::installed() ? self::matches()
            ->whereIn('grant_row.student_course_registration_id', $registrations->map->getKey()->all())
            ->pluck('grant_row.student_course_registration_id')->flip() : collect();
        foreach ($registrations as $registration) {
            $registration->setRelation('reviewedConditionalPass', $ids->has($registration->getKey()));
        }
    }

    public static function applies(StudentCourseRegistration $registration): bool
    {
        if ($registration->relationLoaded('reviewedConditionalPass')) {
            return $registration->getRelation('reviewedConditionalPass') === true;
        }

        return self::installed() && self::matches()
            ->where('grant_row.student_course_registration_id', $registration->getKey())
            ->where('grant_row.student_id', $registration->student_id)
            ->where('grant_row.course_offering_id', $registration->course_offering_id)
            ->where('grant_row.student_course_result_id', $registration->studentCourseResult?->getKey())
            ->exists();
    }
}
