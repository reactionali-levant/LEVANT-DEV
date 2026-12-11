<?php

declare(strict_types=1);

namespace Tests\Support\Excel;

use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Account workbooks built from invented data, for tests.
 *
 * Every fixture in this suite comes from here. No test reads a workbook belonging
 * to the owner or the company — not the operational file, not a backup, not a
 * copy — and the account numbers used are the same invented ones the VBA QA has
 * always used.
 *
 * `.xlsm` fixtures are written as xlsx bytes under an `.xlsm` name on purpose:
 * the importer reads cell data only and must treat the two identically, so a
 * fixture that carried a real macro binary would be testing PhpSpreadsheet's zip
 * handling rather than ours — and would put an executable payload in the
 * repository's temp directory for no benefit.
 */
final class SyntheticWorkbook
{
    /** @var list<string> */
    private array $files = [];

    /**
     * Cells outside the account table.
     *
     * Real workbooks carry working notes and helper columns beside the data, and
     * the importer has to read the table without being confused by them.
     *
     * @var array<string,string>
     */
    private array $strayCells = [];

    private int $headerRow = WorkbookContract::HEADER_ROW;

    /** @var array<int,array<int,string>> */
    private array $rowsAbove = [];

    /**
     * Other sheets in the same file: name => whether it carries the account
     * table's header row (with no data under it).
     *
     * @var array<string,bool>
     */
    private array $otherSheets = [];

    /**
     * Another sheet beside the accounts one — a helper tab, or the accounts
     * sheet's other accepted name, with or without the account table.
     */
    public function withOtherSheet(string $name, bool $withAccountTable = false): self
    {
        $this->otherSheets[$name] = $withAccountTable;

        return $this;
    }

    /** @param array<string,string> $cells coordinate => value */
    public function withStrayCells(array $cells): self
    {
        $this->strayCells = $cells;

        return $this;
    }

    /**
     * Put the header row somewhere other than its usual place.
     *
     * The real workbook keeps an informational count line above the table, and
     * deleting it moves the headers to row 1. Both are the same table.
     */
    public function withHeaderRow(int $row): self
    {
        $this->headerRow = $row;

        return $this;
    }

    /**
     * Whatever the operator keeps above the table - a count, a note, a title.
     *
     * @param  array<int,string>  $cells  column index (1-based) => value
     */
    public function withRowAbove(int $row, array $cells): self
    {
        $this->rowsAbove[$row] = $cells;

        return $this;
    }

    /**
     * @param  list<array<string,mixed>>  $rows  keyed by API field, plus `account_number`
     */
    public function write(array $rows, string $extension = 'xlsx', ?array $headers = null, ?string $sheetName = null): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($sheetName ?? WorkbookContract::SHEET);

        $headers ??= WorkbookContract::headers();
        $column = 1;
        foreach ($headers as $header) {
            $sheet->setCellValueExplicit(
                $this->letter($column).$this->headerRow,
                $header,
                DataType::TYPE_STRING,
            );
            $column++;
        }

        $rowNumber = $this->headerRow + 1;
        foreach ($rows as $row) {
            $column = 1;
            foreach ($headers as $header) {
                $value = $this->valueFor($header, $row);
                $cell = $this->letter($column).$rowNumber;

                if ($value === null) {
                    $column++;

                    continue;
                }

                // A leading `=` writes a REAL formula, exactly as Excel stores
                // one: the source string plus the cached result the writer
                // pre-calculates. That is what the workbook's =DAY($L) column
                // actually is, and a fixture faking it as a text cell would
                // test nothing about how the reader treats formulas.
                if (is_string($value) && str_starts_with($value, '=')) {
                    $sheet->setCellValue($cell, $value);
                } elseif (is_int($value) || is_float($value)) {
                    // Numbers written as numbers on purpose where a test asks
                    // for it: that is how a workbook destroys leading zeros,
                    // and the importer has to notice rather than repair.
                    $sheet->setCellValue($cell, $value);
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }

                // A zero-padding mask on the account column states how many
                // digits the identity has, which is how a numeric cell can
                // still be read exactly.
                if (WorkbookContract::normalizeHeader($header)
                    === WorkbookContract::normalizeHeader(WorkbookContract::ACCOUNT_NUMBER_HEADER)
                    && isset($row['account_format'])) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode((string) $row['account_format']);
                }

                // A currency-formatted number keeps its symbol here and nowhere
                // else, which is the whole reason the reader loads styles.
                if (WorkbookContract::normalizeHeader($header)
                    === WorkbookContract::normalizeHeader(WorkbookContract::FINANCIAL_HEADER)
                    && isset($row['financial_format'])) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode((string) $row['financial_format']);
                }

                // A date format is how Excel records that a number is a date at
                // all — the cell itself holds a serial like 45678.
                if (WorkbookContract::normalizeHeader($header) === 'تاريح استحقاق الدفع'
                    && isset($row['due_date_format'])) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode((string) $row['due_date_format']);
                }
                $column++;
            }
            $rowNumber++;
        }

        foreach ($this->rowsAbove as $above => $cells) {
            foreach ($cells as $columnIndex => $value) {
                $sheet->setCellValueExplicit(
                    $this->letter($columnIndex).$above,
                    $value,
                    DataType::TYPE_STRING,
                );
            }
        }

        foreach ($this->strayCells as $coordinate => $stray) {
            $sheet->setCellValueExplicit($coordinate, $stray, DataType::TYPE_STRING);
        }

        foreach ($this->otherSheets as $name => $withAccountTable) {
            $other = $book->createSheet();
            $other->setTitle($name);
            if ($withAccountTable) {
                foreach (WorkbookContract::headers() as $index => $header) {
                    $other->setCellValueExplicit($this->letter($index + 1).$this->headerRow, $header, DataType::TYPE_STRING);
                }
            } else {
                $other->setCellValueExplicit('A1', 'ملاحظات العمل', DataType::TYPE_STRING);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'levent-synth-').'.'.$extension;
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        $this->files[] = $path;

        return $path;
    }

    /**
     * Which value belongs under a header.
     *
     * Matched on the NORMALIZED header, so a test that deliberately writes
     * `اسم الحساب` without its trailing space — or with an NBSP — still fills
     * that column. Otherwise the fixture would quietly write nothing there and
     * the test would pass or fail for a reason that has nothing to do with the
     * reader.
     *
     * @param  array<string,mixed>  $row
     */
    private function valueFor(string $header, array $row): mixed
    {
        $header = WorkbookContract::normalizeHeader($header);

        if ($header === WorkbookContract::normalizeHeader(WorkbookContract::ACCOUNT_NUMBER_HEADER)) {
            return $row['account_number'] ?? null;
        }

        if ($header === WorkbookContract::normalizeHeader(WorkbookContract::FINANCIAL_HEADER)) {
            // One column, written exactly as an operator would: a string like
            // `130$`, or a bare number whose currency is in `financial_format`.
            return $row['financial'] ?? null;
        }

        foreach (WorkbookContract::FIELD_HEADERS as $contractHeader => $field) {
            if (WorkbookContract::normalizeHeader($contractHeader) === $header) {
                return $row[$field] ?? null;
            }
        }

        return null;
    }

    private function letter(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index);
    }

    public function cleanUp(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->files = [];
    }
}
