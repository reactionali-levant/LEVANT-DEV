<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * What LEVANT bills a classification for one supplier payment.
 *
 * `provider_billing_entries.amount_usd` is what the SUPPLIER charged us. The
 * invoice column «القيمة المستحقة» is a different number — what the customer
 * owes — and Finance has approved this mapping:
 *
 *   the account is free (مجاني)                  -> 0
 *   exactly 55                                   -> 65
 *   below 55, and the ACCOUNT's own price is 65  -> 65
 *   below 120                                    -> 130
 *   120 or above                                 -> the supplier cost + 25%
 *
 * The branches are ordered, and the order IS the rule. Free outranks
 * everything; the two 65 branches outrank the markup; the flat 130 is what is
 * left below the threshold.
 *
 * ## Free is a branch here rather than a caller's `if`
 *
 * `InvoicePopulation` knows which accounts are free, so it could have priced
 * them itself and skipped this class. It does not, for one reason: "free beats
 * the 65 rule" is a precedence statement, and precedence belongs where the other
 * branches are. Split across two files it becomes a rule nobody can read in one
 * place, and the flag is a REQUIRED parameter so a future caller cannot reach
 * the pricing branches without having answered the question.
 *
 * The free device is still a real invoice row — this is 0.00 owed, not an
 * absence. Only the ledger says what the supplier charged, and this says what
 * the customer owes; that they disagree on a free device is the point.
 *
 * ## The 120 boundary is `< 120` versus `>= 120`
 *
 * Finance's wording was "119 and below = 130, 120 and above = +25%", which is a
 * statement about whole dollars and says nothing about 119.99. The continuous
 * form is implemented instead, so every representable amount has exactly one
 * answer and the boundary cannot be argued about later.
 *
 * ## `legacyContract()` exists because a POLICY change is invisible to a diff
 *
 * A period invoiced before the markup shipped holds a row at 150.00 rendered as
 * 130.00. Nothing about that row's raw facts changes when this code deploys —
 * the supplier amount, the payment day, the account, the classification are all
 * exactly as they were — so both fingerprints would match, `InvoiceDiff` would
 * report an empty diff, and Finance would go on downloading a document the
 * current contract says is wrong by 57.50.
 *
 * The fix is to hash what the pricing rules DERIVE, not only what they consume,
 * and to do it without invalidating the rows whose derived price did not move.
 * `legacyContract()` is the frozen pre-2026-09-19 rule, kept so the two can be
 * compared: `InvoicePopulation` appends a derived-price component to the billing
 * fingerprint exactly when the two disagree. A row below 120, or under either 65
 * branch, prices identically under both and keeps its stored hash byte for byte.
 *
 * It is a reimplementation and that is deliberate. The alternative is a boolean
 * saying "policy v2", which would stop tracking the rendered value the moment
 * the markup rate changed again. This one cannot drift from what it describes,
 * because it describes a contract that is finished: it will never take another
 * branch. It can be deleted once no batch generated before the markup remains.
 *
 * ## The amount stays numeric; its current commercial meaning is USD
 *
 * The 65 rule used to require `financial_value_currency` to be USD, because a
 * stored `65` could have been 65 TRY and billing a lira price as sixty-five
 * dollars would have halved what a classification owed.
 *
 * The account field still stores a plain numeric amount. The owner explicitly
 * confirmed on 2026-10-28 that the existing LEVANT 65 / 130 commercial values
 * are USD; this is now a business ruling, not a currency guessed from the
 * supplier's charge. It does not authorize changing historical invoices,
 * transactions or records, and dynamic price snapshots keep currency in their
 * separate catalog field.
 *
 * ## Integer cents, never floats
 *
 * Every comparison and the markup itself go through integers. The inputs are
 * decimal STRINGS whose spelling differs per driver — SQLite hands back `55`
 * where MySQL hands back `55.00` for the same stored value — and a float
 * comparison of money is how a boundary rule stops holding exactly at the
 * boundary. `markedUp()` says why the multiplication is integral too.
 *
 * ## The supplier amount is NOT NULLABLE, and that is a contract not a habit
 *
 * `provider_billing_entries.amount_usd` is `decimal(12,2)` with no `nullable()`,
 * so the ledger cannot produce a row without one. The parameter was nullable
 * anyway, and `MoneyCents::fromDecimalString(null)` canonicalises to zero — so a
 * null would have been read as 0 cents, which is `< 55`, which means an account
 * priced at 65 could reach the second branch and bill 65 on a payment whose
 * amount nobody knew. Tightening the type is the fix rather than inventing a
 * meaning for a value the database cannot store: there is no business answer to
 * "what does an unknown supplier cost bill at", and a guess of 65 is the
 * expensive direction to guess in.
 */
final readonly class CustomerDueAmount
{
    /** The supplier cost that maps to the reduced price, in cents. */
    private const SUPPLIER_REDUCED_CENTS = 5500;

    /** The account price that rescues a sub-55 row, in cents. */
    private const ACCOUNT_REDUCED_CENTS = 6500;

    /** At and above this supplier cost the customer pays cost + 25%. */
    private const MARKUP_THRESHOLD_CENTS = 12000;

    private const DUE_REDUCED_CENTS = 6500;

    private const DUE_FLAT_CENTS = 13000;

    /**
     * The largest minor amount `forSupplierRatio()` will price, so the integer
     * math cannot overflow. Its widest product is `2 * A * S` (the A < B
     * branch); at this bound that is 2e16, far under `PHP_INT_MAX` (~9.2e18),
     * with room to spare for the `+ 100 * B` term. $1,000,000.00 is itself far
     * above any supplier payment or plan price the business writes — amounts are
     * whole dollars and `UsdAmount` already caps capture — so a value past it is
     * a data error, refused rather than silently overflowed into a wrong due.
     *
     * Public so `InvoicePopulation` can refuse an over-bound row AS A NAMED
     * rejection (whole ZIP, account named) before this method would throw — the
     * throw below stays as defence in depth for a direct caller.
     */
    public const MAX_RATIO_MINOR = 100_000_000;

    private function __construct(public int $cents) {}

    /**
     * @param  string  $supplierAmountUsd  `provider_billing_entries.amount_usd`, NOT NULL in schema
     * @param  string|null  $accountFinancialValue  `starlink_accounts.financial_value_amount`,
     *                                              a plain number with no currency beside it
     * @param  bool  $accountIsFree  the RESOLVED account's financial status is مجاني.
     *                               Required, not defaulted: a caller that has
     *                               not answered this must not be able to price
     *                               a row by omission.
     */
    public static function forEntry(
        string $supplierAmountUsd,
        ?string $accountFinancialValue,
        bool $accountIsFree,
    ): self {
        // First, and unconditionally. A free device owes nothing whatever the
        // supplier was charged and whatever the account is priced at.
        if ($accountIsFree) {
            return new self(0);
        }

        $supplier = MoneyCents::fromDecimalString($supplierAmountUsd);

        // At exactly 55 the account's own price is not consulted at all.
        if ($supplier === self::SUPPLIER_REDUCED_CENTS) {
            return new self(self::DUE_REDUCED_CENTS);
        }

        if ($supplier < self::SUPPLIER_REDUCED_CENTS && self::accountPricedAtSixtyFive($accountFinancialValue)) {
            return new self(self::DUE_REDUCED_CENTS);
        }

        if ($supplier < self::MARKUP_THRESHOLD_CENTS) {
            return new self(self::DUE_FLAT_CENTS);
        }

        return new self(self::markedUp($supplier));
    }

    /** Apply a frozen dynamic selling price while preserving the free override. */
    public static function forCommercialEntry(int $frozenCustomerPriceCents, bool $accountIsFree): self
    {
        return new self($accountIsFree ? 0 : $frozenCustomerPriceCents);
    }

    /**
     * The supplier-ratio contract: what the customer owes from the supplier's
     * charge A, the plan's regular supplier baseline B and our selling price S.
     *
     * Owner-approved 2026-11-06; the month-end invoice uses it in place of the
     * fixed 55/65/120/130 tiers for every NEW batch. The branches are
     * B-relative, so the same supplier charge bills differently per plan — that
     * is the point: B is the plan's regular supplier price, A below it is a
     * discount passed proportionally to the customer, and A above it is an
     * excess the customer pays with a 25% markup ON THE EXCESS ONLY.
     *
     *   free device   -> 0                (unconditional, as everywhere)
     *   A = 0         -> 0                (a real zero charge owes nothing)
     *   A < B         -> (A / B) x S
     *   A = B         -> S
     *   A > B         -> S + 1.25 x (A - B)
     *
     * ## Exact integers, one rounding, to the whole dollar
     *
     * The owner's rule is: round the FINAL amount to the nearest whole US
     * dollar, half up, and do NOT round the ratio or any intermediate value. So
     * every branch builds the exact value as a rational in integer cents and
     * rounds ONCE at the end to whole dollars — never a float, never an
     * intermediate round. `round(n/d)` half-up on non-negative integers is
     * `intdiv(2n + d, 2d)` (add half the divisor, then truncate), and each
     * branch is that identity over its own n and d:
     *
     *   A < B : floor((2*A*S + 100*B) / (200*B))      // round( A*S / (100*B) )
     *   A = B : floor((2*S + 100) / 200)              // round( S / 100 )
     *   A > B : floor((8*S + 10*(A-B) + 400) / 800)   // round( (S + 5(A-B)/4) / 100 )
     *
     * The markup is x5 /4, exact in integers, so 1.25*(A-B) never creates a
     * fraction of a cent a float would. The result is a whole number of dollars
     * held as cents (a multiple of 100), so `toDecimalString()` renders `.00`.
     *
     * ## Inputs are cents; the preconditions are the validator's job
     *
     * A, B and S arrive as integer minor units (USD cents): A is
     * `provider_billing_entries.amount_usd` parsed by `MoneyCents`, B the
     * plan/configuration `supplier_price_minor`, S the `sell_price_minor` /
     * `final_sell_price_minor`. `InvoicePopulation` refuses the whole export
     * before pricing when B is missing or <= 0, S is missing, or A is missing or
     * negative, so a row only reaches here with a usable B > 0. The guard below
     * is defence in depth, never a silent re-pricing of a bad input.
     */
    public static function forSupplierRatio(
        int $supplierAmountCents,
        int $supplierBaselineCents,
        int $sellPriceCents,
        bool $accountIsFree,
    ): self {
        if ($accountIsFree) {
            return new self(0);
        }

        // A real zero charge owes nothing, whatever the plan is priced at.
        if ($supplierAmountCents === 0) {
            return new self(0);
        }

        // Never reached with a bad input — InvoicePopulation refuses the ZIP
        // first — but a direct caller must not price a row by dividing by a
        // baseline that is zero or absent, or off a negative amount.
        if ($supplierBaselineCents <= 0 || $sellPriceCents < 0 || $supplierAmountCents < 0) {
            throw new \InvalidArgumentException('supplier_ratio_requires_positive_baseline');
        }

        // Enforced overflow bound: keeps `2 * A * S` well inside a 64-bit int.
        if ($supplierAmountCents > self::MAX_RATIO_MINOR
            || $supplierBaselineCents > self::MAX_RATIO_MINOR
            || $sellPriceCents > self::MAX_RATIO_MINOR) {
            throw new \InvalidArgumentException('supplier_ratio_amount_exceeds_safe_bound');
        }

        $dollars = match (true) {
            $supplierAmountCents < $supplierBaselineCents => intdiv(
                2 * $supplierAmountCents * $sellPriceCents + 100 * $supplierBaselineCents,
                200 * $supplierBaselineCents,
            ),
            $supplierAmountCents === $supplierBaselineCents => intdiv(2 * $sellPriceCents + 100, 200),
            default => intdiv(8 * $sellPriceCents + 10 * ($supplierAmountCents - $supplierBaselineCents) + 400, 800),
        };

        return new self($dollars * 100);
    }

    /** Reuse the amount already written into an earlier invoice item. */
    public static function fromFrozenInvoiceItem(string $customerDueUsd): self
    {
        return new self(MoneyCents::fromDecimalString($customerDueUsd));
    }

    /**
     * What the contract in force before the markup would have billed.
     *
     * FROZEN. A verbatim transcription of `forEntry()` as it stood at
     * `52da132`, kept for one purpose: deciding whether this deployment changed
     * what a row renders as. It takes no free flag because the contract it
     * describes had none — a free device was dropped from the population
     * entirely and never reached a price at all.
     *
     * Do not add branches here. A new pricing rule belongs in `forEntry()`; if
     * this one changes, it stops being a record of what was invoiced and the
     * comparison it exists for becomes meaningless.
     *
     * `CustomerDueAmountTest` pins every branch of it against the hard-coded
     * numbers the old tests asserted.
     */
    public static function legacyContract(
        string $supplierAmountUsd,
        ?string $accountFinancialValue,
    ): self {
        $supplier = MoneyCents::fromDecimalString($supplierAmountUsd);

        if ($supplier === self::SUPPLIER_REDUCED_CENTS) {
            return new self(self::DUE_REDUCED_CENTS);
        }

        if ($supplier < self::SUPPLIER_REDUCED_CENTS && self::accountPricedAtSixtyFive($accountFinancialValue)) {
            return new self(self::DUE_REDUCED_CENTS);
        }

        return new self(self::DUE_FLAT_CENTS);
    }

    /**
     * The derived price to hash, or null when the row prices as it always did.
     *
     * Null is the compatibility case and is the common one: every supplier cost
     * below 120 and both 65 branches render exactly what they rendered before,
     * so their billing fingerprint keeps the three legacy parts and nothing is
     * appended. Their stored hashes still match and no revision is minted by
     * this deployment.
     *
     * A non-null answer is a row the markup repriced. It carries the CENTS
     * rather than a marker saying "v2", so that a later change to the markup —
     * a different rate, a different threshold — moves the fingerprint with the
     * rendered value instead of leaving a flag that already said "v2" and says
     * nothing new.
     *
     * Free-ness is deliberately not consulted. This is the price the SUPPLIER
     * COST maps to, which is a supplier-side fact and belongs in the billing
     * hash; the free override is an account fact and is carried by the
     * master-data hash. Between them no rendered value can change unobserved,
     * and a device crossing into مجاني is reported as what it is — somebody
     * edited the account — rather than as a conversation with the supplier.
     * (Only for a row no revision has issued yet: an issued row keeps the
     * bucket it was issued in, owner 2026-10-31 — `InvoicePopulation`.)
     */
    public static function repricedCents(
        string $supplierAmountUsd,
        ?string $accountFinancialValue,
    ): ?int {
        $current = self::forEntry($supplierAmountUsd, $accountFinancialValue, false)->cents;
        $legacy = self::legacyContract($supplierAmountUsd, $accountFinancialValue)->cents;

        return $current === $legacy ? null : $current;
    }

    /** Two decimal places, the one money spelling this feature emits. */
    public function toDecimalString(): string
    {
        return MoneyCents::toDecimalString($this->cents);
    }

    /**
     * Cost plus 25%, in whole cents.
     *
     * ## Why `× 5 ÷ 4` and not `× 1.25`
     *
     * `(int) round($cents * 1.25)` creates a float, which is the one thing every
     * money path in this module refuses to do. `× 5` is exact in integers and
     * `÷ 4` is the only division, so the arithmetic is auditable end to end.
     *
     * ## The half-cent, and where the rule came from
     *
     * `$cents * 5` is divisible by 4 exactly when `$cents` is, so any supplier
     * amount whose cents are not a multiple of 4 produces a fraction of a cent —
     * 120.01 marks up to 150.0125.
     *
     * The repository had no convention for that. `MoneyCents` only ever adds and
     * multiplies by integer counts and never divides, and the
     * `number_format((float) …, 2)` sites reformat a value already stored at two
     * places rather than derive a new one. So it was put to the owner rather
     * than guessed, and the approved answer is ROUND HALF UP to the nearest
     * cent: the commercial convention, and the one a person doing this by hand
     * applies.
     *
     * `intdiv($product + 2, 4)` is that, in integers. Adding half the divisor
     * before truncating rounds `.25` and `.5` and `.75` the way half-up
     * requires, and creates no float to round.
     *
     * It is currently unreachable in production and is implemented anyway.
     * `UsdAmount` accepts integer dollars only, on capture and on both
     * correction paths, so every stored amount is a multiple of 100 cents and
     * therefore of 4 — the markup is exact for every amount the system can write
     * today. The day the product allows a half-dollar, this is already decided
     * instead of being discovered in an invoice.
     *
     * Half-up rounds away from zero, so this is written for the non-negative
     * amounts the branch can receive: it is reached only above 120.00, and
     * `UsdAmount` refuses anything below 1 dollar.
     */
    private static function markedUp(int $cents): int
    {
        return intdiv($cents * 5 + 2, 4);
    }

    /**
     * A null amount is not zero.
     *
     * An account nobody has priced must fall to the standard rate rather than
     * inherit one from a missing value — `MoneyCents::fromDecimalString(null)`
     * canonicalises to zero cents, which is `< 65`, and a silent zero would
     * quietly bill the reduced rate on an account with no price at all.
     */
    private static function accountPricedAtSixtyFive(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return MoneyCents::fromDecimalString($value) === self::ACCOUNT_REDUCED_CENTS;
    }
}
