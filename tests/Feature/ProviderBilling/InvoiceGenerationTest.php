<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatchItem;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceArtifactBuilder;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulation;
use App\Modules\Accounts\ValueObjects\InvoiceFingerprint;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;
use ZipArchive;

/**
 * Generating a period: when a revision is created, and when one must not be.
 *
 * ## A revision is always COMPLETE
 *
 * Rev 2 is the whole period again, not the rows that arrived after Rev 1.
 * There is no supplement artifact in this model, so the membership assertions
 * below check the FULL set rather than the delta.
 *
 * ## An empty diff must not produce a document
 *
 * Two Finance users pressing Generate a second apart must not manufacture a
 * Rev 2 whose contents equal Rev 1. A second identical financial document is
 * exactly what the revision model exists to avoid, so "nothing changed" means
 * reuse — and that is a decision the generator makes, not a UI nicety.
 *
 * ## A first generation is not a pile of late entries
 *
 * With no previous batch the diff reports every row as NEW — correct, and what
 * drives Rev 1. `hasPreviousRevision` is what stops a caller rendering that as
 * «إضافات متأخرة منذ آخر فاتورة» on an invoice that has never existed before.
 *
 * ## Generating is a REPORTING act
 *
 * It must not settle a day, revert a settlement, or write to the ledger at all.
 * That is asserted rather than assumed, because a reporting feature quietly
 * acquiring a financial side effect is the kind of thing nobody notices until
 * it has run for a month.
 */
final class InvoiceGenerationTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    private function generator(): InvoiceGenerator
    {
        return app(InvoiceGenerator::class);
    }

    private function period(): InvoicePeriod
    {
        return InvoicePeriod::a('2026-09', 15);
    }

    // ---- first generation ----------------------------------------------------

    public function test_the_first_generation_creates_revision_one(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($result->created, 'the first generation did not create a batch');
        $this->assertSame(1, $result->batch->revision);
        $this->assertSame(InvoicePeriod::INDEX_A, $result->batch->period_index);
        $this->assertSame(1, $result->batch->entry_count);

        // The month is reached through the anchor, not duplicated on the batch:
        // a second copy of it would be free to disagree with the row that
        // actually decided the dates.
        $this->assertSame('2026-09', $result->batch->billingMonth());
        $this->assertFalse($result->hasPreviousRevision, 'the first invoice of a month claimed a predecessor');
    }

    public function test_a_batch_cannot_exist_without_its_month_anchor(): void
    {
        /*
         * The structural guarantee, asserted as the database's own refusal
         * rather than as a promise the writer keeps. An official invoice whose
         * month has no fixed split day is a document generated under no
         * boundary — the FK makes it unrepresentable.
         */
        $this->entry(['paid_on' => '2026-09-08']);
        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->expectException(QueryException::class);

        ProviderBillingInvoiceMonth::query()->whereKey($batch->invoice_month_id)->delete();
    }

    public function test_the_batch_records_the_resolved_period_as_evidence(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->assertSame('2026-09-01', $batch->period_start->toDateString());
        $this->assertSame('2026-09-15', $batch->period_end->toDateString());
        $this->assertSame(15, $batch->split_day_used);
    }

    public function test_generation_pins_the_month(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $this->generator()->generate($this->period(), $this->admin());

        $this->assertSame(1, ProviderBillingInvoiceMonth::query()->where('billing_month', '2026-09')->count());
    }

    public function test_every_row_becomes_a_batch_item_with_both_fingerprints(): void
    {
        $a = $this->entry(['paid_on' => '2026-09-08']);
        $b = $this->entry(['paid_on' => '2026-09-09']);

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;
        $items = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $batch->id)->get();

        $this->assertCount(2, $items);
        $this->assertEqualsCanonicalizing(
            [$a->id, $b->id],
            $items->pluck('provider_billing_entry_id')->map(fn ($v) => (int) $v)->all(),
        );
        foreach ($items as $item) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $item->billing_fingerprint);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $item->master_data_fingerprint);
        }
    }

    public function test_the_batch_totals_the_customer_due_rather_than_the_supplier_cost(): void
    {
        // Two rows at 115 supplier cost bill 130 each, not 115.
        $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '115.00']);
        $this->entry(['paid_on' => '2026-09-09', 'amount_usd' => '115.00']);

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->assertSame('260.00', (string) $batch->total_customer_due_usd);
    }

    // ---- nothing changed -> reuse -------------------------------------------

    public function test_regenerating_unchanged_data_reuses_the_existing_revision(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $first = $this->generator()->generate($this->period(), $this->admin());
        $second = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($first->created);
        $this->assertFalse($second->created, 'an unchanged regeneration created a second revision');
        $this->assertSame($first->batch->id, $second->batch->id);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertTrue($second->diff->isEmpty());
    }

    // ---- the late entry ------------------------------------------------------

    public function test_a_late_entry_creates_revision_two_containing_everything(): void
    {
        $a = $this->entry(['paid_on' => '2026-09-08']);
        $b = $this->entry(['paid_on' => '2026-09-09']);
        $c = $this->entry(['paid_on' => '2026-09-10']);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $this->assertSame(3, $rev1->batch->entry_count);

        // The supplier registers a day-15 payment after the invoice went out.
        $d = $this->entry(['paid_on' => '2026-09-15', 'recorded_at' => '2026-09-20 21:00:00']);

        $rev2 = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($rev2->created);
        $this->assertSame(2, $rev2->batch->revision);
        $this->assertSame([$d->id], $rev2->diff->newEntryIds);
        // THIS one really is a late addition, and the flag says so — which is
        // only meaningful because the first generation's flag says the opposite.
        $this->assertTrue($rev2->hasPreviousRevision);

        // COMPLETE, not a delta: Rev 2 holds all four.
        $members = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $rev2->batch->id)
            ->pluck('provider_billing_entry_id')->map(fn ($v) => (int) $v)->all();
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id, $d->id], $members);
        $this->assertSame(4, $rev2->batch->entry_count);
    }

    public function test_the_previous_revision_keeps_its_original_membership(): void
    {
        $a = $this->entry(['paid_on' => '2026-09-08']);
        $rev1 = $this->generator()->generate($this->period(), $this->admin());

        $late = $this->entry(['paid_on' => '2026-09-15']);
        $this->generator()->generate($this->period(), $this->admin());

        // History is not rewritten: Rev 1 still says what it said.
        $rev1Members = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $rev1->batch->id)
            ->pluck('provider_billing_entry_id')->map(fn ($v) => (int) $v)->all();

        $this->assertSame([$a->id], $rev1Members);
        $this->assertNotContains($late->id, $rev1Members);
    }

    public function test_regenerating_an_earlier_period_keeps_its_original_commercial_price_after_plan_change(): void
    {
        $oldPlan = CommercialPlan::create([
            'key' => 'invoice-before-plan-change', 'name_ar' => 'الباقة السابقة', 'status' => 'active',
            'visible_in_new_activation' => true,
        ]);
        $oldPrice = CommercialPlanPrice::create([
            'commercial_plan_id' => $oldPlan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth(),
        ]);
        $newPlan = CommercialPlan::create([
            'key' => 'invoice-after-plan-change', 'name_ar' => 'الباقة الجديدة', 'status' => 'active',
            'visible_in_new_activation' => true,
        ]);
        $newPrice = CommercialPlanPrice::create([
            'commercial_plan_id' => $newPlan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 17500, 'billing_cycle' => 'monthly', 'effective_from' => now(),
        ]);
        $account = $this->account('ACC-PLAN-CHANGE', [
            'commercial_plan_id' => $oldPlan->id,
            'commercial_plan_price_id' => $oldPrice->id,
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-PLAN-CHANGE', 'starlink_account_id' => $account->id,
        ]);

        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $first->batch->id)
            ->where('provider_billing_entry_id', $entry->id)
            ->firstOrFail();
        $this->assertSame($oldPrice->id, $item->commercial_plan_price_id);
        $this->assertSame('115.00', (string) $item->customer_due_usd);

        // This is the account state after a later approved plan change. The old
        // invoice remains tied to the selected price version it was generated with.
        $account->forceFill([
            'commercial_plan_id' => $newPlan->id,
            'commercial_plan_price_id' => $newPrice->id,
        ])->save();
        $regenerated = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($regenerated->created, 'an account price update silently revised an already generated period');
        $this->assertSame(1, $regenerated->batch->revision);
        $this->assertSame('115.00', (string) $item->fresh()->customer_due_usd);
    }

    #[DataProvider('historicalLegacyPrices')]
    public function test_a_later_dynamic_price_does_not_revise_an_invoice_without_a_price_id(string $supplierAmount, string $customerDue): void
    {
        $account = $this->account('ACC-LEGACY-INVOICE');
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => $supplierAmount,
            'acc_snapshot' => 'ACC-LEGACY-INVOICE', 'starlink_account_id' => $account->id,
        ]);
        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->sole();
        $this->assertNull($item->commercial_plan_price_id);
        $this->assertSame($customerDue, (string) $item->customer_due_usd);
        $originalItem = $item->getRawOriginal();
        $originalEntry = $entry->fresh()->getRawOriginal();

        $plan = CommercialPlan::create([
            'key' => 'invoice-later-dynamic-plan', 'name_ar' => 'الباقة الجديدة', 'status' => 'active',
        ]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 17500, 'billing_cycle' => 'monthly', 'effective_from' => now(),
        ]);
        $account->forceFill([
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id,
        ])->save();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($regenerated->created, 'the newer account price created a spurious historical revision');
        $this->assertTrue($regenerated->diff->isEmpty());
        $this->assertSame($first->batch->id, $regenerated->batch->id);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());
        $this->assertSame($originalEntry, $entry->fresh()->getRawOriginal());

        // A real supplier correction must still be detected. Freezing the old
        // hash wholesale would hide it; the issued customer amount stays frozen.
        $entry->forceFill(['amount_usd' => '80.00'])->save();
        $corrected = $this->generator()->generate($this->period(), $this->admin());
        $this->assertTrue($corrected->created);
        $this->assertSame([$entry->id], $corrected->diff->billingChangedEntryIds);
        $correctedItem = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $corrected->batch->id)->sole();
        $this->assertNull($correctedItem->commercial_plan_price_id);
        $this->assertSame($customerDue, (string) $correctedItem->customer_due_usd);
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());
        $this->assertFalse($this->generator()->generate($this->period(), $this->admin())->created);

        // Only a newly invoiced payment uses the account's dynamic price.
        $this->entry([
            'paid_on' => '2026-09-18', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-LEGACY-INVOICE', 'starlink_account_id' => $account->id,
        ]);
        $newPeriod = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $newItem = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $newPeriod->batch->id)->sole();
        $this->assertSame($price->id, $newItem->commercial_plan_price_id);
        $this->assertSame('175.00', (string) $newItem->customer_due_usd);
    }

    // ---- data-block configurations: the frozen quote prices the row ----------

    public function test_a_data_block_account_is_invoiced_at_its_frozen_quote_and_the_item_freezes_it(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account = $this->account('ACC-BLOCKS', [
            'commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id,
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS', 'starlink_account_id' => $account->id,
        ]);
        $originalEntry = $entry->fresh()->getRawOriginal();

        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->sole();

        $this->assertSame('180.00', (string) $item->customer_due_usd);
        $this->assertSame([$quote->id, null], [$item->commercial_price_quote_id, $item->commercial_plan_price_id]);
        $this->assertSame(InvoiceFingerprint::commercialBilling('71.25', $entry->billing_period_month, '2026-09-08', 18000), $item->billing_fingerprint);

        // Every LEVANT price moves afterwards. The quote — and so the issued
        // invoice — does not, and regenerating the period mints no revision.
        $plan = CommercialPlan::query()->findOrFail($quote->commercial_plan_id);
        $later = Carbon::now()->addSecond();
        $this->basePrice($plan, '60.00', 'USD', $later);
        $this->blockPrice($plan, 500, '150.00', 'USD', $later);
        $this->travel(2)->seconds();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());
        $this->assertFalse($regenerated->created, 'a later price revision revised an issued data-block invoice');
        $this->assertTrue($regenerated->diff->isEmpty());
        $this->assertSame('180.00', (string) $item->fresh()->customer_due_usd);

        // The supplier's record is LEVANT's input, never its output.
        $this->assertSame($originalEntry, $entry->fresh()->getRawOriginal());
    }

    public function test_a_later_quote_neither_reprices_nor_revises_an_earlier_period(): void
    {
        $fixedPlan = CommercialPlan::create(['key' => 'invoice-fixed-first', 'name_ar' => 'ثابتة', 'status' => 'active']);
        $fixedPrice = CommercialPlanPrice::create([
            'commercial_plan_id' => $fixedPlan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth(),
        ]);
        $account = $this->account('ACC-FIXED-THEN-BLOCKS', [
            'commercial_plan_id' => $fixedPlan->id, 'commercial_plan_price_id' => $fixedPrice->id,
        ]);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-FIXED-THEN-BLOCKS', 'starlink_account_id' => $account->id,
        ]);
        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->sole();
        $this->assertSame('115.00', (string) $item->customer_due_usd);
        $originalItem = $item->getRawOriginal();

        // The account is later sold a data-block configuration.
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account->forceFill([
            'commercial_plan_id' => $quote->commercial_plan_id,
            'commercial_plan_price_id' => null,
            'commercial_price_quote_id' => $quote->id,
        ])->save();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());
        $this->assertFalse($regenerated->created, 'the new quote revised a period already invoiced at the fixed price');
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());

        // Only a newly invoiced payment uses the quote.
        $this->entry([
            'paid_on' => '2026-09-18', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-FIXED-THEN-BLOCKS', 'starlink_account_id' => $account->id,
        ]);
        $newPeriod = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $newItem = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $newPeriod->batch->id)->sole();
        $this->assertSame([$quote->id, null, '180.00'], [$newItem->commercial_price_quote_id, $newItem->commercial_plan_price_id, (string) $newItem->customer_due_usd]);
    }

    #[DataProvider('historicalLegacyPrices')]
    public function test_a_later_quote_does_not_revise_a_legacy_invoice(string $supplierAmount, string $customerDue): void
    {
        $account = $this->account('ACC-LEGACY-THEN-BLOCKS');
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => $supplierAmount,
            'acc_snapshot' => 'ACC-LEGACY-THEN-BLOCKS', 'starlink_account_id' => $account->id,
        ]);
        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->sole();
        $this->assertSame([null, null, $customerDue], [$item->commercial_plan_price_id, $item->commercial_price_quote_id, (string) $item->customer_due_usd]);
        $originalItem = $item->getRawOriginal();

        ['quote' => $quote] = $this->frozenActivationSelection();
        $account->forceFill(['commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id])->save();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());
        $this->assertFalse($regenerated->created, 'a later quote revised a legacy-priced period');
        $this->assertTrue($regenerated->diff->isEmpty());
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());

        // A genuine supplier correction is still seen; the issued due stays.
        $entry->forceFill(['amount_usd' => '80.00'])->save();
        $corrected = $this->generator()->generate($this->period(), $this->admin());
        $this->assertSame([$entry->id], $corrected->diff->billingChangedEntryIds);
        $this->assertSame($customerDue, (string) ProviderBillingInvoiceBatchItem::query()->where('batch_id', $corrected->batch->id)->sole()->customer_due_usd);
    }

    public function test_moving_from_a_quote_to_a_fixed_price_does_not_revise_the_quote_period(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account = $this->account('ACC-BLOCKS-THEN-FIXED', [
            'commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id,
        ]);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS-THEN-FIXED', 'starlink_account_id' => $account->id,
        ]);
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $this->generator()->generate($this->period(), $this->admin())->batch->id)->sole();
        $originalItem = $item->getRawOriginal();

        $fixedPlan = CommercialPlan::create(['key' => 'invoice-fixed-later', 'name_ar' => 'ثابتة لاحقاً', 'status' => 'active']);
        $fixedPrice = CommercialPlanPrice::create([
            'commercial_plan_id' => $fixedPlan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 9900, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMinute(),
        ]);
        $account->forceFill([
            'commercial_plan_id' => $fixedPlan->id, 'commercial_plan_price_id' => $fixedPrice->id, 'commercial_price_quote_id' => null,
        ])->save();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());
        $this->assertFalse($regenerated->created, 'the new fixed price revised the period invoiced at the quote');
        $this->assertTrue($regenerated->diff->isEmpty());
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());
        $this->assertSame('180.00', (string) $item->fresh()->customer_due_usd);
    }

    public function test_a_data_block_plans_base_price_never_prices_an_invoice_alone(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $base = CommercialPlanPrice::query()->where('commercial_plan_id', $quote->commercial_plan_id)->sole();
        // A stray pair a writer never produces: the plan and its BASE price.
        $stray = $this->account('ACC-BASE-ONLY', ['commercial_plan_id' => $quote->commercial_plan_id, 'commercial_plan_price_id' => $base->id]);
        $control = $this->account('ACC-PLAIN');
        foreach ([[$stray, 'ACC-BASE-ONLY'], [$control, 'ACC-PLAIN']] as [$account, $acc]) {
            $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '71.25', 'acc_snapshot' => $acc, 'starlink_account_id' => $account->id]);
        }

        $this->generator()->generate($this->period(), $this->admin());
        $byAccount = ProviderBillingInvoiceBatchItem::query()->get()->mapWithKeys(fn ($item) => [
            (int) ProviderBillingEntry::query()->findOrFail($item->provider_billing_entry_id)->starlink_account_id => $item,
        ]);

        $this->assertNotSame('40.00', (string) $byAccount[$stray->id]->customer_due_usd, 'the base price was billed as the whole price');
        $this->assertNull($byAccount[$stray->id]->commercial_plan_price_id);
        $this->assertSame((string) $byAccount[$control->id]->customer_due_usd, (string) $byAccount[$stray->id]->customer_due_usd);
    }

    public function test_a_free_data_block_account_owes_nothing(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account = $this->account('ACC-BLOCKS-FREE', [
            'commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id,
            'financial_status' => 'مجاني',
        ]);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS-FREE', 'starlink_account_id' => $account->id,
        ]);

        $control = $this->account('ACC-FREE-PLAIN', ['financial_status' => 'مجاني']);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-FREE-PLAIN', 'starlink_account_id' => $control->id,
        ]);

        $this->generator()->generate($this->period(), $this->admin());
        $items = ProviderBillingInvoiceBatchItem::query()->get()->mapWithKeys(fn ($item) => [
            (int) ProviderBillingEntry::query()->findOrFail($item->provider_billing_entry_id)->starlink_account_id => $item,
        ]);

        // Free outranks every price, the quote included: the row is billed
        // exactly like any free row — same due, same hash, no quote frozen.
        $this->assertSame('0.00', (string) $items[$account->id]->customer_due_usd);
        $this->assertNull($items[$account->id]->commercial_price_quote_id);
        $this->assertSame($items[$control->id]->billing_fingerprint, $items[$account->id]->billing_fingerprint);
    }

    /**
     * The 2026-10-31 ruling on the data-block model: a period invoiced at its
     * frozen quote keeps that amount and workbook when the account is later
     * marked مجاني, and the next period is the one billed 0.00.
     */
    public function test_an_issued_quote_survives_the_account_becoming_free(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account = $this->account('ACC-BLOCKS-THEN-FREE', [
            'classification_id' => $classification->id, 'financial_status' => 'مدفوع',
            'commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id,
        ]);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS-THEN-FREE', 'starlink_account_id' => $account->id,
        ]);
        $first = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->sole();
        $this->assertSame([$quote->id, '180.00', false], [$item->commercial_price_quote_id, (string) $item->customer_due_usd, $item->is_free]);

        $account->forceFill(['financial_status' => 'مجاني'])->save();
        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'the free mark re-issued a period invoiced at its quote');
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($again->batch));
        $this->assertSame('180.00', (string) $again->batch->total_customer_due_usd);

        $this->entry([
            'paid_on' => '2026-09-20', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS-THEN-FREE', 'starlink_account_id' => $account->id,
        ]);
        $periodB = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $next = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $periodB->batch->id)->sole();
        $this->assertSame(['مجاني.xlsx'], $this->entryNames($periodB->batch));
        $this->assertSame([null, '0.00', true], [$next->commercial_price_quote_id, (string) $next->customer_due_usd, $next->is_free]);
    }

    public function test_a_quote_period_survives_the_account_losing_its_commercial_price(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $account = $this->account('ACC-BLOCKS-THEN-LEGACY', [
            'commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id,
        ]);
        $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-BLOCKS-THEN-LEGACY', 'starlink_account_id' => $account->id,
        ]);
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $this->generator()->generate($this->period(), $this->admin())->batch->id)->sole();
        $originalItem = $item->getRawOriginal();

        // A later legacy activation of the same pooled account clears both
        // commercial columns. The period already invoiced at the quote stays.
        $account->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null, 'commercial_price_quote_id' => null])->save();

        $regenerated = $this->generator()->generate($this->period(), $this->admin());
        $this->assertFalse($regenerated->created, 'clearing the account price revised the period invoiced at the quote');
        $this->assertSame($originalItem, $item->fresh()->getRawOriginal());
    }

    public function test_a_quote_in_another_currency_never_prices_an_invoice(): void
    {
        ['quote' => $usdQuote] = $this->frozenActivationSelection();
        // A EUR quote cannot be filed through any offer; written here directly
        // to prove the invoice side converts nothing and borrows nothing.
        $eur = new CommercialPriceQuote;
        $eur->fill([...$usdQuote->only([
            'commercial_plan_id', 'commercial_plan_configuration_id', 'direction', 'block_quantities',
            'total_data_gb', 'pricing_basis', 'components', 'name_snapshot',
        ]), 'currency' => 'EUR', 'minor_unit_exponent' => 2, 'final_sell_price_minor' => 18000])->save();
        $withEur = $this->account('ACC-BLOCKS-EUR', ['commercial_price_quote_id' => $eur->id]);
        $control = $this->account('ACC-NO-COMMERCIAL');
        foreach ([[$withEur, 'ACC-BLOCKS-EUR'], [$control, 'ACC-NO-COMMERCIAL']] as [$account, $acc]) {
            $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '71.25', 'acc_snapshot' => $acc, 'starlink_account_id' => $account->id]);
        }

        $this->generator()->generate($this->period(), $this->admin());
        $byAccount = ProviderBillingInvoiceBatchItem::query()->get()->mapWithKeys(fn ($item) => [
            (int) ProviderBillingEntry::query()->findOrFail($item->provider_billing_entry_id)->starlink_account_id => $item,
        ]);

        // The EUR quote is ignored: the row prices exactly like an account with
        // no commercial price at all.
        $this->assertNull($byAccount[$withEur->id]->commercial_price_quote_id);
        $this->assertSame((string) $byAccount[$control->id]->customer_due_usd, (string) $byAccount[$withEur->id]->customer_due_usd);
        $this->assertNotSame('180.00', (string) $byAccount[$withEur->id]->customer_due_usd);
    }

    public static function historicalLegacyPrices(): array
    {
        return [
            'reduced' => ['55.00', '65.00'],
            'flat' => ['115.00', '130.00'],
            'markup fingerprint' => ['150.00', '187.50'],
        ];
    }

    public function test_a_late_entry_never_appears_in_the_other_period(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);
        $this->generator()->generate($this->period(), $this->admin());

        $late = $this->entry(['paid_on' => '2026-09-15', 'recorded_at' => '2026-09-20 21:00:00']);

        $periodB = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $bMembers = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $periodB->batch->id)
            ->pluck('provider_billing_entry_id')->map(fn ($v) => (int) $v)->all();

        $this->assertNotContains($late->id, $bMembers, 'a period A payment leaked into period B');
    }

    // ---- changes classified --------------------------------------------------

    public function test_a_supplier_correction_is_reported_as_a_billing_change(): void
    {
        $entry = $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '115.00']);
        $this->generator()->generate($this->period(), $this->admin());

        $entry->forceFill(['amount_usd' => '80.00'])->save();
        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertSame([$entry->id], $result->diff->billingChangedEntryIds);
        $this->assertSame([], $result->diff->masterDataChangedEntryIds);
        $this->assertSame(2, $result->batch->revision);
    }

    public function test_moving_a_device_is_reported_as_a_master_data_change(): void
    {
        $old = Classification::query()->create(['name' => 'القديم']);
        $new = Classification::query()->create(['name' => 'الجديد']);
        $account = $this->account('ACC-MOVE', ['classification_id' => $old->id]);
        $entry = $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-MOVE', 'starlink_account_id' => $account->id]);

        $this->generator()->generate($this->period(), $this->admin());
        $account->forceFill(['classification_id' => $new->id])->save();

        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertSame([$entry->id], $result->diff->masterDataChangedEntryIds);
        $this->assertSame([], $result->diff->billingChangedEntryIds);
    }

    // ---- مجاني: never applied retroactively to an issued invoice ---------------

    /**
     * Replaces `test_marking_a_device_free_moves_its_row_and_creates_a_revision`,
     * which itself replaced the older removal test.
     *
     * That test asserted the previous rule: marking an already-invoiced device
     * مجاني minted a revision of the issued period that moved its row into
     * مجاني.xlsx at 0.00. The owner reversed it on 2026-10-31 — previously
     * issued invoices keep their historical amounts, and free status applies to
     * billing periods not yet issued. So the edit now mints nothing for the
     * issued period, and the next period is where it shows: 0.00, in مجاني.xlsx.
     */
    public function test_marking_an_invoiced_device_free_mints_no_revision_and_frees_the_next_period(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-FREE', [
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08',
            'acc_snapshot' => 'ACC-FREE',
            'starlink_account_id' => $account->id,
        ]);
        $this->entry(['paid_on' => '2026-09-09']);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $this->assertSame(2, $rev1->batch->entry_count);
        $this->assertSame('260.00', (string) $rev1->batch->total_customer_due_usd);
        $this->assertEqualsCanonicalizing(['تصنيف.xlsx', 'غير_مصنف.xlsx'], $this->entryNames($rev1->batch));
        $issued = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)
            ->where('provider_billing_entry_id', $entry->id)->sole()->getRawOriginal();

        // The ONLY change: the account's financial status.
        $account->forceFill(['financial_status' => 'مجاني'])->save();

        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'marking a device free re-issued a period that already went out');
        $this->assertTrue($again->diff->isEmpty());
        $this->assertSame($rev1->batch->id, $again->batch->id);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertSame('260.00', (string) $again->batch->fresh()->total_customer_due_usd);
        $this->assertSame($issued, ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)
            ->where('provider_billing_entry_id', $entry->id)->sole()->getRawOriginal(), 'the issued item was rewritten');

        // The next billing period is where free status applies.
        $next = $this->entry([
            'paid_on' => '2026-09-20',
            'acc_snapshot' => 'ACC-FREE',
            'starlink_account_id' => $account->id,
        ]);
        $periodB = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $this->assertSame(['مجاني.xlsx'], $this->entryNames($periodB->batch));
        $this->assertSame('0.00', (string) $periodB->batch->total_customer_due_usd);
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $periodB->batch->id)->sole();
        $this->assertSame([$next->id, true], [(int) $item->provider_billing_entry_id, $item->is_free]);

        // The money is untouched — the ledger is not what this rule edits.
        $this->assertNotNull(ProviderBillingEntry::query()->find($entry->id));
    }

    /**
     * The same rule when the free mark comes from a bulk edit (2026-11-15).
     * The bulk financial status goes through the one-row writer, so it must
     * land exactly as the single edit above does: the issued period mints no
     * revision and keeps every item, and the next period of BOTH devices is
     * 0.00 in مجاني.xlsx — as the bulk preview said.
     */
    public function test_a_bulk_free_mark_keeps_the_issued_period_and_frees_the_next_one(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $admin = $this->admin();
        $accounts = [];
        foreach (['ACC-BULK-1', 'ACC-BULK-2'] as $acc) {
            $accounts[$acc] = $this->account($acc, ['classification_id' => $classification->id, 'financial_status' => 'مدفوع']);
            $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => $acc, 'starlink_account_id' => $accounts[$acc]->id]);
        }

        $rev1 = $this->generator()->generate($this->period(), $admin);
        $this->assertSame('260.00', (string) $rev1->batch->total_customer_due_usd);
        $issued = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->orderBy('id')->get()
            ->map(fn (ProviderBillingInvoiceBatchItem $item): array => $item->getRawOriginal())->all();

        $ids = array_map(fn (StarlinkAccount $account): int => (int) $account->id, array_values($accounts));
        $bulk = app(AccountBulkEditService::class);
        $free = AccountBulkOperation::from(AccountBulkOperation::FINANCIAL_STATUS, 'مجاني');
        $this->assertSame(['becomes_free' => 2, 'stops_free' => 0], $bulk->preview($admin, $ids, $free)['billing']);
        $bulk->apply($admin, $ids, $free);

        $again = $this->generator()->generate($this->period(), $admin);
        $this->assertFalse($again->created, 'a bulk free mark re-issued a period that already went out');
        $this->assertSame($issued, ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->orderBy('id')->get()
            ->map(fn (ProviderBillingInvoiceBatchItem $item): array => $item->getRawOriginal())->all(), 'an issued item was rewritten');

        foreach ($accounts as $acc => $account) {
            $this->entry(['paid_on' => '2026-09-20', 'acc_snapshot' => $acc, 'starlink_account_id' => $account->id]);
        }
        $next = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $admin);
        $this->assertSame(['مجاني.xlsx'], $this->entryNames($next->batch));
        $this->assertSame('0.00', (string) $next->batch->total_customer_due_usd);
        $this->assertSame(2, ProviderBillingInvoiceBatchItem::query()->where('batch_id', $next->batch->id)->where('is_free', true)->count());
    }

    /**
     * Steps 7-8: generating again with nothing changed reuses the revision.
     *
     * The failure this guards is specific and would be invisible: a free marker
     * that varied between two generations — a timestamp, a random nonce, an
     * unstable serialisation — would add and remove the same row forever,
     * minting a revision every time somebody pressed Generate and burying the
     * real ones underneath.
     */
    public function test_an_unchanged_free_row_reuses_the_latest_revision(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $free = $this->account('ACC-ALWAYSFREE', [
            'classification_id' => $classification->id,
            'financial_status' => 'مجاني',
        ]);
        $freeEntry = $this->entry([
            'paid_on' => '2026-09-08',
            'acc_snapshot' => 'ACC-ALWAYSFREE',
            'starlink_account_id' => $free->id,
        ]);
        $billed = $this->entry(['paid_on' => '2026-09-09']);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());

        // Replaces the old assertion that a free device was NOT invoiced: it is
        // invoiced now, and both rows are members.
        $this->assertSame(2, $rev1->batch->entry_count);

        $second = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($second->created, 'a stable free device manufactured a revision');
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());

        $members = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $rev1->batch->id)
            ->pluck('provider_billing_entry_id')->map(fn ($v) => (int) $v)->all();

        $this->assertEqualsCanonicalizing([$freeEntry->id, $billed->id], $members);
    }

    /**
     * Replaces `test_leaving_free_moves_the_row_back_and_creates_a_revision`.
     *
     * That test asserted that a device leaving مجاني re-priced the period it
     * was already invoiced free in. The same 2026-10-31 ruling covers both
     * directions — an issued invoice keeps its historical amounts — so the
     * issued 0.00 stands and the device is billed again from the next period,
     * which is where revenue that must not be lost is now asserted.
     */
    public function test_leaving_free_after_issue_mints_no_revision_and_bills_the_next_period(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-RETURNS', [
            'classification_id' => $classification->id,
            'financial_status' => 'مجاني',
        ]);
        $this->entry([
            'paid_on' => '2026-09-08',
            'acc_snapshot' => 'ACC-RETURNS',
            'starlink_account_id' => $account->id,
            'amount_usd' => '200.00',
        ]);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $this->assertSame(['مجاني.xlsx'], $this->entryNames($rev1->batch));
        $this->assertSame('0.00', (string) $rev1->batch->total_customer_due_usd);
        $this->assertTrue(ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->sole()->is_free);

        $account->forceFill(['financial_status' => 'مدفوع'])->save();

        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'a device leaving مجاني re-priced a period it was issued free in');
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());

        // Back to the pricing rules from the next period, and to the MARKUP
        // rather than the flat rate: 200 is at or above 120, so 250.00.
        $this->entry([
            'paid_on' => '2026-09-20',
            'acc_snapshot' => 'ACC-RETURNS',
            'starlink_account_id' => $account->id,
            'amount_usd' => '200.00',
        ]);
        $periodB = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($periodB->batch));
        $this->assertSame('250.00', (string) $periodB->batch->total_customer_due_usd);
    }

    /**
     * Defect #3 of the dynamic-plans review, at the price it was found at.
     *
     * An account invoiced at its frozen commercial price of 115.00 and then
     * marked مجاني used to come back as a revision that filed the row in
     * مجاني.xlsx while still billing 115.00 — the price frozen, the bucket
     * live. Under the 2026-10-31 ruling the issued row keeps both.
     */
    public function test_an_issued_commercial_price_survives_the_account_becoming_free(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $plan = CommercialPlan::create(['key' => 'invoice-then-free', 'name_ar' => 'باقة الأعمال', 'status' => 'active']);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth(),
        ]);
        $account = $this->account('ACC-COMMERCIAL-FREE', [
            'classification_id' => $classification->id, 'financial_status' => 'مدفوع',
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id,
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-COMMERCIAL-FREE', 'starlink_account_id' => $account->id,
        ]);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->sole();
        $this->assertSame([$price->id, '115.00', false], [$item->commercial_plan_price_id, (string) $item->customer_due_usd, $item->is_free]);

        $account->forceFill(['financial_status' => 'مجاني'])->save();
        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'the free mark re-issued a commercially priced period');
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($again->batch));
        $this->assertSame('115.00', (string) $again->batch->total_customer_due_usd);

        // A genuine supplier correction still reaches the invoice, and its
        // revision keeps the row where it was issued: billed, at its price.
        $entry->forceFill(['amount_usd' => '80.00'])->save();
        $corrected = $this->generator()->generate($this->period(), $this->admin());
        $this->assertTrue($corrected->created);
        $this->assertSame([$entry->id], $corrected->diff->billingChangedEntryIds);
        $this->assertSame([], $corrected->diff->masterDataChangedEntryIds);
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($corrected->batch));
        $this->assertSame('115.00', (string) $corrected->batch->total_customer_due_usd);
        $this->assertFalse(ProviderBillingInvoiceBatchItem::query()->where('batch_id', $corrected->batch->id)->sole()->is_free);

        // And the next period is free.
        $this->entry([
            'paid_on' => '2026-09-20', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-COMMERCIAL-FREE', 'starlink_account_id' => $account->id,
        ]);
        $periodB = $this->generator()->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
        $this->assertSame(['مجاني.xlsx'], $this->entryNames($periodB->batch));
        $this->assertSame('0.00', (string) $periodB->batch->total_customer_due_usd);
        $this->assertNull(ProviderBillingInvoiceBatchItem::query()->where('batch_id', $periodB->batch->id)->sole()->commercial_plan_price_id);
    }

    /**
     * A supplier correction on a legacy-priced row after the free mark.
     *
     * The correction is a real change and mints a revision that names it; the
     * row is priced from the corrected amount by the ordinary rules, because it
     * was issued as billable — the free mark that came later does not ride in
     * on the correction.
     */
    public function test_a_supplier_correction_after_the_free_mark_is_priced_as_issued(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-CORRECTED', ['classification_id' => $classification->id, 'financial_status' => 'مدفوع']);
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '115.00',
            'acc_snapshot' => 'ACC-CORRECTED', 'starlink_account_id' => $account->id,
        ]);
        $this->generator()->generate($this->period(), $this->admin());

        $account->forceFill(['financial_status' => 'مجاني'])->save();
        $entry->forceFill(['amount_usd' => '160.00'])->save();
        $corrected = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($corrected->created);
        $this->assertSame([$entry->id], $corrected->diff->billingChangedEntryIds);
        $this->assertSame([], $corrected->diff->masterDataChangedEntryIds, 'the free mark rode in on the correction');
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($corrected->batch));
        $this->assertSame('200.00', (string) $corrected->batch->total_customer_due_usd);
    }

    /**
     * A classification move is still current-state-wins and still mints a
     * revision; it carries the issued bucket with it rather than the newer free
     * mark, so the row moves workbook by classification and not into مجاني.
     */
    public function test_a_move_after_the_free_mark_keeps_the_issued_bucket(): void
    {
        $old = Classification::query()->create(['name' => 'القديم']);
        $new = Classification::query()->create(['name' => 'الجديد']);
        $account = $this->account('ACC-MOVED-FREE', ['classification_id' => $old->id, 'financial_status' => 'مدفوع']);
        $entry = $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-MOVED-FREE', 'starlink_account_id' => $account->id]);
        $this->generator()->generate($this->period(), $this->admin());

        $account->forceFill(['financial_status' => 'مجاني', 'classification_id' => $new->id])->save();
        $moved = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($moved->created);
        $this->assertSame([$entry->id], $moved->diff->masterDataChangedEntryIds);
        $this->assertSame(['الجديد.xlsx'], $this->entryNames($moved->batch));
        $this->assertSame('130.00', (string) $moved->batch->total_customer_due_usd);
    }

    /**
     * Items issued before `is_free` existed carry null, and are read from
     * their due: a free row was always issued at 0.00 and any other at 65.00
     * or more. Both directions, so the reading is not one constant answer.
     */
    public function test_an_item_issued_before_the_column_is_read_from_its_due(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $billed = $this->account('ACC-OLD-BILLED', ['classification_id' => $classification->id, 'financial_status' => 'مدفوع']);
        $free = $this->account('ACC-OLD-FREE', ['classification_id' => $classification->id, 'financial_status' => 'مجاني']);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-OLD-BILLED', 'starlink_account_id' => $billed->id]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-OLD-FREE', 'starlink_account_id' => $free->id]);
        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->update(['is_free' => null]);

        $billed->forceFill(['financial_status' => 'مجاني'])->save();
        $free->forceFill(['financial_status' => 'مدفوع'])->save();
        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'a pre-column item was re-issued in the other bucket');
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
    }

    /**
     * The other half of the pre-column reading: a commercial price id is only
     * ever written on a row priced as not free, so an item that carries one is
     * read as billed even at a 0.00 price — the case the due alone would get
     * wrong, and the one an item written by this PR before the column exists.
     */
    public function test_a_pre_column_item_with_a_commercial_price_id_is_read_as_billed(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $plan = CommercialPlan::create(['key' => 'invoice-zero-price', 'name_ar' => 'باقة مجانية السعر', 'status' => 'active']);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 0, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth(),
        ]);
        $account = $this->account('ACC-ZERO-PRICE', [
            'classification_id' => $classification->id, 'financial_status' => 'مدفوع',
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id,
        ]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-ZERO-PRICE', 'starlink_account_id' => $account->id]);
        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->sole();
        $this->assertSame([$price->id, '0.00'], [$item->commercial_plan_price_id, (string) $item->customer_due_usd]);
        $item->forceFill(['is_free' => null])->save();

        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'a billed 0.00 commercial item was re-read as free');
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($again->batch));
    }

    /**
     * The recorded bucket is the record; the due is only read where nothing
     * was recorded. A billed item issued at 0.00 — which a 0.00 price would
     * produce — must not be re-read as free and re-issued in مجاني.xlsx.
     */
    public function test_a_recorded_bucket_wins_over_the_due_it_was_issued_at(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-ZERO-BILLED', ['classification_id' => $classification->id, 'financial_status' => 'مدفوع']);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-ZERO-BILLED', 'starlink_account_id' => $account->id]);
        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        ProviderBillingInvoiceBatchItem::query()->where('batch_id', $rev1->batch->id)->update(['customer_due_usd' => '0.00']);

        $again = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($again->created, 'a billed item issued at 0.00 was re-read as free');
    }

    /**
     * The boundary the ruling leaves open, pinned so it is not changed by
     * accident: a payment captured AFTER its period was issued is a row no
     * revision issued, so it reads today's status. Nothing records when an
     * account became free; deciding that such a late row should bill at the
     * status the period was issued under needs an effective-date rule the
     * owner has not made.
     */
    public function test_a_late_payment_for_a_now_free_account_reads_todays_status(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-LATE-FREE', ['classification_id' => $classification->id, 'financial_status' => 'مدفوع']);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-LATE-FREE', 'starlink_account_id' => $account->id]);
        $this->generator()->generate($this->period(), $this->admin());

        $account->forceFill(['financial_status' => 'مجاني'])->save();
        $late = $this->entry(['paid_on' => '2026-09-10', 'acc_snapshot' => 'ACC-LATE-FREE', 'starlink_account_id' => $account->id]);
        $rev2 = $this->generator()->generate($this->period(), $this->admin());

        $this->assertSame([$late->id], $rev2->diff->newEntryIds);
        $this->assertEqualsCanonicalizing(['تصنيف.xlsx', 'مجاني.xlsx'], $this->entryNames($rev2->batch));
        $this->assertSame('130.00', (string) $rev2->batch->total_customer_due_usd);
    }

    /**
     * The compatibility guarantee, stated as a test.
     *
     * An arbitrary change between two NON-free statuses renders nothing
     * differently — same workbook, same price, same cells — so it must mint no
     * revision at all. This is the assertion that would fail if the raw
     * `financial_status` were hashed instead of the derived bucket, and it is
     * the same mechanism that stops this feature reporting the whole invoiced
     * estate as changed the first time it runs: a non-free row's fingerprint
     * does not move.
     */
    public function test_an_edit_between_two_non_free_statuses_mints_nothing(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-RENAMED', [
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
        ]);
        $this->entry([
            'paid_on' => '2026-09-08',
            'acc_snapshot' => 'ACC-RENAMED',
            'starlink_account_id' => $account->id,
        ]);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());

        foreach (['مدفوع مسبقاً', 'قيد التحصيل', 'مجانا', 'free', ''] as $status) {
            $account->forceFill(['financial_status' => $status])->save();

            $again = $this->generator()->generate($this->period(), $this->admin());

            $this->assertFalse(
                $again->created,
                "changing the status to '{$status}' minted a revision of an unchanged document",
            );
        }

        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertSame(1, $rev1->batch->revision);
    }

    public function test_a_stored_non_free_fingerprint_survives_this_feature(): void
    {
        /*
         * The other half of the no-mass-revision proof, at the level the failure
         * would actually appear: through the generator and the stored batch
         * items, not just through the value object.
         *
         * A batch is generated, and its items are then compared against a fresh
         * population of the same unchanged period. Every stored fingerprint must
         * still match — if the free bucket had been added to the hash of ordinary
         * rows, all of these would differ and the next Generate on every period
         * in production would report its entire membership as changed.
         */
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        foreach (['ACC-P1', 'ACC-P2', 'ACC-P3'] as $index => $acc) {
            $account = $this->account($acc, [
                'classification_id' => $classification->id,
                'financial_status' => $index === 0 ? null : 'مدفوع',
            ]);
            $this->entry([
                'paid_on' => '2026-09-08',
                'acc_snapshot' => $acc,
                'starlink_account_id' => $account->id,
            ]);
        }

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $stored = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $batch->id)
            ->pluck('master_data_fingerprint', 'provider_billing_entry_id')
            ->all();
        $this->assertCount(3, $stored);

        foreach (app(InvoicePopulation::class)->forPeriod($this->period())->rows as $row) {
            $this->assertSame(
                $stored[$row->entry->id],
                $row->masterDataFingerprint,
                'a non-free row would be reported as master-data changed',
            );
        }
    }

    // ---- a revision that existed BEFORE this feature -------------------------

    /**
     * The legacy billing fingerprints, taken from the base SHA rather than from
     * this branch.
     *
     * Computed by loading `InvoiceFingerprint` and `MoneyCents` verbatim out of
     * `52da1322314f49074d3c424f9a87961715964000` in a separate process and
     * printing the result. They are what a batch generated before the markup
     * actually stored, which is the only thing that makes the tests below a
     * deployment regression rather than two runs of the same new code agreeing
     * with each other.
     *
     * All four share `billing_period_month` `2026-09` and `paid_on`
     * `2026-09-08`, which is what `historicalRevision()` writes.
     */
    private const LEGACY_BILLING_FINGERPRINT = [
        '150.00' => '53c1170f06714c92e7c08f18c7ed667002b1d69118529ac7933f538d6145b482',
        '120.00' => 'ba8dd7fef81b02f23f1e7983eb97d3fa4c5f585d241f58aa8cbea973fb956259',
        '119.00' => '555de86db845cfc635ad8a74f2c935de0d648acc3656d4a2469cab68ef335c62',
        '55.00' => '18c787b6219f7d84461454fcf5eea59265cf9d7c6e9109c4289003093acf1c47',
        '40.00' => '3d3a032d17e8b62a879726cb4b758d8eda88a76f2bc2146987842945ff046425',
    ];

    /**
     * An invoice revision as it stood before this feature shipped.
     *
     * Written by hand, not generated. The batch row and its item are inserted
     * with the PRE-FEATURE billing fingerprint above and the legacy customer
     * due, so the next generation is genuinely comparing new code against an old
     * document.
     *
     * The master-data fingerprint is taken from the current code, and that is
     * sound rather than convenient: `InvoiceFingerprintTest` pins, against
     * golden hex from the same base SHA, that a non-free row's master hash is
     * byte-identical to the pre-feature one. Every caller below also asserts
     * `masterDataChangedEntryIds` is EMPTY, so if that identity ever broke the
     * tests would fail rather than pass for the wrong reason.
     *
     * @return array{0:ProviderBillingEntry,1:ProviderBillingInvoiceBatch}
     */
    private function historicalRevision(
        string $amountUsd,
        string $legacyDue,
        ?string $accountFinancialValue = null,
    ): array {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-LEGACY', [
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
            'financial_value_amount' => $accountFinancialValue,
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08',
            'billing_period_month' => '2026-09',
            'amount_usd' => $amountUsd,
            'acc_snapshot' => 'ACC-LEGACY',
            'starlink_account_id' => $account->id,
        ]);

        $anchor = new ProviderBillingInvoiceMonth;
        $anchor->forceFill(['billing_month' => '2026-09', 'split_day' => 15])->save();

        $batch = new ProviderBillingInvoiceBatch;
        $batch->forceFill([
            'invoice_month_id' => $anchor->id,
            'period_index' => InvoicePeriod::INDEX_A,
            'revision' => 1,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-15',
            'split_day_used' => 15,
            'entry_count' => 1,
            'classification_file_count' => 1,
            'unclassified_count' => 0,
            'total_customer_due_usd' => $legacyDue,
            // A path from before this branch. Nothing reads the bytes; what
            // matters is that the row is not rewritten by the next generation.
            'zip_disk_path' => '2026-09/A/rev-1-legacy.zip',
            'zip_sha256' => str_repeat('a', 64),
            'generated_by_user_id' => $this->admin()->id,
            'generated_at' => now()->subMonth(),
        ])->save();

        $item = new ProviderBillingInvoiceBatchItem;
        $item->forceFill([
            'batch_id' => $batch->id,
            'provider_billing_entry_id' => $entry->id,
            'billing_fingerprint' => self::LEGACY_BILLING_FINGERPRINT[$amountUsd],
            'master_data_fingerprint' => InvoiceFingerprint::masterData(
                classificationId: (int) $classification->id,
                classificationName: 'تصنيف',
                entityId: null,
                entityName: null,
                ameenCode: null,
                accountNumber: $account->account_number,
                accSnapshot: 'ACC-LEGACY',
                financialValueAmount: $accountFinancialValue,
                free: false,
            ),
            'classification_id' => $classification->id,
            'customer_due_usd' => $legacyDue,
        ])->save();

        return [$entry, $batch->refresh()];
    }

    /**
     * The blocker this section exists for.
     *
     * A 150.00 payment invoiced at 130.00 before the markup shipped. NOTHING
     * about it changes on deployment: the supplier amount, the billing month,
     * the payment day, the classification, the account and its financial value
     * are all exactly as they were, and the account is still not free.
     *
     * Before the derived price was hashed, both fingerprints therefore matched,
     * `InvoiceDiff::isEmpty()` returned true, and the generator handed back the
     * old artifact — Finance would have gone on downloading a document 57.50
     * short with the system reporting it as current.
     */
    public function test_a_pre_feature_row_at_150_is_repriced_into_a_new_revision(): void
    {
        [$entry, $legacy] = $this->historicalRevision('150.00', '130.00');

        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($result->created, 'the markup reused a revision priced under the old contract');
        $this->assertSame(2, $result->batch->revision);

        // A BILLING change: what the supplier's payment is worth to the invoice
        // moved. The account did not move, and saying it had would send somebody
        // looking for an ownership edit that never happened.
        $this->assertSame([$entry->id], $result->diff->billingChangedEntryIds);
        $this->assertSame([], $result->diff->masterDataChangedEntryIds);
        $this->assertSame([], $result->diff->newEntryIds);
        $this->assertSame([], $result->diff->removedEntryIds);

        // The new document says what the current contract says.
        $this->assertSame('187.50', (string) $result->batch->total_customer_due_usd);
        $this->assertSame(
            ['187.50'],
            array_column($this->rowsOf($result->batch, 'تصنيف.xlsx'), 2),
        );

        // And the old one is untouched: a previous revision is a historical
        // document, not a draft.
        $legacy->refresh();
        $this->assertSame(1, $legacy->revision);
        $this->assertSame('130.00', (string) $legacy->total_customer_due_usd);
        $this->assertSame('2026-09/A/rev-1-legacy.zip', $legacy->zip_disk_path);
        $this->assertSame(str_repeat('a', 64), $legacy->zip_sha256);
        $this->assertSame(
            '130.00',
            (string) ProviderBillingInvoiceBatchItem::query()
                ->where('batch_id', $legacy->id)->value('customer_due_usd'),
        );
    }

    public function test_the_repriced_revision_is_then_stable(): void
    {
        // Steps 3 of the regression: once the new revision exists, regenerating
        // unchanged data must reuse it. A reprice component that varied between
        // runs would mint a revision on every press of Generate.
        $this->historicalRevision('150.00', '130.00');

        $second = $this->generator()->generate($this->period(), $this->admin());
        $this->assertTrue($second->created);

        $third = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($third->created, 'a repriced row churned a third revision');
        $this->assertSame(2, $third->batch->revision);
        $this->assertSame(2, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_a_pre_feature_row_at_exactly_120_is_also_repriced(): void
    {
        // The boundary, through the whole stack rather than in the value object.
        [$entry, $legacy] = $this->historicalRevision('120.00', '130.00');

        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertTrue($result->created);
        $this->assertSame([$entry->id], $result->diff->billingChangedEntryIds);
        $this->assertSame('150.00', (string) $result->batch->total_customer_due_usd);
        $this->assertSame('130.00', (string) $legacy->refresh()->total_customer_due_usd);
    }

    /**
     * The compatibility controls, and they are the more important half.
     *
     * Every one of these renders exactly what it rendered before, so its stored
     * fingerprint must still match and the deployment must mint it no revision
     * at all. Without these the fix could have been "hash the due on every row",
     * which would have reported the entire invoiced estate as changed the first
     * time anyone pressed Generate.
     *
     * @return array<string,array{0:string,1:string,2:string|null}>
     */
    public static function rowsTheDeploymentMustNotTouch(): array
    {
        return [
            'the last flat dollar' => ['119.00', '130.00', null],
            'the unconditional 55 rule' => ['55.00', '65.00', null],
            'the sub-55 account-priced-at-65 rule' => ['40.00', '65.00', '65.00'],
            'a sub-55 row the 65 rule does not rescue' => ['40.00', '130.00', null],
        ];
    }

    #[DataProvider('rowsTheDeploymentMustNotTouch')]
    public function test_a_pre_feature_row_whose_price_is_unchanged_mints_no_revision(
        string $amountUsd,
        string $legacyDue,
        ?string $accountFinancialValue,
    ): void {
        $this->historicalRevision($amountUsd, $legacyDue, $accountFinancialValue);

        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse(
            $result->created,
            "a {$amountUsd} row rendering the same {$legacyDue} was given a deployment-only revision",
        );
        $this->assertTrue($result->diff->isEmpty());
        $this->assertSame(1, $result->batch->revision);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertSame($legacyDue, (string) $result->batch->total_customer_due_usd);
    }

    /**
     * One high-cost row walked across the free boundary and back, end to end.
     *
     * Replaces `test_a_repriced_row_crossing_the_free_boundary_and_back`, which
     * asserted that each crossing minted a revision of the issued period —
     * reported as MASTER DATA CHANGED, at 0.00 and then back at 187.50. Under
     * the owner's 2026-10-31 ruling an issued invoice keeps its historical
     * amounts, so neither crossing touches the period that went out: the
     * marked-up 187.50 stands throughout, in its classification workbook.
     * `repricedCents()` still ignores free-ness, which is why the billing hash
     * of this row cannot move with the account edit either.
     */
    public function test_a_repriced_row_keeps_its_issued_price_across_the_free_boundary_and_back(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $account = $this->account('ACC-HIGH', [
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
        ]);
        $this->entry([
            'paid_on' => '2026-09-08',
            'amount_usd' => '150.00',
            'acc_snapshot' => 'ACC-HIGH',
            'starlink_account_id' => $account->id,
        ]);

        $rev1 = $this->generator()->generate($this->period(), $this->admin());
        $this->assertSame('187.50', (string) $rev1->batch->total_customer_due_usd);
        $this->assertSame(['تصنيف.xlsx'], $this->entryNames($rev1->batch));

        foreach (['مجاني', 'مدفوع'] as $status) {
            $account->forceFill(['financial_status' => $status])->save();
            $again = $this->generator()->generate($this->period(), $this->admin());

            $this->assertFalse($again->created, "the status '{$status}' re-issued a period that already went out");
            $this->assertSame($rev1->batch->id, $again->batch->id);
            $this->assertSame('187.50', (string) $again->batch->total_customer_due_usd);
        }
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
    }

    /**
     * Every data row of one workbook, as a list of its seven cells.
     *
     * @return list<list<string>>
     */
    private function rowsOf(ProviderBillingInvoiceBatch $batch, string $entryName): array
    {
        $zip = new ZipArchive;
        $zip->open(Storage::disk(InvoiceArtifactBuilder::DISK)->path((string) $batch->zip_disk_path));
        $bytes = $zip->getFromName($entryName);
        $zip->close();

        $this->assertNotFalse($bytes, "the archive has no {$entryName}");

        $temporary = (string) tempnam(sys_get_temp_dir(), 'wb-').'.xlsx';
        file_put_contents($temporary, (string) $bytes);
        $sheet = IOFactory::createReader('Xlsx')->load($temporary)->getActiveSheet();
        @unlink($temporary);

        $rows = [];
        for ($line = 2; $line <= $sheet->getHighestRow(); $line++) {
            $cells = [];
            for ($column = 1; $column <= 7; $column++) {
                $cells[] = (string) $sheet->getCell([$column, $line])->getValue();
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /** @return list<string> */
    private function entryNames(ProviderBillingInvoiceBatch $batch): array
    {
        $zip = new ZipArchive;
        $zip->open(Storage::disk(InvoiceArtifactBuilder::DISK)->path((string) $batch->zip_disk_path));

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    // ---- the pinned split decides the dates, not the caller ------------------

    /**
     * The overlap case the month anchor exists to prevent.
     *
     * A caller can hold a period it computed earlier — from a page rendered
     * before somebody changed the split, or simply from a stale request body.
     * If the generator trusted it, September would be invoiced 1-10 by one
     * request and 1-15 by another, and days 11-15 would be billed twice.
     *
     * So the period is REBUILT from the month's own anchor, and that is
     * observable: a request carrying a 10 produces a batch ending on the 15th.
     */
    public function test_the_month_anchor_overrides_the_split_the_caller_asked_for(): void
    {
        $this->entry(['paid_on' => '2026-09-12']);

        // Pin September at 15 first, exactly as a previous generation would.
        $this->generator()->generate(InvoicePeriod::a('2026-09', 15), $this->admin());

        // A second caller arrives believing the split is 10.
        $result = $this->generator()->generate(InvoicePeriod::a('2026-09', 10), $this->admin());

        $this->assertSame('2026-09-15', $result->batch->period_end->toDateString(), 'the caller reinterpreted a pinned month');
        $this->assertSame(15, $result->batch->split_day_used);
        // The 12th is inside 1-15, so this is the SAME period and nothing
        // changed — which is only true because the anchor won.
        $this->assertFalse($result->created);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
    }

    /**
     * The device column is part of the master-data fingerprint.
     *
     * «رقم الجهاز» renders `account_number`, so moving a payment onto a
     * different account changes what the workbook says about it. That has to
     * report as MASTER DATA CHANGED — it is an ownership question for whoever
     * moved the device, and the money did not move at all.
     *
     * Asserted because the column was added after the fingerprint was designed:
     * a rendered value that is NOT hashed is a cell that can change between
     * revisions while the system reports nothing happened.
     */
    public function test_changing_the_device_number_is_a_master_data_change(): void
    {
        $account = $this->account('ACC-DEV');
        $account->forceFill(['account_number' => '400'])->save();
        $entry = $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-DEV', 'starlink_account_id' => $account->id]);

        $this->generator()->generate($this->period(), $this->admin());

        $account->forceFill(['account_number' => '401'])->save();
        $result = $this->generator()->generate($this->period(), $this->admin());

        $this->assertSame([$entry->id], $result->diff->masterDataChangedEntryIds);
        $this->assertSame([], $result->diff->billingChangedEntryIds, 'a device number change reported as a money change');
    }

    // ---- counts carried onto the batch ---------------------------------------

    public function test_the_batch_records_the_unclassified_count(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);                              // unclassified
        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);         // undated

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->assertSame(1, $batch->entry_count);
        $this->assertSame(1, $batch->unclassified_count);
    }

    /**
     * Replaces the `undated_count` half of the assertion above.
     *
     * An entry with no `paid_on` belongs to NO period, so a count of them is
     * not a property of period A or period B and is not written onto either.
     * Persisting it also meant scoping it by `billing_month` — which is `Y-m`
     * of `paid_on` by construction, so on an undated row it is legacy filing
     * metadata rather than evidence about the month being invoiced.
     */
    public function test_the_undated_warning_is_not_stored_on_a_batch(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);
        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);
        $this->entry(['paid_on' => null, 'billing_month' => '2026-08']);

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->assertArrayNotHasKey('undated_count', $batch->getAttributes());
        // It is answered live, over the whole ledger, by the population.
        $this->assertSame(2, app(InvoicePopulation::class)->globalUndatedCount());
    }

    public function test_the_file_count_is_one_per_classification_plus_the_unclassified_file(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $south = Classification::query()->create(['name' => 'الجنوب']);

        $a = $this->account('ACC-N1', ['classification_id' => $north->id]);
        $b = $this->account('ACC-N2', ['classification_id' => $north->id]);
        $c = $this->account('ACC-S1', ['classification_id' => $south->id]);

        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-N1', 'starlink_account_id' => $a->id]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-N2', 'starlink_account_id' => $b->id]);
        $this->entry(['paid_on' => '2026-09-09', 'acc_snapshot' => 'ACC-S1', 'starlink_account_id' => $c->id]);
        $this->entry(['paid_on' => '2026-09-10']);   // no account at all

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        // Two classifications sharing three payments are two workbooks, not
        // three; the homeless row adds غير_مصنف.
        $this->assertSame(3, $batch->classification_file_count);
        $this->assertSame(4, $batch->entry_count);
        $this->assertSame(1, $batch->unclassified_count);
    }

    public function test_with_nothing_unclassified_there_is_no_extra_file(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $account = $this->account('ACC-ONLY', ['classification_id' => $north->id]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-ONLY', 'starlink_account_id' => $account->id]);

        $batch = $this->generator()->generate($this->period(), $this->admin())->batch;

        $this->assertSame(1, $batch->classification_file_count);
        $this->assertSame(0, $batch->unclassified_count);
    }

    /**
     * The undated warning is not part of what a revision says.
     *
     * A row with no `paid_on` is in no period, so its arrival changes nothing
     * about the invoice for 1-15 — and must not mint a Rev 2 whose content is
     * identical to Rev 1. Persisting the count on the batch would have made
     * exactly that happen, because the stored number would differ.
     */
    public function test_a_new_undated_entry_does_not_create_a_revision(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);
        $first = $this->generator()->generate($this->period(), $this->admin());

        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);
        $second = $this->generator()->generate($this->period(), $this->admin());

        $this->assertFalse($second->created, 'an undated row manufactured a revision');
        $this->assertSame($first->batch->id, $second->batch->id);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        // The warning still rises — it is reported, just not as a revision.
        $this->assertSame(1, app(InvoicePopulation::class)->globalUndatedCount());
    }

    // ---- one month cannot read another's revisions ---------------------------

    /**
     * The latest-revision lookup is scoped to the ANCHOR, not to a period
     * index.
     *
     * Both months have a period A. If the lookup keyed on `period_index` alone
     * — or on a duplicated `billing_month` string that drifted — October would
     * diff against September's batch, report every row as changed, and open at
     * Rev 2 having never been generated.
     */
    public function test_a_month_does_not_see_another_months_revisions(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);
        $september = $this->generator()->generate($this->period(), $this->admin());

        $this->entry(['paid_on' => '2026-10-08', 'billing_month' => '2026-10']);
        $october = $this->generator()->generate(InvoicePeriod::a('2026-10', 15), $this->admin());

        $this->assertTrue($october->created);
        $this->assertSame(1, $october->batch->revision, 'October continued September\'s revision numbering');
        $this->assertFalse($october->hasPreviousRevision, 'October claimed September as its predecessor');
        $this->assertNotSame(
            (int) $september->batch->invoice_month_id,
            (int) $october->batch->invoice_month_id,
            'two months shared one anchor',
        );

        // And September's membership is untouched by October existing.
        $septemberMembers = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $september->batch->id)->count();
        $this->assertSame(1, $septemberMembers);
    }

    // ---- no side effect on the ledger ----------------------------------------

    public function test_generating_does_not_settle_a_day_or_touch_the_ledger(): void
    {
        $entry = $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '115.00']);
        $before = $entry->fresh()->toArray();

        $this->generator()->generate($this->period(), $this->admin());

        // No settlement row was invented, and the entry is byte-identical.
        $this->assertSame(0, \DB::table('provider_billing_day_settlements')->count());
        $this->assertSame($before, $entry->fresh()->toArray(), 'generating an invoice mutated the ledger');
    }

    // ---- helpers -------------------------------------------------------------

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $accNumber, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'N'.substr(md5($accNumber), 0, 6),
            'acc_number' => $accNumber,
            'device_type' => 'standard',
        ]);

        if ($attributes !== []) {
            $account->forceFill($attributes)->save();
        }

        return $account->refresh();
    }

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-'.Str::random(6),
            'billing_account' => 'bg.6',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'billing_period_month' => '2026-09',
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-08',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
