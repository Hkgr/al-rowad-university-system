<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StudentStatusStatement;
use App\Services\StudentStatusStatementPdf;
use App\Support\StudentStatusStatementAccess;
use Illuminate\Http\Request;

final class StudentStatusStatementController extends Controller
{
    public function context(int $student, Request $request, StudentStatusStatement $service)
    {
        $target = StudentStatusStatementAccess::student($request->user(), $student);

        return response()->json(['success' => true, 'data' => $service->context($target)])->header('Cache-Control', 'private, no-store');
    }

    public function pdf(int $student, Request $request, StudentStatusStatement $service, StudentStatusStatementPdf $pdf)
    {
        $target = StudentStatusStatementAccess::student($request->user(), $student);
        $rules = [];
        foreach (['first_name', 'last_name', 'father_name', 'mother_name', 'birth_place', 'date_of_birth', 'study_level', 'semester', 'college', 'department', 'nationality', 'passport_number', 'national_id', 'student_number', 'issue_number'] as $key) {
            $rules[$key] = [in_array($key, ['first_name', 'last_name', 'issue_number'], true) ? 'required' : 'nullable', 'string', 'max:'.($key === 'birth_place' ? 255 : (in_array($key, ['college', 'department'], true) ? 180 : 100)), 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'];
        }
        $rules['issue_date'] = ['required', 'date_format:Y-m-d'];
        $fields = $request->validate($rules);
        $bytes = $pdf->build($fields);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => "attachment; filename=student-status.pdf; filename*=UTF-8''".rawurlencode($service->filename($target))]);
    }
}
