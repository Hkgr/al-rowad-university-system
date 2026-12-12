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

        return self::writeSheets($path, $sheets);
    }

    public static function writeShared(string $path, array $replace = [], bool $omitPrimary = false, array $planReplace = [], ?array $currentRows = null): string
    {
        $headers = ['B' => 'العام الدراسي', 'D' => 'الكلية', 'E' => 'رقم الفصل', 'F' => 'رمز المقرر',
            'G' => 'الساعات المعتمدة', 'H' => 'المادة', 'I' => 'الرقم الجامعي', 'K' => 'درجة اعمال(1)',
            'L' => 'امتحان نهائي', 'M' => 'تكميلي (1)', 'N' => 'تكميلي (2)', 'O' => 'تكميلي (3)', 'P' => 'تكميلي (4)',
            'Q' => 'اعلى علامة', 'R' => 'المجموع', 'S' => 'النتيجة'];
        $rows = [1 => $headers];
        foreach ([2 => '2024/2023', 3 => '2026/2025', 4 => '2025/2024', 5 => '', 6 => '2025/2025'] as $row => $year) {
            $rows[$row] = ['B' => $year, 'D' => 'Synthetic College', 'E' => '3', 'F' => 'C1', 'G' => '2', 'H' => 'Synthetic Course',
                'I' => 'R24000001', 'J' => 'Synthetic Student', 'K' => '0', 'L' => '0', 'M' => '11', 'N' => '22', 'O' => null, 'P' => '0',
                'Q' => '22', 'R' => '22', 'S' => 'راسب'];
        }
        $rows[3]['R'] = '50';
        foreach ($replace as $row => $values) {
            $rows[$row] = array_replace($rows[$row] ?? [], $values);
        }
        $plans = [1 => ['A' => 'الكلية', 'B' => 'الفصل', 'C' => 'رمز المقرر', 'D' => 'اسم المقرر',
            'E' => 'رمز المتطلب', 'F' => 'القسم', 'G' => 'عدد الساعات'],
            2 => ['A' => 'Synthetic College', 'B' => '3', 'C' => 'C1', 'D' => 'Synthetic Course', 'G' => '3'],
            3 => ['A' => 'Synthetic College', 'B' => '4', 'C' => 'C2', 'D' => 'Incomplete Course'],
        ];
        foreach ($planReplace as $row => $values) {
            $plans[$row] = array_replace($plans[$row] ?? [], $values);
        }
        $sheets = ['قاعدة_البيانات' => [1 => $headers, 2 => ['I' => 'WRONG_SOURCE', 'J' => 'Wrong', 'R' => '100']],
            'الخطة_الدرسية' => $plans];
        if (! $omitPrimary) {
            $sheets['قاعدة_البيانات (2)'] = $rows;
        }
        if ($currentRows !== null) {
            $sheets['سجل_التسجيلات'] = [1 => ['A' => 'الرقم الجامعي', 'E' => 'العام الدراسي', 'F' => 'رمز المقرر']] + $currentRows;
        }

        return self::writeSheets($path, $sheets);
    }

    private static function writeSheets(string $path, array $sheets): string
    {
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
            $relXml .= '<Relationship Id="r'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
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
        $z->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/>';
        for ($n = 1; $n <= $i; $n++) {
            $types .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $z->addFromString('[Content_Types].xml', $types.'</Types>');
        $z->close();

        return hash_file('sha256', $path);
    }

    private static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
