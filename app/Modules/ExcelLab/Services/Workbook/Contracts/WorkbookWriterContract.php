<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\Contracts;

use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Renders a WritePlan against a reference workbook and persists the
 * result to a NEW absolute path. Implementations MUST:
 *   - never mutate the reference workbook,
 *   - write the output to a temp file first then atomic-rename,
 *   - return the final absolute path on success.
 *
 * Bound to PhpSpreadsheetWriter today.
 */
interface WorkbookWriterContract
{
    /**
     * @return string  absolute path of the finalized output workbook
     */
    public function write(string $referenceAbsolutePath, WritePlan $plan, string $outputAbsolutePath): string;
}
