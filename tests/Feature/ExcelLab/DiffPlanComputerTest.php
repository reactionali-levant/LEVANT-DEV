<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Workbook\DiffPlanComputer;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

class DiffPlanComputerTest extends TestCase
{
    public function test_overwrite_entry_will_change_when_existing_differs(): void
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        $reader->set('J', 4, 50);

        $plan = new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'J', 'row' => 4, 'value' => '100', 'mode' => WritePlan::MODE_OVERWRITE],
        ]);

        $diff = (new DiffPlanComputer())->compute($plan, $reader);

        $this->assertSame(1, $diff->changedCount);
        $this->assertSame(0, $diff->unchangedCount);
        $this->assertTrue($diff->entries[0]['will_change']);
        $this->assertSame('50', $diff->entries[0]['existing']);
        $this->assertSame('100', $diff->entries[0]['planned']);
    }

    public function test_overwrite_entry_will_not_change_when_existing_equals_planned(): void
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        $reader->set('J', 4, '100');

        $plan = new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'J', 'row' => 4, 'value' => '100', 'mode' => WritePlan::MODE_OVERWRITE],
        ]);

        $diff = (new DiffPlanComputer())->compute($plan, $reader);

        $this->assertSame(0, $diff->changedCount);
        $this->assertSame(1, $diff->unchangedCount);
        $this->assertFalse($diff->entries[0]['will_change']);
    }

    public function test_merge_entry_is_noop_when_planned_line_is_already_present(): void
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        $reader->set('V', 4, "2025-09-02\n2025-09-11");

        $plan = new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'V', 'row' => 4, 'value' => '2025-09-02', 'mode' => WritePlan::MODE_MERGE_APPEND_DEDUPE],
        ]);

        $diff = (new DiffPlanComputer())->compute($plan, $reader);

        $this->assertSame(0, $diff->changedCount);
        $this->assertSame(1, $diff->unchangedCount);
        $this->assertFalse($diff->entries[0]['will_change']);
    }

    public function test_merge_entry_will_change_when_planned_line_is_new(): void
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        $reader->set('V', 4, '2025-09-11');

        $plan = new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'V', 'row' => 4, 'value' => '2025-09-02', 'mode' => WritePlan::MODE_MERGE_APPEND_DEDUPE],
        ]);

        $diff = (new DiffPlanComputer())->compute($plan, $reader);

        $this->assertSame(1, $diff->changedCount);
        $this->assertTrue($diff->entries[0]['will_change']);
    }

    public function test_empty_existing_renders_as_empty_string_in_diff(): void
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        // No value set → readCell returns null → diff exposes ''.

        $plan = new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'J', 'row' => 4, 'value' => '100', 'mode' => WritePlan::MODE_OVERWRITE],
        ]);

        $diff = (new DiffPlanComputer())->compute($plan, $reader);

        $this->assertSame('', $diff->entries[0]['existing']);
        $this->assertTrue($diff->entries[0]['will_change']);
    }
}
