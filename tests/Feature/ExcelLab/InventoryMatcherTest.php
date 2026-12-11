<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\Matcher;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

/**
 * Behaviour pinned for inventory-update-v1 row-matching, ported from
 * the Python script's matching priority. Synthetic data only.
 */
class InventoryMatcherTest extends TestCase
{
    public function test_single_sn_match_returns_matched_with_row(): void
    {
        $reader = $this->reader([['sn' => 'SN-1', 'kit' => 'KIT-1', 'acc' => 'ACC-1', 'ut' => 'UT-1', 'row' => 4]]);
        $report = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-1', 'kit' => '', 'acc' => '', 'ut' => '']]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_MATCHED, $report->verdicts[0]);
        $this->assertSame(4, $report->referenceRows[0]);
    }

    public function test_sn_and_kit_must_resolve_to_same_row(): void
    {
        // Same row carries both SN-1 and KIT-1 → matched.
        $reader = $this->reader([['sn' => 'SN-1', 'kit' => 'KIT-1', 'acc' => '', 'ut' => '', 'row' => 4]]);
        $report = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-1', 'kit' => 'KIT-1', 'acc' => '', 'ut' => '']]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_MATCHED, $report->verdicts[0]);

        // Different rows for SN-1 and KIT-1 → ambiguous.
        $reader2 = $this->reader([
            ['sn' => 'SN-1', 'kit' => 'KIT-X', 'acc' => '', 'ut' => '', 'row' => 4],
            ['sn' => 'SN-Y', 'kit' => 'KIT-1', 'acc' => '', 'ut' => '', 'row' => 5],
        ]);
        $report2 = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-1', 'kit' => 'KIT-1', 'acc' => '', 'ut' => '']]),
            $reader2,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_AMBIGUOUS, $report2->verdicts[0]);
        $this->assertNull($report2->referenceRows[0]);
    }

    public function test_unmatched_when_no_keys_present(): void
    {
        $reader = $this->reader([['sn' => 'SN-1', 'kit' => 'KIT-1', 'acc' => '', 'ut' => '', 'row' => 4]]);
        $report = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-MISSING', 'kit' => '', 'acc' => '', 'ut' => '']]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_UNMATCHED, $report->verdicts[0]);
    }

    public function test_duplicate_sn_in_workbook_is_ambiguous(): void
    {
        $reader = $this->reader([
            ['sn' => 'SN-DUP', 'kit' => '', 'acc' => '', 'ut' => '', 'row' => 4],
            ['sn' => 'SN-DUP', 'kit' => '', 'acc' => '', 'ut' => '', 'row' => 5],
        ]);
        $report = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-DUP', 'kit' => '', 'acc' => '', 'ut' => '']]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_AMBIGUOUS, $report->verdicts[0]);
    }

    public function test_acc_mismatch_downgrades_match_to_conflict(): void
    {
        $reader = $this->reader([
            ['sn' => 'SN-1', 'kit' => '', 'acc' => 'ACC-FROM-XL', 'ut' => '', 'row' => 4],
        ]);
        $report = (new Matcher())->match(
            new ParseResult([
                ['sn' => 'SN-1', 'kit' => '', 'acc' => 'ACC-FROM-TXT', 'ut' => ''],
            ]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_CONFLICT, $report->verdicts[0]);
        $this->assertSame('acc_mismatch', $report->details[0]);
        $this->assertNull($report->referenceRows[0]);
    }

    public function test_ut_normalization_treats_ut_prefix_as_optional(): void
    {
        $reader = $this->reader([
            ['sn' => 'SN-1', 'kit' => '', 'acc' => '', 'ut' => 'ut123abc', 'row' => 4],
        ]);
        // Workbook says "ut123abc"; record says "UT123ABC" — equal after normalization.
        $report = (new Matcher())->match(
            new ParseResult([['sn' => 'SN-1', 'kit' => '', 'acc' => '', 'ut' => '123abc']]),
            $reader,
        );
        $this->assertSame(ExcelJobOutcome::STATUS_MATCHED, $report->verdicts[0]);
    }

    /**
     * @param  list<array{sn?:string, kit?:string, acc?:string, ut?:string, row:int}>  $rows
     */
    private function reader(array $rows): InMemoryWorkbookReader
    {
        $reader = new InMemoryWorkbookReader();
        $reader->open('not-a-real-path');
        foreach ($rows as $row) {
            $r = $row['row'];
            if (!empty($row['sn']))  { $reader->set(ColumnMap::letter(ColumnMap::COL_SN),  $r, $row['sn']); }
            if (!empty($row['kit'])) { $reader->set(ColumnMap::letter(ColumnMap::COL_KIT), $r, $row['kit']); }
            if (!empty($row['acc'])) { $reader->set(ColumnMap::letter(ColumnMap::COL_ACC), $r, $row['acc']); }
            if (!empty($row['ut']))  { $reader->set(ColumnMap::letter(ColumnMap::COL_UT),  $r, $row['ut']); }
        }
        return $reader;
    }
}
