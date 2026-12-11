<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\Contracts;

use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Reopens the saved output and confirms cell-by-cell that what the writer
 * planned is what landed on disk. Catches bugs in the writer, in
 * PhpSpreadsheet itself, and filesystem flush issues.
 *
 * Bound to PhpSpreadsheetVerifier today.
 */
interface WorkbookVerifierContract
{
    /**
     * @return array<int, array{sheet:string, column:string, row:int, expected:string, actual:string}>
     *         List of mismatches. An empty list means the output verifies.
     */
    public function verify(string $outputAbsolutePath, WritePlan $plan): array;
}
