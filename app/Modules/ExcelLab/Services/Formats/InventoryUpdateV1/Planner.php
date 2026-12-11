<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Builds the WritePlan for inventory-update-v1: monthly consumption +
 * status fields (overwrite mode) and invoice fields (merge-mode for
 * the main column, append-mode for the parallel "بيان" column when
 * applicable).
 *
 * Read-only columns (A..I) are never touched — the planner asserts this
 * with an explicit guard before emitting an entry, so a future column
 * geometry bug cannot silently overwrite matching keys.
 */
final class Planner
{
    public function plan(ParseResult $parsed, ValidationReport $matches, string $sheetName): ?WritePlan
    {
        $entries = [];
        $monthCols   = ColumnMap::monthlyColumns();
        $invoiceCols = ColumnMap::invoiceColumns();
        $bayanCols   = ColumnMap::bayanColumns();

        foreach ($parsed->records as $index => $record) {
            $verdict = $matches->verdicts[$index] ?? null;
            $row     = $matches->referenceRows[$index] ?? null;
            if ($verdict !== ExcelJobOutcome::STATUS_MATCHED || $row === null) {
                continue;
            }

            // Monthly consumption — overwrite.
            $monthly = $record['monthly'] ?? [];
            foreach ($monthly as $key => $value) {
                $col = $monthCols[$key] ?? null;
                if ($col === null) {
                    continue;
                }
                $entries[] = $this->emit($sheetName, $col, $row, (string) $value, WritePlan::MODE_OVERWRITE);
            }

            // Status fields — overwrite when present.
            $statusMap = [
                ColumnMap::COL_SUBSCRIPTION => $record['subscription']  ?? '',
                ColumnMap::COL_SUSPENDED    => $record['suspended']     ?? '',
                ColumnMap::COL_PAUSED       => $record['paused']        ?? '',
                ColumnMap::COL_BILLING_ACC  => $record['billing_acc']   ?? '',
            ];
            foreach ($statusMap as $col => $value) {
                if ($value === '') {
                    continue;
                }
                $entries[] = $this->emit($sheetName, $col, $row, (string) $value, WritePlan::MODE_OVERWRITE);
            }

            // Invoices — merge-mode. Parallel "بيان" columns get the
            // amount/status while the main column keeps date-only.
            $invoices = $record['invoices'] ?? [];
            foreach ($invoices as $key => $entriesForMonth) {
                $mainCol  = $invoiceCols[$key] ?? null;
                if ($mainCol === null) {
                    continue;
                }
                $bayanCol = $bayanCols[$key] ?? null;

                if ($bayanCol !== null) {
                    $mainLines = array_map(static fn (array $e) => $e['date'] ?? '', $entriesForMonth);
                    $bayanLines = array_map(static function (array $e) {
                        $parts = array_filter([$e['amount'] ?? '', $e['status'] ?? ''], static fn ($p) => $p !== '');
                        return implode(' | ', $parts);
                    }, $entriesForMonth);
                    $bayanLines = array_filter($bayanLines, static fn ($l) => $l !== '');
                } else {
                    $mainLines = array_map(static function (array $e) {
                        $parts = array_filter([$e['date'] ?? '', $e['amount'] ?? '', $e['status'] ?? ''], static fn ($p) => $p !== '');
                        return implode(' | ', $parts);
                    }, $entriesForMonth);
                    $bayanLines = [];
                }

                foreach (array_filter($mainLines, static fn ($l) => $l !== '') as $line) {
                    $entries[] = $this->emit($sheetName, $mainCol, $row, (string) $line, WritePlan::MODE_MERGE_APPEND_DEDUPE);
                }
                if ($bayanCol !== null) {
                    foreach ($bayanLines as $line) {
                        $entries[] = $this->emit($sheetName, $bayanCol, $row, (string) $line, WritePlan::MODE_MERGE_APPEND_DEDUPE);
                    }
                }
            }
        }

        if ($entries === []) {
            return null;
        }

        [$collapsed, $superseded] = self::collapseOverwriteDuplicates($entries);
        return new WritePlan($sheetName, $collapsed, $superseded);
    }

    /**
     * Two TXT records that resolve to the same workbook row will both
     * emit overwrite entries for the same (sheet, column, row). The
     * Python script silently last-wins via `cell.value = ...` and then
     * snapshots the final in-memory state, so it never trips its own
     * verifier. PhpSpreadsheetVerifier is stricter — it checks every
     * plan entry against the saved file — so duplicate-target entries
     * surface as `mismatched_count > 0` even though the writer did
     * exactly what was asked.
     *
     * Match the script's semantics by collapsing overwrite-mode
     * duplicates at plan time: same coord, last entry wins. Order is
     * preserved so the writer applies values in the same sequence the
     * script would have.
     *
     * Merge-mode entries are NOT collapsed — they're additive by
     * design (existing ⊕ planned, deduped at the line level inside
     * MergeRules), so multiple entries for the same coord are correct.
     *
     * TODO(excel-lab-extraction): byte-for-byte duplicate of
     * BulkPriceUpdateV1\BulkPriceUpdateV1Format::collapseOverwriteDuplicates.
     * Two call sites is the smell; the third tool extracts to a shared
     * WritePlanBuilder helper (or a static on WritePlan itself).
     *
     * @param  array<int, array{sheet:string, column:string, row:int, value:string, mode:string}>  $entries
     * @return array{0: array<int, array{sheet:string, column:string, row:int, value:string, mode:string}>, 1: int}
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

    /**
     * @return array{sheet:string, column:string, row:int, value:string, mode:string}
     */
    private function emit(string $sheet, int $columnIndex, int $row, string $value, string $mode): array
    {
        if (in_array($columnIndex, ColumnMap::READ_ONLY_COLUMNS, true)) {
            // Hard guard. A future PR that reshapes the column geometry
            // and forgets to update READ_ONLY_COLUMNS will be caught here
            // before any matching key is overwritten.
            throw new \LogicException('inventory_update_v1_planner_refused_read_only_column:' . $columnIndex);
        }
        return [
            'sheet'  => $sheet,
            'column' => ColumnMap::letter($columnIndex),
            'row'    => $row,
            'value'  => $value,
            'mode'   => $mode,
        ];
    }
}
