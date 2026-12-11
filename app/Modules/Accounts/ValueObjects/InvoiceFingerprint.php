<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * What an invoice row looked like, as two hashes.
 *
 * ## Two hashes, because "changed" is not one question
 *
 * Finance needs "the supplier corrected an amount" told apart from "somebody
 * moved this device to another classification". The first is a billing
 * conversation with the supplier; the second is an ownership question for
 * whoever moved it. One combined hash collapses both into "something changed",
 * which nobody can act on — so `billing` and `masterData` are separate and a
 * diff can name which side moved.
 *
 * ## Canonicalisation is the whole risk, not a detail
 *
 * This module already has the scar. `StarlinkAccount` casts
 * `financial_value_amount` to `decimal:2` with the comment that SQLite returns
 * `95` where MySQL returns `95.00` for one stored value. A fingerprint built
 * from raw model attributes would therefore hash the SAME unchanged row
 * differently on the two engines, and a future cast or driver change would make
 * every row in the estate report MASTER DATA CHANGED at once.
 *
 * That failure is worse than having no diff at all: a warning that fires on
 * everything teaches Finance to ignore the warning. So every value is forced
 * into one fixed spelling before hashing — money through `MoneyCents` integer
 * cents, ids through `(int)`, text trimmed, and NULL given an explicit
 * sentinel that no real value can collide with.
 *
 * ## Why the inputs are named scalars and not a model
 *
 * A hash over `$entry` or `$account` would silently change meaning the day
 * somebody adds a column, and its inputs would be invisible at the call site.
 * Named parameters make the hashed set readable in one screen and reviewable in
 * a diff — which matters, because adding an input silently invalidates every
 * stored fingerprint and makes the next generation report the whole period as
 * changed.
 */
final readonly class InvoiceFingerprint
{
    /**
     * The sentinel for "no value".
     *
     * A distinct marker rather than an empty string: "nobody set this" and
     * "somebody set it to blank" are different facts about a financial record,
     * and hashing them identically would hide a real edit.
     */
    private const NULL_MARKER = "\x00NULL\x00";

    private const SEPARATOR = "\x1f";

    /**
     * Appended to a FREE row's master-data hash, and to nothing else.
     *
     * Its value is arbitrary; its absence is not. See `masterData()`.
     */
    private const FREE_MARKER = 'FREE';

    /**
     * Prefixes the derived price on a REPRICED row's billing hash.
     *
     * Unlike the marker above this one carries a value — the cents — so the
     * prefix is there to keep the part self-describing in a dump and to stop a
     * future fourth part colliding with it. See `billing()`.
     */
    private const REPRICED_MARKER = 'REPRICED:';

    private const COMMERCIAL_PRICE_MARKER = 'COMMERCIAL_PRICE:';

    /**
     * Prefixes the supplier-ratio inputs on a ratio-priced row's billing hash.
     *
     * Carries the policy version, the supplier baseline B and the sell price S
     * (the supplier amount A is already the first part), so a later change to
     * the plan's baseline, to the agreed sell, or to the pricing policy moves
     * the hash and a re-export mints the revision — while an unchanged
     * re-export hashes identically and mints none. Used only by the whole-month
     * export path; the A/B legacy hashes are untouched.
     */
    private const SUPPLIER_RATIO_MARKER = 'SUPPLIER_RATIO:';

    /**
     * The supplier-side facts that change what an invoice row says.
     *
     * Effectiveness is deliberately NOT hashed here. `supersededAt` and
     * `deletedAt` were inputs until it was shown they cannot vary: the only
     * caller, `InvoicePopulation`, selects `ProviderBillingEntry::current()`,
     * which IS `superseded_at IS NULL AND deleted_at IS NULL`, so every row
     * reaching this method carries null for both and neither could ever move a
     * hash. Hashing a constant is a check that cannot fail.
     *
     * The behaviour they were meant to produce already exists, and is better:
     * a corrected or deleted entry leaves the population entirely, so
     * `InvoiceDiff` reports it as REMOVED rather than as a row whose billing
     * facts moved. "This payment is no longer effective" and "this payment's
     * amount changed" are different sentences, and the diff should say the
     * first one.
     *
     * What belongs here is what reaches the rendered artifact, its grouping,
     * its naming or its financial meaning. A constant reaches none of those.
     *
     * ## `$repricedCents` — because a PRICING POLICY change moves no raw fact
     *
     * The three parts above are what the supplier told us. They are not what
     * the invoice PRINTS: «القيمة المستحقة» is derived from them by
     * `CustomerDueAmount`, and that derivation is a business rule that can
     * change without any of its inputs changing.
     *
     * It did. A period invoiced before the 25% markup holds a 150.00 payment
     * rendered as 130.00; the current contract renders it as 187.50. Nothing
     * about the row moved — same amount, same month, same day, same account,
     * still not free — so both fingerprints matched, `InvoiceDiff::isEmpty()`
     * reported nothing to do, and the generator handed back the old artifact.
     * Finance would have kept downloading a document 57.50 short, with the
     * system reporting that it was current.
     *
     * So the DERIVED price is hashed too — and only where it moved. The value
     * is null for every row whose price under the current rules equals its price
     * under the contract this replaced, which is every cost below 120 and both
     * 65 branches. Those hash the exact three legacy parts, byte for byte, and
     * their stored fingerprints still match: no revision is minted by the
     * deployment for a row whose rendered output is unchanged.
     *
     * Where it is non-null it carries the CENTS, not a flag. A boolean
     * `pricing_v2` would have worked once and then stopped: change the markup
     * rate later and every already-repriced row still says "v2" while rendering
     * a different number. The cents move with what is printed, which is the
     * property this needs to keep.
     *
     * `CustomerDueAmount::repricedCents()` decides it, and deliberately ignores
     * free-ness — that is an account fact and rides on `masterData()` instead.
     * Between the two hashes, no change to a rendered due can go unobserved:
     * the supplier amount is here, the account's own price and its free flag
     * are there.
     */
    public static function billing(
        ?string $amountUsd,
        ?string $billingPeriodMonth,
        ?string $paidOn,
        ?int $repricedCents,
    ): string {
        $parts = [
            self::money($amountUsd),
            self::text($billingPeriodMonth),
            self::text($paidOn),
        ];

        if ($repricedCents !== null) {
            $parts[] = self::REPRICED_MARKER.$repricedCents;
        }

        return self::hash($parts);
    }

    /**
     * Hash the supplier-ratio inputs beside the supplier facts.
     *
     * The due is DERIVED from (A, B, S) by `CustomerDueAmount::forSupplierRatio`,
     * so — exactly as the legacy `$repricedCents` does for the tier contract —
     * the derivation's own inputs (B, S) and its policy version are hashed, not
     * just A. A changed baseline or a new formula therefore cannot leave a
     * re-export reporting "nothing to do" while rendering a different amount.
     */
    public static function supplierRatioBilling(
        ?string $amountUsd,
        ?string $billingPeriodMonth,
        ?string $paidOn,
        int $supplierBaselineCents,
        int $sellPriceCents,
        string $pricingPolicy,
    ): string {
        return self::hash([
            self::money($amountUsd),
            self::text($billingPeriodMonth),
            self::text($paidOn),
            self::SUPPLIER_RATIO_MARKER.$pricingPolicy.':'.$supplierBaselineCents.':'.$sellPriceCents,
        ]);
    }

    /** Hash the commercial invoice due beside the unchanged supplier facts. */
    public static function commercialBilling(
        ?string $amountUsd,
        ?string $billingPeriodMonth,
        ?string $paidOn,
        int $commercialCustomerDueCents,
    ): string {
        return self::hash([
            self::money($amountUsd),
            self::text($billingPeriodMonth),
            self::text($paidOn),
            self::COMMERCIAL_PRICE_MARKER.$commercialCustomerDueCents,
        ]);
    }

    /**
     * The CURRENT account facts that reach the workbook.
     *
     * Names are hashed beside ids on purpose. The classification name is the
     * workbook's filename and appears in every row, so a rename produces a
     * different file — hashing only the id would leave that change invisible
     * and the invoice would move while the system reported nothing had.
     *
     * ACC and the device number are SEPARATE columns in the invoice contract,
     * and both are hashed because both reach the workbook. The mapping is
     * settled and implemented: `رقم الجهاز` renders `$accountNumber` — the
     * LEVANT business number — and `ACC` renders `$accSnapshot`, the ACC the
     * capture recorded. `InvoiceArtifactBuilder` documents and writes exactly
     * that distinction, which is why `$accSnapshot` is named for what it is
     * rather than `deviceIdentifier`: a parameter called `deviceIdentifier`
     * receiving an ACC would assert an equivalence the contract denies.
     *
     * A changed `$accountNumber` is therefore a MASTER DATA change — the cell
     * under `رقم الجهاز` moves, and the diff has to say so.
     *
     * This paragraph used to say the mapping was unresolved and list
     * serial_number, kit_number, ut_number and account_number as candidates
     * awaiting the workbook slice. That was honest when the fingerprint was
     * written and stopped being true when the owner's template settled it. A
     * comment in financial code telling the next reader that a decided business
     * rule is still open is the kind that gets believed.
     *
     * ## `$free` is the DERIVED bucket, and it is appended rather than added
     *
     * A free device now stays in the population instead of vanishing from it, so
     * the membership change that used to mint a revision by itself is gone. The
     * fact still has to reach a hash, because crossing that line changes the
     * document twice over: the due becomes 0.00, and the row moves out of its
     * classification workbook into مجاني.xlsx. `$free` is the bucket the row is
     * PRINTED in: for a row an invoice already issued that is the issued bucket
     * (owner, 2026-10-31), so an account edit after issue moves no hash.
     *
     * What is hashed is the derived binary bucket — free or not free — and never
     * `financial_status` itself. The raw column is operator-authored free text
     * that changes for reasons this document does not render: «مدفوع» becoming
     * «مدفوع مسبقاً» says nothing about the invoice, and hashing it would mint a
     * revision for every such edit across the estate. This class already refuses
     * to hash an input that cannot move the artifact; an input that moves it for
     * reasons unrelated to it is the same mistake pointed the other way.
     *
     * The marker is APPENDED, and only when true. That is the whole
     * backward-compatibility mechanism and it is not a stylistic choice: a
     * non-free row hashes the exact same eight parts, in the same order, as it
     * did before this parameter existed — the byte string handed to sha256 is
     * identical, so every fingerprint already stored against every historical
     * batch still matches. Adding a ninth part unconditionally, even a constant
     * `'0'`, would change every stored hash at once and make the next generation
     * of every period report the whole invoiced estate as MASTER DATA CHANGED:
     * hundreds of false revisions of documents nobody edited.
     *
     * `InvoiceFingerprintTest` pins the non-free hashes as literal hex captured
     * from the code before this parameter existed, which is what makes that a
     * proof rather than an intention.
     *
     * Free rows have no such history to protect. Under the previous contract
     * they were excluded from the population entirely, so no batch anywhere
     * stores a fingerprint for one, and their first appearance is genuinely new.
     */
    public static function masterData(
        ?int $classificationId,
        ?string $classificationName,
        ?int $entityId,
        ?string $entityName,
        ?string $ameenCode,
        ?string $accountNumber,
        ?string $accSnapshot,
        ?string $financialValueAmount,
        bool $free,
    ): string {
        $parts = [
            self::id($classificationId),
            self::text($classificationName),
            self::id($entityId),
            self::text($entityName),
            self::text($ameenCode),
            self::text($accountNumber),
            self::text($accSnapshot),
            self::money($financialValueAmount),
        ];

        if ($free) {
            $parts[] = self::FREE_MARKER;
        }

        return self::hash($parts);
    }

    /** @param list<string> $parts */
    private static function hash(array $parts): string
    {
        /*
         * The separator is a control character, so a value containing the
         * delimiter cannot shift the field boundaries and make two different
         * records hash alike. `1f` is the ASCII unit separator and cannot occur
         * in an account number, a name or a date from this database.
         */
        return hash('sha256', implode(self::SEPARATOR, $parts));
    }

    /** Money as integer cents, so `95`, `95.0` and `95.00` are one value. */
    private static function money(?string $value): string
    {
        return $value === null ? self::NULL_MARKER : (string) MoneyCents::fromDecimalString($value);
    }

    private static function id(?int $value): string
    {
        return $value === null ? self::NULL_MARKER : (string) $value;
    }

    /**
     * Text, trimmed.
     *
     * Names come from operator-managed master data, where a trailing space
     * somebody typed once is a typo rather than a device having moved. The
     * trim is deliberate and is why a null must be a sentinel: without it,
     * `null` and `'   '` would both become `''`.
     */
    private static function text(?string $value): string
    {
        return $value === null ? self::NULL_MARKER : trim($value);
    }
}
