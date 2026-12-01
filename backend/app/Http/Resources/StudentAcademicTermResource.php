<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\StudentAcademicTerm */
class StudentAcademicTermResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $metrics = app(\App\Services\GradeService::class)->officialTermMetrics(
            \App\Models\Student::withTrashed()->findOrFail($this->student_id), (int) $this->academic_year_id, (int) $this->semester_id
        );
        return [
            'student_academic_term_id' => $this->student_academic_term_id,
            'student_id' => $this->student_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'academic_level_id' => $this->academic_level_id,
            'term_gpa' => $metrics['term_gpa'],
            'cumulative_gpa' => $metrics['cumulative_gpa'],
            'total_registered_hours' => $metrics['total_registered_hours'],
            'attempted_hours' => $metrics['attempted_hours'],
            'earned_hours' => $metrics['earned_hours'],
            'is_finalized' => (bool) $this->is_finalized,
            'finalized_at' => $this->finalized_at,
            'finalized_by_user_id' => $this->finalized_by_user_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
