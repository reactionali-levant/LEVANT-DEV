<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\FormatContract;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnMap;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use RuntimeException;

/**
 * bulk-price-update-v1 — first template-driven Format.
 *
 * Demonstrates how a Format consumes the template foundation:
 *   - holds a TemplateDefinition instance,
 *   - delegates column geometry resolution to the template's matcher,
 *   - delegates per-cell validation to the template's column rules,
 *   - delegates protection enforcement to the template's policy,
 *   - never references Excel column letters by name.
 *
 * Only places this file knows about workbook shape:
 *   - inputKind / accept (`csv`, `txt`),
 *   - the parser shape ({sku, price}),
 *   - emitting WritePlan entries via the resolved TemplateColumnMap.
 *
 * No PhpSpreadsheet imports — boundary stays clean.
 *
 * Implementation note: the template matcher runs TWICE per job (once
 * in match(), once in plan()). It's a header-row scan over a capped
 * column window — O(small constant) — so the duplication is cheap
 * and avoids stateful caching on a singleton format.
 */
final class BulkPriceUpdateV1Format implements FormatContract
{
    public function __construct(
        public readonly BulkPriceUpdateV1Template $template = new BulkPriceUpdateV1Template(),
    ) {}

    public function key(): string         { return $this->template->key(); }
    public function version(): string     { return $this->template->version(); }
    public function displayName(): string { return $this->template->displayName(); }
    public function inputKind(): string   { return 'csv'; }
    public function accept(): array       { return ['csv', 'txt']; }

    public function needsReferenceWorkbook(): bool { return true; }
    public function requiresPreview(): bool {
        return $this->template->capabilities()->supportsPreview;
    }

    public function parse(string $absolutePath): ParseResult
    {
        [$records, $warnings] = Parser::parse($absolutePath);
        return new ParseResult($records, $warnings);
    }

    public function match(ParseResult $parsed, ?WorkbookReaderContract $reference): ValidationReport
    {
        if ($reference === null) {
            throw new RuntimeException('reference_required');
        }
        // TODO(excel-lab-extraction): the template matcher runs twice per
        // job — once here in match(), once again in plan() — because
        // FormatContract has no MatchContext object passed between
        // phases. Cheap today (header scan only), but a future
        // MatchContext would dedupe this AND give inventory-update +
        // template-driven formats a unified shape. Defer until a third
        // template-driven tool clarifies the right contract change.
        $matchOutcome = $this->template->matcher()->match($this->template, $reference);
        if (!$matchOutcome->success || $matchOutcome->map === null) {
            // Template can't be applied to this workbook — every record
            // is an error with a stable detail code.
            $verdicts = [];
            $details  = [];
            foreach ($parsed->records as $i => $_record) {
                $verdicts[$i] = ExcelJobOutcome::STATUS_ERROR;
                $details[$i]  = 'template_unmatched';
            }
            return new ValidationReport($verdicts, $details, []);
        }

        $skuLookup = $this->buildSkuLookup($reference, $matchOutcome->map);

        $skuRule   = BulkPriceUpdateV1Template::inputSkuRule();
        $priceRule = BulkPriceUpdateV1Template::inputPriceRule();

        $verdicts      = [];
        $details       = [];
        $referenceRows = [];

        foreach ($parsed->records as $i => $record) {
            $sku   = trim((string) ($record['sku']   ?? ''));
            $price = trim((string) ($record['price'] ?? ''));

            // Input-row validation (template-driven via the column rules).
            if (!$skuRule->check($sku)) {
                $verdicts[$i]      = ExcelJobOutcome::STATUS_ERROR;
                $details[$i]       = 'sku_format';
                $referenceRows[$i] = null;
                continue;
            }
            if (!$priceRule->check($price)) {
                $verdicts[$i]      = ExcelJobOutcome::STATUS_ERROR;
                $details[$i]       = 'price_not_numeric';
                $referenceRows[$i] = null;
                continue;
            }

            // Workbook lookup.
            $hits = $skuLookup[$sku] ?? [];
            if ($hits === []) {
                $verdicts[$i]      = ExcelJobOutcome::STATUS_UNMATCHED;
                $details[$i]       = null;
                $referenceRows[$i] = null;
                continue;
            }
            if (count($hits) > 1) {
                $verdicts[$i]      = ExcelJobOutcome::STATUS_AMBIGUOUS;
                $details[$i]       = 'sku_duplicate';
                $referenceRows[$i] = null;
                continue;
            }
            $verdicts[$i]      = ExcelJobOutcome::STATUS_MATCHED;
            $details[$i]       = 'by_sku';
            $referenceRows[$i] = $hits[0];
        }

        return new ValidationReport($verdicts, $details, $referenceRows);
    }

    public function plan(ParseResult $parsed, ValidationReport $matches, ?WorkbookReaderContract $reference): ?WritePlan
    {
        if ($reference === null) {
            throw new RuntimeException('reference_required');
        }
        $matchOutcome = $this->template->matcher()->match($this->template, $reference);
        if (!$matchOutcome->success || $matchOutcome->map === null) {
            return null;
        }
        $map        = $matchOutcome->map;
        $policy     = $this->template->protectionPolicy();
        $priceCol   = $this->template->findColumn('price');
        if ($priceCol === null || !$policy->isWritable('price') || !$map->has('price')) {
            return null;
        }
        $priceLetter = $map->letterFor('price');
        if ($priceLetter === null) {
            return null;
        }

        $entries = [];
        foreach ($parsed->records as $i => $record) {
            if (($matches->verdicts[$i] ?? null) !== ExcelJobOutcome::STATUS_MATCHED) {
                continue;
            }
            $row = $matches->referenceRows[$i] ?? null;
            if ($row === null) {
                continue;
            }
            $entries[] = [
                'sheet'     => $map->sheetName,
                'column'    => $priceLetter,
                'row'       => $row,
                'value'     => (string) $record['price'],
                'mode'      => $priceCol->mergeMode ?? WritePlan::MODE_OVERWRITE,
                // Price is numeric: the writer stores via setValueExplicit
                // (TYPE_NUMERIC) and the verifier compares with epsilon, so
                // PhpSpreadsheet's `15.00 → 15` and `49.90 → 49.9` round
                // trips don't trip verify_failed for legitimate writes.
                'valueType' => WritePlan::TYPE_NUMERIC,
            ];
        }

        if ($entries === []) {
            return null;
        }

        // Same dedup discipline as inventory-update-v1's planner — when
        // two records target the same workbook row (duplicate SKUs in
        // the input), the LAST entry wins. We track the count so the
        // SPA can surface the silent override to the user.
        [$collapsed, $superseded] = self::collapseOverwriteDuplicates($entries);
        return new WritePlan($map->sheetName, $collapsed, $superseded);
    }

    /**
     * @return array<string, list<int>>  sku → matching workbook row(s)
     *
     * TODO(excel-lab-extraction): same shape as inventory-update-v1's
     * Matcher::buildLookups (key column → row[] map). A neutral
     * WorkbookKeyIndex utility would absorb both implementations and
     * the workbook-scan loop. Defer until a third tool needs it —
     * three call sites is the right trigger for extracting this.
     */
    private function buildSkuLookup(WorkbookReaderContract $reader, TemplateColumnMap $map): array
    {
        $skuLetter = $map->letterFor('sku');
        if ($skuLetter === null) {
            return [];
        }
        $sheet  = $map->sheetName;
        $maxRow = $reader->maxRow($sheet);
        $startRow = $map->dataStartRow;

        $lookup = [];
        for ($row = $startRow; $row <= $maxRow; $row++) {
            $value = $reader->readCell($sheet, $skuLetter, $row);
            if ($value === null || $value === '') {
                continue;
            }
            $lookup[trim((string) $value)][] = $row;
        }
        return $lookup;
    }

    /**
     * @param  array<int, array{sheet:string, column:string, row:int, value:string, mode:string}>  $entries
     * @return array{0: array<int, array{sheet:string, column:string, row:int, value:string, mode:string}>, 1: int}
     *
     * TODO(excel-lab-extraction): byte-for-byte duplicate of
     * InventoryUpdateV1\Planner::collapseOverwriteDuplicates. A shared
     * WritePlanBuilder (or a static helper on WritePlan itself) would
     * own this logic once. Two call sites is the smell; three is the
     * extraction trigger.
     */
    private static function collapseOverwriteDuplicates(array $entries): array
    {
        $positionByCoord = [];
        $result = [];
        $superseded = 0;
        foreach ($entries as $entry) {
            if ($entry['mode'] !== WritePlan::MODE_OVERWRITE) {
                $result[] = $entry;
                continue;
            }
            $coord = $entry['sheet'] . '|' . $entry['column'] . '|' . $entry['row'];
            if (isset($positionByCoord[$coord])) {
                $result[$positionByCoord[$coord]] = $entry;
                $superseded++;
                continue;
            }
            $positionByCoord[$coord] = count($result);
            $result[] = $entry;
        }
        return [array_values($result), $superseded];
    }
}
