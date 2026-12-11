<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\Matchers\LiteralCoordinateMatcher;
use Tests\Feature\ExcelLab\Support\DemoSimpleTemplate;
use Tests\Feature\ExcelLab\Support\InMemoryWorkbookReader;
use Tests\TestCase;

class LiteralCoordinateMatcherTest extends TestCase
{
    public function test_pinned_letters_resolve_without_reading_headers(): void
    {
        $reader = new InMemoryWorkbookReader('Sheet1');
        $reader->open('not-a-real-path');
        // Notice: NO header cells set. Literal matcher must succeed
        // without reading them.

        $matcher = new LiteralCoordinateMatcher(
            literalLetterByKey: [
                'customer_id'   => 'A',
                'serial_number' => 'B',
                'quantity'      => 'C',
            ],
            headerRow: 3,
            dataStartRow: 4,
        );

        $result = $matcher->match(new DemoSimpleTemplate(), $reader);

        $this->assertTrue($result->success);
        $this->assertSame('A', $result->map->letterFor('customer_id'));
        $this->assertSame(3, $result->map->headerRow);
        $this->assertSame(4, $result->map->dataStartRow);
    }

    public function test_missing_required_pin_surfaces_as_unmatched(): void
    {
        $reader = new InMemoryWorkbookReader('Sheet1');
        $reader->open('not-a-real-path');

        $matcher = new LiteralCoordinateMatcher(
            literalLetterByKey: [
                'customer_id'   => 'A',
                // serial_number intentionally missing
                'quantity'      => 'C',
            ],
            headerRow: 3,
            dataStartRow: 4,
        );

        $result = $matcher->match(new DemoSimpleTemplate(), $reader);

        $this->assertFalse($result->success);
        $this->assertContains('serial_number', $result->unmatched);
    }
}
