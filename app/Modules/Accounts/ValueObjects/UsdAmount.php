<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;

/**
 * A supplier amount: a whole number of US dollars.
 *
 * ## The wire contract is integer syntax
 *
 * `115`, `1`, `999`. Not `115.5`, and deliberately not `115.00` either.
 *
 * Accepting both spellings would mean the API had two ways to say one number,
 * and every consumer would have to decide which one it emits. Refusing the
 * decimal spelling outright makes the contract a single shape that a test can
 * state in one line — and the owner's rule is that these amounts are whole
 * dollars, so the decimal point is never carrying information.
 *
 * ## Storage keeps two decimal places, and that is not a contradiction
 *
 * `provider_billing_entries.amount_usd` stays `DECIMAL(12,2)` and stores
 * `115.00`. Narrowing the column would be a migration whose only effect is to
 * make a future half-dollar impossible to represent — which is a product
 * decision, not a schema one, and this class is where it is enforced. Reads
 * therefore keep returning `"115.00"`, one money format across the feature.
 *
 * ## No floats, ever
 *
 * Parsing is string arithmetic: the integer is read with `intval` off a string
 * the regex has already proved is all digits. `(float) "115"` would be exact
 * too, but the moment somebody adds a hundred of them it stops being, and the
 * habit is what matters in a ledger.
 */
final readonly class UsdAmount
{
    public const ERR_INVALID = 'invalid_amount_usd';

    /**
     * Integer syntax, one to six digits.
     *
     * Six is a hard ceiling roughly four orders of magnitude above any real
     * invoice line. It exists to stop a slipped keyboard, not to bound the
     * business — see `accounts.provider_billing.amount_max_dollars`.
     */
    private const PATTERN = '/^\d{1,6}$/';

    private function __construct(public int $dollars) {}

    /**
     * @throws InvalidArgumentException ERR_INVALID
     */
    public static function parse(mixed $raw, ?int $maxDollars = null): self
    {
        return self::tryParse($raw, $maxDollars) ?? throw new InvalidArgumentException(self::ERR_INVALID);
    }

    public static function tryParse(mixed $raw, ?int $maxDollars = null): ?self
    {
        // A number that arrived as JSON `115` rather than `"115"` is the same
        // amount; a float is not, because `115.0` and `115.5` are the same PHP
        // type and only one of them is a whole dollar.
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (! is_string($raw) || preg_match(self::PATTERN, $raw) !== 1) {
            return null;
        }

        $dollars = (int) $raw;
        $max = $maxDollars ?? (int) config('accounts.provider_billing.amount_max_dollars', 999999);

        // Zero is well-formed and is not a cost. Refusing it here rather than in
        // a validation rule means every writer inherits the refusal.
        if ($dollars < 1 || $dollars > $max) {
            return null;
        }

        return new self($dollars);
    }

    /** The shape the column stores and every read returns: `115.00`. */
    public function forStorage(): string
    {
        return $this->dollars.'.00';
    }

    public function cents(): int
    {
        return $this->dollars * 100;
    }
}
