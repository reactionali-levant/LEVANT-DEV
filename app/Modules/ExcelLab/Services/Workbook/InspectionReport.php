<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

/**
 * Pure value object — the output of WorkbookInspectorContract::inspect().
 *
 * Carries the structural facts the SPA renders for the user, plus a
 * list of risk flags. Header values and sheet titles ARE included
 * (the user uploaded the file; surfacing this back to them is fine)
 * but are NEVER allowed into audit_events — the audit metadata for an
 * inspection job carries only the aggregate counts.
 *
 * Sheet shape:
 *   {
 *     name:                string,
 *     hidden:              bool,
 *     state:               string,                  // 'visible' | 'hidden' | 'veryHidden'
 *     max_row:             int,
 *     max_column:          int,
 *     merged_count:        int,
 *     formula_count:       int,
 *     header_row_guess:    int|null,                // 1-based; null when no plausible row found
 *     header_values:       array<int, string>,      // letter+value pairs from the guessed header row
 *   }
 *
 * Risk flag shape:
 *   { code: string, severity: 'high'|'medium'|'low'|'info', detail?: string }
 */
final class InspectionReport
{
    public const SEVERITY_HIGH   = 'high';
    public const SEVERITY_MEDIUM = 'medium';
    public const SEVERITY_LOW    = 'low';
    public const SEVERITY_INFO   = 'info';

    /**
     * @param  array<int, array<string, mixed>>  $sheets
     * @param  array<int, array{name:string, value:string}>  $namedRanges
     * @param  array<int, string>  $externalLinkUrls
     * @param  array<int, array{code:string, severity:string, detail?:string}>  $riskFlags
     */
    public function __construct(
        public readonly string $originalExtension,
        public readonly bool $hasMacros,
        public readonly bool $hasExternalLinks,
        public readonly array $sheets,
        public readonly array $namedRanges,
        public readonly array $externalLinkUrls,
        public readonly array $riskFlags,
        public readonly int $totalSheets,
        public readonly int $hiddenSheets,
        public readonly int $totalCells,
        public readonly int $totalFormulas,
        public readonly int $totalMergedRanges,
    ) {}

    /**
     * Aggregate counts safe to emit in audit metadata. NEVER include
     * sheet names, header values, named-range names/values, or
     * external-link URLs in audit — only the counts here.
     *
     * @return array<string, int|bool>
     */
    public function auditCounts(): array
    {
        return [
            'total_sheets'        => $this->totalSheets,
            'hidden_sheets'       => $this->hiddenSheets,
            'total_cells'         => $this->totalCells,
            'total_formulas'      => $this->totalFormulas,
            'total_merged_ranges' => $this->totalMergedRanges,
            'named_range_count'   => count($this->namedRanges),
            'external_link_count' => count($this->externalLinkUrls),
            'risk_flag_count'     => count($this->riskFlags),
            'has_macros'          => $this->hasMacros,
            'has_external_links'  => $this->hasExternalLinks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'original_extension'   => $this->originalExtension,
            'has_macros'           => $this->hasMacros,
            'has_external_links'   => $this->hasExternalLinks,
            'sheets'               => $this->sheets,
            'named_ranges'         => $this->namedRanges,
            'external_link_urls'   => $this->externalLinkUrls,
            'risk_flags'           => $this->riskFlags,
            'total_sheets'         => $this->totalSheets,
            'hidden_sheets'        => $this->hiddenSheets,
            'total_cells'          => $this->totalCells,
            'total_formulas'       => $this->totalFormulas,
            'total_merged_ranges'  => $this->totalMergedRanges,
        ];
    }
}
