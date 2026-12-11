<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

use App\Modules\ExcelLab\Services\Workbook\InspectionReport;

/**
 * Builds a WorkbookFingerprint from an InspectionReport.
 *
 * Source-of-truth choice: the inspection report (not a live reader)
 * because the report is already audit-allow-listed (no cell values),
 * already opened the file once with bomb defence, and is naturally
 * persisted alongside an inspection job. Reusing it keeps the
 * fingerprint cheap and the boundary clean — the fingerprinter has
 * NO dependency on PhpSpreadsheet.
 *
 * Algorithm v1:
 *   canonical = JSON of {
 *     algorithm: "v1-sha256",
 *     sheets: sorted list of {
 *       name,
 *       hidden,
 *       row_band,           // 0|10|100|1k|10k|100k|1m|>1m
 *       col_band,           // 0|10|50|100|500|1000|>1000
 *       header_row,         // null when no header detected
 *       headers: sorted normalised header strings (lower-cased, trimmed)
 *     },
 *     named_ranges: sorted list of names (NOT values),
 *     has_macros, has_external_links
 *   }
 *   signature = sha256(canonical)
 */
final class WorkbookFingerprinter
{
    public function fromReport(InspectionReport $report): WorkbookFingerprint
    {
        $sheets = [];
        foreach ($report->sheets as $s) {
            $headers = array_map(
                static fn (array $h) => self::normaliseHeader((string) ($h['value'] ?? '')),
                $s['header_values'] ?? [],
            );
            sort($headers, SORT_STRING);

            $sheets[] = [
                'name'       => (string) ($s['name'] ?? ''),
                'hidden'     => (bool)   ($s['hidden'] ?? false),
                'row_band'   => self::rowBand((int) ($s['max_row'] ?? 0)),
                'col_band'   => self::columnBand((int) ($s['max_column'] ?? 0)),
                'header_row' => $s['header_row_guess'] ?? null,
                'headers'    => $headers,
            ];
        }
        // Sort sheets by canonical name so insertion order doesn't
        // affect the fingerprint.
        usort($sheets, static fn ($a, $b) => strcmp($a['name'], $b['name']));

        $namedRangeNames = array_map(static fn (array $r) => (string) ($r['name'] ?? ''), $report->namedRanges);
        sort($namedRangeNames, SORT_STRING);

        $components = [
            'algorithm'          => WorkbookFingerprint::ALGORITHM_V1,
            'sheets'             => $sheets,
            'named_ranges'       => $namedRangeNames,
            'has_macros'         => $report->hasMacros,
            'has_external_links' => $report->hasExternalLinks,
        ];

        $canonical = json_encode($components, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash('sha256', $canonical !== false ? $canonical : '');

        return new WorkbookFingerprint(
            algorithm:  WorkbookFingerprint::ALGORITHM_V1,
            signature:  $signature,
            components: $components,
        );
    }

    private static function rowBand(int $rows): int
    {
        if ($rows <= 0)       return 0;
        if ($rows <= 10)      return 10;
        if ($rows <= 100)     return 100;
        if ($rows <= 1000)    return 1000;
        if ($rows <= 10000)   return 10000;
        if ($rows <= 100000)  return 100000;
        if ($rows <= 1000000) return 1000000;
        return 1000001;
    }

    private static function columnBand(int $cols): int
    {
        if ($cols <= 0)    return 0;
        if ($cols <= 10)   return 10;
        if ($cols <= 50)   return 50;
        if ($cols <= 100)  return 100;
        if ($cols <= 500)  return 500;
        if ($cols <= 1000) return 1000;
        return 1001;
    }

    private static function normaliseHeader(string $value): string
    {
        $value = trim($value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        if (function_exists('mb_strtolower')) {
            $value = mb_strtolower($value, 'UTF-8');
        } else {
            $value = strtolower($value);
        }
        return $value;
    }
}
