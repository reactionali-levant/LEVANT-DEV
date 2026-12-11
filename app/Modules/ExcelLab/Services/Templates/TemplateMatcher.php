<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Strategy that resolves a TemplateDefinition's logical columns to
 * workbook coordinates against an opened reference reader.
 *
 * Implementations:
 *   - HeaderTextMatcher:        scans the header row, matches columns
 *                               by alias text. Used when the workbook
 *                               shape is shared / drifts over time.
 *   - LiteralCoordinateMatcher: pins column letters directly. Used
 *                               when the workbook geometry is fixed
 *                               by convention (e.g. an internal
 *                               company template).
 *
 * Matchers MUST NOT mutate the workbook. They only call read-only
 * methods on the WorkbookReaderContract — keeps the inspection
 * boundary honest.
 */
interface TemplateMatcher
{
    public function match(TemplateDefinition $template, WorkbookReaderContract $reader): MatchingResult;
}
