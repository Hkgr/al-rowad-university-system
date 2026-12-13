<?php

namespace App\Services;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only initial values. Never persists document edits to academic records. */
final class StudentStatusStatement
{
    public function context(Student $student): array
    {
        $student->load(['currentAcademicLevel', 'academicProgram.department.college']);
        $national = '';
        $nationalReason = 'لا يوجد ربط وزاري موثوق؛ يمكن إدخاله يدويًا.';
        if ($student->admission_application_id && Schema::hasTable('ministry_placement_records')) {
            $ids = DB::table('ministry_placement_records as m')
                ->join('admission_applications as a', 'a.applicant_id', '=', 'm.applicant_id')
                ->join('applicants as p', 'p.applicant_id', '=', 'a.applicant_id')
                ->where('a.admission_application_id', $student->admission_application_id)
                ->whereNotNull('m.national_civil_id')->pluck('m.national_civil_id')
                ->map(fn ($id) => trim((string) $id))->filter(fn ($id) => $id !== '')->unique()->values();
            if ($ids->count() === 1) {
                $national = $ids[0];
                $nationalReason = '';
            } elseif ($ids->count() > 1) {
                $nationalReason = 'توجد أرقام وطنية متعارضة في السجلات الوزارية المرتبطة؛ يلزم التحقق اليدوي.';
            }
        }
        // A current year alone or an active semester lookup is not student enrollment.
        $today = now('Asia/Damascus')->toDateString();
        $years = DB::table('academic_years')->where('start_date', '<=', $today)->where('end_date', '>=', $today)->pluck('academic_year_id');
        $semester = '';
        if ($years->count() === 1) {
            $terms = DB::table('student_academic_terms')->where('student_id', $student->student_id)->where('academic_year_id', $years[0])->pluck('semester_id');
            $registrations = DB::table('student_course_registrations as r')->join('course_offerings as o', 'r.course_offering_id', '=', 'o.course_offering_id')
                ->where('r.student_id', $student->student_id)->where('o.academic_year_id', $years[0])->pluck('o.semester_id');
            $semesters = $terms->merge($registrations)->filter()->unique()->values();
            if ($semesters->count() === 1) {
                $semester = (string) DB::table('semesters')->where('semester_id', $semesters[0])->value('semester_name');
            }
        }
        $fields = [
            'first_name' => $student->first_name ?? '', 'last_name' => $student->last_name ?? '',
            'father_name' => $student->father_name ?? '', 'mother_name' => $student->mother_name ?? '',
            'birth_place' => \App\Support\StudentBirthplace::value($student) ?? '', 'date_of_birth' => $student->date_of_birth?->format('Y-m-d') ?? '',
            'study_level' => $student->currentAcademicLevel?->level_name ?? '', 'semester' => $semester,
            'college' => $student->academicProgram?->department?->college?->college_name ?? '',
            'department' => $student->academicProgram?->department?->department_name ?? '',
            'nationality' => $student->nationality ?? '', 'passport_number' => '', 'national_id' => $national,
            'student_number' => $student->student_number, 'issue_number' => '', 'issue_date' => $today,
        ];

        return ['student_id' => $student->student_id, 'original_student_number' => $student->student_number, 'fields' => $fields,
            'hints' => array_filter(['national_id' => $nationalReason, 'semester' => $semester === '' ? 'لم تُحدد فترة حالية واحدة مرتبطة بالطالب؛ أدخل الفصل عند التحقق منه.' : '',
                'study_level' => 'السنة الدراسية هنا هي المستوى المسجل، وليست العام الأكاديمي.', 'birth_place' => \App\Support\StudentBirthplace::value($student) ? '' : 'لم يُسجل مكان الولادة؛ يمكن إدخاله لهذه الوثيقة دون استخدام العنوان مكانًا له.',
                'passport_number' => 'اختياري؛ يُترك فارغًا إن لم ينطبق.', 'issue_number' => 'أدخل رقم الإفادة المعتمد؛ لا يُنشأ رقم صادر تلقائيًا.'])];
    }

    public function filename(Student $student): string
    {
        $number = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $student->student_number);

        return 'بيان_وضع_'.mb_substr($number ?: (string) $student->student_id, 0, 60).'.pdf';
    }
}
