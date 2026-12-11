<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\Contracts;

/**
 * Reads cell values from a workbook on disk. Bound to PhpSpreadsheetReader
 * by ModuleServiceProvider today. A future out-of-process implementation
 * (subprocess, sidecar) honours the same shape so ProcessExcelJob and
 * the Format classes do not need to change.
 */
interface WorkbookReaderContract
{
    /**
     * Open the workbook at `$absolutePath`. The path MUST already have
     * been validated by ExcelStorage::resolveExisting(); this contract
     * does not re-validate.
     */
    public function open(string $absolutePath): void;

    /**
     * Return the raw cell value at (sheet, column, row). Column is the
     * letter string (e.g. "A", "AL"). Returns null if the cell is empty.
     */
    public function readCell(string $sheet, string $column, int $row): mixed;

    /**
     * Name of the sheet that should be treated as "active" when no
     * sheet name is supplied to readCell(). For inventory-update-v1
     * the workbook only ever has one data sheet, so this is the
     * pragmatic default.
     */
    public function activeSheetName(): string;

    /**
     * All sheet names in the workbook, in workbook order. Templates
     * use this to find a sheet by name without having to bind to a
     * specific PhpSpreadsheet API surface.
     *
     * @return array<int, string>
     */
    public function sheetNames(): array;

    /**
     * Highest row index that contains any cell on the named sheet
     * (or the active sheet when null). Used to bound row scans.
     */
    public function maxRow(?string $sheet = null): int;

    /**
     * Release the underlying resources. After close() is called, calling
     * readCell() is undefined.
     */
    public function close(): void;
}
