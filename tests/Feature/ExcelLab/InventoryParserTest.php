<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\Parser;
use Tests\TestCase;

/**
 * Synthetic-fixture unit tests for the inventory-update-v1 Parser.
 *
 * The Python script ships against real customer data; this test suite
 * deliberately uses only invented identifiers (ACC-TEST-*, S/N, KIT)
 * — never copy the real `D:\Data entry script\some data for test.txt`
 * into the repo.
 */
class InventoryParserTest extends TestCase
{
    public function test_split_returns_one_block_per_account_marker(): void
    {
        $text = $this->fixtureTwoRecords();
        $records = Parser::split($text);
        $this->assertCount(2, $records);
        $this->assertStringStartsWith('حساب:', $records[0]);
        $this->assertStringStartsWith('حساب:', $records[1]);
    }

    public function test_split_returns_empty_for_text_without_account_marker(): void
    {
        $this->assertSame([], Parser::split("just some text without records\n"));
    }

    public function test_parse_record_extracts_acc_sn_kit_ut(): void
    {
        $block = $this->fixtureRecordOne();
        $rec = Parser::parseRecord($block);

        $this->assertSame('ACC-TEST-001', $rec['acc']);
        $this->assertSame('SN-AAAA-1', $rec['sn']);
        $this->assertSame('KIT-AAAA-1', $rec['kit']);
        $this->assertSame('UT123ABC', $rec['ut']);
        $this->assertSame('شهري', $rec['subscription']);
        $this->assertSame('لا', $rec['suspended']);
        $this->assertSame('لا', $rec['paused']);
        $this->assertSame('BILL-1', $rec['billing_acc']);
    }

    public function test_parse_record_strips_status_emojis(): void
    {
        $block = "حساب: ACC-TEST-002 ✅\n"
              . "معرّف الطرفية: ut999\n"
              . "الرقم التسلسلي: KIT-X ⏳\n"
              . "رقم الطبق: SN-X 🖥️\n"
              . "الاشتراك: شهري ✅\n"
              . "موقوف: لا\n"
              . "إيقاف مؤقت: لا\n"
              . "حساب الفوترة: BILL-2\n";
        $rec = Parser::parseRecord($block);

        $this->assertSame('ACC-TEST-002', $rec['acc']);
        $this->assertSame('ut999', $rec['ut']);
        $this->assertSame('KIT-X', $rec['kit']);
        $this->assertSame('SN-X', $rec['sn']);
        $this->assertSame('شهري', $rec['subscription']);
    }

    public function test_parse_acc_takes_the_code_only_when_followed_by_a_dash_separated_name(): void
    {
        $this->assertSame('ACC-TEST-100', Parser::parseAcc('ACC-TEST-100 - Some Customer Name'));
    }

    public function test_parse_monthly_skips_em_dash_entries_and_keeps_numbers(): void
    {
        $text = "شهر 9 - 2025 : 100 GB\n"
              . "شهر 10 - 2025 : — GB\n"
              . "شهر 11 - 2025 : 200 GB\n";
        $monthly = Parser::parseMonthly($text);

        $this->assertSame(['2025-9' => 100, '2025-11' => 200], $monthly);
    }

    public function test_parse_monthly_handles_thousand_separators(): void
    {
        $text = "شهر 9 - 2025 : 1,234 GB\n";
        $this->assertSame(['2025-9' => 1234], Parser::parseMonthly($text));
    }

    public function test_parse_invoices_only_scans_after_the_section_header(): void
    {
        // A date BEFORE the invoice section must not be picked up.
        $text = "حساب: ACC-TEST-001\n"
              . "بيانات أخرى 2024-01-01 - 99 EUR\n"
              . "الفواتير\n"
              . "2025-09-02 - 46.48 EUR - ⏳ متأخر\n"
              . "2025-09-11\n";

        $invoices = Parser::parseInvoices($text);

        $this->assertArrayHasKey('2025-9', $invoices);
        $this->assertArrayNotHasKey('2024-1', $invoices);
        $this->assertCount(2, $invoices['2025-9']);
        $this->assertSame('2025-09-02', $invoices['2025-9'][0]['date']);
        $this->assertSame('46.48 EUR', $invoices['2025-9'][0]['amount']);
        $this->assertSame('متأخر', $invoices['2025-9'][0]['status']);
        $this->assertSame('2025-09-11', $invoices['2025-9'][1]['date']);
        $this->assertSame('', $invoices['2025-9'][1]['amount']);
    }

    public function test_parse_invoices_dedupes_identical_lines(): void
    {
        $text = "الفواتير\n"
              . "2025-09-02 - 46.48 EUR - ⏳ متأخر\n"
              . "2025-09-02 - 46.48 EUR - ⏳ متأخر\n";
        $invoices = Parser::parseInvoices($text);
        $this->assertCount(1, $invoices['2025-9']);
    }

    private function fixtureRecordOne(): string
    {
        return "حساب: ACC-TEST-001 - Customer One\n"
            . "معرّف الطرفية: UT123ABC\n"
            . "الرقم التسلسلي: KIT-AAAA-1\n"
            . "رقم الطبق: SN-AAAA-1\n"
            . "الاشتراك: شهري\n"
            . "موقوف: لا\n"
            . "إيقاف مؤقت: لا\n"
            . "حساب الفوترة: BILL-1\n"
            . "شهر 9 - 2025 : 100 GB\n"
            . "شهر 10 - 2025 : 150 GB\n"
            . "الفواتير\n"
            . "2025-09-02 - 46.48 EUR - ✅ مدفوع\n";
    }

    private function fixtureRecordTwo(): string
    {
        return "حساب: ACC-TEST-002 - Customer Two\n"
            . "معرّف الطرفية: UT456DEF\n"
            . "الرقم التسلسلي: KIT-BBBB-2\n"
            . "رقم الطبق: SN-BBBB-2\n"
            . "الاشتراك: شهري\n"
            . "موقوف: لا\n"
            . "إيقاف مؤقت: لا\n"
            . "حساب الفوترة: BILL-2\n";
    }

    private function fixtureTwoRecords(): string
    {
        return $this->fixtureRecordOne() . "\n" . $this->fixtureRecordTwo();
    }
}
