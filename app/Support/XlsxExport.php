<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 🌟 ตัวช่วย Export ข้อมูลเป็นไฟล์ Excel (.xlsx) — ใช้ร่วมกันทุกหน้าหลังบ้าน
 *
 * XlsxExport::download('orders.xlsx', [
 *     'คำสั่งซื้อ' => ['headers' => ['เลขที่', 'ยอด'], 'rows' => [['ORD-1', 100.5], ...]],
 * ]);
 *
 * - ตัวเลข (int/float) เก็บเป็นตัวเลข → รวมยอดใน Excel ได้
 * - ข้อความเก็บเป็น text เสมอ → เบอร์โทร/เลขผู้เสียภาษีไม่หาย 0 นำหน้า
 */
class XlsxExport
{
    public static function download(string $filename, array $sheets): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $index = 0;

        foreach ($sheets as $title => $sheet) {
            $ws = $index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            // ชื่อชีตห้ามเกิน 31 ตัวอักษรและห้ามมีอักขระพิเศษบางตัว
            $ws->setTitle(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', (string) $title), 0, 31));

            $headers = array_values($sheet['headers'] ?? []);
            $colCount = max(count($headers), 1);

            foreach ($headers as $i => $h) {
                $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1) . '1', (string) $h, DataType::TYPE_STRING);
            }
            $lastCol = Coordinate::stringFromColumnIndex($colCount);
            $ws->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
            $ws->getStyle("A1:{$lastCol}1")->getFill()->setFillType('solid')->getStartColor()->setARGB('FFE2E8F0');
            $ws->freezePane('A2');

            $r = 2;
            foreach (($sheet['rows'] ?? []) as $row) {
                $c = 1;
                foreach (array_values((array) $row) as $value) {
                    $cell = Coordinate::stringFromColumnIndex($c) . $r;
                    if (is_int($value) || is_float($value)) {
                        $ws->setCellValue($cell, $value);
                        if (is_float($value)) {
                            $ws->getStyle($cell)->getNumberFormat()->setFormatCode('#,##0.00');
                        }
                    } elseif ($value !== null && $value !== '') {
                        $ws->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                    }
                    $c++;
                }
                $r++;
            }

            for ($i = 1; $i <= $colCount; $i++) {
                $ws->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
            }
            if ($r > 2) {
                $ws->setAutoFilter("A1:{$lastCol}" . ($r - 1));
            }
            $index++;
        }
        $spreadsheet->setActiveSheetIndex(0);

        return new StreamedResponse(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'max-age=0, no-cache, no-store',
        ]);
    }

    /** วันที่/เวลาแบบ d/m/Y H:i (ว่างถ้าไม่มีค่า) */
    public static function dt($value, string $format = 'd/m/Y H:i'): string
    {
        return $value ? \Carbon\Carbon::parse($value)->format($format) : '';
    }
}
