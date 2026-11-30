<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ExcelExportService
{
    public function __construct(
        private readonly GoogleSheetsSyncService $sheetsSync,
        private readonly SpreadsheetImageHelper $imageHelper,
    ) {}

    /**
     * Build a complete multi-tab .xlsx workbook containing all 20 ERP datasets
     * with physical images (customer ARC photos, unit photos, product photos) embedded directly inside cells.
     *
     * @return string Path to generated temporary .xlsx file (caller should delete after sending).
     */
    public function exportFullWorkbook(): string
    {
        $dataset = $this->sheetsSync->buildStructuredDataset();
        $sheets = $dataset['sheets'];
        $imagePaths = $dataset['image_paths'];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('Yuni Counter ERP')
            ->setTitle('Yuni Counter ERP Master Export');

        $sheetIdx = 0;
        foreach ($sheets as $title => $rows) {
            $worksheet = $sheetIdx === 0
                ? $spreadsheet->getActiveSheet()
                : $spreadsheet->createSheet();

            $worksheet->setTitle(substr($title, 0, 31));
            $worksheet->freezePane('A2');

            $colCount = max(1, count($rows[0] ?? []));
            $lastColLetter = Coordinate::stringFromColumnIndex($colCount);

            // Populate all cell values (explicit types prevent IMEI / phone corruption)
            foreach ($rows as $rowOffset => $row) {
                $excelRow = $rowOffset + 1;
                foreach ($row as $colOffset => $val) {
                    $colLetter = Coordinate::stringFromColumnIndex($colOffset + 1);
                    $coord = "{$colLetter}{$excelRow}";

                    if ($rowOffset > 0 && (is_int($val) || is_float($val))) {
                        $worksheet->getCell($coord)->setValueExplicit($val, DataType::TYPE_NUMERIC);
                    } else {
                        $worksheet->getCell($coord)->setValueExplicit((string) ($val ?? ''), DataType::TYPE_STRING);
                    }
                }
            }

            // Style header row
            $worksheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                    'size' => 10,
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '111827'],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $worksheet->getRowDimension(1)->setRowHeight(24);

            // Auto-size columns
            $photoColIndex = isset($imagePaths[$title]) ? (int) $imagePaths[$title]['col_index'] : null;
            for ($c = 1; $c <= $colCount; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c);
                if ($photoColIndex !== null && $c === ($photoColIndex + 1)) {
                    $worksheet->getColumnDimension($colLetter)->setWidth(18);
                } else {
                    $worksheet->getColumnDimension($colLetter)->setAutoSize(true);
                }
            }

            // Embed physical photos directly into cells for photo-bearing tabs
            if ($photoColIndex !== null) {
                $photoColLetter = Coordinate::stringFromColumnIndex($photoColIndex + 1);
                $paths = $imagePaths[$title]['paths'] ?? [];

                foreach ($paths as $dataIdx => $relPath) {
                    if (! $relPath) {
                        continue;
                    }
                    $gdImage = $this->imageHelper->createGdImage($relPath, maxWidth: 280);
                    if (! $gdImage) {
                        continue;
                    }

                    $excelRow = $dataIdx + 2;
                    $drawing = new MemoryDrawing();
                    $drawing->setName("Photo_{$title}_{$excelRow}");
                    $drawing->setDescription("Embedded Photo");
                    $drawing->setImageResource($gdImage);
                    $drawing->setRenderingFunction(MemoryDrawing::RENDERING_JPEG);
                    $drawing->setMimeType(MemoryDrawing::MIMETYPE_DEFAULT);
                    $drawing->setHeight(72);
                    $drawing->setOffsetX(6);
                    $drawing->setOffsetY(6);
                    $drawing->setCoordinates("{$photoColLetter}{$excelRow}");
                    $drawing->setWorksheet($worksheet);

                    $worksheet->getRowDimension($excelRow)->setRowHeight(64);
                }
            }

            $sheetIdx++;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'yuni_erp_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return $tempPath;
    }
}
