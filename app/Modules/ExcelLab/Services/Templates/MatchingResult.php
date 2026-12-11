<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Pure value object — the output of TemplateMatcher::match().
 *
 * `success` is true when every REQUIRED column resolved to a workbook
 * coordinate. Optional columns may be missing without failing the
 * match. The caller can still consult $unmatched / $warnings to
 * surface them to the user.
 *
 * Warnings are short, allow-listed machine codes (`sheet_not_found`,
 * `header_row_ambiguous`, `column_alias_collision`) — never free-form
 * messages — so they're safe to surface in audit metadata.
 */
final class MatchingResult
{
    /**
     * @param  array<int, string>  $matched      logical keys that mapped successfully
     * @param  array<int, string>  $unmatched    logical keys that did NOT map
     * @param  array<int, string>  $warnings     allow-listed warning codes
     */
    public function __construct(
        public readonly bool $success,
        public readonly ?TemplateColumnMap $map,
        public readonly array $matched,
        public readonly array $unmatched,
        public readonly array $warnings = [],
    ) {}

    public static function failure(array $unmatched, array $warnings = []): self
    {
        return new self(false, null, [], $unmatched, $warnings);
    }
}
