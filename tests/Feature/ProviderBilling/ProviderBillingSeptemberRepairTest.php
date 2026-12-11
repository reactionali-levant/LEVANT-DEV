<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\ValueObjects\BillingPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The one-off repair of the September 2026 Provider Billing dataset.
 *
 * ## What went wrong
 *
 * These rows were captured before the billing-period work shipped, by an
 * extension that sent no payment history at all — so the resolver had nothing
 * to read and every row is `unresolved` with an empty شهر الفوترة and an empty
 * تاريخ الاستحقاق. Their legacy `due_date` came from the account's
 * `nextDueDate`: the invoice coming NEXT, which is the one invoice a payment
 * provably did not settle, and which frequently points into October.
 *
 * ## What the repair may and may not conclude
 *
 * The business has confirmed one fact and only one: this batch is September
 * 2026. That is an external statement, not something recoverable from the rows,
 * so the repair is scoped to exactly it and records honestly that a person said
 * so — `september_2026_confirmed_repair` — rather than dressing the result up as
 * evidence the resolver observed.
 *
 * The DAY still has to come from the data. A snapshotted `billing_day_of_month`
 * when there is one; otherwise the day component of the legacy date, which is
 * the account's own billing day even when the month around it is wrong. Never
 * the 1st, never today.
 */
final class ProviderBillingSeptemberRepairTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'provider-billing:repair-september-2026';

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- 18. dry run writes nothing -----------------------------------------

    public function test_the_dry_run_is_the_default_and_changes_nothing(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND)->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertNull($fresh->billing_period_month);
        $this->assertNull($fresh->billing_due_date);
        $this->assertSame('2026-10-12', $fresh->due_date?->toDateString());
    }

    /** And it says what it would do, in enough detail to audit. */
    public function test_the_dry_run_reports_what_it_found(): void
    {
        $this->entry(['due_date' => '2026-10-12']);
        $this->entry(['due_date' => '2026-09-07', 'billing_day_of_month' => 7]);

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Candidate rows: 2')
            ->assertExitCode(0);
    }

    // ---- 12-14. what --apply does -------------------------------------------

    /**
     * The October month is wrong; the DAY in it is not.
     *
     * `nextDueDate` named the wrong invoice, but the day of the month it landed
     * on is the account's own billing day — which is the one thing in that date
     * worth keeping.
     */
    public function test_an_october_legacy_date_keeps_its_day_and_moves_to_september(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertSame('2026-09', $fresh->billing_period_month);
        $this->assertSame('2026-09-12', $fresh->billing_due_date?->toDateString());
        $this->assertSame(BillingPeriod::RESOLVED, $fresh->billing_period_state);
        $this->assertSame('september_2026_confirmed_repair', $fresh->billing_period_reason);
    }

    /** A snapshotted day is preferred over the legacy date. */
    public function test_a_snapshotted_billing_day_wins(): void
    {
        $entry = $this->entry([
            'due_date' => '2026-10-12',
            'billing_day_of_month' => 7,
        ]);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertSame('2026-09-07', $entry->fresh()->billing_due_date?->toDateString());
    }

    /** The legacy field itself is corrected too, so nothing still says October. */
    public function test_the_legacy_october_date_is_corrected_to_september(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertSame('2026-09-12', $entry->fresh()->due_date?->toDateString());
    }

    /** A legacy date already in September keeps its own day untouched. */
    public function test_a_september_legacy_date_is_left_where_it_is(): void
    {
        $entry = $this->entry(['due_date' => '2026-09-03']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertSame('2026-09-03', $fresh->due_date?->toDateString());
        $this->assertSame('2026-09-03', $fresh->billing_due_date?->toDateString());
    }

    // ---- what it refuses to touch -------------------------------------------

    /**
     * A day outside 1–28 is not a billing day Starlink issues.
     *
     * Left alone and reported rather than clamped: the whole point of the
     * 1–28 contract is that a value outside it means the evidence is wrong, and
     * repairing it into the 28th would turn a broken row into a confident one.
     */
    public function test_a_legacy_day_past_the_provider_maximum_is_not_repaired(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-30']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertNull($fresh->billing_period_month, 'an unusable day was repaired anyway');
        $this->assertSame('2026-10-30', $fresh->due_date?->toDateString());
    }

    /**
     * Every row HAS a legacy date, which is why the day is always recoverable.
     *
     * This was written as "a row with no due date is left alone" and the
     * premise cannot exist: `provider_billing_entries.due_date` is NOT NULL.
     * Asserting the guarantee is the honest version — it is what makes the
     * legacy-day fallback dependable, and a test that cannot construct its own
     * premise proves nothing.
     *
     * The genuinely unrepairable case is a day outside 1-28, covered above.
     */
    public function test_every_row_carries_a_legacy_date_to_recover_a_day_from(): void
    {
        $entry = $this->entry();

        $this->assertNotNull($entry->due_date);

        $this->expectException(QueryException::class);

        $this->entry(['due_date' => null]);
    }

    /**
     * A row the resolver ALREADY answered is never overwritten.
     *
     * The repair exists for rows with no evidence. One that resolved from a real
     * payment history is better evidence than a human statement about a batch,
     * and replacing it would destroy the better answer.
     */
    public function test_an_already_resolved_row_is_untouched(): void
    {
        $entry = $this->entry([
            'due_date' => '2026-10-12',
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-15',
            'billing_period_state' => BillingPeriod::RESOLVED,
        ]);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertSame('2026-08', $fresh->billing_period_month);
        $this->assertSame('2026-08-15', $fresh->billing_due_date?->toDateString());
    }

    // ---- 17. scope ----------------------------------------------------------

    public function test_rows_outside_september_are_untouched(): void
    {
        $august = $this->entry(['billing_month' => '2026-08', 'due_date' => '2026-10-12']);
        $october = $this->entry(['billing_month' => '2026-10', 'due_date' => '2026-11-12']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertNull($august->fresh()->billing_period_month);
        $this->assertNull($october->fresh()->billing_period_month);
    }

    /** A superseded or deleted row is not part of the live dataset. */
    public function test_a_removed_row_is_not_repaired(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);
        $entry->forceFill(['deleted_at' => now()])->save();

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertNull($entry->fresh()->billing_period_month);
    }

    // ---- 16. the evidence beside it is not the repair's business ------------

    public function test_invoice_evidence_dates_are_never_modified(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);

        $invoice = new ProviderBillingEntryInvoice;
        $invoice->forceFill([
            'provider_billing_entry_id' => $entry->id,
            'invoice_number' => 'INV-REAL-1',
            'invoice_due_at' => '2026-10-08',
        ])->save();

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertSame('2026-10-08', $invoice->fresh()->invoice_due_at?->toDateString(),
            'the repair rewrote real provider invoice evidence');
    }

    /** And nothing financial or identifying moves either. */
    public function test_the_repair_touches_no_money_or_identity(): void
    {
        $entry = $this->entry([
            'due_date' => '2026-10-12',
            'amount_usd' => '115.00',
            'acc_snapshot' => 'ACC-KEEP',
            'billing_account' => 'bg.10',
            'recorded_at' => '2026-09-11 21:05:00',
        ]);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $fresh = $entry->fresh();

        $this->assertSame('115.00', $fresh->amount_usd);
        $this->assertSame('ACC-KEEP', $fresh->acc_snapshot);
        $this->assertSame('bg.10', $fresh->billing_account);
        $this->assertSame('2026-09-11 21:05:00', $fresh->recorded_at?->toDateTimeString());
        // The month the money is FILED under is not this repair's business.
        $this->assertSame('2026-09', $fresh->billing_month);
    }

    // ---- 8. post-repair invariants ------------------------------------------

    public function test_no_repaired_row_is_left_pointing_at_october(): void
    {
        $this->entry(['due_date' => '2026-10-12']);
        $this->entry(['due_date' => '2026-10-05']);
        $this->entry(['due_date' => '2026-09-20']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        foreach (ProviderBillingEntry::query()->whereNotNull('billing_period_month')->get() as $row) {
            $this->assertSame('2026-09', $row->billing_period_month);
            $this->assertStringStartsWith('2026-09', (string) $row->billing_due_date?->toDateString());
        }
    }

    // ---- 19. apply performs exactly what the preview described --------------

    public function test_apply_repairs_exactly_what_the_dry_run_counted(): void
    {
        $this->entry(['due_date' => '2026-10-12']);
        $this->entry(['due_date' => '2026-10-05', 'billing_day_of_month' => 9]);
        // Not repairable: the legacy day is past the provider's maximum.
        $this->entry(['due_date' => '2026-10-30']);

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Candidate rows: 3')
            ->assertExitCode(0);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertSame(2, ProviderBillingEntry::query()->whereNotNull('billing_period_month')->count());
        $this->assertSame(1, ProviderBillingEntry::query()->whereNull('billing_period_month')->count());
    }

    /** Running it twice repairs nothing further. */
    public function test_the_repair_is_idempotent(): void
    {
        $entry = $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);
        $first = $entry->fresh()->billing_due_date?->toDateString();

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertSame($first, $entry->fresh()->billing_due_date?->toDateString());
    }

    // ---- audit ---------------------------------------------------------------

    public function test_the_repair_is_audited(): void
    {
        $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND, ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'provider_billing.september_2026_repaired',
            'result' => 'success',
        ]);
    }

    public function test_a_dry_run_writes_no_audit_row(): void
    {
        $this->entry(['due_date' => '2026-10-12']);

        $this->artisan(self::COMMAND)->assertExitCode(0);

        $this->assertDatabaseMissing('audit_events', [
            'action' => 'provider_billing.september_2026_repaired',
        ]);
    }

    // ---- helpers -------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-'.Str::random(6),
            'billing_account' => 'bg.10',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'paid_on' => '2026-09-11',
            'due_date' => '2026-10-12',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->actor->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
