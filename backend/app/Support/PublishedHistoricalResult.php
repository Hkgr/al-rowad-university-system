<?php

namespace App\Support;

use App\Models\StudentCourseRegistration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A grant is for a specific adopted version, never for a student or an offering. */
final class PublishedHistoricalResult
{
    public const TABLE = 'historical_result_publications';

    private const PINS = [
        'student_course_registration_id' => 'pr.student_course_registration_id',
        'student_course_result_id' => 'pm.student_course_result_id',
        'student_id' => 'pr.student_id',
        'course_offering_id' => 'pr.course_offering_id',
        'course_id' => 'po.course_id',
        'academic_year_id' => 'po.academic_year_id',
        'semester_id' => 'po.semester_id',
        'grade_approval_id' => 'pg.grade_approval_id',
        'result_status_id' => 'pm.result_status_id',
        'final_mark' => 'pm.final_mark',
        'historical_outcome_id' => 'ph.historical_outcome_id',
        'credit_evidence_id' => 'pc.credit_evidence_id',
        'credit_hours' => 'pc.credit_hours',
        'work_item_id' => 'ph.work_item_id',
    ];

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Identical predicates for review, postcondition and official reads. */
    public static function candidates(): Builder
    {
        return self::versions()->where('pas.status_code', 'returned_for_correction');
    }

    /** Approved and returned offerings share the same immutable version checks. */
    public static function versions(): Builder
    {
        $query = DB::table('student_course_registrations as pr')
            ->join('registration_statuses as prs', 'prs.registration_status_id', '=', 'pr.registration_status_id')
            ->join('course_offerings as po', 'po.course_offering_id', '=', 'pr.course_offering_id')
            ->join('student_course_results as pm', 'pm.student_course_registration_id', '=', 'pr.student_course_registration_id')
            ->join('result_statuses as ps', 'ps.result_status_id', '=', 'pm.result_status_id')
            ->join('grade_approvals as pg', 'pg.course_offering_id', '=', 'po.course_offering_id')
            ->join('approval_statuses as pas', 'pas.approval_status_id', '=', 'pg.approval_status_id')
            ->join(HistoricalExamSchema::OUTCOMES.' as ph', 'ph.student_course_registration_id', '=', 'pr.student_course_registration_id')
            ->join(HistoricalExamSchema::CREDITS.' as pc', 'pc.student_course_registration_id', '=', 'pr.student_course_registration_id')
            ->join(HistoricalExamSchema::WORK.' as pw', 'pw.work_item_id', '=', 'ph.work_item_id')
            ->whereIn('prs.status_code', ['registered', 'completed'])
            ->where('po.status', 'closed')
            ->where('pm.is_deprived', 0)
            ->whereColumn('pw.academic_program_id', 'po.academic_program_id')
            ->whereColumn('pr.result_status_id', 'pm.result_status_id')
            ->whereColumn('pw.student_course_registration_id', 'pr.student_course_registration_id')
            ->whereColumn('pw.student_id', 'pr.student_id')
            ->whereColumn('pw.course_offering_id', 'po.course_offering_id')
            ->whereColumn('pw.course_id', 'po.course_id')
            ->whereColumn('pw.academic_year_id', 'po.academic_year_id')
            ->whereColumn('pw.semester_id', 'po.semester_id')
            ->whereColumn('pc.work_item_id', 'ph.work_item_id')
            ->whereColumn('pc.operation_id', 'pw.operation_id')
            ->where('pc.credit_hours', '>', 0)
            ->whereIn('ps.status_code', ['passed', 'failed'])->where('ps.is_active', 1)
            ->whereBetween('pm.final_mark', [0, 100])
            ->whereIn('pas.status_code', ['approved', 'returned_for_correction'])->where('pas.is_active', 1)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('grade_approvals as newer')
                ->whereColumn('newer.course_offering_id', 'pg.course_offering_id')
                ->whereColumn('newer.grade_approval_id', '<>', 'pg.grade_approval_id'));
        foreach ([HistoricalExamSchema::OUTCOMES => 'ph', HistoricalExamSchema::CREDITS => 'pc'] as $table => $alias) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from($table.' as later')
                ->whereColumn('later.student_course_registration_id', 'pr.student_course_registration_id')
                ->whereColumn('later.revision', '>', $alias.'.revision'));
        }
        foreach (self::PINS as $name => $column) {
            $query->addSelect($column.' as '.$name);
        }

        return $query;
    }

    public static function ids(bool $offerings = false): Builder
    {
        return self::withPins(self::candidates(), self::TABLE)
            ->select($offerings ? 'grant_row.course_offering_id' : 'grant_row.student_course_registration_id');
    }

    public static function withPins(Builder $query, string $table): Builder
    {
        $query->join($table.' as grant_row', 'grant_row.student_course_registration_id', '=', 'pr.student_course_registration_id');
        foreach (self::PINS as $name => $column) {
            $query->whereColumn('grant_row.'.$name, $column);
        }

        return $query;
    }

    public static function visible(StudentCourseRegistration $registration): bool
    {
        return self::installed() && self::ids()
            ->where('grant_row.student_course_registration_id', $registration->getKey())
            ->where('grant_row.student_id', $registration->student_id)
            ->where('grant_row.course_offering_id', $registration->course_offering_id)
            ->where('grant_row.student_course_result_id', $registration->studentCourseResult?->getKey())
            ->exists();
    }
}
