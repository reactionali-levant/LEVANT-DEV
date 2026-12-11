<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use Tests\TestCase;

class InventoryColumnMapTest extends TestCase
{
    public function test_letter_round_trip_for_known_indices(): void
    {
        $this->assertSame('A',  ColumnMap::letter(1));
        $this->assertSame('I',  ColumnMap::letter(9));
        $this->assertSame('J',  ColumnMap::letter(10));
        $this->assertSame('Z',  ColumnMap::letter(26));
        $this->assertSame('AA', ColumnMap::letter(27));
        $this->assertSame('AL', ColumnMap::letter(38));
        $this->assertSame('AN', ColumnMap::letter(40));
        $this->assertSame('AO', ColumnMap::letter(41));
    }

    public function test_read_only_columns_block_a_through_i(): void
    {
        // The planner uses this list to refuse writes to matching keys.
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], ColumnMap::READ_ONLY_COLUMNS);
    }
}
