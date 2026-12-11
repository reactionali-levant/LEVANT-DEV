<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\TemplateColumnMap;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\Feature\ExcelLab\Support\DemoSimpleTemplate;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

/**
 * Proves the foundation works end-to-end without a registered format
 * or HTTP endpoint:
 *
 *   1. Build an in-memory workbook with the expected headers.
 *   2. Run the template's matcher → resolved TemplateColumnMap.
 *   3. Validate a sample value via the writable column's rules.
 *   4. Translate logical key + row into a workbook coordinate.
 *   5. Demonstrate that a planner could emit a WritePlan entry from
 *      the coordinate (no protected column writes).
 */
class TemplateEndToEndTest extends TestCase
{
    public function test_match_validate_then_emit_a_logical_write_plan_entry(): void
    {
        $template = new DemoSimpleTemplate();

        $reader = new InMemoryWorkbookReader('Inventory');
        $reader->open('not-a-real-path');
        $reader->set('A', 1, 'Customer ID');
        $reader->set('B', 1, 'S/N');
        $reader->set('C', 1, 'Qty');
        $reader->set('A', 2, 'CUST-1');
        $reader->set('B', 2, 'SN-1');
        $reader->set('C', 2, 50);

        // 1. Match the template against the workbook.
        $result = $template->matcher()->match($template, $reader);
        $this->assertTrue($result->success);
        $this->assertInstanceOf(TemplateColumnMap::class, $result->map);

        // 2. Validate a sample value with the quantity rules.
        $qty = collect($template->columns())->firstWhere('key', 'quantity');
        $this->assertNotNull($qty);
        $this->assertNull($qty->firstFailingRuleCode(100));
        $this->assertSame('not_empty', $qty->firstFailingRuleCode(''));
        $this->assertSame('numeric',   $qty->firstFailingRuleCode('abc'));

        // 3. Translate a logical key + row into a coord.
        $coord = $result->map->coordinate('quantity', 2);
        $this->assertSame('C2', $coord);

        // 4. The protection policy refuses overwrites to KEY columns.
        $policy = $template->protectionPolicy();
        $this->assertFalse($policy->isWritable('serial_number'));
        $this->assertTrue($policy->isWritable('quantity'));

        // 5. A planner sitting on top would emit only WRITABLE-column
        //    entries. We synthesise that here to prove the abstraction
        //    composes cleanly with the existing WritePlan value object.
        $entries = [];
        foreach ($template->columns() as $col) {
            if (!$policy->isWritable($col->key)) {
                continue;
            }
            $entries[] = [
                'sheet'  => $result->map->sheetName,
                'column' => $result->map->letterFor($col->key),
                'row'    => 2,
                'value'  => '999',
                'mode'   => $col->mergeMode ?? WritePlan::MODE_OVERWRITE,
            ];
        }
        $plan = new WritePlan($result->map->sheetName, $entries);

        $this->assertSame(1, $plan->entryCount());
        $this->assertSame('C', $plan->entries[0]['column']);
        $this->assertSame(WritePlan::MODE_OVERWRITE, $plan->entries[0]['mode']);
    }
}
