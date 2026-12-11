<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;

/**
 * Concrete WorkbookReader backed by phpoffice/phpspreadsheet.
 *
 * This is one of the THREE files in the module that may import
 * `PhpOffice\PhpSpreadsheet`. The boundary is enforced by
 * ProcessingBoundaryTest — protect it.
 *
 * Phase 0 ships a minimal usable shape: open / readCell / close. The
 * setReadDataOnly(true) optimisation is applied at open() so every caller
 * benefits from the cap on parse work.
 */
final class PhpSpreadsheetReader implements WorkbookReaderContract
{
    private ?Spreadsheet $spreadsheet = null;

    public function open(string $absolutePath): void
    {
        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(true);
        $this->spreadsheet = $reader->load($absolutePath);
    }

    public function readCell(string $sheet, string $column, int $row): mixed
    {
        if ($this->spreadsheet === null) {
            throw new RuntimeException('reader_not_open');
        }
        $worksheet = $this->spreadsheet->getSheetByName($sheet)
            ?? $this->spreadsheet->getActiveSheet();
        $value = $worksheet->getCell($column . $row)->getValue();
        return $value === '' ? null : $value;
    }

    public function activeSheetName(): string
    {
        if ($this->spreadsheet === null) {
            throw new RuntimeException('reader_not_open');
        }
        return $this->spreadsheet->getActiveSheet()->getTitle();
    }

    public function sheetNames(): array
    {
        if ($this->spreadsheet === null) {
            throw new RuntimeException('reader_not_open');
        }
        return $this->spreadsheet->getSheetNames();
    }

    public function maxRow(?string $sheet = null): int
    {
        if ($this->spreadsheet === null) {
            throw new RuntimeException('reader_not_open');
        }
        $worksheet = $sheet === null
            ? $this->spreadsheet->getActiveSheet()
            : ($this->spreadsheet->getSheetByName($sheet) ?? $this->spreadsheet->getActiveSheet());
        return $worksheet->getHighestRow();
    }

    public function close(): void
    {
        if ($this->spreadsheet !== null) {
            $this->spreadsheet->disconnectWorksheets();
            $this->spreadsheet = null;
        }
    }
}
