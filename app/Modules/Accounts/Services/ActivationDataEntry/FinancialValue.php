<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Modules\Accounts\ValueObjects\MoneyCents;
use InvalidArgumentException;

/**
 * The amount a `FINANCIAL_STATUS` line carries, and nothing else from it.
 *
 * Two shapes are read, and each is read whole:
 *
 *     130                          ->  130.00   the unified extension, today
 *     65.00                        ->   65.00
 *     التجوال - غير محدود - 95 EUR  ->   95.00   historic provider blocks
 *
 * ## The bare amount is what the extension sends now
 *
 * The unified extension decides LEVANT's internal amount by the plan's IDENTITY
 * — Roam Unlimited is 130 and Roam 100GB is 65 whatever the provider charges
 * this month — and writes it as a bare number. This used to require a currency
 * and refused every one of those blocks with `financial_value_unreadable`, so
 * the Telegram path could not accept a single report from the current
 * extension. A line that is a number and nothing else is that amount.
 *
 * ## The historic shape stays anchored at the end
 *
 * A plan description can contain digits of its own — a data allowance, a
 * speed, a term — so in a descriptive line the amount is the FINAL
 * amount-and-currency pair, never the first number: `100 GB - 45 EUR` is 45.
 * The three-letter code is what anchors it; without one, `100` and `45` are
 * two numbers with nothing to choose between them. A descriptive line with a
 * number but no currency is therefore refused rather than guessed — `Roam
 * Unlimited 130` is not read as 130, because nothing says the 130 is money.
 *
 * ## Nothing partial, and no float
 *
 * A line with no readable amount throws, and the caller abandons the whole
 * message: storing the other fields and leaving the money null would give an
 * account that looks fully entered and is not. The canonical two-decimal form
 * is produced by `MoneyCents`' string arithmetic, so `130`, `130.0` and
 * `130.00` are one value in the column and in every comparison against it.
 */
final readonly class FinancialValue
{
    public const ERR_UNREADABLE = 'financial_value_unreadable';

    /** The whole line is an amount: digits, and at most two decimals. */
    private const BARE = '/^(?<amount>\d{1,9}(?:[.,]\d{1,2})?)$/u';

    /**
     * The final amount-and-currency pair of a descriptive line. The currency
     * is ISO-like — three letters — and deliberately not a list of known ones:
     * refusing `SYP` because nobody wrote it down would make a correct message
     * unprocessable. It anchors the amount and is then discarded, because the
     * account financial value has no currency to store it in.
     */
    private const WITH_CURRENCY = '/(?<amount>\d{1,9}(?:[.,]\d{1,2})?)\s*(?<currency>[A-Za-z]{3})\s*$/u';

    private function __construct(
        public string $amount,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public static function fromLine(string $line): self
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $line) ?? '');

        if (preg_match(self::BARE, $normalized, $matches) !== 1
            && preg_match(self::WITH_CURRENCY, $normalized, $matches) !== 1) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        // A decimal comma is how the amount arrives from several European
        // locales, and `95,50` is ninety-five and a half — not two values.
        $amount = str_replace(',', '.', $matches['amount']);

        return new self(MoneyCents::toDecimalString(MoneyCents::fromDecimalString($amount)));
    }
}
