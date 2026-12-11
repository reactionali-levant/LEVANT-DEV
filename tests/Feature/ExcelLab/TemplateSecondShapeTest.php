<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\TemplateColumnMap;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\Feature\ExcelLab\Support\DemoMergeModeTemplate;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

/**
 * Second template-subsystem end-to-end pin. DemoSimpleTemplate (already
 * tested by TemplateEndToEndTest) exercises overwrite-only writable
 * columns. This test exercises:
 *
 *   - merge_append_dedupe writable column
 *   - mixed overwrite + merge writable columns in the same template
 *   - multiple KEY (protected) columns
 *   - numeric valueType propagating into emitted WritePlan entries
 *
 * Together with TemplateEndToEndTest this proves the template
 * subsystem can host a future tool that combines these shapes without
 * requiring subsystem changes.
 */
class TemplateSecondShapeTest extends TestCase
{
    public function test_match_emit_well_formed_plan_with_mixed_modes_and_numeric_type(): void
    {
        $template = new DemoMergeModeTemplate();

        $reader = new InMemoryWorkbookReader('Catalog');
        $reader->open('not-a-real-path');
        // Header row
        $reader->set('A', 1, 'Account');
        $reader->set('B', 1, 'Serial');
        $reader->set('C', 1, 'KIT');
        $reader->set('D', 1, 'Price');
        $reader->set('E', 1, 'Notes');
        // One data row to translate against
        $reader->set('A', 2, 'ACC-1');
        $reader->set('B', 2, 'SN-1');
        $reader->set('C', 2, 'KIT-1');
        $reader->set('D', 2, '19.99');
        $reader->set('E', 2, 'existing-note');

        $result = $template->matcher()->match($template, $reader);
        $this->assertTrue($result->success);
        $this->assertInstanceOf(TemplateColumnMap::class, $result->map);

        $policy = $template->protectionPolicy();
        // All three KEY columns must be protected, both writables must be writable.
        $this->assertFalse($policy->isWritable('account_id'));
        $this->assertFalse($policy->isWritable('serial'));
        $this->assertFalse($policy->isWritable('kit'));
        $this->assertTrue($policy->isWritable('price'));
        $this->assertTrue($policy->isWritable('notes'));

        // Synthesise the planner output a real tool would emit on top
        // of this template. Two writable columns produce two entries —
        // one overwrite with numeric valueType, one merge-mode.
        $entries = [];
        foreach ($template->columns() as $col) {
            if (!$policy->isWritable($col->key)) {
                continue;
            }
            $entry = [
                'sheet'  => $result->map->sheetName,
                'column' => $result->map->letterFor($col->key),
                'row'    => 2,
                'value'  => $col->key === 'price' ? '24.50' : 'new-note-line',
                'mode'   => $col->mergeMode ?? WritePlan::MODE_OVERWRITE,
            ];
            if ($col->key === 'price') {
                $entry['valueType'] = WritePlan::TYPE_NUMERIC;
            }
            $entries[] = $entry;
        }

        $plan = new WritePlan($result->map->sheetName, $entries);
        $this->assertSame(2, $plan->entryCount());

        // The whole point of this test: the emitted plan must pass the
        // trust-boundary validator that FinalizeExcelJob will fire.
        WritePlan::assertWellFormed($plan);

        // Spot-check the mode distribution survived end-to-end.
        $byMode = collect($plan->entries)->groupBy('mode');
        $this->assertSame(1, $byMode[WritePlan::MODE_OVERWRITE]->count());
        $this->assertSame(1, $byMode[WritePlan::MODE_MERGE_APPEND_DEDUPE]->count());

        // Numeric valueType is preserved on the price entry only.
        $priceEntry = collect($plan->entries)->firstWhere('mode', WritePlan::MODE_OVERWRITE);
        $this->assertSame(WritePlan::TYPE_NUMERIC, $priceEntry['valueType']);
        $notesEntry = collect($plan->entries)->firstWhere('mode', WritePlan::MODE_MERGE_APPEND_DEDUPE);
        $this->assertArrayNotHasKey('valueType', $notesEntry);
    }
}
