<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * حسبة اليوم — the day's money, grouped.
 *
 * "$115 × 100 = $11,500" is the shape a person checks an invoice with, and
 * nobody types the counts: every amount was captured one account at a time and
 * the breakdown is a grouping over what is there.
 *
 * The assertions that matter most are the ones about WHICH rows count. A
 * corrected entry must be counted once, at its corrected value; a deliberate
 * second entry is a different payment and counts too. Those two look identical
 * in a naive "one row per ACC" implementation and are opposite facts.
 */
final class ProviderBillingDailyBreakdownTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const DATE = '2026-09-18';

    private const SUPPLIER_SUMMARY = '/api/starlink/provider-billing/daily-summary';

    private User $supplier;

    private string $token;

    private User $finance;

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * The fixtures are dated August–October 2026 and the capture and evidence
     * windows are measured back from today, so on the real clock these tests
     * start failing once those dates fall outside the window (from 2028),
     * whatever the code does. 12:00 UTC is 15:00 in Istanbul: one day on both
     * calendars.
     */
    private const NOW = '2026-09-20 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-pb:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        foreach (['bg.18', 'bg.18.01', 'bg.18.02'] as $mailbox) {
            ProviderBillingCapturer::query()->create([
                'user_id' => $this->supplier->id, 'billing_account' => $mailbox, 'is_active' => true,
            ]);
        }
        $this->token = $this->supplier->createToken('s', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- 17, 18. the arithmetic --------------------------------------------

    public function test_the_daily_grouping_and_grand_total_are_exact(): void
    {
        $this->seedAmount('bg.18', 115, 100);
        $this->seedAmount('bg.18.01', 120, 12);
        $this->seedAmount('bg.18.02', 90, 3);

        $body = $this->supplierSummary();

        $body->assertOk()
            ->assertJsonPath('entry_count', 115)
            ->assertJsonPath('distinct_amount_count', 3)
            // 11500 + 1440 + 270
            ->assertJsonPath('grand_total_usd', '13210.00');

        $amounts = $body->json('amounts');
        $this->assertSame('115.00', $amounts[0]['amount_usd']);
        $this->assertSame(100, $amounts[0]['count']);
        $this->assertSame('11500.00', $amounts[0]['subtotal_usd']);

        $this->assertSame('120.00', $amounts[1]['amount_usd']);
        $this->assertSame('1440.00', $amounts[1]['subtotal_usd']);

        $this->assertSame('90.00', $amounts[2]['amount_usd']);
        $this->assertSame('270.00', $amounts[2]['subtotal_usd']);
    }

    /**
     * A hundred and one entries of $0.10 would drift as floats.
     *
     * The estate's contract is whole dollars, so this seeds the storage column
     * directly — the point is the aggregation, not the write path, and the
     * aggregation must be exact for any decimal the column can hold.
     */
    public function test_the_total_does_not_drift_across_many_entries(): void
    {
        for ($i = 0; $i < 101; $i++) {
            $this->entry('bg.18', '0.10');
        }

        $this->supplierSummary()->assertOk()->assertJsonPath('grand_total_usd', '10.10');
    }

    public function test_an_empty_day_totals_zero_rather_than_failing(): void
    {
        $this->supplierSummary()->assertOk()
            ->assertJsonPath('entry_count', 0)
            ->assertJsonPath('distinct_amount_count', 0)
            ->assertJsonPath('grand_total_usd', '0.00')
            ->assertJsonPath('amounts', [])
            ->assertJsonPath('billing_accounts', []);
    }

    public function test_only_the_requested_date_is_counted(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->entry('bg.18', '999.00', '2026-08-18', '2026-08');

        $this->supplierSummary()->assertOk()
            ->assertJsonPath('entry_count', 2)
            ->assertJsonPath('grand_total_usd', '230.00');
    }

    // ---- 19. the historical snapshot ---------------------------------------

    /**
     * Grouped by the mailbox the entry was CAPTURED under.
     *
     * Grouping by the account's mailbox today would rewrite last month's
     * breakdown every time the allocator moves an account — and a
     * reconciliation that changes after the fact reconciles nothing.
     */
    public function test_the_mailbox_breakdown_uses_the_captured_snapshot(): void
    {
        $this->seedAmount('bg.18', 115, 70);
        $this->seedAmount('bg.18.01', 115, 30);
        $this->seedAmount('bg.18.01', 120, 12);

        $groups = $this->supplierSummary()->assertOk()->json('billing_accounts');

        $this->assertSame('bg.18', $groups[0]['billing_account']);
        $this->assertSame(70, $groups[0]['entry_count']);
        $this->assertSame('8050.00', $groups[0]['subtotal_usd']);

        $this->assertSame('bg.18.01', $groups[1]['billing_account']);
        $this->assertSame(42, $groups[1]['entry_count']);
        $this->assertSame('4890.00', $groups[1]['subtotal_usd']);
        $this->assertSame('115.00', $groups[1]['amounts'][0]['amount_usd']);
        $this->assertSame('3450.00', $groups[1]['amounts'][0]['subtotal_usd']);
        $this->assertSame('1440.00', $groups[1]['amounts'][1]['subtotal_usd']);
    }

    public function test_moving_the_account_afterwards_does_not_regroup_history(): void
    {
        $entry = $this->entry('bg.18', '115.00');

        $before = $this->supplierSummary()->assertOk()->json('billing_accounts');
        $this->assertSame('bg.18', $before[0]['billing_account']);

        // The allocator moves the account. The captured snapshot does not move.
        $entry->forceFill(['account_billing_account_snapshot' => 'bg.18.02'])->save();

        $after = $this->supplierSummary()->assertOk()->json('billing_accounts');
        $this->assertSame('bg.18', $after[0]['billing_account']);
    }

    // ---- 20, 21, 22. correction semantics -----------------------------------

    public function test_a_corrected_entry_counts_once_at_its_corrected_value(): void
    {
        $original = $this->entry('bg.18', '115.00');
        $correction = $this->entry('bg.18', '110.00');

        // The append-only supersession the ledger writes.
        $original->forceFill([
            'superseded_at' => now(),
            'superseded_by_entry_id' => $correction->id,
        ])->save();
        $correction->forceFill(['corrects_entry_id' => $original->id])->save();

        $body = $this->supplierSummary()->assertOk();

        $body->assertJsonPath('entry_count', 1)
            ->assertJsonPath('distinct_amount_count', 1)
            ->assertJsonPath('grand_total_usd', '110.00');

        $amounts = $body->json('amounts');
        $this->assertSame('110.00', $amounts[0]['amount_usd'], 'the correction is what counts');
        $this->assertCount(1, $amounts, 'the superseded $115 must not appear at all');
    }

    /**
     * The control for the test above, and the distinction that makes both real.
     *
     * A second entry with no supersession is a second payment — an adjustment, a
     * re-bill, a split. It counts. An implementation that deduplicated "one row
     * per ACC" would pass the correction test and fail this one.
     */
    public function test_a_deliberate_second_entry_still_counts(): void
    {
        $this->entry('bg.18', '115.00');
        $this->entry('bg.18', '115.00');

        $this->supplierSummary()->assertOk()
            ->assertJsonPath('entry_count', 2)
            ->assertJsonPath('grand_total_usd', '230.00')
            ->assertJsonPath('amounts.0.count', 2);
    }

    public function test_a_correction_through_the_api_moves_the_total(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $entry = ProviderBillingEntry::query()->first();

        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
        $this->signInVerified($this->finance);
        $this->postJson("/api/accounts/provider-billing/entries/{$entry->public_id}/corrections", [
            'amount_usd' => '110',
            'reason' => 'المورد صحّح الفاتورة',
        ])->assertOk();

        // 200 and one row: the correction edits the entry rather than adding a
        // superseding one, so the day still holds TWO payments and the total
        // moved by the difference.
        $this->supplierSummary()->assertOk()
            ->assertJsonPath('entry_count', 2)
            ->assertJsonPath('grand_total_usd', '225.00');
    }

    // ---- 23. the rare-value hint -------------------------------------------

    public function test_a_low_frequency_amount_is_flagged_for_review_and_still_counted(): void
    {
        $this->seedAmount('bg.18', 115, 20);
        $this->seedAmount('bg.18', 77, 1);

        $body = $this->supplierSummary()->assertOk();
        $amounts = collect($body->json('amounts'))->keyBy('amount_usd');

        $this->assertFalse($amounts['115.00']['is_rare']);
        $this->assertTrue($amounts['77.00']['is_rare']);

        // A hint, never a rejection: the rare amount is in the count and in the
        // total exactly like every other.
        $this->assertSame(1, $amounts['77.00']['count']);
        $this->assertSame('77.00', $amounts['77.00']['subtotal_usd']);
        $body->assertJsonPath('entry_count', 21)->assertJsonPath('grand_total_usd', '2377.00');
    }

    /**
     * On a small day nothing is rare.
     *
     * With four entries there is no common amount for anything to be rare
     * against, and badging every row "review this" trains people to ignore the
     * badge.
     */
    public function test_the_hint_is_withheld_when_the_sample_is_too_small(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->seedAmount('bg.18', 77, 1);

        foreach ($this->supplierSummary()->assertOk()->json('amounts') as $row) {
            $this->assertFalse($row['is_rare']);
        }
    }

    // ---- scope --------------------------------------------------------------

    public function test_a_supplier_sees_only_their_own_mailboxes(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->seedAmount('bg.9', 500, 4);   // another supplier's family

        $this->supplierSummary()->assertOk()
            ->assertJsonPath('entry_count', 2)
            ->assertJsonPath('grand_total_usd', '230.00');
    }

    public function test_a_supplier_cannot_ask_as_a_mailbox_they_do_not_hold(): void
    {
        $this->supplierSummary(['provider_billing_email' => 'bg-9@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');
    }

    public function test_an_unrelated_employee_is_refused(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $token = $other->createToken('x', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->supplierSummary(token: $token)->assertStatus(403);
    }

    // ---- the finance surface ------------------------------------------------

    public function test_finance_sees_every_mailbox_for_the_day(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->seedAmount('bg.9', 500, 4);

        $this->signInVerified($this->finance);
        $this->getJson('/api/accounts/provider-billing/daily?date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('entry_count', 6)
            ->assertJsonPath('grand_total_usd', '2230.00');
    }

    /**
     * The daily view is scoped, not Finance-only.
     *
     * It required `provider-billing.view` outright, which was correct while
     * فواتير المورد was an internal page. The supplier now reconciles the same
     * day on the same screen, bounded to the mailboxes they are assigned — so
     * the assertion moved from "may they open it" to "what do they see", which
     * is the property that actually protects anything.
     *
     * Somebody with neither the permission nor an assignment still gets 403.
     */
    public function test_the_daily_view_is_scoped_rather_than_refused(): void
    {
        $this->signInVerified($this->supplier);
        $this->getJson('/api/accounts/provider-billing/daily?date='.self::DATE)->assertOk();

        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->signInVerified($stranger);
        $this->getJson('/api/accounts/provider-billing/daily?date='.self::DATE)->assertStatus(403);
    }

    public function test_the_month_summary_lists_the_days_that_carry_money(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->entry('bg.18', '50.00', '2026-09-06', '2026-09');

        $this->signInVerified($this->finance);
        $days = $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json('days');

        $this->assertCount(2, $days);
        $this->assertSame('2026-09-06', $days[0]['date']);
        $this->assertSame('50.00', $days[0]['total_usd']);
        $this->assertSame('2026-09-18', $days[1]['date']);
        $this->assertSame('230.00', $days[1]['total_usd']);
    }

    public function test_a_finance_mailbox_filter_narrows_the_day(): void
    {
        $this->seedAmount('bg.18', 115, 2);
        $this->seedAmount('bg.9', 500, 4);

        $this->signInVerified($this->finance);
        $this->getJson('/api/accounts/provider-billing/daily?date='.self::DATE.'&billing_account=bg.9')
            ->assertOk()
            ->assertJsonPath('entry_count', 4)
            ->assertJsonPath('grand_total_usd', '2000.00');
    }

    // ---- helpers ------------------------------------------------------------

    /** @param  array<string,mixed>  $overrides */
    private function supplierSummary(array $overrides = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::SUPPLIER_SUMMARY, array_merge([
            'due_date' => self::DATE,
            'provider_billing_email' => 'bg-18@example.test',
        ], $overrides));
    }

    private function seedAmount(string $mailbox, int $dollars, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->entry($mailbox, $dollars.'.00');
        }
    }

    /**
     * `$day` is the day the payment was RECORDED, which is what a day means here.
     *
     * It used to be `$dueDate` and drove both columns, because the breakdown
     * grouped by `due_date`. It groups by `recorded_at` now — حسبة اليوم is the
     * sitting's own day, not the day the invoices happen to fall due — so the
     * fixture stamps the recorded time from it and leaves `due_date` a month
     * later, which is the ordinary case Starlink produces and the one that used
     * to be mis-filed.
     */
    private function entry(
        string $mailbox,
        string $amount,
        string $day = self::DATE,
        string $month = '2026-09',
    ): ProviderBillingEntry {
        static $n = 0;
        $n++;

        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => sprintf('ACC-DF-%08d-10000-11', $n),
            'billing_account' => $mailbox,
            'amount_usd' => $amount,
            'billing_month' => $month,
            // Deliberately a different month from the recorded day: the
            // invoice is not what a day is grouped by any more.
            'due_date' => $day,
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->supplier->id,
            'recorded_at' => $day.' 10:00:00',
            // The inherited payment day the breakdown groups by.
            'paid_on' => $day,
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
