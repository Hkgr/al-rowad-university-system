<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\StudentCourseResult */
class StudentCourseResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $decision = $this->resultStatus?->status_code === 'failed'
            ? \App\Support\ConditionalPass::displayStatus((int) $this->student_course_registration_id) : null;

        return [
            'student_course_result_id' => $this->student_course_result_id,
            'student_course_registration_id' => $this->student_course_registration_id,
            'theoretical_total' => $this->theoretical_total,
            'practical_total' => $this->practical_total,
            'coursework_total' => $this->coursework_total,
            'final_mark' => $this->resultStatus?->status_code === 'incomplete' ? null : $this->final_mark,
            'result_lifecycle' => $this->whenLoaded('studentCourseRegistration', fn () => \App\Support\IncompleteOutcomeGuard::readState($this->studentCourseRegistration)),
            'result_status_id' => $decision?->getKey() ?? $this->result_status_id,
            'is_deprived' => $this->is_deprived,
            'calculated_at' => $this->calculated_at,
            'calculated_by_user_id' => $this->calculated_by_user_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
