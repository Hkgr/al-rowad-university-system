<?php

namespace Tests\Support;

use App\Services\StudentCompletion\CompletionData;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SharedCatalogueProjectionTest;

/** Public academic source facts only; all database/student context is synthetic. */
final class SharedCatalogueTitleFixture
{
    public static function source(): array
    {
        $source = SharedCatalogueProjectionTest::bundle([['C' => 'BR111', 'D' => 'برمجة (1) C++', 'G' => '3']]);
        $hash = '921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b';
        $source['source']['sha256'] = $hash;
        $source['curriculum'][0]['reference']['workbook_sha256'] = $hash;
        foreach ([141 => ['5', 'CE314', 'منشأ تبيتون مسلح (1)'], 152 => ['7', 'CE411', 'هندسة الأساسيات(1)'],
            159 => ['8', 'CE421', 'هندسة الأساسيات(2)']] as $row => [$term, $code, $name]) {
            $values = ['A' => 'هندسة البناء وإعادة الإعمار', 'B' => $term, 'C' => $code, 'D' => $name];
            if ($row === 159) {
                $values['E'] = 'CE411';
            }
            $values['G'] = '3';
            $cells = array_map(fn ($v) => ['value' => $v], $values);
            $source['curriculum'][] = ['reference' => ['row' => $row, 'sheet' => SharedExamWorkbookSource::PLAN_SHEET,
                'workbook_sha256' => $hash], 'cells' => $cells, 'row_hash' => CompletionData::hash($cells)];
        }

        return $source;
    }

    public static function courses(): array
    {
        $out = [];
        foreach ([864 => ['CE314', 'منشأت بيتون مسلح (1)'], 872 => ['CE411', 'هندسة الأساسات (1)'],
            875 => ['CE421', 'هندسة الأساسات (2)']] as $id => [$code, $name]) {
            $out[] = ['course_id' => (string) $id, 'course_code' => $code, 'course_name' => $name, 'credit_hours' => '3',
                'theoretical_hours' => '2', 'practical_hours' => '2', 'is_active' => '1', 'description' => 'Synthetic context'];
        }

        return $out;
    }

    public static function state(): array
    {
        $state = SharedCatalogueProjectionTest::state();
        $state['colleges'][] = ['college_id' => '2', 'college_code' => 'FBER'];
        $state['departments'][] = ['department_id' => '2', 'college_id' => '2', 'department_code' => 'CIVIL', 'department_name' => 'Synthetic civil'];
        $state['academic_programs'][] = ['academic_program_id' => '2', 'department_id' => '2', 'plan_state' => 'legacy'];
        foreach (self::courses() as $c) {
            $state['courses'][] = $c;
            $state['course_departments'][] = ['course_id' => $c['course_id'], 'department_id' => '2'];
            $state['program_courses'][] = ['program_course_id' => (string) (count($state['program_courses']) + 1),
                'academic_program_id' => '2', 'course_id' => $c['course_id'], 'academic_plan_version_id' => null, 'is_active' => '1'];
        }

        return $state;
    }

    public static function seed(): void
    {
        DB::table('colleges')->insert(['college_id' => 2, 'college_code' => 'FBER']);
        DB::table('departments')->insert(['department_id' => 2, 'college_id' => 2, 'department_code' => 'CIVIL', 'department_name' => 'Synthetic civil']);
        DB::table('academic_programs')->insert(['academic_program_id' => 2, 'department_id' => 2, 'plan_state' => 'legacy', 'total_credit_hours' => 9]);
        foreach (self::courses() as $c) {
            DB::table('courses')->insert($c);
            DB::table('course_departments')->insert(['course_id' => $c['course_id'], 'department_id' => 2]);
            DB::table('program_courses')->insert(['academic_program_id' => 2, 'course_id' => $c['course_id']]);
        }
    }
}
