<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\Matchers\HeaderTextMatcher;
use Tests\Feature\ExcelLab\Support\DemoSimpleTemplate;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

class HeaderTextMatcherTest extends TestCase
{
    public function test_matches_columns_by_alias_against_header_row(): void
    {
        $reader = new InMemoryWorkbookReader('Sheet1');
        $reader->open('not-a-real-path');
        $reader->set('A', 1, 'Customer ID');
        $reader->set('B', 1, 'S/N');
        $reader->set('C', 1, 'Qty');

        $result = (new HeaderTextMatcher())->match(new DemoSimpleTemplate(), $reader);

        $this->assertTrue($result->success);
        $this->assertNotNull($result->map);
        $this->assertSame('A', $result->map->letterFor('customer_id'));
        $this->assertSame('B', $result->map->letterFor('serial_number'));
        $this->assertSame('C', $result->map->letterFor('quantity'));
        $this->assertSame(1, $result->map->headerRow);
        $this->assertSame(2, $result->map->dataStartRow);
        $this->assertSame([], $result->unmatched);
    }

    public function test_alias_match_is_case_insensitive_and_whitespace_collapsed(): void
    {
        $reader = new InMemoryWorkbookReader('Sheet1');
        $reader->open('not-a-real-path');
        $reader->set('A', 1, '  CUSTOMER   ID  ');
        $reader->set('B', 1, 's/n');
        $reader->set('C', 1, 'الكمية');   // Arabic alias

        $result = (new HeaderTextMatcher())->match(new DemoSimpleTemplate(), $reader);

        $this->assertTrue($result->success);
        $this->assertSame('A', $result->map->letterFor('customer_id'));
        $this->assertSame('B', $result->map->letterFor('serial_number'));
        $this->assertSame('C', $result->map->letterFor('quantity'));
    }

    public function test_required_column_missing_returns_failure_with_unmatched(): void
    {
        $reader = new InMemoryWorkbookReader('Sheet1');
        $reader->open('not-a-real-path');
        $reader->set('A', 1, 'Customer ID');
        $reader->set('B', 1, 'S/N');
        // No quantity header.

        $result = (new HeaderTextMatcher())->match(new DemoSimpleTemplate(), $reader);

        $this->assertFalse($result->success);
        $this->assertContains('quantity', $result->unmatched);
    }
}
