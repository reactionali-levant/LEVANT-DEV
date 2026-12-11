<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatchItem;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceArtifactBuilder;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicyConflictException;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulation;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationIncompleteException;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationResult;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceRow;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The whole-month export's supplier-ratio pricing and its full-ZIP validation.
 *
 * The A/B legacy pricing is covered by InvoicePopulationTest / InvoiceGeneration
 * Test and is deliberately untouched here. This file proves the MONTH path:
 * the customer due is (A/B)*S / S / S+1.25(A-B) rounded to the whole dollar; the
 * supplier baseline B is the fixed plan's price IN FORCE at issue while the sell
 * S is the account's frozen agreed price; a non-free row with no usable
 * plan/baseline/sell stops the ENTIRE export; free stays 0; and the inputs are
 * snapshotted onto the issued invoice so a later edit cannot rewrite it.
 *
 * The clock is inside September 2026, so September is the month still running
 * — the only month the generate action issues, priced on the plan in force at
 * issue. These ran on the wall clock until #140 and so priced a CLOSED
 * September once October began; a closed month is now priced only from the
 * plan history recorded for it and refused where history does not reach it,
 * which is AccountPlanEffectiveBillingTest's subject, not this file's.
 */
final class SupplierRatioInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00', 'UTC'));
    }

    private function population(): InvoicePopulation
    {
        return app(InvoicePopulation::class);
    }

    private function month(): InvoicePeriod
    {
        return InvoicePeriod::month('2026-09');
    }

    // ---- pricing: each branch, at the population level -----------------------

    public function test_below_the_baseline_passes_the_discount_proportionally(): void
    {
        // B = $100, S = $120, A = $80  ->  0.8 * 120 = $96.00.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');

        $row = $this->onlyRow();
        $this->assertSame('96.00', $row->customerDue->toDecimalString());
        $this->assertSame('supplier_ratio_v1', $row->pricingPolicy);
        $this->assertSame(8000, $row->supplierAmountMinor);
        $this->assertSame(10000, $row->supplierBaselineMinor);
        $this->assertSame(12000, $row->sellPriceMinor);
    }

    public function test_at_the_baseline_the_due_is_our_sell(): void
    {
        // A = B = $100, S = $120  ->  $120.00.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '100.00');

        $this->assertSame('120.00', $this->onlyRow()->customerDue->toDecimalString());
    }

    public function test_above_the_baseline_marks_up_only_the_excess(): void
    {
        // A = $110 over B = $100 at S = $120: 120 + 1.25*10 = 132.50 -> $133.00.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');

        $this->assertSame('133.00', $this->onlyRow()->customerDue->toDecimalString());
    }

    public function test_a_zero_supplier_amount_on_a_non_free_account_is_zero_but_still_needs_prices(): void
    {
        // A real zero charge owes zero — but it is NOT free and NOT missing: the
        // baseline and sell are present and valid, so the row prices (at 0.00)
        // rather than being rejected.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '0.00');

        $row = $this->onlyRow();
        $this->assertSame('0.00', $row->customerDue->toDecimalString());
        $this->assertSame('supplier_ratio_v1', $row->pricingPolicy);
        $this->assertSame(0, $row->supplierAmountMinor);
        $this->assertSame([], $this->population()->forPeriod($this->month())->rejections);
    }

    public function test_a_free_account_is_zero_and_carries_no_ratio_inputs(): void
    {
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00', financialStatus: 'مجاني');

        $result = $this->population()->forPeriod($this->month());
        $row = $this->onlyRowOf($result);
        $this->assertSame('0.00', $row->customerDue->toDecimalString());
        $this->assertTrue($row->isFree);
        $this->assertSame('free', $row->pricingPolicy);
        $this->assertNull($row->supplierBaselineMinor);
        $this->assertSame([], $result->rejections, 'a free account must never trip the missing-price rejection');
    }

    public function test_a_padded_free_value_is_still_free_and_bills_zero(): void
    {
        // The free signal is normalized before the equality check — surrounding
        // whitespace and bidi marks are trimmed — so a value a workbook or the UI
        // left padded still reads as free and bills 0.00. The SPA mirrors this
        // exact rule (resources/js/api/financialStatus.ts) so its «مجاني» toggle
        // reflects such a value as free.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00', financialStatus: "\u{200F} مجاني ");

        $result = $this->population()->forPeriod($this->month());
        $row = $this->onlyRowOf($result);
        $this->assertSame('0.00', $row->customerDue->toDecimalString());
        $this->assertTrue($row->isFree);
        $this->assertSame([], $result->rejections, 'a padded free value must not trip the missing-price rejection');
    }

    // ---- validation: a bad non-free row stops the WHOLE export ---------------

    public function test_a_missing_supplier_baseline_rejects_the_whole_export(): void
    {
        $this->fixedAccountWithEntry(sell: 12000, supplier: null, amountUsd: '80.00');

        $result = $this->population()->forPeriod($this->month());
        $this->assertCount(1, $result->rejections);
        $this->assertSame('missing_supplier_baseline', $result->rejections[0]['reason']);
    }

    public function test_an_account_with_no_commercial_plan_is_rejected(): void
    {
        $account = $this->account('ACC-NOPLAN', ['financial_status' => 'مدفوع']);
        $this->entry(['acc_snapshot' => 'ACC-NOPLAN', 'starlink_account_id' => $account->id, 'amount_usd' => '80.00']);

        $result = $this->population()->forPeriod($this->month());
        $this->assertCount(1, $result->rejections);
        $this->assertSame('no_commercial_plan_resolved', $result->rejections[0]['reason']);
    }

    public function test_a_configuration_account_is_rejected_not_guessed(): void
    {
        $plan = CommercialPlan::create(['key' => 'db-'.Str::random(6), 'name_ar' => 'باقة بلوكات', 'status' => 'active', 'visible_in_new_activation' => true]);
        $plan->forceFill(['configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS])->save();
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 12000, 'supplier_price_minor' => 10000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subDay(),
        ]);
        $account = $this->account('ACC-CFG', ['financial_status' => 'مدفوع', 'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id]);
        $this->entry(['acc_snapshot' => 'ACC-CFG', 'starlink_account_id' => $account->id, 'amount_usd' => '80.00']);

        $result = $this->population()->forPeriod($this->month());
        $this->assertCount(1, $result->rejections);
        $this->assertSame('configuration_account_no_fixed_supplier_price', $result->rejections[0]['reason']);
    }

    public function test_the_sell_is_the_frozen_version_and_the_baseline_is_the_current_one(): void
    {
        // The account was sold at an OLD version (S = $120, no baseline). The
        // plan's CURRENT version carries the baseline B = $100 and a different
        // sell. The invoice must use the frozen S ($120) and the current B
        // ($100): A = $80 -> 0.8 * 120 = $96.00, never 0.8 * (current sell).
        $plan = CommercialPlan::create(['key' => 'fx-'.Str::random(6), 'name_ar' => 'باقة', 'status' => 'active', 'visible_in_new_activation' => true]);
        $sold = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 12000, 'supplier_price_minor' => null, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMonths(2), 'effective_to' => now()->subDay(),
        ]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 20000, 'supplier_price_minor' => 10000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subDay(),
        ]);
        $account = $this->account('ACC-FROZEN', ['financial_status' => 'مدفوع', 'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $sold->id]);
        $this->entry(['acc_snapshot' => 'ACC-FROZEN', 'starlink_account_id' => $account->id, 'amount_usd' => '80.00']);

        $row = $this->onlyRow();
        $this->assertSame('96.00', $row->customerDue->toDecimalString());
        $this->assertSame(12000, $row->sellPriceMinor, 'the agreed (frozen) sell must be used, not the current one');
        $this->assertSame(10000, $row->supplierBaselineMinor, 'the baseline must be the current effective one');
    }

    // ---- the full export (generator): snapshot, total, refusal, re-export ----

    public function test_the_whole_month_generation_persists_the_snapshot_and_total(): void
    {
        [$account, $entry] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');

        $result = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertTrue($result->created);
        $this->assertSame('m', $result->batch->period_index);
        $this->assertSame('133.00', (string) $result->batch->total_customer_due_usd);

        $item = ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $result->batch->id)
            ->where('provider_billing_entry_id', $entry->id)
            ->firstOrFail();
        $this->assertSame('133.00', (string) $item->customer_due_usd);
        $this->assertSame('supplier_ratio_v1', $item->pricing_policy);
        $this->assertSame(11000, (int) $item->supplier_amount_minor);
        $this->assertSame(10000, (int) $item->supplier_baseline_minor);
        $this->assertSame(12000, (int) $item->sell_price_minor);
    }

    public function test_a_missing_baseline_refuses_the_whole_zip_and_writes_no_batch(): void
    {
        $this->fixedAccountWithEntry(sell: 12000, supplier: null, amountUsd: '80.00');

        try {
            app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
            $this->fail('the export should have been refused');
        } catch (InvoicePopulationIncompleteException $e) {
            $this->assertSame('missing_supplier_baseline', $e->rejections[0]['reason']);
        }

        // Refused whole: the transaction rolled back, so no batch exists.
        $this->assertDatabaseCount('provider_billing_invoice_batches', 0);
        $this->assertDatabaseCount('provider_billing_invoice_batch_items', 0);
    }

    public function test_a_clean_re_export_mints_no_new_revision(): void
    {
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');

        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertTrue($first->created);
        $this->assertFalse($second->created, 'an unchanged re-export must reuse the revision, not mint a new one');
        $this->assertSame($first->batch->id, $second->batch->id);
    }

    public function test_an_amount_past_the_safe_bound_refuses_the_whole_zip_by_name(): void
    {
        // S = $2,000,000, past the ~$1M safe integer bound: a data error that is
        // NAMED as a rejection (account listed), not thrown opaquely.
        $this->fixedAccountWithEntry(sell: 200_000_000, supplier: 10000, amountUsd: '80.00');

        try {
            app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
            $this->fail('the over-bound row should have refused the export');
        } catch (InvoicePopulationIncompleteException $e) {
            $this->assertSame('amount_exceeds_safe_bound', $e->rejections[0]['reason']);
        }

        $this->assertDatabaseCount('provider_billing_invoice_batches', 0);
    }

    public function test_a_whole_month_export_is_refused_when_a_half_month_batch_exists(): void
    {
        // paid_on 2026-09-08 falls in half A (days 1-15), so the half batch holds
        // the row; billing it again whole-month would double-bill it.
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');
        $half = app(InvoiceGenerator::class)->generate(InvoicePeriod::a('2026-09', 15), $this->admin());
        $this->assertTrue($half->created);

        try {
            app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
            $this->fail('the whole-month export should have been refused');
        } catch (InvoicePeriodPolicyConflictException $e) {
            $this->assertSame('m', $e->requestedIndex);
            $this->assertSame('a', $e->existingIndex);
        }

        // Only the half batch exists; the refused whole-month generate wrote nothing.
        $this->assertDatabaseCount('provider_billing_invoice_batches', 1);
    }

    public function test_a_half_month_export_is_refused_when_a_whole_month_batch_exists(): void
    {
        $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');
        app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->expectException(InvoicePeriodPolicyConflictException::class);
        app(InvoiceGenerator::class)->generate(InvoicePeriod::b('2026-09', 15), $this->admin());
    }

    // ---- post-issue corrections, baseline freeze, free-status (finding 6/7) --

    public function test_a_supplier_amount_correction_reprices_only_that_row_on_reissue(): void
    {
        // Issued at A=$110, B=$100, S=$120  ->  120 + 1.25*10 = $133.00.
        [, $entry] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');
        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertSame('133.00', (string) $first->batch->total_customer_due_usd);

        // The supplier amount is corrected to $150 after issue. New due holds B
        // and S frozen and moves only with A: 120 + 1.25*50 = 182.50 -> $183.00.
        $entry->forceFill(['amount_usd' => '150.00'])->save();
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertTrue($second->created, 'a corrected supplier amount must mint a new revision');
        $this->assertSame('183.00', (string) $second->batch->total_customer_due_usd);

        $item = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $second->batch->id)->firstOrFail();
        $this->assertSame('183.00', (string) $item->customer_due_usd);
        $this->assertSame(15000, (int) $item->supplier_amount_minor, 'the snapshot A must follow the correction');
        $this->assertSame(10000, (int) $item->supplier_baseline_minor, 'B stays frozen at the issued baseline');
        $this->assertSame(12000, (int) $item->sell_price_minor, 'S stays frozen at the issued sell');

        // The original revision is untouched: its row still reads $133.00.
        $firstItem = ProviderBillingInvoiceBatchItem::query()->where('batch_id', $first->batch->id)->firstOrFail();
        $this->assertSame('133.00', (string) $firstItem->customer_due_usd);
    }

    public function test_a_two_row_correction_moves_only_the_corrected_row_and_leaves_the_original_file_intact(): void
    {
        // Two priced rows in one month:
        //   row 1: A=$110, B=$100, S=$120  ->  120 + 1.25*10 = $133.00
        //   row 2: A=$80,  B=$100, S=$120  ->  0.8 * 120      = $96.00
        [, $corrected] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');
        [, $untouched] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');

        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertTrue($first->created);
        $this->assertSame('229.00', (string) $first->batch->total_customer_due_usd);

        $originalZipSha = $first->batch->zip_sha256;
        $originalZipPath = $first->batch->zip_disk_path;
        $originalRevision = $first->batch->revision;
        $this->assertNotNull($originalZipSha);

        // Correct ONLY row 1's supplier amount to $150 after issue; B and S stay
        // frozen, so the new due is 120 + 1.25*50 = 182.50 -> $183.00. Row 2 is
        // not touched and must stay $96.00.
        $corrected->forceFill(['amount_usd' => '150.00'])->save();
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertTrue($second->created, 'the correction must mint a new revision');
        $this->assertNotSame($first->batch->id, $second->batch->id);
        $this->assertSame('279.00', (string) $second->batch->total_customer_due_usd, '183.00 corrected + 96.00 untouched');

        $correctedItem = $this->itemFor($second->batch->id, $corrected->id);
        $untouchedItem = $this->itemFor($second->batch->id, $untouched->id);
        $this->assertSame('183.00', (string) $correctedItem->customer_due_usd);
        $this->assertSame(15000, (int) $correctedItem->supplier_amount_minor, 'A follows the correction');
        $this->assertSame(10000, (int) $correctedItem->supplier_baseline_minor, 'B stays frozen');
        $this->assertSame(12000, (int) $correctedItem->sell_price_minor, 'S stays frozen');
        $this->assertSame('96.00', (string) $untouchedItem->customer_due_usd, 'the other row is unchanged');

        // Re-exporting AGAIN, with nothing further changed, mints no revision and
        // leaves the corrected row exactly as it was — the correction is not
        // re-applied on top of itself.
        $third = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertFalse($third->created, 'a clean re-export after the correction mints no new revision');
        $this->assertSame($second->batch->id, $third->batch->id);
        $this->assertSame('183.00', (string) $this->itemFor($third->batch->id, $corrected->id)->customer_due_usd);

        // The ORIGINAL invoice file is untouched: same revision, same bytes, same
        // path, and its rows still read the amounts it was issued with.
        $firstReloaded = $first->batch->fresh();
        $this->assertSame($originalRevision, $firstReloaded->revision);
        $this->assertSame($originalZipSha, $firstReloaded->zip_sha256, 'the original ZIP bytes must not change');
        $this->assertSame($originalZipPath, $firstReloaded->zip_disk_path);
        $this->assertSame('229.00', (string) $firstReloaded->total_customer_due_usd);
        $this->assertSame('133.00', (string) $this->itemFor($first->batch->id, $corrected->id)->customer_due_usd);
        $this->assertSame('96.00', (string) $this->itemFor($first->batch->id, $untouched->id)->customer_due_usd);
    }

    public function test_the_original_zip_file_on_disk_keeps_its_byte_fingerprint_across_a_correction(): void
    {
        // Stronger than the DB-column check: read the REAL archive off disk and
        // compare its byte fingerprint before the correction and after the
        // revision is issued. The original file must be byte-for-byte identical.
        [, $entry] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');
        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $disk = Storage::disk(InvoiceArtifactBuilder::DISK);
        $originalPath = (string) $first->batch->zip_disk_path;
        $this->assertTrue($disk->exists($originalPath), 'the issued revision must have written its archive');

        // The bytes actually on disk, and a check that the stored fingerprint
        // describes them (not some other content).
        $shaBefore = hash('sha256', (string) $disk->get($originalPath));
        $this->assertSame($first->batch->zip_sha256, $shaBefore, 'the stored sha256 must describe the bytes on disk');

        // Correct the supplier amount and issue a revision.
        $entry->forceFill(['amount_usd' => '150.00'])->save();
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertTrue($second->created);
        $this->assertNotSame($first->batch->id, $second->batch->id);

        // The ORIGINAL file is still there and its bytes are unchanged.
        $this->assertTrue($disk->exists($originalPath), 'the original archive must not be deleted by the revision');
        $this->assertSame($shaBefore, hash('sha256', (string) $disk->get($originalPath)), 'the original ZIP bytes on disk must be identical after the correction');

        // The revision is a DIFFERENT file whose bytes differ (the due changed).
        $revisionPath = (string) $second->batch->zip_disk_path;
        $this->assertNotSame($originalPath, $revisionPath, 'the revision writes its own file, not over the original');
        $this->assertNotSame($shaBefore, hash('sha256', (string) $disk->get($revisionPath)), 'the revision archive must carry the recomputed due');
    }

    public function test_a_correction_after_a_catalog_price_change_still_uses_the_frozen_reference_prices(): void
    {
        // Two priced rows issued at B=$100, S=$120:
        //   row 1: A=$110 -> 120 + 1.25*10 = $133.00
        //   row 2: A=$80  -> 0.8 * 120      = $96.00
        [$correctedAccount, $corrected] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');
        [, $untouched] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '80.00');

        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertTrue($first->created);
        $this->assertSame('229.00', (string) $first->batch->total_customer_due_usd);

        // AFTER issue, the plan's prices change: a NEW version with B=$150 and
        // S=$200 supersedes the one the invoice was issued on. If an issued row
        // wrongly used today's catalog, the corrected row would read $200 (A=B at
        // the new prices) and the untouched row $107 ((80/150)*200). It must not.
        $plan = CommercialPlan::query()->findOrFail($correctedAccount->commercial_plan_id);
        CommercialPlanPrice::query()->where('commercial_plan_id', $plan->id)->whereNull('effective_to')
            ->update(['effective_to' => now()->subSecond()]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 20000, 'supplier_price_minor' => 15000, 'cost_minor' => null,
            'billing_cycle' => 'monthly', 'effective_from' => now(),
        ]);

        // Now the supplier corrects row 1's amount to $150. The corrected row
        // holds the FROZEN B=$100 and S=$120: 120 + 1.25*50 = 182.50 -> $183.00,
        // never $200. Row 2 keeps its frozen $96.00, never $107.
        $corrected->forceFill(['amount_usd' => '150.00'])->save();
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertTrue($second->created, 'the supplier-amount correction must mint a revision');
        $this->assertSame('279.00', (string) $second->batch->total_customer_due_usd, '183.00 corrected + 96.00 untouched');

        $correctedItem = $this->itemFor($second->batch->id, $corrected->id);
        $this->assertSame('183.00', (string) $correctedItem->customer_due_usd, 'the corrected row uses the FROZEN reference prices, not the new catalog');
        $this->assertSame(15000, (int) $correctedItem->supplier_amount_minor, 'only A follows the correction');
        $this->assertSame(10000, (int) $correctedItem->supplier_baseline_minor, 'B stays the issued baseline, not the new $150');
        $this->assertSame(12000, (int) $correctedItem->sell_price_minor, 'S stays the issued sell, not the new $200');

        $this->assertSame('96.00', (string) $this->itemFor($second->batch->id, $untouched->id)->customer_due_usd, 'the other row keeps its frozen due across the catalog change');
    }

    public function test_marking_an_issued_row_free_after_issue_mints_no_revision_and_keeps_its_amount(): void
    {
        [$account] = $this->fixedAccountWithEntry(sell: 12000, supplier: 10000, amountUsd: '110.00');
        $first = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());
        $this->assertSame('133.00', (string) $first->batch->total_customer_due_usd);

        // Free status is never applied retroactively (DECISIONS 2026-10-31): the
        // issued row keeps its $133.00 and the free mark alone mints no revision.
        $account->forceFill(['financial_status' => 'مجاني'])->save();
        $second = app(InvoiceGenerator::class)->generate($this->month(), $this->admin());

        $this->assertFalse($second->created, 'the free mark alone must not mint a revision for an issued row');
        $this->assertSame('133.00', (string) $second->batch->total_customer_due_usd);
    }

    // ---- helpers -------------------------------------------------------------

    private function onlyRow(): InvoiceRow
    {
        return $this->onlyRowOf($this->population()->forPeriod($this->month()));
    }

    private function itemFor(int $batchId, int $entryId): ProviderBillingInvoiceBatchItem
    {
        return ProviderBillingInvoiceBatchItem::query()
            ->where('batch_id', $batchId)
            ->where('provider_billing_entry_id', $entryId)
            ->firstOrFail();
    }

    private function onlyRowOf(InvoicePopulationResult $result): InvoiceRow
    {
        $this->assertCount(1, $result->rows, 'expected exactly one priced row');

        return $result->rows[0];
    }

    /**
     * A fixed-plan account with a current USD price and one supplier payment.
     *
     * @return array{0:StarlinkAccount,1:ProviderBillingEntry}
     */
    private function fixedAccountWithEntry(int $sell, ?int $supplier, string $amountUsd, string $financialStatus = 'مدفوع'): array
    {
        $plan = CommercialPlan::create(['key' => 'fx-'.Str::random(6), 'name_ar' => 'باقة', 'status' => 'active', 'visible_in_new_activation' => true]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier, 'cost_minor' => null,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subDay(),
        ]);
        $acc = 'ACC-'.Str::random(6);
        $account = $this->account($acc, ['financial_status' => $financialStatus, 'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id]);
        $entry = $this->entry(['acc_snapshot' => $acc, 'starlink_account_id' => $account->id, 'amount_usd' => $amountUsd]);

        return [$account, $entry];
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $accNumber, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => $attributes['account_number'] ?? ('N'.substr(md5($accNumber), 0, 6)),
            'acc_number' => $accNumber,
            'device_type' => 'standard',
        ]);

        unset($attributes['account_number']);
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
