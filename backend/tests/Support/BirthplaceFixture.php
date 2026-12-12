<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BirthplaceFixture
{
    public static function install(): void
    {
        StudentFormFixture::install();
        Schema::table('students', fn (Blueprint $t) => $t->string('place_of_birth', 255)->nullable());
        Schema::create('academic_catalog_control', function (Blueprint $t) {
            $t->integer('control_id')->primary();
            $t->integer('schema_version');
            $t->integer('revision');
            $t->boolean('is_ready');
        });
        DB::table('academic_catalog_control')->insert(['control_id' => 1, 'schema_version' => 1, 'revision' => 7, 'is_ready' => 1]);
        Schema::create('user_activity_logs', function (Blueprint $t) {
            $t->increments('activity_log_id');
            $t->integer('user_id');
            $t->string('module_code');
            $t->string('action_code');
            $t->text('description');
            $t->timestamp('created_at')->nullable();
        });
        foreach ([11, 12, 13] as $id) {
            DB::table('students')->where('student_id', $id)->update(['student_number' => 'R240100'.str_pad((string) $id, 2, '0', STR_PAD_LEFT)]);
        }
    }

    /** Minimal cached-cell OOXML, no real people or macros. */
    public static function workbook(string $path, string $sheet, array $cells): string
    {
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Cannot write fixture.');
        }
        $rows = [];
        foreach ($cells as $address => $value) {
            preg_match('/[0-9]+/', $address, $m);
            $rows[(int) $m[0]][] = '<c r="'.$address.'" t="inlineStr"><is><t>'.htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
        }
        ksort($rows);
        $xml = '';
        foreach ($rows as $n => $row) {
            $xml .= '<row r="'.$n.'">'.implode('', $row).'</row>';
        }
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$sheet.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
        $zip->close();

        return hash_file('sha256', $path);
    }

    public static function sourceArguments(string $directory): array
    {
        $roster = $directory.'/roster.xlsx';
        $transcript = $directory.'/transcript.xlsm';

        return ['--roster' => $roster, '--roster-sha256' => self::workbook($roster, 'بيانات الطلاب', [
            'A3' => 'الرقم الجامعي', 'H3' => 'مكان الولادة', 'A4' => 'R24019999', 'H4' => 'صف المثال',
            'A5' => 'R24010011', 'H5' => 'مكان أول اصطناعي', 'A6' => 'R24010013', 'H6' => 'مكان مؤرشف',
            'A7' => '', 'H7' => 'بلا رقم', 'A8' => 'R24010014', 'H8' => 'مكان غير موجود',
        ]), '--transcript' => $transcript, '--transcript-sha256' => self::workbook($transcript, 'Data', [
            'P2' => 'الرقم الجامعي', 'G2' => 'مكان الولادة', 'P3' => 'R24010011', 'G3' => 'مكان ثان مختلف',
            'P4' => 'R24010012', 'G4' => 'مكان احتياطي اصطناعي', 'P5' => 'R24010012', 'G5' => 'مكان احتياطي اصطناعي',
        ])];
    }
}
