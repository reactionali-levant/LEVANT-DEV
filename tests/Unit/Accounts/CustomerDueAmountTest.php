<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\CustomerDueAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TypeError;

/**
 * What LEVANT bills the classification, from what the supplier cost us.
 *
 * `provider_billing_entries.amount_usd` is the SUPPLIER cost. The invoice
 * column «القيمة المستحقة» is a different number — what the customer owes —
 * and the mapping between them is a three-branch business rule the owner
 * stated:
 *
 *   the account is free (مجاني)                          -> 0
 *   exactly 55                                           -> 65
 *   below 55, and the account's own financial value is 65 -> 65
 *   below 120                                            -> 130
 *   120 or above                                         -> the cost + 25%
 *
 * ## What changed, and what deliberately did not
 *
 * Finance approved a markup above 120 and a zero price for free devices. The
 * two 65 branches are untouched and are asserted below exactly as they were —
 * they have priority over the markup, and the tests that pinned them are kept
 * rather than rewritten, because the easiest way to break a preserved rule is
 * to restate it while adding a new one beside it.
 *
 * ## There is no currency condition, and there used to be
 *
 * Rule 2 once required `financial_value_currency` to be USD, because `65` in
 * the amount column could have been 65 TRY and billing that as sixty-five
 * dollars would have halved what a classification owed.
 *
 * The owner has removed currency from the account financial value entirely — it
 * is a plain number now — so the guard has nothing left to check and is gone
 * rather than defaulted. The tests that asserted it are rewritten below rather
 * than deleted, so the reason it existed survives the change.
 *
 * ## Integer cents, never floats
 *
 * Comparisons go through `MoneyCents` for the same reason every other money
 * path in this module does: the amount arrives as a decimal STRING whose
 * spelling differs per driver (`55` on SQLite, `55.00` on MySQL), and `(float)`
 * comparison of money is how a boundary rule stops holding at the boundary.
 */
final class CustomerDueAmountTest extends TestCase
{
    // ---- rule 1: exactly 55 --------------------------------------------------

    /**
     * Every spelling of fifty-five a driver can hand back is still fifty-five.
     *
     * @return list<array{0:string}>
     */
    public static function fiftyFiveSpellings(): array
    {
        return [['55'], ['55.00'], ['55.0'], ['0055.00']];
    }

    #[DataProvider('fiftyFiveSpellings')]
    public function test_a_supplier_cost_of_exactly_55_bills_65(string $supplier): void
    {
        $this->assertSame('65.00', CustomerDueAmount::forEntry($supplier, null, false)->toDecimalString());
    }

    public function test_55_bills_65_regardless_of_the_accounts_financial_value(): void
    {
        // Rule 1 is unconditional: it does not consult the account at all.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('55', '130.00', false)->toDecimalString());
        $this->assertSame('65.00', CustomerDueAmount::forEntry('55', null, false)->toDecimalString());
        $this->assertSame('65.00', CustomerDueAmount::forEntry('55', '65.00', false)->toDecimalString());
    }

    // ---- rule 2: below 55, and the account is priced at 65 -------------------

    public function test_below_55_bills_65_whatever_the_supplier_paid(): void
    {
        // The supplier side varies here; the sibling below varies the account
        // side. Rule 2 asks only that the cost is under 55 and the account is
        // priced at 65 — there is no third condition, and there is no longer a
        // currency among them.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('40', '65.00', false)->toDecimalString());
        $this->assertSame('65.00', CustomerDueAmount::forEntry('1', '65', false)->toDecimalString());
    }

    /**
     * Replaces `test_below_55_with_a_65_value_in_any_other_currency_bills_130`.
     *
     * That test fed 65 alongside TRY, EUR, SYP, null, '' and near-misses like
     * 'US' and 'USDT', and required every one of them to bill 130 — the whole
     * point being that 65 of something else is not 65 dollars.
     *
     * The account financial value no longer has a currency beside it, so there
     * is no "something else" left to distinguish: 65 is 65. The replacement
     * asserts the rule that took its place, in every spelling the amount can
     * arrive in, because the comparison is in integer cents and a driver may
     * hand back `65`, `65.0` or `65.00` for one stored value.
     */
    public function test_below_55_with_a_65_account_value_bills_65_whatever_the_spelling(): void
    {
        foreach (['65', '65.0', '65.00', ' 65.00 '] as $value) {
            $this->assertSame(
                '65.00',
                CustomerDueAmount::forEntry('40', trim($value), false)->toDecimalString(),
                "a 65 account value spelled '{$value}' did not bill 65",
            );
        }
    }

    public function test_below_55_with_no_account_value_at_all_bills_130(): void
    {
        // A null amount is not zero and not 65. An account nobody priced falls
        // to the standard rate rather than inheriting one from a missing value.
        $this->assertSame('130.00', CustomerDueAmount::forEntry('40', null, false)->toDecimalString());
    }

    public function test_below_55_with_any_other_account_value_bills_130(): void
    {
        foreach (['50.00', '64.99', '65.01', '130.00', '0.00'] as $value) {
            $this->assertSame(
                '130.00',
                CustomerDueAmount::forEntry('40', $value, false)->toDecimalString(),
                "an account value of {$value} should not have triggered the 65 rule",
            );
        }
    }

    // ---- rule 3: everything else ---------------------------------------------

    /** @return list<array{0:string}> */
    public static function costsAbove55(): array
    {
        return [['56'], ['80'], ['86'], ['100'], ['115'], ['55.01']];
    }

    /**
     * Replaces `test_a_supplier_cost_above_55_always_bills_130`.
     *
     * The assertions are identical and every value in the provider is unchanged
     * — only the NAME was wrong after Finance added the markup, because "always"
     * stopped being true at 120. All six of these are still below it, so the
     * flat 130 is still the right answer for each; the sibling below covers the
     * other side.
     *
     * Renaming rather than deleting keeps the original point: a cost above 55
     * ignores the account's own price completely.
     */
    #[DataProvider('costsAbove55')]
    public function test_a_supplier_cost_above_55_and_below_120_bills_130(string $supplier): void
    {
        // Even with the account value that would rescue a sub-55 row.
        $this->assertSame('130.00', CustomerDueAmount::forEntry($supplier, '65.00', false)->toDecimalString());
    }

    // ---- the boundary, stated once per side ----------------------------------

    public function test_the_boundary_holds_on_both_sides_of_55(): void
    {
        // 54.99 is BELOW, so the account value decides it.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('54.99', '65.00', false)->toDecimalString());
        $this->assertSame('130.00', CustomerDueAmount::forEntry('54.99', '50.00', false)->toDecimalString());

        // 55.00 is the rule-1 case; 55.01 is above and is unconditionally 130.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('55.00', '50.00', false)->toDecimalString());
        $this->assertSame('130.00', CustomerDueAmount::forEntry('55.01', '65.00', false)->toDecimalString());
    }

    // ---- the supplier amount is required ------------------------------------

    /**
     * A missing supplier amount is refused by the TYPE, not interpreted.
     *
     * `provider_billing_entries.amount_usd` is `decimal(12,2)` with no
     * `nullable()`, so the ledger cannot produce a row without one and there is
     * nothing for this object to decide.
     *
     * The parameter used to be nullable, and that was not harmless:
     * `MoneyCents::fromDecimalString(null)` canonicalises to 0 cents, 0 is
     * `< 55`, so a null amount on an account priced at 65 satisfied rule 2
     * and billed 65. An unknown supplier cost would have been charged at the
     * REDUCED rate — the expensive direction to guess in, on money.
     */
    public function test_a_null_supplier_amount_is_not_accepted_at_all(): void
    {
        $this->expectException(TypeError::class);

        // @phpstan-ignore-next-line — the point of the test is the refusal.
        CustomerDueAmount::forEntry(null, '65.00', false);
    }

    public function test_a_zero_supplier_amount_is_a_real_amount_and_still_prices_normally(): void
    {
        // The control for the case above: 0 is a VALUE, not a missing one, and
        // must keep behaving like a value. If the refusal above were achieved by
        // rejecting falsy input instead of null, this would break.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('0', '65.00', false)->toDecimalString());
        $this->assertSame('130.00', CustomerDueAmount::forEntry('0', null, false)->toDecimalString());
    }

    // ---- shape ---------------------------------------------------------------

    public function test_the_result_is_exposed_as_cents_and_as_a_two_place_string(): void
    {
        $due = CustomerDueAmount::forEntry('115', null, false);

        $this->assertSame(13000, $due->cents);
        $this->assertSame('130.00', $due->toDecimalString());
    }

    /**
     * Replaces `test_only_three_outcomes_are_reachable`.
     *
     * That test enumerated a fixed grid of inputs and required exactly
     * `['130.00', '65.00']` to come out, so that a fourth number would mean
     * somebody had added a branch without saying so. The guard is worth keeping
     * and the number is simply no longer three — `200` now bills 250.00 and a
     * free account bills 0.00, both deliberately.
     *
     * So the grid is widened to cross the new boundary and the free flag, and
     * the expected set is restated. It still fails if an unannounced outcome
     * appears.
     */
    public function test_the_reachable_outcomes_are_exactly_these(): void
    {
        $seen = [];
        foreach (['55', '40', '115', '0', '54.99', '119.99', '120', '200'] as $supplier) {
            foreach ([null, '65.00', '50.00'] as $value) {
                foreach ([false, true] as $free) {
                    $seen[CustomerDueAmount::forEntry($supplier, $value, $free)->toDecimalString()] = true;
                }
            }
        }

        // Order-independent: `ksort` compares numeric strings numerically, so
        // asserting a sorted list here would pin PHP's comparison rules rather
        // than the business rule.
        $outcomes = array_keys($seen);
        sort($outcomes, SORT_STRING);

        $this->assertSame(['0.00', '130.00', '150.00', '250.00', '65.00'], $outcomes);
    }

    // ---- the 120 boundary and the 25% markup ---------------------------------

    /**
     * Finance's approved table, transcribed.
     *
     * Their wording was "119 and below = 130, 120 and above = +25%", which is a
     * statement about whole dollars and is silent on 119.99. The continuous form
     * `< 120` versus `>= 120` is implemented instead so every representable
     * amount has exactly one answer, and both sides of that are pinned here.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function financeTable(): array
    {
        return [
            // Below the threshold: the flat price, whatever the cost.
            '70 is flat' => ['70.00', '130.00'],
            '100 is flat' => ['100.00', '130.00'],
            '119 is flat' => ['119.00', '130.00'],
            // The value the business wording could not answer.
            '119.99 is still flat' => ['119.99', '130.00'],
            // At and above the threshold: cost plus a quarter.
            '120 is the first marked-up amount' => ['120.00', '150.00'],
            '130' => ['130.00', '162.50'],
            '150' => ['150.00', '187.50'],
            '200' => ['200.00', '250.00'],
        ];
    }

    #[DataProvider('financeTable')]
    public function test_the_approved_pricing_table(string $supplier, string $expected): void
    {
        $this->assertSame($expected, CustomerDueAmount::forEntry($supplier, null, false)->toDecimalString());
    }

    public function test_the_120_boundary_is_closed_below_and_open_above(): void
    {
        // Stated once per side, in cents, so the boundary cannot drift by a cent
        // without this failing. 119.99 -> flat; 120.00 -> marked up.
        $this->assertSame(13000, CustomerDueAmount::forEntry('119.99', null, false)->cents);
        $this->assertSame(15000, CustomerDueAmount::forEntry('120.00', null, false)->cents);
    }

    public function test_the_markup_never_undercuts_the_flat_price(): void
    {
        /*
         * The property behind the threshold, and the reason 120 is where it is:
         * 120 x 1.25 is 150, which is the first marked-up amount that exceeds
         * the flat 130. A threshold set any lower would bill a MORE expensive
         * device LESS than a cheaper one — 100 would pay 130 while 110 paid
         * 137.50 is fine, but 100 paying 130 while 104 paid 130 and 105 paid
         * 131.25 is where it starts, and below 104 the markup is simply smaller
         * than the flat rate.
         *
         * So the invoice must be monotonic: a higher supplier cost never
         * produces a lower customer due. Walked across the boundary in whole
         * dollars, which is the only shape `UsdAmount` can write.
         */
        $previous = 0;
        for ($dollars = 100; $dollars <= 200; $dollars++) {
            $due = CustomerDueAmount::forEntry($dollars.'.00', null, false)->cents;

            $this->assertGreaterThanOrEqual(
                $previous,
                $due,
                "a supplier cost of {$dollars} bills less than the dollar below it",
            );
            $previous = $due;
        }
    }

    /**
     * @return list<array{0:string}>
     */
    public static function oneHundredAndTwentySpellings(): array
    {
        return [['120'], ['120.0'], ['120.00'], ['0120.00'], [' 120.00 ']];
    }

    /**
     * One stored amount is one amount, whichever driver spelled it.
     *
     * SQLite hands back `120` where MySQL hands back `120.00`, so a boundary
     * compared as text or as a float would hold on one engine and not the other
     * — and this is the boundary where 20 dollars of difference hangs on it.
     */
    #[DataProvider('oneHundredAndTwentySpellings')]
    public function test_every_spelling_of_120_prices_identically(string $supplier): void
    {
        $this->assertSame('150.00', CustomerDueAmount::forEntry(trim($supplier), null, false)->toDecimalString());
    }

    public function test_the_markup_is_exact_for_every_amount_the_system_can_write(): void
    {
        /*
         * `UsdAmount` accepts integer dollars only — on capture and on both
         * correction paths — so every stored `amount_usd` is a whole number of
         * dollars, which is a whole number of hundreds of cents, which is
         * divisible by 4. `cents x 5 / 4` is therefore exact for every amount
         * the system can produce, and no rounding happens in production at all.
         *
         * This walks the whole supported range in dollars and asserts the result
         * lands on a whole cent by reconstructing it: if a fraction were ever
         * dropped, the reconstruction would not match.
         */
        for ($dollars = 120; $dollars <= 600; $dollars++) {
            $cents = CustomerDueAmount::forEntry($dollars.'.00', null, false)->cents;

            $this->assertSame(
                $dollars * 100 * 5,
                $cents * 4,
                "a supplier cost of {$dollars} dollars did not mark up exactly",
            );
        }
    }

    /**
     * The half-cent case: round HALF UP, on the owner's ruling.
     *
     * A 25% markup is `cents x 5 / 4`, which is fractional exactly when the
     * supplier cents are not a multiple of 4. No amount the system can write is
     * such a value (see the test above), and the repository had no convention
     * for rounding a derived money value — `MoneyCents` never divides, and the
     * `number_format` sites reformat a value already stored at two places. So it
     * was put to the owner rather than guessed, and half-up is the answer.
     *
     * The case is pinned even though it is unreachable, because the column is
     * `DECIMAL(12,2)` and the day the product allows a half-dollar this is
     * already decided instead of being discovered inside an invoice.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function halfCentCases(): array
    {
        return [
            // 12001 x 5 = 60005 -> 15001.25 -> down
            '.25 of a cent rounds down' => ['120.01', '150.01'],
            // 12002 x 5 = 60010 -> 15002.5 -> the exact half, rounds UP
            'the exact half rounds up' => ['120.02', '150.03'],
            // 12003 x 5 = 60015 -> 15003.75 -> up
            '.75 of a cent rounds up' => ['120.03', '150.04'],
            // 12004 is a multiple of 4 again: exact, no rounding at all.
            'a multiple of four is exact' => ['120.04', '150.05'],
        ];
    }

    #[DataProvider('halfCentCases')]
    public function test_a_fractional_cent_rounds_half_up(string $supplier, string $expected): void
    {
        $this->assertSame($expected, CustomerDueAmount::forEntry($supplier, null, false)->toDecimalString());
    }

    public function test_the_markup_creates_no_float(): void
    {
        /*
         * A guard against the obvious regression: `(int) round($cents * 1.25)`
         * passes every case above and is wrong for large amounts, where the
         * float stops being able to represent the product exactly.
         *
         * 999999 dollars is `UsdAmount`'s own ceiling. In integers the answer is
         * exactly 124999875 cents; through a float it is not reliably that.
         */
        $this->assertSame(
            124999875,
            CustomerDueAmount::forEntry('999999.00', null, false)->cents,
        );
    }

    // ---- مجاني: zero, and it outranks every other branch ----------------------

    public function test_a_free_account_owes_nothing(): void
    {
        $this->assertSame('0.00', CustomerDueAmount::forEntry('115.00', null, true)->toDecimalString());
        $this->assertSame(0, CustomerDueAmount::forEntry('115.00', null, true)->cents);
    }

    public function test_free_outranks_every_pricing_branch_including_the_65_rule(): void
    {
        /*
         * The precedence, stated against one representative of each branch it
         * has to beat. The 65 rule is the interesting one: it is checked first
         * among the pricing branches and is unconditional at exactly 55, so a
         * free flag that were tested after it would bill 65 for a device the
         * owner said is free.
         */
        foreach ([
            'the unconditional 55 rule' => ['55.00', null],
            'the sub-55 account-priced-at-65 rule' => ['40.00', '65.00'],
            'the flat rate' => ['100.00', null],
            'the markup' => ['200.00', null],
            'the markup with a 65 account value beside it' => ['200.00', '65.00'],
        ] as $branch => [$supplier, $accountValue]) {
            $this->assertSame(
                '0.00',
                CustomerDueAmount::forEntry($supplier, $accountValue, $free = true)->toDecimalString(),
                "free did not override {$branch}",
            );
        }
    }

    public function test_the_same_inputs_bill_normally_when_the_account_is_not_free(): void
    {
        // The control for the test above. Without it, a constructor that always
        // returned zero would satisfy every free assertion in this file.
        $this->assertSame('65.00', CustomerDueAmount::forEntry('55.00', null, false)->toDecimalString());
        $this->assertSame('65.00', CustomerDueAmount::forEntry('40.00', '65.00', false)->toDecimalString());
        $this->assertSame('130.00', CustomerDueAmount::forEntry('100.00', null, false)->toDecimalString());
        $this->assertSame('250.00', CustomerDueAmount::forEntry('200.00', null, false)->toDecimalString());
    }

    public function test_the_free_flag_is_required_and_not_defaulted(): void
    {
        /*
         * A default of `false` would let a future caller price a row by
         * omission, and the omission would be invisible at the call site — the
         * row would be billed at the full rate with nothing saying the question
         * was never asked. Money branches are stated, not inherited.
         */
        $parameters = (new ReflectionMethod(CustomerDueAmount::class, 'forEntry'))->getParameters();

        $this->assertCount(3, $parameters);
        $this->assertSame('accountIsFree', $parameters[2]->getName());
        $this->assertSame('bool', (string) $parameters[2]->getType());
        $this->assertFalse($parameters[2]->isOptional());
    }

    // ---- the contract this replaced, and what it is for ----------------------

    /**
     * The frozen legacy rule, pinned against the numbers the old tests asserted.
     *
     * `legacyContract()` is a transcription of `forEntry()` as it stood at
     * `52da132`, and it exists so the code can tell whether THIS deployment
     * changed what a row renders as. If it drifts, that comparison stops meaning
     * anything and either invents revisions or hides them — so every branch of
     * it is pinned here against the same hard numbers the pre-feature test file
     * used.
     *
     * @return array<string,array{0:string,1:string|null,2:string}>
     */
    public static function theContractThisReplaced(): array
    {
        return [
            'exactly 55 was 65' => ['55.00', null, '65.00'],
            '55 ignored the account price' => ['55.00', '130.00', '65.00'],
            'below 55 with a 65 account was 65' => ['40.00', '65.00', '65.00'],
            'below 55 with no account price was 130' => ['40.00', null, '130.00'],
            'below 55 with another account price was 130' => ['40.00', '50.00', '130.00'],
            'above 55 was 130' => ['56.00', '65.00', '130.00'],
            '119 was 130' => ['119.00', null, '130.00'],
            // The three the markup moved.
            '120 was ALSO 130' => ['120.00', null, '130.00'],
            '150 was ALSO 130' => ['150.00', null, '130.00'],
            '200 was ALSO 130' => ['200.00', null, '130.00'],
        ];
    }

    #[DataProvider('theContractThisReplaced')]
    public function test_the_legacy_contract_is_transcribed_faithfully(
        string $supplier,
        ?string $accountValue,
        string $expected,
    ): void {
        $this->assertSame(
            $expected,
            CustomerDueAmount::legacyContract($supplier, $accountValue)->toDecimalString(),
        );
    }

    public function test_the_legacy_contract_has_no_free_branch(): void
    {
        /*
         * It cannot have one: under that contract a free device was dropped from
         * the population entirely and never reached a price at all. A free flag
         * here would be inventing history, and it would also break the
         * comparison — free-ness is an account fact carried by the master-data
         * hash, not by the billing one.
         */
        $parameters = (new ReflectionMethod(CustomerDueAmount::class, 'legacyContract'))->getParameters();

        $this->assertSame(
            ['supplierAmountUsd', 'accountFinancialValue'],
            array_map(fn ($p) => $p->getName(), $parameters),
        );
    }

    // ---- which rows the deployment reprices ----------------------------------

    /**
     * Null means "prices exactly as it always did", and null is the common case.
     *
     * This is the whole backward-compatibility decision: a null keeps the
     * billing fingerprint at its three legacy parts, byte for byte, so the row's
     * stored hash still matches and the deployment mints it no revision.
     *
     * @return array<string,array{0:string,1:string|null}>
     */
    public static function rowsThePolicyDidNotReprice(): array
    {
        return [
            'exactly 55' => ['55.00', null],
            'exactly 55 with an account price' => ['55.00', '130.00'],
            'below 55 rescued by a 65 account' => ['40.00', '65.00'],
            'below 55 not rescued' => ['40.00', null],
            'a zero cost' => ['0.00', null],
            'just above 55' => ['55.01', null],
            'the flat middle' => ['100.00', null],
            'the last flat dollar' => ['119.00', null],
            'the last flat cent' => ['119.99', null],
        ];
    }

    #[DataProvider('rowsThePolicyDidNotReprice')]
    public function test_a_row_that_prices_as_it_always_did_is_not_repriced(
        string $supplier,
        ?string $accountValue,
    ): void {
        $this->assertNull(
            CustomerDueAmount::repricedCents($supplier, $accountValue),
            'a row whose rendered price did not change would be given a new fingerprint',
        );

        // And the two contracts really do agree on it — the assertion above
        // would also pass if `repricedCents()` simply always returned null.
        $this->assertSame(
            CustomerDueAmount::legacyContract($supplier, $accountValue)->cents,
            CustomerDueAmount::forEntry($supplier, $accountValue, false)->cents,
        );
    }

    /**
     * @return array<string,array{0:string,1:int}>
     */
    public static function rowsThePolicyRepriced(): array
    {
        return [
            'the first marked-up dollar' => ['120.00', 15000],
            '130' => ['130.00', 16250],
            '150' => ['150.00', 18750],
            '200' => ['200.00', 25000],
        ];
    }

    #[DataProvider('rowsThePolicyRepriced')]
    public function test_a_repriced_row_reports_its_new_price_in_cents(string $supplier, int $expected): void
    {
        $this->assertSame($expected, CustomerDueAmount::repricedCents($supplier, null));

        // It is the CURRENT price, not a version flag: the value is what the
        // workbook now prints, so a later change to the markup moves it.
        $this->assertSame(
            CustomerDueAmount::forEntry($supplier, null, false)->cents,
            CustomerDueAmount::repricedCents($supplier, null),
        );
    }

    public function test_the_reprice_boundary_is_the_same_boundary_as_the_price(): void
    {
        // Stated once per side. 119.99 prices as before; 120.00 does not.
        $this->assertNull(CustomerDueAmount::repricedCents('119.99', null));
        $this->assertSame(15000, CustomerDueAmount::repricedCents('120.00', null));
    }

    public function test_the_reprice_ignores_free_because_free_is_an_account_fact(): void
    {
        /*
         * A deliberate decision, and the reason the diff classifies things the
         * way it does.
         *
         * `repricedCents()` answers what the SUPPLIER COST maps to under the
         * pricing rules, which is a supplier-side fact and belongs in the
         * billing hash. Whether the account is مجاني is an account fact and
         * rides on the master-data hash instead. So a device crossing into or
         * out of مجاني is reported as a master-data change — somebody edited the
         * account — and never as a conversation with the supplier about money,
         * whose amount did not move at all.
         *
         * Between the two hashes nothing can change unobserved, which is the
         * invariant that actually matters.
         */
        $this->assertSame(18750, CustomerDueAmount::repricedCents('150.00', null));

        // The rendered due for that same row when the account IS free is 0.00,
        // and the billing component is unchanged by it.
        $this->assertSame('0.00', CustomerDueAmount::forEntry('150.00', null, true)->toDecimalString());
    }

    public function test_the_account_price_still_reaches_the_reprice_decision(): void
    {
        /*
         * The 65 rule reads the account's own price, so `repricedCents()` has to
         * take it too — otherwise a sub-55 row would be compared against the
         * wrong legacy branch. Both contracts apply that rule identically, so
         * the answer is null either way; the point is that the parameter is
         * consulted rather than ignored.
         */
        $this->assertNull(CustomerDueAmount::repricedCents('40.00', '65.00'));
        $this->assertNull(CustomerDueAmount::repricedCents('40.00', null));

        $this->assertSame(
            6500,
            CustomerDueAmount::forEntry('40.00', '65.00', false)->cents,
        );
        $this->assertSame(
            13000,
            CustomerDueAmount::forEntry('40.00', null, false)->cents,
        );
    }

    /**
     * The supplier-ratio contract (owner 2026-11-06), in whole-dollar cents.
     * Each row is [A, B, S, expected-due] in integer USD cents; the expected
     * due is always a multiple of 100 because the final amount is rounded once
     * to a whole dollar, half up.
     *
     * @return array<string, array{int, int, int, int}>
     */
    public static function supplierRatioTable(): array
    {
        return [
            // The owner's worked example: B = $100, S = $120.
            'A below B passes the discount proportionally' => [8000, 10000, 12000, 9600],   // 0.8 * 120 = 96.00
            'A equal to B is exactly our selling price' => [10000, 10000, 12000, 12000],    // 120
            'A above B marks up only the excess by 25%' => [11000, 10000, 12000, 13300],    // 120 + 1.25*10 = 132.50 -> 133
            'A of zero owes nothing' => [0, 10000, 12000, 0],
            'A below B rounds the final amount down' => [7000, 9000, 12500, 9700],          // 97.22 -> 97
            'a half-dollar below B rounds up' => [5000, 10000, 12300, 6200],                // 61.50 -> 62
            'S of x.49 rounds down' => [10000, 10000, 12049, 12000],                        // 120.49 -> 120
            'S of x.50 rounds up' => [10000, 10000, 12050, 12100],                          // 120.50 -> 121
            'A double B marks up the excess only' => [20000, 10000, 12000, 24500],          // 120 + 1.25*100 = 245.00
        ];
    }

    #[DataProvider('supplierRatioTable')]
    public function test_the_supplier_ratio_prices_each_branch(int $a, int $b, int $s, int $expected): void
    {
        $this->assertSame($expected, CustomerDueAmount::forSupplierRatio($a, $b, $s, false)->cents);
    }

    public function test_the_supplier_ratio_result_is_always_whole_dollars(): void
    {
        $this->assertSame('133.00', CustomerDueAmount::forSupplierRatio(11000, 10000, 12000, false)->toDecimalString());
        $this->assertSame(0, CustomerDueAmount::forSupplierRatio(11000, 10000, 12000, false)->cents % 100);
    }

    public function test_a_free_account_owes_nothing_under_the_supplier_ratio(): void
    {
        $this->assertSame(0, CustomerDueAmount::forSupplierRatio(20000, 10000, 12000, true)->cents);
    }

    public function test_the_supplier_ratio_refuses_a_baseline_that_cannot_divide(): void
    {
        // Defence in depth: InvoicePopulation rejects the ZIP before a row with
        // no usable baseline reaches here; a direct caller must never price by
        // dividing by zero or an absent baseline.
        $this->expectException(\InvalidArgumentException::class);
        CustomerDueAmount::forSupplierRatio(10000, 0, 12000, false);
    }

    public function test_a_free_account_is_zero_even_with_an_unusable_baseline(): void
    {
        // Free is answered before the baseline is consulted, so a free device
        // never trips the divide-by-zero guard.
        $this->assertSame(0, CustomerDueAmount::forSupplierRatio(10000, 0, 12000, true)->cents);
    }

    public function test_the_supplier_ratio_is_exact_for_large_amounts_within_the_bound(): void
    {
        // $300k / $500k * $400k = $240,000.00 — the widest product (2*A*S) is
        // 2.4e15 here, far under PHP_INT_MAX, so the result is exact.
        $this->assertSame(24_000_000, CustomerDueAmount::forSupplierRatio(30_000_000, 50_000_000, 40_000_000, false)->cents);
        // $500k over a $400k baseline at a $450k sell: 450000 + 1.25*100000 = $575,000.00.
        $this->assertSame(57_500_000, CustomerDueAmount::forSupplierRatio(50_000_000, 40_000_000, 45_000_000, false)->cents);
    }

    public function test_the_supplier_ratio_refuses_an_amount_past_the_safe_bound(): void
    {
        // Above the enforced bound is a data error, refused rather than silently
        // overflowed into a wrong due.
        $this->expectException(\InvalidArgumentException::class);
        CustomerDueAmount::forSupplierRatio(100_000_001, 10_000, 12_000, false);
    }
}
