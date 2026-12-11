<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Workbook-aware matching + ACC/UT validation for inventory-update-v1.
 *
 * Strict rules ported from the Python script:
 *   - When BOTH S/N and KIT are present in the record, they must resolve
 *     to the SAME unique row, otherwise the match is `ambiguous`.
 *   - When only one of S/N or KIT is present, a single-row hit on that
 *     key is `matched`; multiple hits is `ambiguous`; zero is `unmatched`.
 *   - Once matched, ACC and UT must agree with the matched row's values
 *     (case-insensitive, with `ut`-prefix normalization). A mismatch
 *     downgrades the verdict to `conflict` — no writes for this record.
 *
 * Detail codes are short, allow-listed strings — never free-form
 * messages — so they're safe to surface in audit metadata.
 */
final class Matcher
{
    public function match(ParseResult $parsed, WorkbookReaderContract $reference): ValidationReport
    {
        $sheet     = $reference->activeSheetName();
        $maxRow    = $reference->maxRow($sheet);
        [$snMap, $kitMap] = $this->buildLookups($reference, $sheet, $maxRow);

        $verdicts = [];
        $details = [];
        $referenceRows = [];

        foreach ($parsed->records as $index => $record) {
            $sn  = trim((string) ($record['sn']  ?? ''));
            $kit = trim((string) ($record['kit'] ?? ''));
            $acc = trim((string) ($record['acc'] ?? ''));
            $ut  = trim((string) ($record['ut']  ?? ''));

            [$row, $matchKey, $status] = $this->findRow($sn, $kit, $snMap, $kitMap);

            if ($status === 'unmatched') {
                $verdicts[$index]      = ExcelJobOutcome::STATUS_UNMATCHED;
                $details[$index]       = null;
                $referenceRows[$index] = null;
                continue;
            }
            if ($status === 'ambiguous') {
                $verdicts[$index]      = ExcelJobOutcome::STATUS_AMBIGUOUS;
                $details[$index]       = $matchKey === null ? null : 'ambiguous_' . str_replace('+', '_', strtolower($matchKey));
                $referenceRows[$index] = null;
                continue;
            }

            // status=matched — validate ACC/UT consistency before
            // letting the planner emit writes for this row.
            $conflict = $this->checkAccUt($reference, $sheet, $row, $acc, $ut);
            if ($conflict !== null) {
                $verdicts[$index]      = ExcelJobOutcome::STATUS_CONFLICT;
                $details[$index]       = $conflict;
                $referenceRows[$index] = null;
                continue;
            }

            $verdicts[$index]      = ExcelJobOutcome::STATUS_MATCHED;
            $details[$index]       = 'by_' . str_replace('+', '_', strtolower((string) $matchKey));
            $referenceRows[$index] = $row;
        }

        return new ValidationReport($verdicts, $details, $referenceRows);
    }

    /**
     * @return array{0: array<string, list<int>>, 1: array<string, list<int>>}
     *
     * TODO(excel-lab-extraction): same shape as bulk-price-update-v1's
     * BulkPriceUpdateV1Format::buildSkuLookup (key column → row[] map),
     * just multiplied across two key columns. A neutral
     * WorkbookKeyIndex utility would absorb both — three call sites
     * (SN map, KIT map, SKU map) makes the trigger ripe.
     */
    private function buildLookups(WorkbookReaderContract $reader, string $sheet, int $maxRow): array
    {
        $snMap  = [];
        $kitMap = [];
        $snLetter  = ColumnMap::letter(ColumnMap::COL_SN);
        $kitLetter = ColumnMap::letter(ColumnMap::COL_KIT);

        for ($row = ColumnMap::DATA_START_ROW; $row <= $maxRow; $row++) {
            $snValue  = $reader->readCell($sheet, $snLetter, $row);
            $kitValue = $reader->readCell($sheet, $kitLetter, $row);

            if ($snValue !== null && $snValue !== '') {
                $snMap[trim((string) $snValue)][] = $row;
            }
            if ($kitValue !== null && $kitValue !== '') {
                $kitMap[trim((string) $kitValue)][] = $row;
            }
        }
        return [$snMap, $kitMap];
    }

    /**
     * @param  array<string, list<int>>  $snMap
     * @param  array<string, list<int>>  $kitMap
     * @return array{0: ?int, 1: ?string, 2: string}
     */
    private function findRow(string $sn, string $kit, array $snMap, array $kitMap): array
    {
        $snRows  = $sn  !== '' ? ($snMap[$sn]   ?? []) : [];
        $kitRows = $kit !== '' ? ($kitMap[$kit] ?? []) : [];

        if ($sn !== '' && $kit !== '') {
            if (count($snRows) === 1 && count($kitRows) === 1) {
                if ($snRows[0] === $kitRows[0]) {
                    return [$snRows[0], 'S/N+KIT', 'matched'];
                }
                return [null, 'S/N vs KIT', 'ambiguous'];
            }
            if ($snRows === [] && $kitRows === []) {
                return [null, null, 'unmatched'];
            }
            return [null, 'S/N+KIT', 'ambiguous'];
        }

        if ($sn !== '') {
            if (count($snRows) === 1) {
                return [$snRows[0], 'S/N', 'matched'];
            }
            if ($snRows === []) {
                return [null, null, 'unmatched'];
            }
            return [null, 'S/N', 'ambiguous'];
        }

        if ($kit !== '') {
            if (count($kitRows) === 1) {
                return [$kitRows[0], 'KIT', 'matched'];
            }
            if ($kitRows === []) {
                return [null, null, 'unmatched'];
            }
            return [null, 'KIT', 'ambiguous'];
        }

        return [null, null, 'unmatched'];
    }

    /**
     * @return ?string  detail_code if a conflict exists, else null
     */
    private function checkAccUt(WorkbookReaderContract $reader, string $sheet, int $row, string $acc, string $ut): ?string
    {
        if ($acc !== '') {
            $xlAcc = (string) ($reader->readCell($sheet, ColumnMap::letter(ColumnMap::COL_ACC), $row) ?? '');
            if ($xlAcc !== '' && $this->normalizeAcc($xlAcc) !== $this->normalizeAcc($acc)) {
                return 'acc_mismatch';
            }
        }
        if ($ut !== '') {
            $xlUt = (string) ($reader->readCell($sheet, ColumnMap::letter(ColumnMap::COL_UT), $row) ?? '');
            if ($xlUt !== '' && $this->normalizeUt($xlUt) !== $this->normalizeUt($ut)) {
                return 'ut_mismatch';
            }
        }
        return null;
    }

    private function normalizeAcc(string $value): string
    {
        return strtoupper(trim($value));
    }

    private function normalizeUt(string $value): string
    {
        $lower = strtolower(trim($value));
        return str_starts_with($lower, 'ut') ? substr($lower, 2) : $lower;
    }
}
