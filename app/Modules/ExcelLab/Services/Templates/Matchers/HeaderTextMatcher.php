<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates\Matchers;

use App\Modules\ExcelLab\Services\Templates\MatchingResult;
use App\Modules\ExcelLab\Services\Workbook\ColumnLetter;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnMap;
use App\Modules\ExcelLab\Services\Templates\TemplateDefinition;
use App\Modules\ExcelLab\Services\Templates\TemplateMatcher;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Default matcher: scans the header row, matches each TemplateColumn
 * to the first header cell whose value (after normalisation) hits
 * one of the column's aliases.
 *
 * Sheet selection: pick the first name in TemplateDefinition::
 * expectedSheetNames() that exists in the workbook; fall back to
 * activeSheetName() when the list is empty or none match.
 *
 * Header row: use TemplateDefinition::headerRow() if non-null;
 * otherwise probe rows 1..MAX_HEADER_PROBE_ROWS for the row with the
 * highest count of distinct alias hits and pick that.
 *
 * Normalisation rules (case-insensitive Unicode):
 *   - trim
 *   - collapse whitespace
 *   - mb_strtolower with UTF-8
 * Alias text is normalised the same way at match time.
 *
 * The matcher reads a CAPPED column window (MAX_COLUMN_PROBE) so a
 * pathological reference with 16,000 columns doesn't OOM the worker.
 */
final class HeaderTextMatcher implements TemplateMatcher
{
    private const MAX_HEADER_PROBE_ROWS = 10;
    private const MAX_COLUMN_PROBE      = 200;

    public function match(TemplateDefinition $template, WorkbookReaderContract $reader): MatchingResult
    {
        $sheet = $this->resolveSheet($template, $reader);
        if ($sheet === null) {
            return MatchingResult::failure(
                array_map(static fn ($c) => $c->key, $template->columns()),
                ['sheet_not_found'],
            );
        }

        $headerRow = $template->headerRow();
        if ($headerRow === null) {
            $headerRow = $this->guessHeaderRow($template, $reader, $sheet);
            if ($headerRow === null) {
                return MatchingResult::failure(
                    array_map(static fn ($c) => $c->key, $template->columns()),
                    ['header_row_not_found'],
                );
            }
        }

        $headers = $this->readHeaderRow($reader, $sheet, $headerRow);

        $columnLetters = [];
        $matched   = [];
        $unmatched = [];
        $warnings  = [];
        $usedLetters = [];

        foreach ($template->columns() as $column) {
            $hit = $this->findColumn($column->aliases, $headers, $usedLetters);
            if ($hit === null) {
                $columnLetters[$column->key] = null;
                if ($column->required) {
                    $unmatched[] = $column->key;
                }
                continue;
            }
            $columnLetters[$column->key] = $hit;
            $usedLetters[$hit] = true;
            $matched[] = $column->key;
        }

        $success = $unmatched === [];
        $map = new TemplateColumnMap(
            sheetName: $sheet,
            headerRow: $headerRow,
            dataStartRow: $headerRow + 1,
            columnLetterByKey: $columnLetters,
        );

        return new MatchingResult($success, $map, $matched, $unmatched, $warnings);
    }

    private function resolveSheet(TemplateDefinition $template, WorkbookReaderContract $reader): ?string
    {
        $available = $reader->sheetNames();
        foreach ($template->expectedSheetNames() as $expected) {
            foreach ($available as $name) {
                if (self::normalise($name) === self::normalise($expected)) {
                    return $name;
                }
            }
        }
        if ($template->expectedSheetNames() === []) {
            return $reader->activeSheetName();
        }
        return null;
    }

    /**
     * @return array<string, string>  letter → normalised header value
     */
    private function readHeaderRow(WorkbookReaderContract $reader, string $sheet, int $row): array
    {
        $cap = self::MAX_COLUMN_PROBE;
        $headers = [];
        for ($col = 1; $col <= $cap; $col++) {
            $letter = ColumnLetter::fromIndex($col);
            $raw = $reader->readCell($sheet, $letter, $row);
            if ($raw === null || $raw === '') {
                continue;
            }
            $headers[$letter] = self::normalise((string) $raw);
        }
        return $headers;
    }

    private function guessHeaderRow(TemplateDefinition $template, WorkbookReaderContract $reader, string $sheet): ?int
    {
        $aliasIndex = [];
        foreach ($template->columns() as $column) {
            foreach ($column->aliases as $alias) {
                $aliasIndex[self::normalise($alias)] = true;
            }
        }
        if ($aliasIndex === []) {
            return null;
        }

        $bestRow = null;
        $bestScore = 0;
        $maxRow = $reader->maxRow($sheet);
        $cap = (int) min($maxRow, self::MAX_HEADER_PROBE_ROWS);
        for ($row = 1; $row <= $cap; $row++) {
            $score = 0;
            for ($col = 1; $col <= self::MAX_COLUMN_PROBE; $col++) {
                $letter = ColumnLetter::fromIndex($col);
                $raw = $reader->readCell($sheet, $letter, $row);
                if ($raw === null || $raw === '') {
                    continue;
                }
                if (isset($aliasIndex[self::normalise((string) $raw)])) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $row;
            }
        }
        // Require at least 2 alias hits before claiming we found the
        // header row — a single match is too easy to land by accident.
        return $bestScore >= 2 ? $bestRow : null;
    }

    /**
     * @param  array<int, string>  $aliases
     * @param  array<string, string>  $headers   letter → normalised value
     * @param  array<string, bool>   $usedLetters
     */
    private function findColumn(array $aliases, array $headers, array $usedLetters): ?string
    {
        $normalisedAliases = [];
        foreach ($aliases as $alias) {
            $normalisedAliases[self::normalise($alias)] = true;
        }
        foreach ($headers as $letter => $value) {
            if (isset($usedLetters[$letter])) {
                continue;
            }
            if (isset($normalisedAliases[$value])) {
                return $letter;
            }
        }
        return null;
    }

    public static function normalise(string $value): string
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
