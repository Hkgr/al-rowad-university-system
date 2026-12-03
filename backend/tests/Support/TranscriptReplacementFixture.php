<?php

namespace Tests\Support;

/** Synthetic cached OOXML. No actual student, mark file, SQL, macro or spreadsheet calculation. */
final class TranscriptReplacementFixture
{
    public static function write(string $path, array $replace = [], bool $omitPrimary = false): string
    {
        $headers = ['D' => 'الفصل', 'E' => 'رمز المقرر', 'F' => 'اسم المقرر', 'H' => 'الرقم الجامعي',
            'I' => 'الاسم', 'J' => 'درجة اعمال', 'K' => 'الامتحان النهائي', 'L' => 'نهائي الفصل', 'R' => 'العام الدراسي'];
        $rows = [1 => $headers];
        foreach ([2 => '2024/2023', 3 => '2025/2024', 4 => '2026/2025', 5 => '', 6 => '2025/2025', 7 => '2023/2024', 8 => '2024/2025'] as $row => $year) {
            $rows[$row] = ['B' => 'Synthetic College', 'C' => 'Synthetic Program', 'D' => '1', 'E' => 'C1',
                'F' => 'Synthetic course', 'G' => '3', 'H' => 'S'.$row, 'I' => 'Synthetic student '.$row,
                'J' => '0', 'K' => null, 'L' => '0', 'R' => $year, 'S' => '2024/2023'];
        }
        $rows[3]['L'] = ['formula' => 'THIS_MUST_NOT_BE_EXECUTED()', 'value' => null];
        $rows[4]['L'] = '99';
        $rows[7]['E'] = null;
        $rows[8]['H'] = null;
        foreach ($replace as $row => $values) {
            $rows[$row] = array_replace($rows[$row] ?? [], $values);
        }
        $plans = [1 => ['A' => 'رمز الكلية', 'B' => 'القسم', 'C' => 'الفصل', 'D' => 'رمز المقرر',
            'E' => 'اسم المقرر', 'F' => 'الساعات المعتمدة', 'G' => 'المتطلب'],
            2 => ['A' => 'COL', 'B' => 'Synthetic Program', 'C' => '1', 'D' => 'C1', 'E' => 'Synthetic course', 'F' => '0', 'G' => '-'],
            3 => ['A' => 'COL', 'B' => 'Synthetic Program', 'C' => '4', 'F' => '3'],
            4 => ['A' => 'COL', 'B' => 'Synthetic Program']];
        $sheets = ['OutcomeofMater (2)' => [1 => $headers, 2 => ['H' => 'Wrong source', 'I' => 'Synthetic alternate', 'L' => '100', 'R' => '2024/2023']], 'DBMater' => $plans];
        if (! $omitPrimary) {
            $sheets['OutcomeofMater'] = $rows;
        }
        $z = new \ZipArchive;
        if ($z->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Cannot create private synthetic workbook.');
        }
        $sheetXml = '';
        $relXml = '';
        $i = 0;
        foreach ($sheets as $name => $values) {
            $i++;
            $sheetXml .= '<sheet name="'.$name.'" sheetId="'.$i.'" r:id="r'.$i.'"/>';
            $relXml .= '<Relationship Id="r'.$i.'" Target="worksheets/sheet'.$i.'.xml"/>';
            $body = '';
            foreach ($values as $row => $cells) {
                $body .= '<row r="'.$row.'">';
                foreach ($cells as $column => $value) {
                    if ($value === null) {
                        continue;
                    }
                    $address = $column.$row;
                    if (is_array($value)) {
                        $body .= '<c r="'.$address.'"><f>'.self::escape($value['formula']).'</f>'.($value['value'] === null ? '' : '<v>'.self::escape($value['value']).'</v>').'</c>';
                    } else {
                        $body .= '<c r="'.$address.'" t="inlineStr"><is><t>'.self::escape($value).'</t></is></c>';
                    }
                }
                $body .= '</row>';
            }
            $z->addFromString('xl/worksheets/sheet'.$i.'.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$body.'</sheetData></worksheet>');
        }
        $z->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheetXml.'</sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relXml.'</Relationships>');
        $z->close();

        return hash_file('sha256', $path);
    }

    private static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
