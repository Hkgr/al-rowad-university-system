<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StudentStatementFixture
{
    public static function install(): void
    {
        StudentDisciplineFixture::install();
        Schema::table('students', function (Blueprint $t) {
            $t->integer('admission_application_id')->nullable();
            $t->date('date_of_birth')->nullable();
            $t->string('nationality')->nullable();
        });
        Schema::table('departments', fn (Blueprint $t) => $t->string('department_name')->nullable());
        Schema::table('academic_years', function (Blueprint $t) {
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
        });
        Schema::create('student_academic_terms', function (Blueprint $t) {
            $t->increments('student_academic_term_id');
            $t->integer('student_id');
            $t->integer('academic_year_id');
            $t->integer('semester_id');
        });
        Schema::create('applicants', fn (Blueprint $t) => $t->increments('applicant_id'));
        Schema::create('admission_applications', function (Blueprint $t) {
            $t->increments('admission_application_id');
            $t->integer('applicant_id');
        });
        Schema::create('ministry_placement_records', function (Blueprint $t) {
            $t->increments('placement_record_id');
            $t->integer('applicant_id')->nullable();
            $t->string('national_civil_id')->nullable();
        });
        DB::table('applicants')->insert(['applicant_id' => 1]);
        DB::table('admission_applications')->insert(['admission_application_id' => 1, 'applicant_id' => 1]);
        DB::table('students')->where('student_id', 11)->update(['first_name' => 'طالب تجريبي', 'father_name' => 'أب تجريبي', 'last_name' => 'عينة اصطناعية', 'mother_name' => 'أم تجريبية',
            'date_of_birth' => '2003-05-15', 'nationality' => 'سورية', 'admission_application_id' => 1]);
        DB::table('departments')->where('department_id', 1)->update(['department_name' => 'قسم تجريبي']);
        DB::table('academic_years')->where('academic_year_id', 1)->update(['year_name' => '2026–2027', 'start_date' => '2026-09-01', 'end_date' => '2027-08-31']);
        DB::table('semesters')->where('semester_id', 1)->update(['semester_name' => 'الأول']);
        DB::table('ministry_placement_records')->insert(['applicant_id' => 1, 'national_civil_id' => '00000000000']);
    }
}
