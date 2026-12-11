<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Modules\Accounts\ValueObjects\UsdAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The money primitives, exercised where they are defined.
 *
 * The HTTP tests prove the contract reaches the wire; these prove the rule
 * itself, including the inputs a middleware would normalise before an endpoint
 * could ever see them.
 */
final class UsdAmountTest extends TestCase
{
    /** @return list<array{0:mixed,1:int}> */
    public static function acceptable(): array
    {
        return [['115', 115], ['1', 1], ['999', 999], [115, 115], ['999999', 999999]];
    }

    #[DataProvider('acceptable')]
    public function test_accepts_whole_positive_dollars(mixed $raw, int $expected): void
    {
        $amount = UsdAmount::tryParse($raw);

        $this->assertNotNull($amount);
        $this->assertSame($expected, $amount->dollars);
    }

    /** @return list<array{0:mixed}> */
    public static function unacceptable(): array
    {
        return [
            ['0'], ['-1'], ['115.5'], ['115.00'], ['0.01'], ['1e5'], ['0x1A'], ['abc'], [''],
            [' 115'], ['115 '], ['+115'], ['１１５'], [null], [true], [115.0], [115.5], [[115]],
            // Past the six-digit ceiling.
            ['1000000'], ['999999999'],
        ];
    }

    #[DataProvider('unacceptable')]
    public function test_refuses_everything_that_is_not_whole_positive_dollars(mixed $raw): void
    {
        $this->assertNull(UsdAmount::tryParse($raw));
    }

    /**
     * `115.0` is refused even though it is arithmetically whole.
     *
     * A float has no whole-dollar syntax to check: `115.0` and `115.5` are the
     * same PHP type, and accepting one means deciding what to do with the other
     * at a place that has already lost the caller's spelling.
     */
    public function test_a_float_is_refused_whatever_its_value(): void
    {
        $this->assertNull(UsdAmount::tryParse(115.0));
        $this->assertNull(UsdAmount::tryParse(115.5));
    }

    public function test_storage_form_carries_the_columns_scale(): void
    {
        $this->assertSame('115.00', UsdAmount::parse('115')->forStorage());
        $this->assertSame('1.00', UsdAmount::parse('1')->forStorage());
        $this->assertSame(11500, UsdAmount::parse('115')->cents());
    }

    public function test_the_ceiling_is_configurable(): void
    {
        $this->assertNotNull(UsdAmount::tryParse('500', 500));
        $this->assertNull(UsdAmount::tryParse('501', 500));
    }

    // ---- MoneyCents ---------------------------------------------------------

    /** @return list<array{0:?string,1:int}> */
    public static function decimals(): array
    {
        return [
            ['115.00', 11500], ['115', 11500], ['0.01', 1], ['0.05', 5], ['0.5', 50],
            ['11500.00', 1150000], ['-115.00', -11500], [null, 0], ['', 0],
            // Three places cannot reach a DECIMAL(12,2) column; truncating is
            // describing the column rather than inventing a rounding rule.
            ['115.999', 11599],
        ];
    }

    #[DataProvider('decimals')]
    public function test_cents_are_read_off_the_string_without_a_float(?string $stored, int $expected): void
    {
        $this->assertSame($expected, MoneyCents::fromDecimalString($stored));
    }

    public function test_cents_round_trip(): void
    {
        foreach ([0, 1, 5, 11500, 1150000, -11500] as $cents) {
            $this->assertSame($cents, MoneyCents::fromDecimalString(MoneyCents::toDecimalString($cents)));
        }
    }

    /**
     * The reason this class exists, stated as an assertion.
     *
     * A hundred and one $0.10 amounts added as floats do not come to $10.10.
     * Added as integer cents they do, on every driver and every platform.
     */
    public function test_integer_cents_add_up_where_floats_do_not(): void
    {
        $float = 0.0;
        $cents = 0;
        for ($i = 0; $i < 101; $i++) {
            $float += 0.10;
            $cents += MoneyCents::fromDecimalString('0.10');
        }

        $this->assertSame('10.10', MoneyCents::toDecimalString($cents));

        /*
         * Compared as a NUMBER, not as a formatted string.
         *
         * An earlier version of this assertion compared `number_format($float,
         * 2)` and passed for the wrong reason: formatting rounds the drift away
         * at two places, so the test would have gone green with a float
         * implementation and proved nothing. The drift is real and it is
         * upstream of the formatting — which is exactly why it is dangerous.
         */
        $this->assertNotSame(10.10, $float, 'the float sum is expected to drift');
        $this->assertGreaterThan(0.0, abs($float - 10.10));
    }
}
