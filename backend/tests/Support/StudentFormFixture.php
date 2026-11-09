<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StudentFormFixture
{
    public static function install(): void
    {
        StudentStatementFixture::install();
        foreach (['academic_programs', 'student_statuses', 'academic_levels'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        }
        Schema::table('academic_levels', fn (Blueprint $t) => $t->integer('level_order')->default(1));
        Schema::table('students', function (Blueprint $t) {
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->string('gender')->nullable();
            $t->date('enrollment_date')->nullable();
        });
        DB::table('academic_levels')->insert(['academic_level_id' => 2, 'level_name' => 'الثانية', 'level_order' => 2]);
        DB::table('student_statuses')->insert(['student_status_id' => 2, 'status_code' => 'frozen', 'status_name' => 'مجمد']);
        DB::table('students')->where('student_id', 11)->update(['current_academic_level_id' => 2, 'enrollment_date' => '2025-09-15']);
    }
}
