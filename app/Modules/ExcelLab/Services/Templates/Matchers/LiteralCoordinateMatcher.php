<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates\Matchers;

use App\Modules\ExcelLab\Services\Templates\MatchingResult;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnMap;
use App\Modules\ExcelLab\Services\Templates\TemplateDefinition;
use App\Modules\ExcelLab\Services\Templates\TemplateMatcher;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Matcher for templates whose workbook geometry is fixed by
 * convention. The mapping is supplied at construction time as a
 * literal { logical_key → column_letter } array; the matcher only
 * resolves the sheet name and validates that the header row exists.
 *
 * Use this when a workbook is internal-template-shaped (e.g. the
 * inventory shape that ships with the inventory-update format) and
 * header text drift is NOT a concern. For shared / drifting workbooks
 * use HeaderTextMatcher instead.
 */
final class LiteralCoordinateMatcher implements TemplateMatcher
{
    /**
     * @param  array<string, string>  $literalLetterByKey
     */
    public function __construct(
        public readonly array $literalLetterByKey,
        public readonly int $headerRow,
        public readonly int $dataStartRow,
    ) {}

    public function match(TemplateDefinition $template, WorkbookReaderContract $reader): MatchingResult
    {
        $sheet = $this->resolveSheet($template, $reader);
        if ($sheet === null) {
            return MatchingResult::failure(
                array_map(static fn ($c) => $c->key, $template->columns()),
                ['sheet_not_found'],
            );
        }

        $columnLetters = [];
        $matched   = [];
        $unmatched = [];
        foreach ($template->columns() as $column) {
            $letter = $this->literalLetterByKey[$column->key] ?? null;
            $columnLetters[$column->key] = $letter;
            if ($letter !== null) {
                $matched[] = $column->key;
            } elseif ($column->required) {
                $unmatched[] = $column->key;
            }
        }

        $map = new TemplateColumnMap(
            sheetName: $sheet,
            headerRow: $this->headerRow,
            dataStartRow: $this->dataStartRow,
            columnLetterByKey: $columnLetters,
        );

        return new MatchingResult($unmatched === [], $map, $matched, $unmatched, []);
    }

    private function resolveSheet(TemplateDefinition $template, WorkbookReaderContract $reader): ?string
    {
        $available = $reader->sheetNames();
        foreach ($template->expectedSheetNames() as $expected) {
            foreach ($available as $name) {
                if (HeaderTextMatcher::normalise($name) === HeaderTextMatcher::normalise($expected)) {
                    return $name;
                }
            }
        }
        if ($template->expectedSheetNames() === []) {
            return $reader->activeSheetName();
        }
        return null;
    }
}
