<?php

namespace App\Support;

use App\Models\Student;
use App\Models\User;
use App\Services\DataScopeService;

/** Deliberately no administrator/office-operator bypass for this document. */
final class StudentStatusStatementAccess
{
    public static function student(?User $actor, int $id): Student
    {
        abort_unless($actor && $actor->accountStatus?->status_code === 'active'
            && $actor->userRoleRecords()->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('assigned_at')->orWhere('assigned_at', '<=', now()))
                ->whereHas('role', fn ($q) => $q->where('role_code', 'registration_officer')->where('is_active', true))->exists()
            && $actor->effectivePermissions()->contains('students.view'), 403, 'استخراج بيان الوضع متاح لشؤون الطلاب فقط.');
        $scope = app(DataScopeService::class);
        $scopes = collect($scope->scopes($actor));
        abort_unless($scopes->contains(fn ($s) => in_array($s['type'], ['university', 'college', 'department', 'program'], true)), 403);
        // Even a multi-role administrator uses the actual document scope here.
        $query = Student::query();
        if (! $scopes->contains('type', 'university')) {
            $query->where(fn ($q) => $q->whereIn('academic_program_id', $scopes->where('type', 'program')->pluck('id'))
                ->orWhereHas('academicProgram', fn ($p) => $p->whereIn('department_id', $scopes->where('type', 'department')->pluck('id'))
                    ->orWhereHas('department', fn ($d) => $d->whereIn('college_id', $scopes->where('type', 'college')->pluck('id')))));
        }
        $student = $query->find($id);
        abort_unless($student, 403, 'الطالب غير متاح ضمن نطاقك.');

        return $student;
    }
}
