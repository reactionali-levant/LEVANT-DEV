<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAccountNumberResolver;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLeventAccountResolver;
use App\Modules\Accounts\ValueObjects\CustomerDueAmount;
use App\Modules\Accounts\ValueObjects\InvoiceFingerprint;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\InvoiceWorkbookName;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use Carbon\CarbonImmutable;

/**
 * The rows one invoice period is built from.
 *
 * ## The source is the ledger, never the account table
 *
 * `provider_billing_entries` is the financial population. Ten thousand devices
 * with no supplier payment in the period produce no invoice rows at all; seven
 * hundred payments produce seven hundred. `starlink_accounts` is consulted only
 * to PRESENT a row a payment already put there — which is why building from the
 * account side would invent invoices for devices nobody was charged for.
 *
 * ## Membership is `paid_on`, inclusive
 *
 * The day the SUPPLIER PAID, the same column the day cards and settlements use.
 * Not `recorded_at`, which is when an employee typed it in: a payment made on
 * the 15th and registered on the 20th is period A's row forever, and never
 * leaks into period B because it arrived late.
 *
 * ## The account is resolved, not read off the link
 *
 * Master data comes from `ProviderBillingLeventAccountResolver` — the same
 * primitive الرقم resolves through — so one row cannot answer two ways.
 *
 * This used to be `$entry->account`, and the difference is not academic. A
 * capture made before Data Entry created the account leaves the stored link
 * null FOREVER, which is the ordinary order of work here. Such a row printed a
 * resolved account number from the number resolver's ACC match while its
 * classification, entity, Ameen code and financial value all came back null —
 * so it went to غير_مصنف.xlsx despite having a known owner, and priced at 130
 * because the account's own financial value of 65 was never seen. The wrong
 * workbook is visible; the wrong price is not.
 *
 * ## Current master data, on purpose
 *
 * The account is read live. A device moved between classifications appears
 * under its new one, and there is no historical hierarchy snapshot anywhere in
 * this feature — the owner decided the current state wins.
 *
 * Free-ness is the one account fact that does not follow it for a row an
 * invoice already issued (owner, 2026-10-31): an issued invoice keeps its
 * historical amounts, and free status applies to billing periods not yet
 * issued, never retroactively. A row the latest revision of its period holds
 * keeps the bucket that revision issued it in; see `forPeriod()`.
 *
 * ## Two pricing contracts, by period
 *
 * The whole-month export (`InvoicePeriod::month()`) prices each row by the
 * SUPPLIER-RATIO contract — `CustomerDueAmount::forSupplierRatio(A, B, S)`,
 * where B is the supplier baseline EFFECTIVE on the account's fixed plan at the
 * issue instant and S is the account's agreed (frozen) sell — and refuses the
 * WHOLE export, listing the affected accounts, when a non-free row has no
 * resolvable fixed plan, no current baseline or no sell. The legacy A/B split
 * keeps its tiered/commercial pricing untouched, so every historical batch
 * re-exports byte-for-byte as it was issued. A row only ever prices under one
 * of them: a month batch never holds an A/B row and vice versa.
 *
 * ## A closed month is priced only on the plan history recorded for it
 *
 * A month still running — the only month the product issues — is priced on
 * the plan in force at issue, as it always was, including after a change
 * earlier in that month, whose calculation is not yet decided; history is not
 * read for it. A row no revision issued in a month that has CLOSED is priced on
 * the plan the account was on when the month closed, and only where
 * `AccountCommercialPlanHistory` recorded that plan with a known start: a plan
 * changed in November never re-prices October (team lead, 2026-11-14). Where
 * history does not reach the month — an account nothing has recorded since the
 * history began, or the state a first recorded change replaced — the row is
 * refused (`plan_history_unknown`), never billed on today's plan or on the last
 * state history happens to hold. B stays the baseline of that plan in force at
 * issue (2026-11-07). Rows an invoice already issued replay their frozen
 * snapshot either way. The legacy A/B split is not regenerated any more and
 * keeps its own rules.
 *
 * ## Nothing is ever dropped — including the free devices
 *
 * An entry with no resolvable account, or an account with no classification,
 * keeps its row and goes to غير_مصنف. Financial rows disappearing because a
 * link is missing is the one outcome worse than an ugly file. (A non-free row a
 * supplier-ratio export cannot PRICE is different: that stops the whole ZIP so
 * nobody is billed on a guess — the row is not silently dropped, the export is
 * refused and the account is named.)
 *
 * A device marked مجاني used to be the one exception: it was skipped outright
 * and appeared in no workbook. Finance reversed that, because "we are not
 * billing for this device" is something the archive has to be able to SAY, and
 * a row that is simply absent says nothing — it is indistinguishable from a
 * device nobody captured a payment for. So a free row stays in the population,
 * is priced at 0.00 by `CustomerDueAmount`, and is filed in مجاني.xlsx with its
 * classification and entity still on it.
 *
 * The ledger is untouched either way. This decides what a generated document
 * says; it has never decided what the supplier was paid.
 */
final readonly class InvoicePopulation
{
    /**
     * The owner's word for a device that is not CHARGED FOR.
     *
     * Free text in `starlink_accounts.financial_status`, not an enum — this is
     * the one value the invoice cares about, so it is named here rather than a
     * vocabulary being invented for the column.
     *
     * It no longer means "not invoiced". The device is invoiced, at 0.00, in its
     * own workbook: see the class note.
     */
    private const FREE = 'مجاني';

    /** The policy stamped on a row priced by the supplier-ratio contract. */
    private const POLICY_SUPPLIER_RATIO = 'supplier_ratio_v1';

    /** The policy stamped on a free row under the supplier-ratio export (due 0). */
    private const POLICY_FREE = 'free';

    public function __construct(
        private ProviderBillingAccountNumberResolver $numbers,
        private ProviderBillingLeventAccountResolver $accounts,
        private AccountCommercialPlanHistory $history,
    ) {}

    /**
     * @param  array<int,array{price_id:?int,quote_id?:?int,customer_due_usd:string,free:bool,pricing_policy?:?string,supplier_amount_minor?:?int,supplier_baseline_minor?:?int,sell_price_minor?:?int}>  $issuedItems  the period's latest revision, by billing-entry id
     * @param  ?CarbonImmutable  $asOf  the issue instant the supplier baseline is read at; defaults to now
     * @param  ?CarbonImmutable  $monthChosenAt  when the caller chose the month; a month still running then is
     *                                           priced as running even if it closed while the issue waited; defaults to `$asOf`
     */
    public function forPeriod(InvoicePeriod $period, array $issuedItems = [], ?CarbonImmutable $asOf = null, ?CarbonImmutable $monthChosenAt = null): InvoicePopulationResult
    {
        // The supplier baseline B is the price in force when the invoice is
        // issued, so it is resolved against one fixed instant for the whole run.
        $asOf ??= CarbonImmutable::now();
        // The whole-month export prices by the supplier-ratio contract; the A/B
        // split keeps its legacy pricing, so this is the one switch between them.
        $ratioPolicy = $period->index === InvoicePeriod::INDEX_MONTH;

        $entries = ProviderBillingEntry::query()
            ->current()
            /*
             * whereDate on both ends, not whereBetween on raw values. The
             * column is DATE and Laravel writes a date-cast attribute through
             * getDateFormat(), so SQLite holds `2026-09-08 00:00:00` where
             * MySQL truncates — the comparison this module was already burned
             * by once. whereDate compiles to each driver's own day comparison.
             */
            ->whereDate('paid_on', '>=', $period->start->toDateString())
            ->whereDate('paid_on', '<=', $period->end->toDateString())
            ->orderBy('id')
            ->get();

        $numbers = $this->numbers->resolveMany($entries);
        // `classificationRecord` / `entityRecord` are the relation names on
        // StarlinkAccount; `classification` exists as an alias but `entity`
        // does not, so the pair is named consistently here.
        $accounts = $this->accounts->resolveMany($entries, ['classificationRecord', 'entityRecord', 'commercialPlanPrice.plan', 'commercialPriceQuote']);

        $frozenPrices = $issuedItems === []
            ? collect()
            : CommercialPlanPrice::query()->with('plan')->whereKey(array_values(array_unique(array_filter(array_column($issuedItems, 'price_id')))))->get()->keyBy('id');
        $frozenQuotes = $issuedItems === []
            ? collect()
            : CommercialPriceQuote::query()->whereKey(array_values(array_unique(array_filter(array_column($issuedItems, 'quote_id')))))->get()->keyBy('id');

        $rows = [];
        /** @var list<array{entryId:int,accountNumber:?string,reason:string}> $rejections */
        $rejections = [];
        /** @var array<int,?int> $planBaselines per-plan current supplier baseline, cached */
        $planBaselines = [];
        // When this month closed, or null while it is still running — then
        // every row is priced on the plan in force at issue and history is not
        // read at all (`AccountCommercialPlanHistory::closedAt`).
        $closedAt = AccountCommercialPlanHistory::closedAt($period, $monthChosenAt ?? $asOf);
        $histories = $ratioPolicy && $closedAt !== null
            ? $this->history->periodsFor(array_values(array_map(static fn (StarlinkAccount $account): int => (int) $account->id, $accounts)))
            : [];
        /** @var array{prices:array<int,?CommercialPlanPrice>,quotes:array<int,?CommercialPriceQuote>} $earlier versions a closed month was on, cached */
        $earlier = ['prices' => [], 'quotes' => []];

        foreach ($entries as $entry) {
            $account = $accounts[(int) $entry->id] ?? null;
            $issued = $issuedItems[(int) $entry->id] ?? null;

            /*
             * Free status applies to periods not yet issued, never
             * retroactively (owner, 2026-10-31). A row the latest revision
             * already issued keeps the bucket it was issued in, so marking a
             * device مجاني — or taking it out — moves neither the amount nor
             * the workbook of an invoice that went out, and mints no revision
             * by itself. A supplier correction or a classification move still
             * does, and that revision keeps the row in its issued bucket too.
             *
             * A row no revision issued yet — a new period, or a payment
             * captured after its period was invoiced — reads today's status:
             * nothing records the day a status changed, and none is assumed.
             *
             * Today's status is read from the RESOLVED account, so it applies
             * only when we know exactly which device the payment belongs to.
             * An entry that resolves to no account, or to more than one, is
             * NEVER assumed free: it keeps its unresolved behaviour and lands
             * in غير_مصنف at the ordinary price. Guessing that an unidentified
             * payment is free would zero real money out of an invoice, which
             * is the expensive direction to be wrong in.
             */
            $isFree = is_array($issued) ? $issued['free'] : self::isFree($account?->financial_status);

            $classification = $account?->classificationRecord;
            $entity = $account?->entityRecord;

            $accountNumber = $numbers[(int) $entry->id]->number ?? null;
            $ameen = $account?->ameen_code;
            $financialAmount = $account?->financial_value_amount === null
                ? null
                : (string) $account->financial_value_amount;

            if ($ratioPolicy) {
                // ---- supplier-ratio export (the whole-month invoice) ----
                $priced = $this->priceRatioRow($entry, $account, is_array($issued) ? $issued : null, $isFree, $asOf, $planBaselines,
                    $account === null ? [] : ($histories[(int) $account->id] ?? []), $closedAt, $earlier);
                if (isset($priced['reason'])) {
                    // A non-free row with no usable plan/baseline/sell: the
                    // whole ZIP is refused, the account named, nothing guessed.
                    $rejections[] = ['entryId' => (int) $entry->id, 'accountNumber' => $accountNumber, 'reason' => $priced['reason']];

                    continue;
                }
                $customerDue = $priced['due'];
                $billingFingerprint = $priced['billingFingerprint'];
                $commercialPlanPriceId = null;
                $commercialPriceQuoteId = null;
                $supplierAmountMinor = $priced['a'];
                $supplierBaselineMinor = $priced['b'];
                $sellPriceMinor = $priced['s'];
                $pricingPolicy = $priced['policy'];
            } else {
                // ---- legacy A/B pricing, unchanged (historical batches) ----
                // A historical null price id means legacy pricing, not permission
                // to use today's account price. That fallback preserved the amount
                // below but changed the billing hash and minted a false revision.
                // Recompute legacy hashes from supplier facts so real corrections
                // still show up; never reuse a historical fingerprint wholesale.
                $commercialPrice = is_array($issued)
                    ? $frozenPrices->get($issued['price_id'] ?? 0)
                    : $account?->commercialPlanPrice;
                /*
                 * A data-block account is billed from its frozen quote — the final
                 * price the request was filed at, read off an immutable row — the
                 * same way a fixed plan's account is billed from its price version,
                 * under the same USD/2-place rule, and with the same free override.
                 * The two never combine: an account carries one of them (its only
                 * writers clear the other), and the quote is read first so a stray
                 * pair can never bill the base price of a configuration as its
                 * whole price.
                 */
                $commercialQuote = is_array($issued)
                    ? $frozenQuotes->get($issued['quote_id'] ?? 0)
                    : $account?->commercialPriceQuote;
                $commercialQuoteEligible = $commercialQuote?->currency === 'USD'
                    && (int) $commercialQuote->minor_unit_exponent === 2;
                // A data-block plan's price version is only its BASE price: billed
                // alone it would charge the subscription without its blocks.
                $commercialPriceEligible = ! $commercialQuoteEligible
                    && $commercialPrice?->currency === 'USD'
                    && (int) $commercialPrice->minor_unit_exponent === 2
                    && ! $commercialPrice->plan?->hasDataBlocks();
                $commercialDueCents = match (true) {
                    $isFree => null,
                    $commercialQuoteEligible => (int) $commercialQuote->final_sell_price_minor,
                    $commercialPriceEligible => (int) $commercialPrice->sell_price_minor,
                    default => null,
                };
                $commercialPlanPriceId = $commercialPriceEligible ? (int) $commercialPrice->id : null;
                $commercialPriceQuoteId = $commercialQuoteEligible ? (int) $commercialQuote->id : null;
                // Preserve every previous commercial snapshot. If an old invoice
                // predates this column and has no price id, a newly assigned current
                // plan price — or quote — still must not silently reprice that
                // earlier period. Ordinary legacy rows without a commercial price
                // keep their prior invoice rules.
                $hasFrozenCommercialPrice = is_array($issued)
                    && (($issued['price_id'] ?? null) !== null || ($issued['quote_id'] ?? null) !== null
                        || $account?->commercial_plan_price_id !== null || $account?->commercial_price_quote_id !== null);

                $customerDue = $hasFrozenCommercialPrice
                    ? CustomerDueAmount::fromFrozenInvoiceItem($issued['customer_due_usd'])
                    : ($commercialDueCents === null
                        ? CustomerDueAmount::forEntry((string) $entry->amount_usd, $financialAmount, $isFree)
                        : CustomerDueAmount::forCommercialEntry($commercialDueCents, $isFree));
                $commercialPlanPriceId = $hasFrozenCommercialPrice
                    ? ($issued['price_id'] ?? null)
                    : ($commercialDueCents === null ? null : $commercialPlanPriceId);
                $commercialPriceQuoteId = $hasFrozenCommercialPrice
                    ? ($issued['quote_id'] ?? null)
                    : ($commercialDueCents === null ? null : $commercialPriceQuoteId);
                /*
                 * The derived price is hashed beside the raw supplier facts,
                 * and ONLY where the current rules render something the
                 * contract they replaced did not.
                 *
                 * Without it a pricing-policy change is invisible to the diff:
                 * a 150.00 payment invoiced at 130.00 before the markup has no
                 * raw fact that moves when the markup ships, so `isEmpty()`
                 * would hand back the old artifact and Finance would keep
                 * downloading 130.00 for a row the contract now prices at
                 * 187.50.
                 *
                 * Null for every row that prices as it always did — below 120
                 * and both 65 branches — so those keep their stored hash byte
                 * for byte and the deployment mints them no revision.
                 */
                $billingFingerprint = $commercialDueCents === null
                    ? InvoiceFingerprint::billing(
                        amountUsd: (string) $entry->amount_usd,
                        billingPeriodMonth: $entry->billing_period_month,
                        paidOn: $entry->paid_on?->toDateString(),
                        repricedCents: CustomerDueAmount::repricedCents((string) $entry->amount_usd, $financialAmount),
                    )
                    : InvoiceFingerprint::commercialBilling(
                        amountUsd: (string) $entry->amount_usd,
                        billingPeriodMonth: $entry->billing_period_month,
                        paidOn: $entry->paid_on?->toDateString(),
                        commercialCustomerDueCents: $commercialDueCents,
                    );
                // The legacy contract carries no supplier-ratio snapshot.
                $supplierAmountMinor = null;
                $supplierBaselineMinor = null;
                $sellPriceMinor = null;
                $pricingPolicy = null;
            }

            $rows[] = new InvoiceRow(
                entry: $entry,
                classificationId: $classification?->id,
                classificationName: $classification?->name,
                entityId: $entity?->id,
                entityName: $entity?->name,
                ameenCode: $ameen,
                accountNumber: $accountNumber,
                customerDue: $customerDue,
                isFree: $isFree,
                commercialPlanPriceId: $commercialPlanPriceId,
                billingFingerprint: $billingFingerprint,
                /*
                 * The DERIVED free bucket is hashed, never the raw status.
                 *
                 * Free-ness used to need no hash at all: a free device simply
                 * left the population, so `InvoiceDiff` reported it as REMOVED
                 * and a revision followed from membership alone. Now that the
                 * row stays, that mechanism is gone and the fact has to reach a
                 * fingerprint — the due changes to and from 0.00 and the row
                 * moves between two workbooks, and neither may happen silently.
                 * For an issued row the bucket is the one it was issued in, so
                 * the hash it stored still matches and nothing moves at all.
                 *
                 * `InvoiceFingerprint::masterData()` appends its marker only
                 * when this is true, so a non-free row's hash is byte-identical
                 * to the one already stored against every historical batch.
                 * That is what keeps this feature from reporting the entire
                 * invoiced estate as changed the first time it runs.
                 */
                masterDataFingerprint: InvoiceFingerprint::masterData(
                    classificationId: $classification?->id,
                    classificationName: $classification?->name,
                    entityId: $entity?->id,
                    entityName: $entity?->name,
                    ameenCode: $ameen,
                    accountNumber: $accountNumber,
                    accSnapshot: $entry->acc_snapshot,
                    financialValueAmount: $financialAmount,
                    free: $isFree,
                ),
                commercialPriceQuoteId: $commercialPriceQuoteId,
                supplierAmountMinor: $supplierAmountMinor,
                supplierBaselineMinor: $supplierBaselineMinor,
                sellPriceMinor: $sellPriceMinor,
                pricingPolicy: $pricingPolicy,
            );
        }

        /*
         * Counted from the rows through the SAME function the archive groups
         * by, rather than tallied in the loop above from `$classification`
         * alone.
         *
         * The count means "rows in غير_مصنف.xlsx", and a free device with no
         * classification is not one of them — it is in مجاني.xlsx. Re-deriving
         * the condition here is how the number and the file quietly stop
         * agreeing; asking the row where it went cannot.
         */
        $unclassified = 0;
        foreach ($rows as $row) {
            if ($row->workbookBucket() === InvoiceWorkbookName::UNCLASSIFIED) {
                $unclassified++;
            }
        }

        return new InvoicePopulationResult(
            rows: $rows,
            unclassifiedCount: $unclassified,
            rejections: $rejections,
        );
    }

    /**
     * Price (or reject) one row under the supplier-ratio export.
     *
     * An issued row replays from its frozen snapshot, so a clean re-export
     * mints no revision and a later baseline or sell edit never rewrites it. A
     * new free row owes 0.00 with no inputs. A new non-free row must resolve a
     * fixed plan, its agreed (frozen) sell S and the supplier baseline B in
     * force at `$asOf`; any missing or invalid piece returns a reason, and the
     * generator refuses the whole ZIP rather than bill on a guess.
     *
     * @param  array<string,mixed>|null  $issued
     * @param  array<int,?int>  $planBaselines  per-plan baseline cache (by reference)
     * @param  list<AccountCommercialPlanPeriod>  $periods  the account's plan history, oldest first
     * @param  array{prices:array<int,?CommercialPlanPrice>,quotes:array<int,?CommercialPriceQuote>}  $earlier  earlier versions cache (by reference)
     * @return array{due:CustomerDueAmount,billingFingerprint:string,a:?int,b:?int,s:?int,policy:string}|array{reason:string}
     */
    private function priceRatioRow(ProviderBillingEntry $entry, ?StarlinkAccount $account, ?array $issued, bool $isFree, CarbonImmutable $asOf, array &$planBaselines, array $periods, ?CarbonImmutable $closedAt, array &$earlier): array
    {
        $amountUsd = (string) $entry->amount_usd;
        $month = $entry->billing_period_month;
        $paidOn = $entry->paid_on?->toDateString();

        if ($issued !== null) {
            if (($issued['pricing_policy'] ?? null) === self::POLICY_SUPPLIER_RATIO) {
                // Reference prices for an issued ratio row stay FROZEN at what it
                // was issued with: the supplier baseline B and the agreed sell S.
                // A later plan-price change never re-prices an issued row (owner,
                // 2026-11-07). Only the supplier amount A can move, by a
                // correction to the ledger row.
                $b = (int) $issued['supplier_baseline_minor'];
                $s = (int) $issued['sell_price_minor'];
                $frozenA = (int) $issued['supplier_amount_minor'];
                $currentA = MoneyCents::fromDecimalString($amountUsd);

                if ($currentA === $frozenA) {
                    // Unchanged: replay the exact frozen due so a clean re-export
                    // is a byte-for-byte no-op and mints no revision.
                    return [
                        'due' => CustomerDueAmount::fromFrozenInvoiceItem($issued['customer_due_usd']),
                        'billingFingerprint' => InvoiceFingerprint::supplierRatioBilling($amountUsd, $month, $paidOn, $b, $s, self::POLICY_SUPPLIER_RATIO),
                        'a' => $frozenA,
                        'b' => $b,
                        's' => $s,
                        'policy' => self::POLICY_SUPPLIER_RATIO,
                    ];
                }

                // The supplier amount was CORRECTED after issue. Re-price the
                // corrected row on the NEW amount and the agreed formula, holding
                // B and S at the frozen reference prices (only A changed). The
                // billing fingerprint moves with A, so the generator mints a new
                // revision that clearly carries the recomputed due; every other
                // issued row keeps its frozen due. A correction to an invalid
                // amount is named, exactly as a first issue would be.
                if ($currentA < 0) {
                    return ['reason' => 'negative_supplier_amount'];
                }
                if ($currentA > CustomerDueAmount::MAX_RATIO_MINOR) {
                    return ['reason' => 'amount_exceeds_safe_bound'];
                }

                return [
                    'due' => CustomerDueAmount::forSupplierRatio($currentA, $b, $s, false),
                    'billingFingerprint' => InvoiceFingerprint::supplierRatioBilling($amountUsd, $month, $paidOn, $b, $s, self::POLICY_SUPPLIER_RATIO),
                    'a' => $currentA,
                    'b' => $b,
                    's' => $s,
                    'policy' => self::POLICY_SUPPLIER_RATIO,
                ];
            }

            // An issued free row: 0.00 in مجاني.xlsx, no ratio inputs.
            return [
                'due' => CustomerDueAmount::fromFrozenInvoiceItem($issued['customer_due_usd']),
                'billingFingerprint' => InvoiceFingerprint::billing($amountUsd, $month, $paidOn, null),
                'a' => null, 'b' => null, 's' => null, 'policy' => self::POLICY_FREE,
            ];
        }

        // Free is answered before any price is consulted, exactly as the formula
        // does — a free device owes 0.00 whatever the supplier charged.
        if ($isFree) {
            return [
                'due' => CustomerDueAmount::forSupplierRatio(0, 0, 0, true),
                'billingFingerprint' => InvoiceFingerprint::billing($amountUsd, $month, $paidOn, null),
                'a' => null, 'b' => null, 's' => null, 'policy' => self::POLICY_FREE,
            ];
        }

        $commercial = $this->commercialAt($account, $periods, $closedAt, $earlier);
        if (isset($commercial['reason'])) {
            return ['reason' => $commercial['reason']];
        }
        // A configuration account has no fixed-plan baseline. Configs are hidden
        // and no account uses one today; if one ever reaches an export it is
        // stopped and named, never billed on a guessed price.
        $price = $commercial['price'];
        if ($commercial['quote'] !== null || $price?->plan?->hasDataBlocks()) {
            return ['reason' => 'configuration_account_no_fixed_supplier_price'];
        }
        if ($price === null) {
            return ['reason' => 'no_commercial_plan_resolved'];
        }
        if ($price->currency !== 'USD' || (int) $price->minor_unit_exponent !== 2) {
            return ['reason' => 'sell_price_not_usd'];
        }
        $plan = $price->plan;
        if ($plan === null) {
            return ['reason' => 'no_commercial_plan_resolved'];
        }
        $s = (int) $price->sell_price_minor;

        $planId = (int) $plan->id;
        if (! array_key_exists($planId, $planBaselines)) {
            $current = $this->currentFixedPrice($planId, $asOf);
            $planBaselines[$planId] = $current === null || $current->supplier_price_minor === null
                ? null
                : (int) $current->supplier_price_minor;
        }
        $b = $planBaselines[$planId];
        if ($b === null || $b <= 0) {
            return ['reason' => 'missing_supplier_baseline'];
        }

        $a = MoneyCents::fromDecimalString($amountUsd);
        if ($a < 0) {
            return ['reason' => 'negative_supplier_amount'];
        }

        // An amount past the safe integer bound is a data error (a typo'd price,
        // a bad capture). Name it HERE as a rejection — whole ZIP, account named
        // — rather than let CustomerDueAmount throw an opaque, account-less
        // error that would 422 the whole export with nothing to fix.
        if ($a > CustomerDueAmount::MAX_RATIO_MINOR
            || $b > CustomerDueAmount::MAX_RATIO_MINOR
            || $s > CustomerDueAmount::MAX_RATIO_MINOR) {
            return ['reason' => 'amount_exceeds_safe_bound'];
        }

        return [
            'due' => CustomerDueAmount::forSupplierRatio($a, $b, $s, false),
            'billingFingerprint' => InvoiceFingerprint::supplierRatioBilling($amountUsd, $month, $paidOn, $b, $s, self::POLICY_SUPPLIER_RATIO),
            'a' => $a,
            'b' => $b,
            's' => $s,
            'policy' => self::POLICY_SUPPLIER_RATIO,
        ];
    }

    /**
     * The price version (or quote) the account was on when the month closed.
     *
     * The account's own relations when that is still its plan — every month
     * still running, and a closed month history recorded on the plan the
     * account still carries — so those rows price exactly as they did; an
     * earlier version, read once, when the month closed on a plan the account
     * has since left. A month history does not reach is refused, not resolved.
     *
     * @param  list<AccountCommercialPlanPeriod>  $periods
     * @param  array{prices:array<int,?CommercialPlanPrice>,quotes:array<int,?CommercialPriceQuote>}  $earlier
     * @return array{price:?CommercialPlanPrice,quote:?CommercialPriceQuote}|array{reason:string}
     */
    private function commercialAt(?StarlinkAccount $account, array $periods, ?CarbonImmutable $closedAt, array &$earlier): array
    {
        if ($account === null) {
            return ['price' => null, 'quote' => null];
        }
        $resolved = AccountCommercialPlanHistory::stateAt($account, $periods, $closedAt);
        if (isset($resolved['reason'])) {
            return $resolved;
        }
        $state = $resolved['state'];
        if ($state === AccountCommercialPlanHistory::stateOf($account)) {
            return ['price' => $account->commercialPlanPrice, 'quote' => $account->commercialPriceQuote];
        }

        $priceId = $state['commercial_plan_price_id'];
        $quoteId = $state['commercial_price_quote_id'];
        if ($priceId !== null && ! array_key_exists($priceId, $earlier['prices'])) {
            $earlier['prices'][$priceId] = CommercialPlanPrice::query()->with('plan')->find($priceId);
        }
        if ($quoteId !== null && ! array_key_exists($quoteId, $earlier['quotes'])) {
            $earlier['quotes'][$quoteId] = CommercialPriceQuote::query()->find($quoteId);
        }

        return [
            'price' => $priceId === null ? null : $earlier['prices'][$priceId],
            'quote' => $quoteId === null ? null : $earlier['quotes'][$quoteId],
        ];
    }

    /**
     * The fixed-plan USD price version in force at `$asOf`, or null.
     *
     * Mirrors `PlanPricingService::currentPrice()`'s effective-date resolution
     * (a read, no business rule), kept here so the invoice does not depend on
     * that service's authorisation/audit constructor. The DB holds at most one
     * open version per (plan, currency), so this is deterministic.
     */
    private function currentFixedPrice(int $planId, CarbonImmutable $asOf): ?CommercialPlanPrice
    {
        return CommercialPlanPrice::query()
            ->where('commercial_plan_id', $planId)
            ->where('currency', 'USD')
            ->where('effective_from', '<=', $asOf)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $asOf))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * Is this account's financial status the owner's word for "free"?
     *
     * The answer decides three things that must agree — the price (0.00), the
     * workbook (مجاني.xlsx) and the master-data fingerprint — and it decides
     * none of them here. It is asked once per entry and carried on the row.
     *
     * Whitespace only. The invisible characters a spreadsheet leaves behind —
     * NBSP, the bidi marks, a stray BOM — are the reason a value that looks
     * exactly like `مجاني` can fail a plain `===`, so they are stripped and
     * internal runs collapsed. Nothing else: no synonym list, no prefix match,
     * no stemming. There is no canonical normaliser for this column in the
     * repository, and inventing fuzzy matching for a field that decides whether
     * a device is billed would mean guessing which words the owner considers
     * free. `مجانا` and `free` are deliberately not this.
     *
     * Public so a screen that changes a financial status says what billing
     * will do with exactly the rule billing uses (`AccountBulkEditService`'s
     * preview), rather than a copy that drifts from it.
     */
    public static function isFree(?string $financialStatus): bool
    {
        if ($financialStatus === null) {
            return false;
        }

        $value = preg_replace('/^[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+$/u', '', $financialStatus);
        if (! is_string($value) || $value === '') {
            return false;
        }

        $value = preg_replace('/[\s\x{00A0}]+/u', ' ', $value);

        return is_string($value) && $value === self::FREE;
    }

    /**
     * Current entries carrying no payment day, across the whole ledger.
     *
     * Deliberately NOT scoped to the month being invoiced. `billing_month` is
     * `Y-m` of `paid_on` BY CONSTRUCTION, so a row with no `paid_on` carries a
     * month that did not come from a payment date at all — it is legacy filing
     * metadata that the 2026-09-08 refile left untouched rather than guess at.
     * Counting by it would answer "how many September rows have no day" using a
     * value that is not evidence about September.
     *
     * So the warning is what it honestly is: entries sitting outside every
     * official period, which is a data-quality fact and not a property of
     * period A or period B. It is computed live and stored on no batch.
     *
     * Named `global` in full so no later reader mistakes it for period
     * membership — it is deliberately not scoped to the period, the month, or
     * anything else, and a bare `undatedCount()` beside a period invites
     * exactly that misreading.
     */
    public function globalUndatedCount(): int
    {
        return ProviderBillingEntry::query()
            ->current()
            ->whereNull('paid_on')
            ->count();
    }
}
