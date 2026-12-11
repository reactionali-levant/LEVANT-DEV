<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats;

/**
 * Pure value object — the output of FormatContract::match(). Carries
 * the per-record verdict, optional detail codes, and (for workbook
 * formats) the matched reference-row number per record.
 *
 * Verdicts use the ExcelJobOutcome STATUS_* values. Detail codes are
 * short allow-listed machine strings — never free-form messages — so
 * they're safe to surface in audit metadata.
 */
final class ValidationReport
{
    /**
     * @param  array<int, string>       $verdicts        record-index → status
     * @param  array<int, string|null>  $details         record-index → detail_code
     * @param  array<int, int|null>     $referenceRows   record-index → workbook row (for matched workbook formats)
     */
    public function __construct(
        public readonly array $verdicts,
        public readonly array $details = [],
        public readonly array $referenceRows = [],
    ) {}

    public function countOf(string $status): int
    {
        return count(array_filter($this->verdicts, static fn (string $v) => $v === $status));
    }

    public function totalRecords(): int
    {
        return count($this->verdicts);
    }
}
