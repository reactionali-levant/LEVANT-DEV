<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\InvoiceFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;

/**
 * The two hashes that tell Finance what changed since the last invoice.
 *
 * ## Why two and not one
 *
 * "The supplier corrected an amount" and "somebody moved this device to another
 * classification" are operationally different events. One combined hash
 * flattens both into "something changed", which is not actionable — the first
 * is a billing question for the supplier, the second is an ownership question
 * for whoever moved the device.
 *
 * ## Why canonicalisation is the whole risk
 *
 * This module already carries the scar: `financial_value_amount` is cast
 * `decimal:2` precisely because SQLite hands back `95` where MySQL hands back
 * `95.00` for one stored value. A fingerprint built from raw driver output
 * would hash the SAME unchanged row differently per engine — and any future
 * cast change would make every row report MASTER DATA CHANGED at once. On a
 * financial screen that is worse than no diff, because it teaches Finance to
 * ignore the warning.
 *
 * So the stability tests below are not ceremony. They are the feature.
 */
final class InvoiceFingerprintTest extends TestCase
{
    /** A complete, realistic billing input. */
    private static function billing(array $over = []): string
    {
        return InvoiceFingerprint::billing(...array_merge([
            'amountUsd' => '115.00',
            'billingPeriodMonth' => '2026-09',
            'paidOn' => '2026-09-08',
            // The default is a row the markup did not reprice, which is the set
            // whose stored hashes must not have moved.
            'repricedCents' => null,
        ], $over));
    }

    /** A complete, realistic master-data input. */
    private static function master(array $over = []): string
    {
        return InvoiceFingerprint::masterData(...array_merge([
            'classificationId' => 7,
            'classificationName' => 'تصنيف ابو محمد',
            'entityId' => 12,
            'entityName' => 'جهة الشمال',
            'ameenCode' => 'AM-4410',
            'accountNumber' => 'M204',
            'accSnapshot' => 'ACC-DF-15668511',
            'financialValueAmount' => '65.00',
            // The default is the ordinary case: a billed device. Every existing
            // assertion in this file is therefore about a NON-free row, which is
            // exactly the set whose stored hashes must not have moved.
            'free' => false,
        ], $over));
    }

    // ---- shape ---------------------------------------------------------------

    public function test_a_fingerprint_is_64_hex_characters(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', self::billing());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', self::master());
    }

    // ---- stability -----------------------------------------------------------

    public function test_identical_input_hashes_identically(): void
    {
        $this->assertSame(self::billing(), self::billing());
        $this->assertSame(self::master(), self::master());
    }

    public function test_money_spellings_that_differ_only_by_driver_hash_the_same(): void
    {
        /*
         * The engine-parity case, and the reason this class exists. All four of
         * these are one stored DECIMAL(12,2) value as different drivers and
         * casts hand it back. If any pair disagreed, every row in the estate
         * would report as changed the first time the reading changed.
         */
        $canonical = self::billing(['amountUsd' => '115.00']);

        foreach (['115', '115.0', '115.00', '0115.00'] as $spelling) {
            $this->assertSame(
                $canonical,
                self::billing(['amountUsd' => $spelling]),
                "the spelling {$spelling} produced a different fingerprint",
            );
        }
    }

    public function test_account_money_spellings_also_hash_the_same(): void
    {
        $canonical = self::master(['financialValueAmount' => '65.00']);

        foreach (['65', '65.0', '65.00'] as $spelling) {
            $this->assertSame($canonical, self::master(['financialValueAmount' => $spelling]), $spelling);
        }
    }

    public function test_null_and_empty_string_are_not_the_same_value(): void
    {
        // "nobody set this" and "somebody set it to blank" are different facts,
        // and collapsing them would hide a real edit.
        $this->assertNotSame(
            self::master(['ameenCode' => null]),
            self::master(['ameenCode' => '']),
        );
    }

    public function test_the_two_fingerprints_are_independent(): void
    {
        // A billing change must not move the master hash, or the diff cannot
        // say which side changed — which is the entire reason there are two.
        $baselineMaster = self::master();
        $this->assertSame($baselineMaster, self::master());
        $this->assertNotSame(self::billing(), self::master());
    }

    // ---- every declared input must participate --------------------------------

    /**
     * The anti-"check that cannot fail" test.
     *
     * A fingerprint that silently ignores one of its inputs still passes every
     * stability test above while failing to notice the change it was built to
     * notice. So each field is varied on its own and required to move the hash.
     */
    public function test_every_billing_input_changes_the_billing_fingerprint(): void
    {
        $baseline = self::billing();

        foreach ([
            'amountUsd' => '110.00',
            'billingPeriodMonth' => '2026-08',
            'paidOn' => '2026-09-09',
            // The derived price is an input like any other and belongs in the
            // enumeration, so "every input" keeps meaning every input.
            'repricedCents' => 18750,
        ] as $field => $changed) {
            $this->assertNotSame(
                $baseline,
                self::billing([$field => $changed]),
                "changing {$field} did not change the billing fingerprint",
            );
        }
    }

    /**
     * Effectiveness is NOT a billing input, and this is the assertion that
     * replaced the one claiming it was.
     *
     * `supersededAt` and `deletedAt` were hashed here until it was shown they
     * cannot vary. The only caller, `InvoicePopulation`, selects
     * `ProviderBillingEntry::current()` — which IS
     * `superseded_at IS NULL AND deleted_at IS NULL` — so both were null for
     * every row that ever reached the hash. The old test passed only by feeding
     * the method values production can never produce, which made it a check
     * that could not fail on anything real.
     *
     * What the product actually does with a corrected or deleted entry is drop
     * it from the population, so `InvoiceDiff` reports it as REMOVED rather
     * than as a row whose billing facts moved — a different and more accurate
     * sentence. `InvoiceGenerationTest` covers that path.
     *
     * Asserted structurally rather than by hashing, because the defect to catch
     * is somebody re-adding an input: a value test would go on passing.
     */
    public function test_the_billing_fingerprint_hashes_only_the_supplier_facts_and_the_derived_price(): void
    {
        $parameters = array_map(
            static fn (ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(InvoiceFingerprint::class, 'billing'))->getParameters(),
        );

        $this->assertSame(
            ['amountUsd', 'billingPeriodMonth', 'paidOn', 'repricedCents'],
            $parameters,
            'the billing fingerprint gained or lost an input; every stored fingerprint is invalidated by that',
        );

        // Required, not defaulted, for the same reason `free` is: a caller that
        // has not asked whether the pricing policy repriced this row must not
        // be able to produce a hash that silently says it did not.
        $reprice = (new ReflectionMethod(InvoiceFingerprint::class, 'billing'))->getParameters()[3];
        $this->assertFalse($reprice->isOptional());
    }

    public function test_every_master_data_input_changes_the_master_fingerprint(): void
    {
        $baseline = self::master();

        foreach ([
            'classificationId' => 8,
            'classificationName' => 'تصنيف آخر',
            'entityId' => 13,
            'entityName' => 'جهة الجنوب',
            'ameenCode' => 'AM-9999',
            'accountNumber' => 'M205',
            'accSnapshot' => 'ACC-DF-99999999',
            'financialValueAmount' => '130.00',
            // The derived bucket is an input like any other and belongs in the
            // enumeration, so "every input" keeps meaning every input.
            'free' => true,
        ] as $field => $changed) {
            $this->assertNotSame(
                $baseline,
                self::master([$field => $changed]),
                "changing {$field} did not change the master-data fingerprint",
            );
        }
    }

    /**
     * A RENAME must register, not only a re-link.
     *
     * The classification name is written into the workbook filename and into
     * every row. Hashing only the id would leave a renamed classification
     * producing a different file under an unchanged fingerprint — the invoice
     * would change while the system reported nothing had.
     */
    public function test_renaming_a_classification_without_moving_the_device_is_a_change(): void
    {
        $this->assertNotSame(
            self::master(['classificationName' => 'الاسم القديم']),
            self::master(['classificationName' => 'الاسم الجديد']),
        );
    }

    // ---- ordering must not matter --------------------------------------------

    public function test_the_hash_does_not_depend_on_incidental_whitespace_in_names(): void
    {
        // Names arrive from user-managed master data. A trailing space somebody
        // typed once should not look like a device having moved.
        $this->assertSame(
            self::master(['classificationName' => 'تصنيف ابو محمد']),
            self::master(['classificationName' => '  تصنيف ابو محمد  ']),
        );
    }

    /**
     * Replaces `test_currency_case_does_not_move_the_hash`.
     *
     * That test existed because `financialValueCurrency` was upper-cased before
     * hashing, so `USD` and `usd` were one value. Currency was removed from the
     * account financial value, and `upper()` went with it — there is no
     * case-folded input left to assert about.
     *
     * What survives is the reason it mattered: the SAME stored value must hash
     * identically however the driver spelled it back. For money that is a
     * decimal-spelling question rather than a case one, which is what this
     * asserts instead.
     */
    public function test_one_stored_amount_hashes_identically_however_it_is_spelled(): void
    {
        $this->assertSame(
            self::master(['financialValueAmount' => '65']),
            self::master(['financialValueAmount' => '65.00']),
        );
        $this->assertSame(
            self::master(['financialValueAmount' => '65.0']),
            self::master(['financialValueAmount' => '65.00']),
        );
    }

    // ---- the derived free bucket ---------------------------------------------

    /**
     * The hashes that are already in the database, and must still match.
     *
     * These hex strings were computed by running this class at `52da132` — the
     * commit before `$free` existed — over the inputs below, and pasted here
     * unchanged. That provenance is the whole value of the test: it is not a
     * snapshot of what the code currently does, it is a record of what it DID,
     * so it fails if the eight-part hash ever moves for any reason at all.
     *
     * What it guards is a specific and expensive failure.
     * `provider_billing_invoice_batch_items` stores a `master_data_fingerprint`
     * for every row of every revision ever generated, and `InvoiceDiff` compares
     * the stored string against a freshly computed one. Had adding the free
     * bucket changed the hash of an ORDINARY row, the next generation of every
     * period would have reported its entire membership as MASTER DATA CHANGED
     * and minted a revision of a document nobody edited — once per period,
     * across the whole invoiced estate, with no way to tell the false alarms
     * from a real move.
     *
     * The marker is appended only when `free` is true, so these are unchanged. A
     * ninth part added unconditionally — even a constant `'0'` — would break
     * every line below, which is what makes this a proof rather than a hope.
     *
     * @return array<string,array{0:string,1:array<string,mixed>}>
     */
    public static function hashesFromBeforeTheFreeBucket(): array
    {
        return [
            'a typical billed row' => [
                '38c81648ac9a5e58efa54c198a2eec20789d6a1b3923cde80a9eb0114344e661',
                [
                    'classificationId' => 7,
                    'classificationName' => 'شركة الشمال',
                    'entityId' => 12,
                    'entityName' => 'المدير أحمد',
                    'ameenCode' => 'AM-100',
                    'accountNumber' => '453',
                    'accSnapshot' => 'ACC-DF-15668511-24635-49',
                    'financialValueAmount' => '65.00',
                ],
            ],
            'every input null' => [
                '472913ca8009b43c41804b1d64b089b6ff6c81189fbea7a0869d16931b24950a',
                [
                    'classificationId' => null,
                    'classificationName' => null,
                    'entityId' => null,
                    'entityName' => null,
                    'ameenCode' => null,
                    'accountNumber' => null,
                    'accSnapshot' => null,
                    'financialValueAmount' => null,
                ],
            ],
            'a mini device with no Ameen code' => [
                '76b2eb76996693e809b4f758c3ee6cce687d6215884f4926f8a52e8258ac3740',
                [
                    'classificationId' => 3,
                    'classificationName' => 'شركة الجنوب',
                    'entityId' => 9,
                    'entityName' => 'المدير خالد',
                    'ameenCode' => null,
                    'accountNumber' => 'M2213',
                    'accSnapshot' => 'ACC-DF-1-2-3',
                    'financialValueAmount' => '130.00',
                ],
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $inputs
     */
    #[DataProvider('hashesFromBeforeTheFreeBucket')]
    public function test_a_non_free_row_hashes_exactly_as_it_did_before_the_free_bucket(
        string $expected,
        array $inputs,
    ): void {
        $this->assertSame(
            $expected,
            InvoiceFingerprint::masterData(...array_merge($inputs, ['free' => false])),
            'a stored fingerprint no longer matches — every invoiced period would report as changed',
        );
    }

    public function test_the_billing_fingerprint_was_not_touched_either(): void
    {
        // The same pin for the other hash, captured from the same commit.
        // Free-ness is an account fact and has no business moving the
        // supplier-side hash; this fails if it ever starts to.
        $this->assertSame(
            'f8e5cb78371b8624dffcb0cc9bd9a0dbae41ecc15b81d948a62e7a217def657e',
            InvoiceFingerprint::billing('115.00', '2026-09', '2026-09-08', null),
        );
        $this->assertSame(
            '004b135412e06db5f4dbbf07ae104db85f5a8032c4cfdd995582e561708197a2',
            InvoiceFingerprint::billing('55', null, null, null),
        );
    }

    // ---- the derived price -----------------------------------------------------

    /**
     * The legacy billing hashes, for the amounts the markup decides between.
     *
     * Computed by loading `InvoiceFingerprint` and `MoneyCents` verbatim from
     * base SHA `52da132` in a separate process and printing the result — not by
     * running the current code and recording what it said. These are what a
     * batch generated before the markup actually stored.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function legacyBillingHashes(): array
    {
        return [
            '150.00' => ['150.00', '53c1170f06714c92e7c08f18c7ed667002b1d69118529ac7933f538d6145b482'],
            '120.00' => ['120.00', 'ba8dd7fef81b02f23f1e7983eb97d3fa4c5f585d241f58aa8cbea973fb956259'],
            '119.00' => ['119.00', '555de86db845cfc635ad8a74f2c935de0d648acc3656d4a2469cab68ef335c62'],
            '55.00' => ['55.00', '18c787b6219f7d84461454fcf5eea59265cf9d7c6e9109c4289003093acf1c47'],
            '40.00' => ['40.00', '3d3a032d17e8b62a879726cb4b758d8eda88a76f2bc2146987842945ff046425'],
        ];
    }

    /**
     * A null reprice reproduces the pre-feature hash exactly, at every amount.
     *
     * This is the compatibility half, and it holds even for 150.00 and 120.00 —
     * the amounts the markup DOES reprice — because the null is what says "this
     * row prices as it always did". The decision of when to pass null lives in
     * `CustomerDueAmount::repricedCents()`; this only proves that passing it
     * leaves the hash untouched.
     */
    #[DataProvider('legacyBillingHashes')]
    public function test_a_null_reprice_hashes_exactly_as_it_did_before(string $amount, string $expected): void
    {
        $this->assertSame(
            $expected,
            InvoiceFingerprint::billing($amount, '2026-09', '2026-09-08', null),
            'a stored billing fingerprint no longer matches',
        );
    }

    /**
     * And a repriced row does NOT reproduce it.
     *
     * The control for the line above, and the whole point of the component: a
     * 150.00 payment invoiced at 130.00 before the markup has no raw fact that
     * changes when the markup ships. If this hash matched the legacy one, the
     * diff would be empty and Finance would keep the 130.00 document.
     */
    public function test_a_repriced_row_does_not_match_its_pre_feature_hash(): void
    {
        $this->assertNotSame(
            '53c1170f06714c92e7c08f18c7ed667002b1d69118529ac7933f538d6145b482',
            InvoiceFingerprint::billing('150.00', '2026-09', '2026-09-08', 18750),
        );
    }

    public function test_the_derived_price_is_the_cents_and_not_a_version_flag(): void
    {
        /*
         * Two different repriced values must hash differently. A boolean
         * `pricing_v2` would satisfy every other assertion in this file and then
         * stop working the day the markup rate changes: every already-repriced
         * row would still say "v2" while rendering a different number, and the
         * diff would report nothing.
         */
        $this->assertNotSame(
            self::billing(['repricedCents' => 18750]),
            self::billing(['repricedCents' => 19500]),
        );

        // And it is stable, so an unchanged repriced row mints no revision.
        $this->assertSame(
            self::billing(['repricedCents' => 18750]),
            self::billing(['repricedCents' => 18750]),
        );
    }

    public function test_the_reprice_component_cannot_be_forged_by_a_raw_value(): void
    {
        /*
         * The separator is a control character and the component is prefixed,
         * so a row whose paid_on somehow read `REPRICED:18750` still cannot
         * collide with a genuinely repriced row. Cheap to assert, and it is the
         * field-shifting failure the separator exists for.
         */
        $this->assertNotSame(
            self::billing(['paidOn' => 'REPRICED:18750', 'repricedCents' => null]),
            self::billing(['paidOn' => null, 'repricedCents' => 18750]),
        );
    }

    /**
     * The control for the pin above, and the half that makes the feature work.
     *
     * Under the previous contract a free device left the population, so
     * `InvoiceDiff` reported REMOVED and a revision followed from membership
     * alone. The row stays now, so if this hash did NOT move, a device crossing
     * into مجاني would have its due changed to 0.00 and move to another workbook
     * while `isEmpty()` reported that nothing had happened — and Finance would
     * go on downloading the previous revision.
     */
    public function test_becoming_free_changes_the_master_fingerprint(): void
    {
        $this->assertNotSame(self::master(['free' => false]), self::master(['free' => true]));
    }

    public function test_a_free_row_hashes_stably_so_an_unchanged_one_mints_nothing(): void
    {
        // The other direction of the same rule: free is not a nonce. Two
        // generations of an unchanged free row must agree, or the archive would
        // churn a revision every time somebody pressed Generate.
        $this->assertSame(self::master(['free' => true]), self::master(['free' => true]));
    }

    /**
     * The deliberate NON-feature, checked at the signature because there is
     * nothing else to check it against.
     *
     * `financial_status` is operator-authored free text that changes for reasons
     * the invoice does not render — «مدفوع» becoming «مدفوع مسبقاً» — and hashing
     * it would mint a revision of an unchanged document every time somebody
     * rephrased a note. Only the derived binary FREE / NOT FREE reaches the
     * hash, and the parameter is a required `bool` so a caller cannot reach the
     * hash without having answered the question. If a later edit widens this to
     * the raw column, or gives it a default, this fails.
     */
    public function test_the_hash_takes_a_derived_boolean_and_not_the_raw_status(): void
    {
        $parameters = (new ReflectionMethod(InvoiceFingerprint::class, 'masterData'))->getParameters();

        $this->assertSame([
            'classificationId', 'classificationName', 'entityId', 'entityName',
            'ameenCode', 'accountNumber', 'accSnapshot', 'financialValueAmount',
            'free',
        ], array_map(static fn (ReflectionParameter $p): string => $p->getName(), $parameters));

        $free = $parameters[8];
        $this->assertSame('bool', (string) $free->getType(), 'the free input is not a derived boolean');
        $this->assertFalse($free->isOptional(), 'a caller can reach the hash without answering the free question');
    }

    public function test_supplier_ratio_billing_moves_with_baseline_sell_and_policy(): void
    {
        $base = InvoiceFingerprint::supplierRatioBilling('80.00', '2026-11', '2026-11-03', 10000, 12000, 'supplier_ratio_v1');
        // Identical inputs hash identically — a clean re-export mints no revision.
        $this->assertSame($base, InvoiceFingerprint::supplierRatioBilling('80.00', '2026-11', '2026-11-03', 10000, 12000, 'supplier_ratio_v1'));
        // A changed baseline, sell, amount or policy each moves the hash.
        $this->assertNotSame($base, InvoiceFingerprint::supplierRatioBilling('80.00', '2026-11', '2026-11-03', 10500, 12000, 'supplier_ratio_v1'));
        $this->assertNotSame($base, InvoiceFingerprint::supplierRatioBilling('80.00', '2026-11', '2026-11-03', 10000, 12500, 'supplier_ratio_v1'));
        $this->assertNotSame($base, InvoiceFingerprint::supplierRatioBilling('90.00', '2026-11', '2026-11-03', 10000, 12000, 'supplier_ratio_v1'));
        $this->assertNotSame($base, InvoiceFingerprint::supplierRatioBilling('80.00', '2026-11', '2026-11-03', 10000, 12000, 'supplier_ratio_v2'));
    }
}
