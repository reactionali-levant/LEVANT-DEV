<?php

declare(strict_types=1);

namespace App\Platform\Dashboard;

use App\Modules\Accounts\Services\SpreadsheetSafeCell;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * A right-to-left workbook of plain tables, written only through
 * `SpreadsheetSafeCell`.
 *
 * Every text cell is stored as an explicit string, so an operator-typed name
 * or note beginning with `=`, `+`, `-` or `@` stays text and never becomes a
 * formula in the file an employee opens. Numbers stay numbers. Nothing here
 * decides WHAT goes in a sheet — the export service does, from data that was
 * already bounded by the caller's authority.
 */
final class DashboardWorkbook
{
    private Spreadsheet $book;

    private bool $pristine = true;

    public function __construct()
    {
        $this->book = new Spreadsheet;
    }

    /**
     * One sheet of blocks. A block is an optional heading, an optional header
     * row, and its rows; blocks are separated by one empty row.
     *
     * @param  list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>  $blocks
     */
    public function sheet(string $title, array $blocks): void
    {
        $sheet = $this->pristine ? $this->book->getActiveSheet() : $this->book->createSheet();
        $this->pristine = false;
        // Excel's limit, and none of `: \ / ? * [ ]` — the titles here are
        // fixed Arabic words, so this only ever trims.
        $sheet->setTitle(mb_substr($title, 0, 31));
        $sheet->setRightToLeft(true);

        $row = 1;
        $widest = 1;
        foreach ($blocks as $block) {
            if ($row > 1) {
                $row++;
            }
            if (isset($block['heading'])) {
                SpreadsheetSafeCell::put($sheet, 1, $row, $block['heading'], 'xlsx');
                $sheet->getStyle([1, $row])->getFont()->setBold(true)->setSize(12);
                $row++;
            }
            if (isset($block['headers'])) {
                $this->line($sheet, $row, $block['headers']);
                $sheet->getStyle([1, $row, max(1, count($block['headers'])), $row])->getFont()->setBold(true);
                $widest = max($widest, count($block['headers']));
                $row++;
            }
            foreach ($block['rows'] as $cells) {
                $this->line($sheet, $row, $cells);
                $widest = max($widest, count($cells));
                $row++;
            }
        }

        for ($column = 1; $column <= $widest; $column++) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }
    }

    /** Writes the file to a temporary path the caller streams and deletes. */
    public function save(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dashx');

        try {
            (new Xlsx($this->book))->save($path);
        } catch (Throwable $e) {
            // A half-written file is never returned.
            @unlink($path);
            throw $e;
        } finally {
            $this->book->disconnectWorksheets();
        }

        return $path;
    }

    /** @param list<string|int|float|null> $cells */
    private function line(Worksheet $sheet, int $row, array $cells): void
    {
        $column = 1;
        foreach ($cells as $value) {
            SpreadsheetSafeCell::put($sheet, $column++, $row, $value, 'xlsx');
        }
    }
}
