<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

use InvalidArgumentException;

/**
 * Runtime resolution of TemplateColumn keys to workbook coordinates.
 *
 * Built by a TemplateMatcher against an opened reference workbook.
 * The map is the only place in the codebase where logical column
 * keys (`serial_number`) cross over into Excel column letters (`C`).
 *
 * A `null` letter for a key means: this column is not present in the
 * resolved workbook. Required-but-unmapped columns surface as
 * MatchingResult::$unmatched and the orchestrator decides whether to
 * fail the job or proceed in degraded mode.
 *
 * Column-letter conversion goes through Services/Workbook/ColumnLetter
 * — kept neutral so templates don't depend on any specific format.
 */
final class TemplateColumnMap
{
    /**
     * @param  array<string, string|null>  $columnLetterByKey  logical-key → Excel letter (or null when absent)
     */
    public function __construct(
        public readonly string $sheetName,
        public readonly int $headerRow,
        public readonly int $dataStartRow,
        public readonly array $columnLetterByKey,
    ) {
        if ($sheetName === '') {
            throw new InvalidArgumentException('template_column_map_empty_sheet');
        }
        if ($headerRow < 1) {
            throw new InvalidArgumentException('template_column_map_header_row_lt_1');
        }
        if ($dataStartRow <= $headerRow) {
            throw new InvalidArgumentException('template_column_map_data_start_must_follow_header');
        }
    }

    public function has(string $logicalKey): bool
    {
        return ($this->columnLetterByKey[$logicalKey] ?? null) !== null;
    }

    public function letterFor(string $logicalKey): ?string
    {
        return $this->columnLetterByKey[$logicalKey] ?? null;
    }

    /**
     * Resolved Excel coordinate (e.g. "C5") for a logical key + row.
     * Returns null when the key isn't mapped.
     */
    public function coordinate(string $logicalKey, int $row): ?string
    {
        $letter = $this->letterFor($logicalKey);
        if ($letter === null || $row < 1) {
            return null;
        }
        return $letter . $row;
    }

    /**
     * Static convenience for tests / code-defined templates that pin
     * column letters directly (e.g. inventory-update-v1's geometry).
     *
     * @param  array<string, string>  $literal  logical-key → Excel letter
     */
    public static function literal(string $sheetName, int $headerRow, int $dataStartRow, array $literal): self
    {
        return new self($sheetName, $headerRow, $dataStartRow, $literal);
    }

    /** @return array<string, string|null> */
    public function all(): array
    {
        return $this->columnLetterByKey;
    }
}
