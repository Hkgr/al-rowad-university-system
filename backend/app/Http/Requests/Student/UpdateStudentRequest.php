<?php

namespace App\Http\Requests\Student;

use App\Models\Student;
use App\Models\StudentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Gate;

class UpdateStudentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('student_status_code')) {
            $statusId = StudentStatus::query()
                ->where('status_code', $this->string('student_status_code')->toString())
                ->value('student_status_id');

            if ($statusId !== null) {
                $this->merge(['student_status_id' => $statusId]);
            }
        }
    }
    public function authorize(): bool
    {
        $student = $this->route('student');
        if (! $student instanceof Student) {
            $student = Student::query()->find($student);
        }

        return $student !== null && Gate::allows('update', $student);
    }

    public function rules(): array
    {
        $studentId = $this->route('student');

        if ($studentId instanceof Student) {
            $studentId = $studentId->student_id;
        }

        return [
            'student_number' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('students', 'student_number')->ignore($studentId, 'student_id'),
            ],

            'admission_application_id' => ['sometimes', 'nullable', 'integer', 'exists:admission_applications,admission_application_id'],

            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'father_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:100'],

            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'place_of_birth' => ['sometimes', 'nullable', 'string', 'max:255'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:20'],

            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:150',
                Rule::unique('students', 'email')->ignore($studentId, 'student_id'),
            ],

            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],

            'academic_program_id' => ['sometimes', 'required', 'integer', 'exists:academic_programs,academic_program_id'],
            'current_academic_level_id' => ['sometimes', 'required', 'integer', 'exists:academic_levels,academic_level_id'],
            'enrollment_date' => ['sometimes', 'required', 'date'],
            'student_status_id' => ['sometimes', 'required', 'integer', 'exists:student_statuses,student_status_id'],
            'student_status_code' => ['sometimes', 'required', 'string', 'exists:student_statuses,status_code'],
        ];
    }
}
