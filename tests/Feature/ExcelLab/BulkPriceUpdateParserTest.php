<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1\Parser;
use Tests\TestCase;

class BulkPriceUpdateParserTest extends TestCase
{
    public function test_parses_csv_with_header(): void
    {
        $path = $this->writeTemp("sku,price\nSKU-001,29.99\nSKU-002,45.50\n");
        try {
            [$records, $warnings] = Parser::parse($path);
            $this->assertCount(2, $records);
            $this->assertSame([], $warnings);
            $this->assertSame('SKU-001', $records[0]['sku']);
            $this->assertSame('29.99',   $records[0]['price']);
            $this->assertSame(2,         $records[0]['_line']);
            $this->assertSame('SKU-002', $records[1]['sku']);
        } finally {
            @unlink($path);
        }
    }

    public function test_parses_csv_without_header(): void
    {
        $path = $this->writeTemp("SKU-001,29.99\nSKU-002,45.50\n");
        try {
            [$records, ] = Parser::parse($path);
            $this->assertCount(2, $records);
            $this->assertSame('SKU-001', $records[0]['sku']);
        } finally {
            @unlink($path);
        }
    }

    public function test_arabic_header_label_is_recognised_and_skipped(): void
    {
        $path = $this->writeTemp("الرمز,السعر\nSKU-001,29.99\n");
        try {
            [$records, ] = Parser::parse($path);
            $this->assertCount(1, $records);
            $this->assertSame('SKU-001', $records[0]['sku']);
        } finally {
            @unlink($path);
        }
    }

    public function test_blank_lines_are_skipped(): void
    {
        $path = $this->writeTemp("sku,price\n\nSKU-001,29.99\n\n\nSKU-002,45.50\n");
        try {
            [$records, ] = Parser::parse($path);
            $this->assertCount(2, $records);
        } finally {
            @unlink($path);
        }
    }

    public function test_short_row_emits_warning_with_line_number_only(): void
    {
        $path = $this->writeTemp("sku,price\nSKU-001\nSKU-002,45.50\n");
        try {
            [$records, $warnings] = Parser::parse($path);
            $this->assertCount(1, $records);
            $this->assertSame(['parse_short_row_line_2'], $warnings);
            // Critically, the warning code carries only a line number,
            // never the row contents.
            foreach ($warnings as $w) {
                $this->assertStringNotContainsString('SKU-001', $w);
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_unreadable_input_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('input_unreadable');
        Parser::parse('/nonexistent/' . uniqid('csv-') . '.csv');
    }

    private function writeTemp(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk-price-') . '.csv';
        file_put_contents($path, $contents);
        return $path;
    }
}
