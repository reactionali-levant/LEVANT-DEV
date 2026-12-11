<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use App\Modules\ExcelLab\Services\Workbook\WritePlanInvalidException;
use Tests\TestCase;

/**
 * Pins WritePlan::assertWellFormed — the structural validator fired at
 * the disk-JSON trust boundary in FinalizeExcelJob. Coverage spans the
 * happy paths the writer/verifier accept plus every malformed case the
 * validator must reject.
 */
class WritePlanAssertWellFormedTest extends TestCase
{
    public function test_well_formed_string_entry_passes(): void
    {
        $plan = new WritePlan('Inventory', [
            ['sheet' => 'Inventory', 'column' => 'C', 'row' => 4, 'value' => 'hello', 'mode' => WritePlan::MODE_OVERWRITE],
        ]);
        WritePlan::assertWellFormed($plan);
        $this->assertTrue(true);
    }

    public function test_well_formed_numeric_entry_passes(): void
    {
        $plan = new WritePlan('Prices', [
            ['sheet' => 'Prices', 'column' => 'B', 'row' => 2, 'value' => '15.00', 'mode' => WritePlan::MODE_OVERWRITE, 'valueType' => WritePlan::TYPE_NUMERIC],
        ]);
        WritePlan::assertWellFormed($plan);
        $this->assertTrue(true);
    }

    public function test_well_formed_merge_entry_passes(): void
    {
        $plan = new WritePlan('Inventory', [
            ['sheet' => 'Inventory', 'column' => 'V', 'row' => 7, 'value' => 'invoice-line-A', 'mode' => WritePlan::MODE_MERGE_APPEND_DEDUPE],
        ]);
        WritePlan::assertWellFormed($plan);
        $this->assertTrue(true);
    }

    public function test_empty_entries_list_passes(): void
    {
        $plan = new WritePlan('Inventory', []);
        WritePlan::assertWellFormed($plan);
        $this->assertTrue(true);
    }

    public function test_empty_sheet_name_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_sheet_name$/');
        WritePlan::assertWellFormed(new WritePlan('', []));
    }

    public function test_sheet_name_over_31_chars_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_sheet_name$/');
        WritePlan::assertWellFormed(new WritePlan(str_repeat('A', 32), []));
    }

    public function test_negative_superseded_count_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_superseded_count$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [], -1));
    }

    public function test_entries_not_a_list_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^entries_not_list$/');
        $plan = new WritePlan('Sheet1', [
            'not-an-int-key' => ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]);
        WritePlan::assertWellFormed($plan);
    }

    public function test_missing_column_key_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^missing_key:column:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_missing_row_key_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^missing_key:row:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_missing_mode_key_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^missing_key:mode:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'x'],
        ]));
    }

    public function test_bad_column_letter_empty_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_column_letter:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => '', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_bad_column_letter_digits_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_column_letter:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => '123', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_bad_column_letter_too_long_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_column_letter:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'ABCD', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_row_zero_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_row:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 0, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_row_negative_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_row:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => -3, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_value_not_string_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_value:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 42, 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_unknown_mode_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^unknown_mode:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'x', 'mode' => 'append_only'],
        ]));
    }

    public function test_unknown_value_type_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^unknown_value_type:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE, 'valueType' => 'currency'],
        ]));
    }

    public function test_numeric_value_type_with_non_numeric_value_rejected(): void
    {
        // Reject loudly per Phase 3 decision: refuse to silently coerce
        // 'abc' to 0.0 the way the writer would have today.
        $this->expectExceptionMessageMatches('/^numeric_value_not_numeric:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'abc', 'mode' => WritePlan::MODE_OVERWRITE, 'valueType' => WritePlan::TYPE_NUMERIC],
        ]));
    }

    public function test_bad_sheet_in_entry_rejected(): void
    {
        $this->expectExceptionMessageMatches('/^bad_sheet_in_entry:0$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => '', 'column' => 'A', 'row' => 1, 'value' => 'x', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_index_in_reason_code_identifies_offending_entry(): void
    {
        // Two well-formed entries followed by a malformed one — error
        // reason must carry index 2, not 0, so logs can pinpoint it.
        $this->expectExceptionMessageMatches('/^bad_row:2$/');
        WritePlan::assertWellFormed(new WritePlan('Sheet1', [
            ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'a', 'mode' => WritePlan::MODE_OVERWRITE],
            ['sheet' => 'Sheet1', 'column' => 'B', 'row' => 2, 'value' => 'b', 'mode' => WritePlan::MODE_OVERWRITE],
            ['sheet' => 'Sheet1', 'column' => 'C', 'row' => 0, 'value' => 'c', 'mode' => WritePlan::MODE_OVERWRITE],
        ]));
    }

    public function test_exception_carries_reason_property(): void
    {
        try {
            WritePlan::assertWellFormed(new WritePlan('Sheet1', [
                ['sheet' => 'Sheet1', 'column' => 'A', 'row' => 1, 'value' => 'x', 'mode' => 'frobnicate'],
            ]));
            $this->fail('Expected WritePlanInvalidException');
        } catch (WritePlanInvalidException $e) {
            $this->assertSame('unknown_mode:0', $e->reason);
        }
    }
}
