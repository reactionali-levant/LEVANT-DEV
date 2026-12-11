<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;

/**
 * Currency-aware conversion between a decimal money string and integer minor
 * units, by STRING manipulation only — never `(float) $x * 100`.
 *
 * `MoneyCents` is pinned to two decimals for the legacy 65/130 figures and
 * stays as it is. The dynamic catalog is multi-currency, where the number of
 * minor units per major unit differs (2 for EUR/USD, 0 for JPY/KRW, 3 for
 * KWD/BHD), so each price stores its own exponent and conversion is done here
 * against that exponent. This complements `MoneyCents`; it does not replace it.
 */
final readonly class MinorUnits
{
    /** Currencies whose minor-unit exponent is not the 2 that most use. */
    private const EXPONENT_OVERRIDES = [
        'JPY' => 0, 'KRW' => 0, 'CLP' => 0, 'ISK' => 0, 'VND' => 0, 'XOF' => 0, 'XAF' => 0,
        'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'TND' => 3, 'JOD' => 3, 'IQD' => 3,
    ];

    /** The minor-unit exponent for an ISO currency, defaulting to 2. */
    public static function exponentFor(?string $currency): int
    {
        if ($currency === null || ! preg_match('/^[A-Za-z]{3}$/', $currency)) {
            return 2;
        }

        return self::EXPONENT_OVERRIDES[strtoupper($currency)] ?? 2;
    }

    /**
     * A decimal string ('45', '45.5', '79.83', '0', '1200') to integer minor
     * units at the given exponent. Rejects malformed input and more fractional
     * digits than the exponent allows (a currency cannot carry sub-minor money).
     */
    public static function toMinor(string $decimal, int $exponent): int
    {
        if ($exponent < 0 || $exponent > 6) {
            throw new InvalidArgumentException('minor_units_bad_exponent');
        }
        $trimmed = trim($decimal);
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $trimmed, $m)) {
            throw new InvalidArgumentException('minor_units_bad_decimal');
        }
        [$sign, $whole, $frac] = [$m[1] === '-' ? -1 : 1, $m[2], $m[3] ?? ''];
        if (strlen($frac) > $exponent) {
            throw new InvalidArgumentException('minor_units_too_precise');
        }
        // The minor value is the whole part followed by `exponent` fractional
        // digits — a number with strlen($whole)+$exponent digits. int64 holds up
        // to 19 digits (9.22e18); cap the total at 18 so `(int) $whole * 10^exp`
        // never silently overflows to a float and corrupts a stored price. A real
        // money amount never approaches this; the guard is against malformed input.
        if (strlen(ltrim($whole, '0')) + $exponent > 18) {
            throw new InvalidArgumentException('minor_units_overflow');
        }
        $frac = str_pad($frac, $exponent, '0');
        $minor = (int) $whole * (10 ** $exponent) + ($frac === '' ? 0 : (int) $frac);

        return $sign * $minor;
    }

    /** Integer minor units back to a decimal string with exactly `exponent` places. */
    public static function toDecimal(int $minor, int $exponent): string
    {
        if ($exponent < 0 || $exponent > 6) {
            throw new InvalidArgumentException('minor_units_bad_exponent');
        }
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        if ($exponent === 0) {
            return $sign.$abs;
        }
        $divisor = 10 ** $exponent;

        return $sign.intdiv($abs, $divisor).'.'.str_pad((string) ($abs % $divisor), $exponent, '0', STR_PAD_LEFT);
    }
}
