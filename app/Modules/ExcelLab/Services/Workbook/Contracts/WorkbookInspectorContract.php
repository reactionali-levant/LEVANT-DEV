<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\Contracts;

use App\Modules\ExcelLab\Services\Workbook\InspectionReport;

/**
 * Read-only structural inspection of an XLSX file. Distinct from
 * WorkbookReaderContract (which is for cell-level reads driving
 * matching/diffing): the inspector returns a single
 * InspectionReport summary in one call.
 *
 * Bound to PhpSpreadsheetInspector today. A future out-of-process
 * implementation honours the same shape (file path in, value object
 * out), so the inspection job and the format that wraps it never need
 * to change.
 *
 * Contract: implementations MUST treat `$absolutePath` as untrusted.
 * Pre-flight ZIP-bomb defence (entry count, uncompressed size,
 * compression ratio) before opening the file with any XLSX library.
 */
interface WorkbookInspectorContract
{
    public function inspect(string $absolutePath): InspectionReport;
}
