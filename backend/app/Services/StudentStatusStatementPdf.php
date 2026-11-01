<?php

namespace App\Services;

use App\Services\Payroll\PayrollPdfExport;
use Carbon\CarbonImmutable;
use RuntimeException;
use TCPDF;

/** Official reference layout, text data (not a screenshot of the completed page). */
final class StudentStatusStatementPdf
{
    public function __construct(private readonly PayrollPdfExport $fonts) {}

    public function build(array $fields): string
    {
        $dir = $this->fonts->fontDirectory();
        if (! defined('K_PATH_FONTS')) {
            define('K_PATH_FONTS', $dir.'/');
        }
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->setCreator('Alrowad University');
        $pdf->setTitle('إفادة بيان وضع');
        $pdf->setMargins(10, 10, 10);
        $pdf->setAutoPageBreak(false);
        $pdf->AddFont('cairo', '', $dir.'/cairo.php');
        $pdf->AddFont('cairo', 'B', $dir.'/cairob.php');
        $pdf->AddPage();
        // Absolute layout is measured left-to-right; Arabic text is shaped by TCPDF.
        $pdf->setRTL(false);
        $pdf->Image(resource_path('student-status/letterhead.png'), 0, 0, 210, 44.22, 'PNG');
        $pdf->setTextColor(0, 0, 0);
        $pdf->setDrawColor(0, 0, 0);
        $pdf->setLineWidth(.2);
        $pdf->setCellPaddings(1.8, 1, 1.8, 1);
        $text = function (float $x, float $y, float $w, float $h, string $value, bool $bold = false, float $size = 12, string $align = 'R') use ($pdf): void {
            // TCPDF's fitcell shrinks/wraps the bounded, validated text inside its cell.
            $pdf->setFont('cairo', $bold ? 'B' : '', $size);
            $pdf->MultiCell($w, $h, $value, 0, $align, false, 1, $x, $y, true, 0, false, true, $h, 'M', true);
        };
        $pdf->setFillColor(167, 207, 137);
        $pdf->Rect(76, 47.5, 59, 10, 'F');
        $text(76, 47.5, 59, 10, 'إفادة بيان وضع', true, 16, 'C');
        $text(151, 48, 49, 10, 'الرقم: '.($fields['issue_number'] ?? ''), false, 11);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $fields['issue_date'])->format('d / m / Y');
        $text(10, 48, 62, 10, 'التاريخ: '.$date.' م', false, 11, 'C');
        $text(10, 60, 190, 10, 'بيانات الطالب/ة:', false, 13, 'C');
        $right = ['first_name' => 'اسم الطالب:', 'last_name' => 'الكنية:', 'father_name' => 'اسم الأب:', 'mother_name' => 'اسم الأم:', 'birth_place' => 'مكان الميلاد:', 'date_of_birth' => 'تاريخ الميلاد:', 'study_level' => 'السنة الدراسية:'];
        $left = ['semester' => 'الفصل الدراسي:', 'college' => 'الكلية:', 'department' => 'القسم:', 'nationality' => 'الجنسية:', 'passport_number' => 'رقم الجواز:', 'national_id' => 'الرقم الوطني:', 'student_number' => 'الرقم الجامعي:'];
        $pdf->setFillColor(201, 224, 180);
        foreach ([[$right, 100, 154, 46], [$left, 10, 67.5, 32.5]] as [$rows, $x, $labelX, $labelW]) {
            foreach (array_keys($rows) as $i => $key) {
                $y = 74 + $i * 11;
                $pdf->Rect($x, $y, $labelX - $x, 11);
                $pdf->Rect($labelX, $y, $labelW, 11, 'DF');
                $text($labelX, $y, $labelW, 11, $rows[$key], false, 11);
                $text($x, $y, $labelX - $x, 11, (string) ($fields[$key] ?? ''), false, 11, 'C');
            }
        }
        $fullName = trim(implode(' ', array_filter([$fields['first_name'] ?? '', $fields['father_name'] ?? '', $fields['last_name'] ?? ''])));
        $text(12, 160, 186, 28, 'لدى مراجعة سجلاتنا تبين لنا أن الطالب '.$fullName.' من طلاب جامعة الرواد للعلوم والتقانة وقد أعطيت هذه الإفادة بناء على طلبه دون تحمل أدنى مسؤولية تجاه الغير.', true, 13);
        $text(113, 195, 85, 12, 'رئيس دائرة شؤون الطلاب', true, 12, 'C');
        $text(12, 195, 88, 12, 'مدير شؤون الطلاب والامتحانات المركزية', true, 12, 'C');
        $text(113, 208, 85, 12, 'أ. عاصم دياب', true, 13, 'C');
        $text(12, 208, 88, 12, 'أ. ياسين ياسين', true, 13, 'C');
        if ($pdf->getNumPages() !== 1) {
            throw new RuntimeException('Statement must fit one A4 page.');
        }

        return $pdf->Output('student-status.pdf', 'S');
    }
}
