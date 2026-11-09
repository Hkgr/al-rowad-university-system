<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicLevel;
use App\Models\AcademicProgram;
use App\Models\Student;
use App\Models\StudentStatus;
use App\Services\DataScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Small, scoped lookup projection for the existing student create/edit policies. */
final class StudentFormOptionsController extends Controller
{
    public function __invoke(Request $request, DataScopeService $scope): JsonResponse
    {
        Gate::authorize('viewAny', Student::class);
        $data = $request->validate(['student_id' => ['nullable', 'integer', 'min:1']]);
        $student = null;
        if (! empty($data['student_id'])) {
            $student = Student::findOrFail($data['student_id']);
            Gate::authorize('update', $student);
        } else {
            Gate::authorize('create', Student::class);
        }
        $programs = $scope->scopePrograms(AcademicProgram::query(), $request->user())
            ->where(fn ($q) => $q->where('is_active', true)->when($student, fn ($q) => $q->orWhere('academic_program_id', $student->academic_program_id)))
            ->orderBy('program_name')->orderBy('academic_program_id')
            ->get(['academic_program_id', 'program_name', 'program_code', 'is_active']);
        $statuses = StudentStatus::query()
            ->where(fn ($q) => $q->where('is_active', true)->when($student, fn ($q) => $q->orWhere('student_status_id', $student->student_status_id)))
            ->orderBy('student_status_id')->get(['student_status_id', 'status_code', 'status_name', 'is_active']);

        return response()->json(['success' => true, 'data' => [
            'student_id' => $student?->student_id,
            'programs' => $programs, 'statuses' => $statuses,
            'levels' => $student ? [] : AcademicLevel::where('is_active', true)->orderBy('level_order')->orderBy('academic_level_id')->get(['academic_level_id', 'level_name']),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
