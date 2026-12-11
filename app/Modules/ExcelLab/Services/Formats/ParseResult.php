<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats;

/**
 * Pure value object — the output of FormatContract::parse(). Carries the
 * structured records extracted from a raw input file plus warnings and
 * counts. Holds nothing live: no file handles, no DB rows.
 *
 * `records` is an opaque list-of-arrays — the shape is owned by each
 * Format. The orchestrator passes the whole ParseResult into
 * FormatContract::validate() and never inspects record contents itself.
 */
final class ParseResult
{
    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<int, string>                $warnings  short, allow-listed warning codes
     */
    public function __construct(
        public readonly array $records,
        public readonly array $warnings = [],
    ) {}

    public function recordCount(): int
    {
        return count($this->records);
    }
}
