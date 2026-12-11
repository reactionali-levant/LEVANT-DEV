<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\Planner;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\TestCase;

/**
 * Phase 1 regression — when two TXT records resolve to the same
 * workbook row, the planner must emit ONE overwrite entry per cell
 * (last wins). Otherwise the verifier flags the earlier entry as a
 * mismatch even though the writer wrote correctly.
 */
class InventoryPlannerTest extends TestCase
{
    public function test_overwrite_duplicates_for_same_cell_are_collapsed_last_wins(): void
    {
        $records = [
            $this->record(monthly: ['2025-9' => 100]),
            $this->record(monthly: ['2025-9' => 999]),  // same row, same column, conflicting value
        ];
        $verdicts      = [0 => ExcelJobOutcome::STATUS_MATCHED, 1 => ExcelJobOutcome::STATUS_MATCHED];
        $referenceRows = [0 => 545, 1 => 545];   // both records → row 545

        $plan = (new Planner())->plan(
            new ParseResult($records),
            new ValidationReport($verdicts, [], $referenceRows),
            'Sheet1',
        );

        $this->assertNotNull($plan);
        $entries = array_values(array_filter(
            $plan->entries,
            static fn ($e) => $e['column'] === ColumnMap::letter(10) && $e['row'] === 545 && $e['mode'] === WritePlan::MODE_OVERWRITE,
        ));
        $this->assertCount(1, $entries, 'Duplicate overwrite entries for the same cell must collapse to one.');
        $this->assertSame('999', $entries[0]['value'], 'The later record must win (matches Python script semantics).');
        $this->assertSame(1, $plan->supersededCount, 'Superseded count must reflect the dropped earlier entry.');
    }

    public function test_unique_overwrite_entries_have_zero_superseded(): void
    {
        $records = [
            $this->record(monthly: ['2025-9' => 100]),
            $this->record(monthly: ['2025-10' => 200]),
        ];
        $plan = (new Planner())->plan(
            new ParseResult($records),
            new ValidationReport(
                [0 => ExcelJobOutcome::STATUS_MATCHED, 1 => ExcelJobOutcome::STATUS_MATCHED],
                [],
                [0 => 4, 1 => 5],
            ),
            'Sheet1',
        );
        $this->assertNotNull($plan);
        $this->assertSame(0, $plan->supersededCount);
    }

    public function test_merge_mode_entries_are_not_collapsed(): void
    {
        $records = [
            $this->record(invoices: ['2025-9' => [['date' => '2025-09-02', 'amount' => '46.48 EUR', 'status' => 'مدفوع']]]),
            $this->record(invoices: ['2025-9' => [['date' => '2025-09-11', 'amount' => '', 'status' => '']]]),
        ];
        $verdicts      = [0 => ExcelJobOutcome::STATUS_MATCHED, 1 => ExcelJobOutcome::STATUS_MATCHED];
        $referenceRows = [0 => 100, 1 => 100];

        $plan = (new Planner())->plan(
            new ParseResult($records),
            new ValidationReport($verdicts, [], $referenceRows),
            'Sheet1',
        );

        $this->assertNotNull($plan);
        $invoiceEntries = array_values(array_filter(
            $plan->entries,
            static fn ($e) => $e['row'] === 100
                && $e['mode'] === WritePlan::MODE_MERGE_APPEND_DEDUPE
                && $e['column'] === ColumnMap::letter(31), // 2025-9 main invoice column
        ));
        $this->assertGreaterThanOrEqual(2, count($invoiceEntries),
            'Merge-mode entries must NOT be collapsed — both lines should reach the writer.');
    }

    public function test_distinct_columns_for_same_row_both_emit_entries(): void
    {
        $records = [
            $this->record(monthly: ['2025-9' => 100, '2025-10' => 200]),
        ];
        $plan = (new Planner())->plan(
            new ParseResult($records),
            new ValidationReport([0 => ExcelJobOutcome::STATUS_MATCHED], [], [0 => 545]),
            'Sheet1',
        );

        $this->assertNotNull($plan);
        $cols = array_map(static fn ($e) => $e['column'], $plan->entries);
        $this->assertContains(ColumnMap::letter(10), $cols);
        $this->assertContains(ColumnMap::letter(11), $cols);
    }

    /**
     * @param  array<string, int>  $monthly
     * @param  array<string, array<int, array{date:string, amount:string, status:string}>>  $invoices
     * @return array<string, mixed>
     */
    private function record(array $monthly = [], array $invoices = []): array
    {
        return [
            'acc'          => '',
            'ut'           => '',
            'kit'          => '',
            'sn'           => '',
            'subscription' => '',
            'suspended'    => '',
            'paused'       => '',
            'billing_acc'  => '',
            'monthly'      => $monthly,
            'invoices'     => $invoices,
        ];
    }
}
