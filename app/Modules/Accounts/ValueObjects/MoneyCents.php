<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * Decimal money as an integer number of cents, converted by string surgery.
 *
 * ## Why not `SUM()` and why not `(float)`
 *
 * The daily breakdown multiplies an amount by a count and adds the products.
 * Three ways to do that, and two of them are wrong here:
 *
 *  - **`SUM(amount_usd)` in the database.** Exact on MySQL, which returns
 *    DECIMAL. SQLite — the test driver — has no DECIMAL type at all and sums
 *    these as floats, so the aggregate a test asserts is not the aggregate
 *    production computes. A money test that only proves the behaviour of the
 *    driver it ran on is worth very little.
 *  - **`(float) '115.00'`.** Exact for one value and not for a hundred of them
 *    added together. `0.1 + 0.2 !== 0.3` is the whole reason the column is
 *    DECIMAL, and casting it out of DECIMAL to add it up gives the precision
 *    straight back.
 *  - **Integer cents in PHP.** Exact everywhere, identical on both drivers,
 *    and the arithmetic is `int + int`. This class.
 *
 * ## The conversion never touches a float either
 *
 * `(int) round(((float) $stored) * 100)` is the obvious one-liner and it
 * reintroduces exactly what the class exists to avoid. Splitting the string on
 * the decimal point and reading two integers costs four lines and cannot drift.
 */
final readonly class MoneyCents
{
    /**
     * Cents from a stored decimal string such as `115.00`, `0.05` or `115`.
     *
     * Tolerant on input on purpose: the column is `DECIMAL(12,2)` and different
     * drivers hand it back with different trailing zeros, so this reads what
     * any of them produce rather than insisting on one spelling.
     */
    public static function fromDecimalString(?string $stored): int
    {
        if ($stored === null) {
            return 0;
        }

        $value = trim($stored);
        $negative = str_starts_with($value, '-');
        if ($negative || str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        // Digits only. A stray character makes the part zero rather than
        // throwing, because this reads a column the database already typed.
        $whole = preg_replace('/\D/', '', $whole) ?? '';
        $fraction = preg_replace('/\D/', '', $fraction) ?? '';

        // Two places exactly: pad `5` to `50`, truncate `567` to `56`. The
        // column cannot hold a third place, so truncating is describing it.
        $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);

        $cents = ((int) $whole) * 100 + (int) $fraction;

        return $negative ? -$cents : $cents;
    }

    /** The wire and display shape: `1150000` cents becomes `11500.00`. */
    public static function toDecimalString(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
