<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatchItem;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Generate one invoice period, or hand back the revision that already says it.
 *
 * ## Everything happens under the month lock
 *
 * `lockMonth()` is taken first and held for the whole decision. That single
 * fact provides three guarantees that would otherwise each need their own
 * mechanism:
 *
 *  - the month's split day is fixed before any date is resolved, so period A
 *    and period B of one month can never be computed from different boundaries
 *    and can never overlap;
 *  - two generations of the SAME period serialise, so the second reads the
 *    revision the first wrote instead of both concluding "none exists";
 *  - the revision number is allocated while nobody else can allocate one.
 *
 * Without it, two clicks a second apart produce either two Rev 1s that collide
 * on the unique index, or two revisions of identical content — a second
 * financial document for the same money.
 *
 * ## Nothing changed means NO new revision
 *
 * The diff is computed inside the lock against the latest batch. Empty means
 * the existing artifact is returned untouched. Blindly incrementing the
 * revision on every request is exactly the failure this prevents.
 *
 * ## A revision is COMPLETE
 *
 * Rev 2 holds the entire period, not the rows that arrived after Rev 1. There
 * is no supplement artifact in this model, so a previous revision's membership
 * is never rewritten and history stays readable.
 *
 * ## A first generation is not a pile of late entries
 *
 * With no previous batch the diff reports every row as NEW, which is correct
 * and is what drives Rev 1. The RESULT therefore says whether a previous
 * revision existed, so a caller cannot render the first invoice of a month as
 * hundreds of additions since a last invoice that never existed.
 *
 * ## The batch belongs to the anchor, structurally
 *
 * A batch carries `invoice_month_id`, not a copy of the month string, and the
 * latest-revision lookup is scoped to that anchor. So two months each holding a
 * period A is ordinary, October cannot read September's revisions, and an
 * official invoice for a month with no fixed split day is refused by the
 * database rather than by a check somebody has to remember.
 *
 * ## Generating is a reporting act
 *
 * It reads `provider_billing_entries` and writes only invoice tables. It never
 * settles a day, never reverts a settlement and never mutates the ledger — a
 * reporting feature that acquires a financial side effect is the kind of defect
 * nobody notices for a month.
 *
 * It also stores no undated count. An entry with no `paid_on` is in no period,
 * so its arrival changes nothing this document says — and persisting the number
 * would have made a new undated row mint a Rev 2 identical to Rev 1. The
 * warning is `InvoicePopulation::globalUndatedCount()`, computed live.
 */
final readonly class InvoiceGenerator
{
    public function __construct(
        private InvoicePeriodPolicy $policy,
        private InvoicePopulation $population,
        private InvoiceArtifactBuilder $artifacts,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  ?CarbonImmutable  $monthChosenAt  when the caller chose `$requested`'s month (the generate action pins
     *                                           the current month at request start); see `InvoicePopulation::forPeriod()`
     */
    public function generate(InvoicePeriod $requested, User $actor, ?CarbonImmutable $monthChosenAt = null): InvoiceGenerationResult
    {
        return DB::transaction(function () use ($requested, $actor, $monthChosenAt): InvoiceGenerationResult {
            // The serialization point, taken before anything is resolved so the
            // PINNED split decides the dates rather than the caller's copy.
            $anchor = $this->policy->lockMonth($requested->billingMonth, $actor);

            /*
             * Rebuilt from the pinned split rather than trusting the period
             * handed in. A caller holding a period computed before the month
             * was pinned would otherwise generate under a boundary this month
             * does not use — precisely the overlap the anchor exists to stop.
             */
            $period = match ($requested->index) {
                // The simplified month-end export: the whole month, no split.
                InvoicePeriod::INDEX_MONTH => InvoicePeriod::month($requested->billingMonth),
                InvoicePeriod::INDEX_A => InvoicePeriod::a($requested->billingMonth, $anchor->split_day),
                default => InvoicePeriod::b($requested->billingMonth, $anchor->split_day),
            };

            // A month is billed under ONE period policy. The whole-month ('m')
            // population is every paid_on in the month, so mixing it with an
            // already-issued half ('a'/'b') would bill the overlap twice under
            // different pricing. Refused whole before anything is priced, so the
            // transition month's issued halves are never re-billed.
            $this->assertNoConflictingPeriodPolicy($anchor, $period);

            $latest = $this->latestBatch($anchor, $period);
            // What the latest revision issued — its commercial price, its due
            // and its free bucket — so a later account edit cannot reprice a
            // row that already went out (`InvoicePopulation::forPeriod()`).
            $issuedItems = $latest === null
                ? []
                : ProviderBillingInvoiceBatchItem::query()
                    ->where('batch_id', $latest->id)
                    ->get(['provider_billing_entry_id', 'commercial_plan_price_id', 'commercial_price_quote_id', 'customer_due_usd', 'is_free', 'pricing_policy', 'supplier_amount_minor', 'supplier_baseline_minor', 'sell_price_minor'])
                    ->mapWithKeys(fn (ProviderBillingInvoiceBatchItem $item): array => [(int) $item->provider_billing_entry_id => [
                        'price_id' => $item->commercial_plan_price_id === null ? null : (int) $item->commercial_plan_price_id,
                        'quote_id' => $item->commercial_price_quote_id === null ? null : (int) $item->commercial_price_quote_id,
                        'customer_due_usd' => (string) $item->customer_due_usd,
                        'free' => $item->issuedFree(),
                        // Supplier-ratio replay: a row issued under that policy
                        // keeps its frozen inputs so a clean re-export is a no-op
                        // and a later price edit never rewrites it.
                        'pricing_policy' => $item->pricing_policy,
                        'supplier_amount_minor' => $item->supplier_amount_minor === null ? null : (int) $item->supplier_amount_minor,
                        'supplier_baseline_minor' => $item->supplier_baseline_minor === null ? null : (int) $item->supplier_baseline_minor,
                        'sell_price_minor' => $item->sell_price_minor === null ? null : (int) $item->sell_price_minor,
                    ]])
                    ->all();
            $result = $this->population->forPeriod($period, $issuedItems, monthChosenAt: $monthChosenAt);

            if ($result->rejections !== []) {
                // A supplier-ratio export with any unpriceable non-free row is
                // refused whole — no ZIP, no partial file — so nobody is billed
                // on a guess. Throwing rolls back the transaction; the caller
                // renders the affected accounts and reasons.
                throw new InvoicePopulationIncompleteException($result->rejections);
            }

            $diff = InvoiceDiff::between(
                previous: $this->fingerprintsOf($latest),
                current: $result->fingerprints(),
            );

            if ($latest !== null && $diff->isEmpty()) {
                // Identical to what was already generated. Hand it back rather
                // than mint a second document saying the same thing.
                return new InvoiceGenerationResult($latest, $diff, created: false, hasPreviousRevision: true);
            }

            /*
             * The ZIP is built BEFORE the batch is written, from the population
             * already in hand, and a failure here propagates so the transaction
             * rolls back.
             *
             * The alternative — commit the revision, then render — is a race
             * with the estate: a classification, an Ameen code or a financial
             * value can move between the two, leaving stored fingerprints that
             * describe one document and a file containing another. Worse, a
             * render that simply fails leaves a committed Rev N whose document
             * never existed. An orphan FILE from a rolled-back attempt is the
             * acceptable direction to fail in; an orphan REVISION is not.
             */
            $revision = ($latest?->revision ?? 0) + 1;
            $artifact = $this->artifacts->build($period, $revision, $result);

            $batch = $this->writeBatch($anchor, $period, $result, $revision, $artifact, $actor);

            $this->audit->success('accounts', 'provider_billing.invoice.generated', $actor, [
                'billing_month' => $period->billingMonth,
                'period_index' => $period->index,
                'period_start' => $period->start->toDateString(),
                'period_end' => $period->end->toDateString(),
                'revision' => $batch->revision,
                'entry_count' => $batch->entry_count,
                'unclassified_count' => $batch->unclassified_count,
                // The figure, not the rows: an audit entry is not a copy of the
                // invoice.
                'total_customer_due_usd' => (string) $batch->total_customer_due_usd,
                // The digest, not the path: an audit row says WHICH document,
                // not where the bytes happen to live today.
                'zip_sha256' => $batch->zip_sha256,
            ]);

            return new InvoiceGenerationResult($batch, $diff, created: true, hasPreviousRevision: $latest !== null);
        }, 3);
    }

    private function latestBatch(ProviderBillingInvoiceMonth $anchor, InvoicePeriod $period): ?ProviderBillingInvoiceBatch
    {
        return ProviderBillingInvoiceBatch::query()
            ->where('invoice_month_id', $anchor->id)
            ->where('period_index', $period->index)
            ->orderByDesc('revision')
            ->first();
    }

    /**
     * A month is billed under one period policy — whole-month OR the two halves,
     * never both. A whole-month ('m') generate is refused when any half ('a'/'b')
     * batch was issued for the month, and a half generate is refused when a
     * whole-month batch exists. Either mix would double-bill the overlapping
     * days. Checked under the month lock so a concurrent generate cannot slip a
     * conflicting policy in between this and the write.
     */
    private function assertNoConflictingPeriodPolicy(ProviderBillingInvoiceMonth $anchor, InvoicePeriod $period): void
    {
        $conflicting = $period->index === InvoicePeriod::INDEX_MONTH
            ? [InvoicePeriod::INDEX_A, InvoicePeriod::INDEX_B]
            : [InvoicePeriod::INDEX_MONTH];

        $existing = ProviderBillingInvoiceBatch::query()
            ->where('invoice_month_id', $anchor->id)
            ->whereIn('period_index', $conflicting)
            ->value('period_index');

        if ($existing !== null) {
            throw new InvoicePeriodPolicyConflictException($period->billingMonth, $period->index, (string) $existing);
        }
    }

    private function fingerprintsOf(?ProviderBillingInvoiceBatch $batch): InvoiceRowFingerprints
    {
        if ($batch === null) {
            return new InvoiceRowFingerprints([]);
        }

        $map = [];
        foreach (ProviderBillingInvoiceBatchItem::query()->where('batch_id', $batch->id)->get() as $item) {
            $map[(int) $item->provider_billing_entry_id] = [
                'billing' => $item->billing_fingerprint,
                'master' => $item->master_data_fingerprint,
            ];
        }

        return new InvoiceRowFingerprints($map);
    }

    private function writeBatch(
        ProviderBillingInvoiceMonth $anchor,
        InvoicePeriod $period,
        InvoicePopulationResult $result,
        int $revision,
        InvoiceArtifact $artifact,
        User $actor,
    ): ProviderBillingInvoiceBatch {
        $totalCents = 0;
        foreach ($result->rows as $row) {
            $totalCents += $row->customerDue->cents;
        }

        $batch = new ProviderBillingInvoiceBatch;
        $batch->forceFill([
            'invoice_month_id' => $anchor->id,
            'period_index' => $period->index,
            'revision' => $revision,
            'period_start' => $period->start->toDateString(),
            'period_end' => $period->end->toDateString(),
            'split_day_used' => $anchor->split_day,
            'entry_count' => count($result->rows),
            // From the archive that was actually written, not recomputed: the
            // count and the file it describes come from one place.
            'classification_file_count' => $artifact->fileCount,
            'unclassified_count' => $result->unclassifiedCount,
            'total_customer_due_usd' => MoneyCents::toDecimalString($totalCents),
            'zip_disk_path' => $artifact->diskPath,
            'zip_sha256' => $artifact->sha256,
            'generated_by_user_id' => $actor->getKey(),
            'generated_at' => now(),
        ])->save();

        foreach ($result->rows as $row) {
            $item = new ProviderBillingInvoiceBatchItem;
            $item->forceFill([
                'batch_id' => $batch->id,
                'provider_billing_entry_id' => $row->entry->id,
                'billing_fingerprint' => $row->billingFingerprint,
                'master_data_fingerprint' => $row->masterDataFingerprint,
                'classification_id' => $row->classificationId,
                'customer_due_usd' => $row->customerDue->toDecimalString(),
                'is_free' => $row->isFree,
                'commercial_plan_price_id' => $row->commercialPlanPriceId,
                'commercial_price_quote_id' => $row->commercialPriceQuoteId,
                // Frozen supplier-ratio inputs + policy, for a row priced that
                // way; null on legacy and free rows.
                'supplier_amount_minor' => $row->supplierAmountMinor,
                'supplier_baseline_minor' => $row->supplierBaselineMinor,
                'sell_price_minor' => $row->sellPriceMinor,
                'pricing_policy' => $row->pricingPolicy,
            ])->save();
        }

        return $batch->refresh();
    }
}
