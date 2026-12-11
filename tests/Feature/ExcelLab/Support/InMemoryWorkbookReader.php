<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab\Support;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Test double for WorkbookReaderContract used by the Matcher unit
 * tests. Carries an in-memory grid keyed by [sheet][column-letter][row]
 * so tests can assemble small reference workbooks without touching
 * PhpSpreadsheet.
 */
final class InMemoryWorkbookReader implements WorkbookReaderContract
{
    /** @var array<string, array<string, array<int, mixed>>> */
    private array $cells = [];
    private string $activeSheet = 'Sheet1';
    private int $maxRow = 1;
    private bool $opened = false;

    public function __construct(string $activeSheet = 'Sheet1')
    {
        $this->activeSheet = $activeSheet;
    }

    public function set(string $column, int $row, mixed $value, ?string $sheet = null): self
    {
        $sheet ??= $this->activeSheet;
        $this->cells[$sheet][$column][$row] = $value;
        if ($row > $this->maxRow) {
            $this->maxRow = $row;
        }
        return $this;
    }

    public function open(string $absolutePath): void
    {
        $this->opened = true;
    }

    public function readCell(string $sheet, string $column, int $row): mixed
    {
        if (!$this->opened) {
            return null;
        }
        return $this->cells[$sheet][$column][$row] ?? null;
    }

    public function activeSheetName(): string
    {
        return $this->activeSheet;
    }

    public function sheetNames(): array
    {
        $names = array_keys($this->cells);
        if ($names === []) {
            return [$this->activeSheet];
        }
        // Ensure the configured active sheet is always represented.
        if (!in_array($this->activeSheet, $names, true)) {
            $names[] = $this->activeSheet;
        }
        return array_values(array_unique($names));
    }

    public function maxRow(?string $sheet = null): int
    {
        return $this->maxRow;
    }

    public function close(): void
    {
        $this->opened = false;
    }
}
