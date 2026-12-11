<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\ProviderBillingInvoiceSplitPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The invoice tables, and the constraints that are the actual design.
 *
 * Four of these assertions are not schema trivia — they are financial
 * invariants expressed in DDL, and if any stops holding the feature is unsafe
 * rather than merely broken:
 *
 *  - UNIQUE(effective_from_month) on the split policy, so one month cannot be
 *    governed by two rival rules whose winner is decided by row order;
 *  - UNIQUE(billing_month) on the anchor, because that row is the LOCK and two
 *    rows for one month is no lock at all;
 *  - UNIQUE(invoice_month_id, period_index, revision), so one period cannot
 *    hold two documents claiming the same revision number;
 *  - the batch → anchor FOREIGN KEY, so an official invoice for a month with no
 *    fixed split day cannot be written at all.
 *
 * ## What replaced the settings singleton
 *
 * There was a `provider_billing_invoice_settings` table here holding "the split
 * day" as one row, and three tests asserting its singleton guard. It is gone,
 * and the tests for it are replaced rather than deleted, because the reason it
 * failed is worth keeping: a single current value cannot say what was in force
 * for a month that closed before it was written, so an October nobody had
 * invoiced resolved against a November decision.
 */
final class InvoiceSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_invoice_table_exists(): void
    {
        foreach ([
            'provider_billing_invoice_split_policies',
            'provider_billing_invoice_months',
            'provider_billing_invoice_batches',
            'provider_billing_invoice_batch_items',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} was not created");
        }
    }

    public function test_the_settings_singleton_is_gone(): void
    {
        // Stated explicitly rather than left as an absence. The singleton was
        // not merely renamed — a table that answers "the split day" with one
        // undated value is the defect, so its return would be a regression.
        $this->assertFalse(Schema::hasTable('provider_billing_invoice_settings'));
    }

    public function test_no_existing_provider_billing_column_was_touched(): void
    {
        // The migration is additive. If it ever starts altering the ledger the
        // whole "reporting only" claim stops being true.
        foreach (['paid_on', 'amount_usd', 'billing_month', 'billing_period_month', 'recorded_at'] as $column) {
            $this->assertTrue(
                Schema::hasColumn('provider_billing_entries', $column),
                "provider_billing_entries.{$column} disappeared",
            );
        }
    }

    // ---- the split policy history --------------------------------------------

    public function test_a_policy_is_recorded_against_the_month_it_takes_effect_from(): void
    {
        // Replaces `test_the_settings_table_accepts_the_singleton_row`. The
        // value alone is not the record; the month it starts governing is half
        // of it, and it is the half the singleton could not express.
        $policy = new ProviderBillingInvoiceSplitPolicy;
        $policy->forceFill(['effective_from_month' => '2026-11', 'split_day' => 10])->save();

        $stored = ProviderBillingInvoiceSplitPolicy::query()->sole();
        $this->assertSame('2026-11', $stored->effective_from_month);
        $this->assertSame(10, $stored->split_day);
    }

    public function test_two_policies_cannot_take_effect_from_the_same_month(): void
    {
        /*
         * Replaces `test_a_second_settings_row_is_refused_by_the_database`, and
         * keeps its reasoning at the level where it is still true. The singleton
         * refused a second row outright because there was one split day;
         * policies are a history, so several rows are correct — but two
         * claiming the SAME effective month is the original defect back again,
         * with the resolver picking between them by row order.
         */
        DB::table('provider_billing_invoice_split_policies')->insert([
            'effective_from_month' => '2026-11', 'split_day' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('provider_billing_invoice_split_policies')->insert([
            'effective_from_month' => '2026-11', 'split_day' => 12, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_successive_months_may_each_carry_their_own_policy(): void
    {
        // The control for the case above: a HISTORY is the point, so several
        // rows must be accepted as long as each governs a different month.
        DB::table('provider_billing_invoice_split_policies')->insert([
            ['effective_from_month' => '2026-11', 'split_day' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['effective_from_month' => '2027-03', 'split_day' => 12, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->assertSame(2, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    // ---- the month anchor ----------------------------------------------------

    public function test_a_month_can_be_pinned_once_and_only_once(): void
    {
        ProviderBillingInvoiceMonth::query()->create([
            'billing_month' => '2026-10',
            'split_day' => 15,
        ]);

        // The uniqueness IS the lock. A second row for one month would be a
        // second serialization point, which is none.
        $this->expectException(QueryException::class);
        ProviderBillingInvoiceMonth::query()->create([
            'billing_month' => '2026-10',
            'split_day' => 10,
        ]);
    }

    public function test_two_different_months_pin_independently(): void
    {
        ProviderBillingInvoiceMonth::query()->create(['billing_month' => '2026-10', 'split_day' => 15]);
        ProviderBillingInvoiceMonth::query()->create(['billing_month' => '2026-11', 'split_day' => 10]);

        // The control for the case above: October keeping 15 while November
        // takes 10 is the entire point of a per-month pin.
        $this->assertSame(15, ProviderBillingInvoiceMonth::query()->where('billing_month', '2026-10')->value('split_day'));
        $this->assertSame(10, ProviderBillingInvoiceMonth::query()->where('billing_month', '2026-11')->value('split_day'));
    }

    // ---- batches -------------------------------------------------------------

    public function test_a_batch_requires_an_existing_month_anchor(): void
    {
        // The structural rule: an official invoice for a month whose split day
        // was never fixed is a document generated under no boundary.
        $user = User::factory()->create();

        $this->expectException(QueryException::class);

        ProviderBillingInvoiceBatch::query()->create($this->batchAttributes(404_404, 'a', 1, $user));
    }

    public function test_an_anchor_with_batches_cannot_be_deleted(): void
    {
        // restrictOnDelete, not cascade. Removing the anchor would orphan
        // financial documents from the rule that produced their dates.
        $anchor = $this->anchor('2026-10');
        $this->batch($anchor, 'a', 1);

        $this->expectException(QueryException::class);

        ProviderBillingInvoiceMonth::query()->whereKey($anchor->id)->delete();
    }

    public function test_one_period_cannot_hold_two_batches_of_the_same_revision(): void
    {
        $anchor = $this->anchor('2026-10');
        $this->batch($anchor, 'a', 1);

        $this->expectException(QueryException::class);
        $this->batch($anchor, 'a', 1);
    }

    public function test_the_same_period_may_hold_successive_revisions(): void
    {
        $anchor = $this->anchor('2026-10');
        $this->batch($anchor, 'a', 1);
        $this->batch($anchor, 'a', 2);

        // A revision is the re-export the feature exists for; the unique key
        // must permit it while still refusing a duplicate of one.
        $this->assertSame(2, ProviderBillingInvoiceBatch::query()
            ->where('invoice_month_id', $anchor->id)->where('period_index', 'a')->count());
    }

    public function test_the_two_periods_of_one_month_are_separate_batches(): void
    {
        $anchor = $this->anchor('2026-10');
        $this->batch($anchor, 'a', 1);
        $this->batch($anchor, 'b', 1);

        $this->assertSame(2, ProviderBillingInvoiceBatch::query()->where('invoice_month_id', $anchor->id)->count());
    }

    public function test_two_months_may_each_hold_a_revision_one(): void
    {
        // The control for the unique key: it is scoped to the ANCHOR, so
        // October and November both having a Rev 1 of period A is ordinary.
        $this->batch($this->anchor('2026-10'), 'a', 1);
        $this->batch($this->anchor('2026-11'), 'a', 1);

        $this->assertSame(2, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_a_batch_cannot_be_written_without_its_archive(): void
    {
        /*
         * The invariant in the schema rather than in the writer's memory.
         *
         * A committed revision whose ZIP was never produced is a financial
         * document the system claims exists and cannot hand over. The generator
         * builds the archive inside the transaction and rolls back on failure —
         * this is the half that holds when some future caller forgets.
         */
        $anchor = $this->anchor('2026-10');
        $attributes = $this->batchAttributes((int) $anchor->id, 'a', 1, User::factory()->create());
        unset($attributes['zip_disk_path'], $attributes['zip_sha256']);

        $this->expectException(QueryException::class);

        ProviderBillingInvoiceBatch::query()->create($attributes);
    }

    public function test_a_batch_carries_no_undated_count(): void
    {
        // An entry with no `paid_on` belongs to no period, so the count is not
        // a property of one. It is answered live over the whole ledger.
        $this->assertFalse(Schema::hasColumn('provider_billing_invoice_batches', 'undated_count'));
    }

    public function test_a_batch_does_not_duplicate_the_billing_month(): void
    {
        // A second copy of the month would be free to disagree with the anchor
        // that actually decided the dates.
        $this->assertFalse(Schema::hasColumn('provider_billing_invoice_batches', 'billing_month'));
    }

    // ---- helpers -------------------------------------------------------------

    private function anchor(string $month): ProviderBillingInvoiceMonth
    {
        return ProviderBillingInvoiceMonth::query()->create([
            'billing_month' => $month,
            'split_day' => 15,
        ]);
    }

    private function batch(ProviderBillingInvoiceMonth $anchor, string $index, int $revision): ProviderBillingInvoiceBatch
    {
        return ProviderBillingInvoiceBatch::query()->create(
            $this->batchAttributes((int) $anchor->id, $index, $revision, User::factory()->create()),
        );
    }

    /** @return array<string,mixed> */
    private function batchAttributes(int $anchorId, string $index, int $revision, User $user): array
    {
        return [
            'invoice_month_id' => $anchorId,
            'period_index' => $index,
            'revision' => $revision,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-15',
            'split_day_used' => 15,
            'entry_count' => 0,
            'classification_file_count' => 0,
            'unclassified_count' => 0,
            'total_customer_due_usd' => '0.00',
            // NOT NULL now, and the helper has to say so: a batch without its
            // archive is a revision claiming a document that does not exist.
            'zip_disk_path' => '2026-10/a/rev-1-test.zip',
            'zip_sha256' => str_repeat('a', 64),
            'generated_by_user_id' => $user->id,
            'generated_at' => now(),
        ];
    }
}
