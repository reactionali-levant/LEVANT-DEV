<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\Planner as InventoryPlanner;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\TestCase;

/**
 * Guards against a planner regression that produces a plan shape the
 * trust-boundary validator (WritePlan::assertWellFormed) would reject.
 *
 * If either real planner ever emits an entry that fails validation,
 * FinalizeExcelJob would mark the job preview_corrupt — a silent
 * regression. This test runs the planners' output through the
 * validator and asserts no exception is raised.
 */
class PlannerProducesWellFormedPlanTest extends TestCase
{
    public function test_inventory_planner_emits_well_formed_overwrite_entries(): void
    {
        $records = [
            $this->inventoryRecord(monthly: ['2025-9' => 100, '2025-10' => 200]),
            $this->inventoryRecord(monthly: ['2025-9' => 350]),
        ];
        $verdicts      = [0 => ExcelJobOutcome::STATUS_MATCHED, 1 => ExcelJobOutcome::STATUS_MATCHED];
        $referenceRows = [0 => 12, 1 => 45];

        $plan = (new InventoryPlanner())->plan(
            new ParseResult($records),
            new ValidationReport($verdicts, [], $referenceRows),
            'Sheet1',
        );

        $this->assertNotNull($plan);
        $this->assertGreaterThan(0, $plan->entryCount());
        WritePlan::assertWellFormed($plan);
    }

    public function test_inventory_planner_emits_well_formed_merge_entries(): void
    {
        $records = [
            $this->inventoryRecord(invoices: [
                '2025-9' => [['date' => '2025-09-02', 'amount' => '46.48 EUR', 'status' => 'مدفوع']],
            ]),
        ];

        $plan = (new InventoryPlanner())->plan(
            new ParseResult($records),
            new ValidationReport([0 => ExcelJobOutcome::STATUS_MATCHED], [], [0 => 100]),
            'Sheet1',
        );

        $this->assertNotNull($plan);
        WritePlan::assertWellFormed($plan);
    }

    /**
     * @param  array<string, int>  $monthly
     * @param  array<string, array<int, array{date:string, amount:string, status:string}>>  $invoices
     * @return array<string, mixed>
     */
    private function inventoryRecord(array $monthly = [], array $invoices = []): array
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
