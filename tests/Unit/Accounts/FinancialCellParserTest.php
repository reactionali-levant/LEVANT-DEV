<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\SmartImport\Workbook\FinancialCellParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The money column, which is one column, two fields, and free text.
 *
 * The parser began as a port of `LeventFinancial.bas` and accepted only a bare
 * amount beside a currency. The estate's real cells turned out to describe the
 * package as well as price it — `التجوال - 100 غيغابايت - 45 EUR` — and every
 * one of those was blocked as an invalid amount.
 *
 * So descriptive text is now allowed *around* the money, and the rule that
 * makes that safe is that the money still has to be unambiguous: exactly one
 * amount standing next to exactly one currency. `100 غيغابايت` is a capacity
 * and never becomes a price, because it has no currency beside it.
 *
 * The strict formats are unchanged and are asserted here alongside the new
 * ones, because "we relaxed the parser" is exactly the change that quietly
 * breaks the formats that already worked.
 */
final class FinancialCellParserTest extends TestCase
{
    private FinancialCellParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new FinancialCellParser;
    }

    // ---- the formats that already worked, unchanged -------------------------

    /**
     * Legacy cells still read, and their currency is discarded.
     *
     * These used to return an amount AND a currency. Currency was removed from
     * the account financial value, so the same cells parse to the amount alone
     * — refusing files already in circulation would strand real workbooks for
     * no gain.
     */
    #[DataProvider('structuredFormats')]
    public function test_the_legacy_formats_still_read_and_lose_their_currency(string $cell, string $amount): void
    {
        $this->assertSame($amount, $this->parser->parse($cell, ''));
    }

    /** @return iterable<string,array{string,string}> */
    public static function structuredFormats(): iterable
    {
        yield 'symbol suffix' => ['130$', '130.00'];
        yield 'symbol prefix' => ['$130', '130.00'];
        yield 'code suffix' => ['130 USD', '130.00'];
        yield 'code prefix' => ['USD 130', '130.00'];
        yield 'euro symbol' => ['100€', '100.00'];
        yield 'lira symbol' => ['250₺', '250.00'];
        yield 'riyal reversed' => ['س.ر 500', '500.00'];
        yield 'decimal comma' => ['130,50 EUR', '130.50'];
        yield 'decimal dot' => ['130.50$', '130.50'];
    }

    /**
     * The plain cell, which is now the ordinary one.
     *
     * Replaces `test_a_bare_number_takes_its_currency_from_the_cell_format` and
     * `test_a_bare_number_with_no_currency_format_is_still_refused`. Between
     * them those two said a number was only readable if its cell FORMAT
     * declared a currency — which is precisely why a workbook of plain 65s
     * could not be imported. Nothing about the value was ever unreadable.
     */
    #[DataProvider('plainNumbers')]
    public function test_a_plain_number_needs_no_currency_at_all(mixed $value, string $format, string $expected): void
    {
        $this->assertSame($expected, $this->parser->parse($value, $format));
    }

    /** @return iterable<string,array{mixed,string,string}> */
    public static function plainNumbers(): iterable
    {
        yield 'integer, no format' => [65, 'General', '65.00'];
        yield 'integer, currency format' => [130, '[$$-409]#,##0.00', '130.00'];
        yield 'float' => [95.5, 'General', '95.50'];
        yield 'text integer' => ['65', '', '65.00'];
        yield 'text decimal' => ['95.50', '', '95.50'];
        yield 'text decimal comma' => ['95,50', '', '95.50'];
        yield 'arabic digits' => ['٦٥', '', '65.00'];
        yield 'padded' => ['  130  ', '', '130.00'];
    }

    public function test_a_blank_cell_is_a_deliberate_clear_and_not_an_error(): void
    {
        $this->assertNull($this->parser->parse(null, ''));
        $this->assertNull($this->parser->parse('', ''));
        $this->assertNull($this->parser->parse('   ', ''));
    }

    // ---- the free-text cells the owner identified ---------------------------

    #[DataProvider('descriptiveCells')]
    public function test_descriptive_text_around_one_amount_is_accepted(string $cell, string $amount): void
    {
        $this->assertSame($amount, $this->parser->parse($cell, ''));
    }

    /** @return iterable<string,array{string,string}> */
    public static function descriptiveCells(): iterable
    {
        // The three the owner named, verbatim.
        yield 'standby' => ['وضع الاستعداد - 10 EUR', '10.00'];
        yield 'roaming with capacity' => ['التجوال - 100 غيغابايت - 45 EUR', '45.00'];
        yield 'roaming unlimited' => ['التجوال - غير محدود - 95 EUR', '95.00'];

        // English description, one amount.
        yield 'english prefix' => ['Standby package - 10 EUR', '10.00'];
        yield 'english suffix' => ['45 EUR monthly plan', '45.00'];

        // Unrelated numbers on both sides of the one monetary pair.
        yield 'numbers either side' => ['باقة 3 أشهر - 45 EUR - 100 غيغابايت', '45.00'];

        // A symbol rather than a code, inside description.
        yield 'symbol in description' => ['وضع الاستعداد - 10$', '10.00'];

        // Decimals survive the scan.
        yield 'descriptive decimal' => ['التجوال - 45,50 EUR', '45.50'];
    }

    /**
     * The capacity is not the price.
     *
     * The single most important assertion in this file: `100 غيغابايت` sits
     * before the money and must never be mistaken for it. If the scanner ever
     * starts taking the first number it sees, this fails.
     */
    public function test_a_capacity_is_never_read_as_the_amount(): void
    {
        $parsed = $this->parser->parse('التجوال - 100 غيغابايت - 45 EUR', '');

        $this->assertSame('45.00', $parsed);
        $this->assertNotSame('100.00', $parsed);
    }

    /**
     * The refusal this loosening gave up, recorded rather than deleted.
     *
     * `approximately $130` was refused on purpose: the word says the amount is
     * uncertain and the stored number will not. It cannot be kept, because
     * `وضع الاستعداد - 10 EUR` is structurally the same cell and the owner
     * requires it. Separating them needs a dictionary of hedging words.
     *
     * Asserted so the change is a decision on the record — if somebody later
     * restores the strict behaviour, this fails and says why it was traded.
     */
    public function test_a_hedged_amount_is_now_accepted_which_it_previously_was_not(): void
    {
        $this->assertSame(
            '130.00',
            $this->parser->parse('approximately $130', ''),
        );
    }

    // ---- what stays refused -------------------------------------------------

    #[DataProvider('refusedCells')]
    public function test_unresolvable_cells_are_refused(string $cell, string $code): void
    {
        try {
            $this->parser->parse($cell, '');
            $this->fail("[{$cell}] was accepted; expected {$code}");
        } catch (InvalidArgumentException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function refusedCells(): iterable
    {
        // Two monetary pairs. Which one is the price is not the parser's guess
        // to make.
        yield 'two amounts' => ['التجوال - 45 EUR - 95 USD', 'financial_value_ambiguous'];
        yield 'two amounts same currency' => ['45 EUR - 95 EUR', 'financial_value_ambiguous'];

        /*
         * No amount can be identified. These used to report
         * `financial_currency_unrecognised`; that code went with the currency
         * field, because telling an operator to add a currency would send them
         * to fix something this column no longer has. They now report a missing
         * AMOUNT, which is what is actually wrong with the cell.
         */
        yield 'description only' => ['التجوال - غير محدود', 'financial_amount_missing'];
        yield 'garbage after number' => ['130 garbage', 'financial_amount_missing'];
        yield 'question marks' => ['130 ???', 'financial_amount_missing'];
        yield 'currency alone' => ['EUR', 'financial_amount_missing'];

        /*
         * The honest cost of removing currency, recorded as a decision.
         *
         * `التجوال - 100 غيغابايت` has a number in it and no marker beside
         * it. While currency existed, adjacency told a capacity from a price;
         * with no marker there is nothing to distinguish them, so the cell is
         * refused rather than guessed at. Reading it as 100 would file a
         * capacity as money, which is the defect this parser exists to prevent.
         */
        yield 'bare number inside description' => ['التجوال - 100 غيغابايت', 'financial_amount_missing'];

        // A thousands separator became a second dot. Still refused rather than
        // reinterpreted.
        yield 'thousands separator' => ['1,234.50 USD', 'financial_amount_invalid'];

        // Three decimals. Refused rather than rounded — unchanged rule.
        yield 'three decimals' => ['130.567 USD', 'financial_amount_invalid'];
    }

    /**
     * Every code this class can throw is declared.
     *
     * The frontend translates a blocked reason from a map, so an undeclared
     * code reaches an operator as "unknown reason". The new ambiguity code is
     * the one at risk here.
     */
    public function test_every_thrown_code_is_declared(): void
    {
        $this->assertContains('financial_value_ambiguous', FinancialCellParser::ERROR_CODES);

        // The ambiguity refusal needs a sentence of its own: it is the one an
        // operator can act on ("leave one amount"), and the fallback sentence
        // says only that the cell was not understood. `financial_value_unreadable`
        // deliberately keeps the fallback — it is the "not a string or a number"
        // case, where there is nothing more specific to say.
        $this->assertNotSame(
            FinancialCellParser::messageFor('financial_value_unreadable'),
            FinancialCellParser::messageFor('financial_value_ambiguous'),
        );

        foreach (FinancialCellParser::ERROR_CODES as $code) {
            $this->assertNotSame('', FinancialCellParser::messageFor($code), "[{$code}] has no message");
        }
    }
}
