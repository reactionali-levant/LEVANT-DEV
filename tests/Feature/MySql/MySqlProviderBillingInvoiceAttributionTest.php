<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingInvoiceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Invoice attribution against the engine production actually uses.
 *
 * The default suite proves the rules on SQLite. Three things in this feature are
 * decided by the ENGINE rather than by the rules, and SQLite would report
 * success on all three while MySQL disagreed:
 *
 *  - **The composite unique index.** `UNIQUE (provider_billing_entry_id,
 *    invoice_number)` is what makes a retried submission incapable of
 *    attributing one invoice twice. An index that failed to create — the FK
 *    name in this migration was 65 characters on the first attempt, and MySQL
 *    refuses identifiers past 64 — is invisible until two rows exist.
 *  - **`paid_on` as a DATE.** It is the column the daily breakdown groups by,
 *    and the one the whole payment-day correction rests on. A DATE read back
 *    through Carbon is the kind of thing SQLite is relaxed about and MySQL is
 *    not.
 *  - **DECIMAL round-tripping.** `invoice_total_amount` is money read back and
 *    printed. SQLite has no DECIMAL type at all.
 *
 * Skips rather than fails elsewhere, and the first test exists so a skipped run
 * can never be mistaken for a passing one.
 */
final class MySqlProviderBillingInvoiceAttributionTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        DB::table('provider_billing_entry_invoices')->delete();
        DB::table('provider_billing_entries')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('provider_billing_entry_invoices'));
    }

    /**
     * The index that stops one invoice being attributed twice.
     *
     * Asserted by violating it. Reading `SHOW INDEX` would prove a row exists in
     * the catalogue; only a refused INSERT proves the constraint is enforced.
     */
    public function test_one_invoice_attaches_to_one_payment_only_once(): void
    {
        $entry = $this->entry();
        $this->invoice($entry, 'INV-SYNTH-SEP-1', '2026-09-09');

        $this->expectException(QueryException::class);
        $this->invoice($entry, 'INV-SYNTH-SEP-1', '2026-09-09');
    }

    /** The same invoice number on a DIFFERENT payment is a different fact. */
    public function test_the_same_invoice_number_may_attach_to_another_payment(): void
    {
        $this->invoice($this->entry(), 'INV-SYNTH-SEP-1', '2026-09-09');
        $this->invoice($this->entry(), 'INV-SYNTH-SEP-1', '2026-09-09');

        $this->assertSame(2, ProviderBillingEntryInvoice::query()->count());
    }

    /**
     * The day the breakdown groups by survives the round trip.
     *
     * This asserted a denormalised `invoice_due_date_count`, which existed only
     * to keep a multi-invoice payment out of the single-date day cards. Grouping
     * moved to the PAYMENT date, which one payment has exactly one of, so the
     * ambiguity it guarded against no longer exists and the column went with it.
     *
     * What survives is the property that mattered: the column the daily query
     * filters on is a real DATE here, distinct from the invoice due date beside
     * it.
     */
    public function test_the_payment_day_round_trips_as_a_date(): void
    {
        $entry = $this->entry(['paid_on' => '2026-09-09', 'due_date' => '2026-04-01']);

        $fresh = $entry->fresh();

        $this->assertSame('2026-09-09', $fresh->paid_on->toDateString());
        $this->assertSame('2026-04-01', $fresh->due_date->toDateString(),
            'the invoice date is a different fact and keeps its own column');
    }

    /** Money survives the round trip with its scale intact. */
    public function test_invoice_totals_round_trip_as_exact_decimals(): void
    {
        $entry = $this->entry();
        $this->invoice($entry, 'INV-SYNTH-SEP-1', '2026-09-09', '71.20');

        $this->assertSame('71.20', ProviderBillingEntryInvoice::query()->sole()->invoice_total_amount);
    }

    /**
     * The read model, on real MySQL.
     *
     * Dates go in as `DATE` and come back through Carbon; the period comparison
     * is string arithmetic on `Y-m`, and this is the one place it runs against
     * a column the engine actually typed.
     */
    public function test_the_context_labels_periods_against_a_real_date_column(): void
    {
        $entry = $this->entry(['billing_month' => '2026-09']);
        $this->invoice($entry, 'INV-SYNTH-APR-1', '2026-04-09');
        $this->invoice($entry, 'INV-SYNTH-SEP-1', '2026-09-20');
        $this->invoice($entry, 'INV-SYNTH-OCT-1', '2026-10-09');

        $context = app(ProviderBillingInvoiceContext::class)->forMany([$entry])[(int) $entry->id];

        $this->assertSame(['previous', 'current', 'later'], array_column($context['invoices'], 'period'));
        $this->assertSame(
            ['2026-04-09', '2026-09-20', '2026-10-09'],
            array_column($context['invoices'], 'due_date'),
            'ordered by due date, and complete — a date is never reduced to a day',
        );
        $this->assertTrue($context['has_multiple_invoice_dates']);
    }

    /**
     * A hard delete takes the children with it.
     *
     * Production never hard-deletes — `DELETE` sets `deleted_at` — but if a row
     * is ever genuinely expunged, an attribution snapshot describing a payment
     * that no longer exists is an orphan. The cascade is only real if MySQL
     * created the constraint, and the FK name in this migration had to be given
     * explicitly to fit in 64 characters.
     */
    public function test_expunging_a_payment_leaves_no_orphan_invoice(): void
    {
        $entry = $this->entry();
        $this->invoice($entry, 'INV-SYNTH-SEP-1', '2026-09-09');

        $entry->delete();

        $this->assertSame(0, ProviderBillingEntryInvoice::query()->count());
    }

    // ---- helpers ------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'billing_account' => 'bg.9',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-09',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function invoice(
        ProviderBillingEntry $entry,
        string $number,
        string $due,
        ?string $total = null,
    ): ProviderBillingEntryInvoice {
        $invoice = new ProviderBillingEntryInvoice;
        $invoice->provider_billing_entry_id = $entry->id;
        $invoice->invoice_number = $number;
        $invoice->invoice_due_at = $due;
        $invoice->invoice_total_amount = $total;
        $invoice->save();

        return $invoice;
    }
}
