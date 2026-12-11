<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingDaySettlement;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Has LEVANT paid the supplier for this payment day?
 *
 * ## A different question from every other date on this page
 *
 * Nothing here is about Starlink. `Captured` / `Pending` / `Failed`,
 * `provider_paid_at` and invoice attribution all describe what the SUPPLIER
 * paid the PROVIDER. This describes what LEVANT paid the SUPPLIER, and the two
 * are separate obligations that settle at different times through different
 * channels. No provider field is read or written here.
 *
 * ## The unit is the day
 *
 * The supplier sends LEVANT one invoice per day, so LEVANT settles a day as a
 * whole. There is deliberately no per-entry, per-mailbox or per-amount-bucket
 * paid flag: the amount buckets stay an inspection tool, and marking 66
 * operations individually would invent a partial-payment workflow the business
 * does not have.
 *
 * ## Read widely, written narrowly
 *
 * The supplier is the main audience — they need to know LEVANT has paid them —
 * and Finance reconciles against it. Both READ it. Only an administrator writes
 * it, and that is enforced on the server: Finance holds
 * `provider-billing.correct` and `.delete` already, so "can change money on this
 * page" is emphatically not the same authority as "can declare LEVANT has paid".
 */
final class ProviderBillingDaySettlementTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const SUMMARY = '/api/accounts/provider-billing/summary';

    private const DAILY = '/api/accounts/provider-billing/daily';

    private const DAY = '2026-09-08';

    private const OTHER_DAY = '2026-09-09';

    private const MONTH = '2026-09';

    private const MAILBOX = 'bg.10';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        /*
         * The ledger view is granted BY NAME now. `admin` stopped receiving it
         * as a role default, because reconciling the estate's supplier cost is a
         * job somebody is given rather than something every administrator gets
         * on the day their account is created. Without it this actor has no view
         * SCOPE, and `.correct` / `.delete` resolve no rows at all — which is
         * the production shape, so the fixtures say it out loud.
         */
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->admin,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $this->admin = $this->admin->fresh();
    }

    private function settleUrl(string $date): string
    {
        return "/api/accounts/provider-billing/days/{$date}/settlement";
    }

    private function revertUrl(string $date): string
    {
        return "/api/accounts/provider-billing/days/{$date}/settlement/revert";
    }

    // ---- 1-3. the state ------------------------------------------------------

    public function test_a_day_with_no_settlement_reads_unpaid(): void
    {
        $this->entry();

        $day = $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk();

        $day->assertJsonPath('settlement.is_paid', false);
        $day->assertJsonPath('settlement.paid_at', null);
        $day->assertJsonPath('settlement.paid_by', null);
    }

    public function test_an_admin_marks_a_day_paid(): void
    {
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);

        $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);
    }

    /** Who declared it, and when — the two facts a dispute needs. */
    public function test_a_paid_day_names_the_administrator_and_the_moment(): void
    {
        $this->travelTo('2026-09-12 10:30:00');
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $day = $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk();

        $day->assertJsonPath('settlement.paid_by', $this->admin->name);
        $this->assertStringStartsWith(
            '2026-09-12',
            (string) $day->json('settlement.paid_at'),
        );
    }

    /** The month's card strip carries it too, so a month is scannable. */
    public function test_the_day_cards_say_which_days_are_paid(): void
    {
        $this->entry();
        $this->entry(['paid_on' => self::OTHER_DAY]);

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $days = $this->signedIn($this->admin)
            ->getJson(self::SUMMARY.'?month='.self::MONTH)
            ->assertOk()
            ->json('days');

        $byDate = array_column($days, 'is_paid', 'date');

        $this->assertTrue($byDate[self::DAY]);
        $this->assertFalse($byDate[self::OTHER_DAY]);
    }

    // ---- 4-5. both read-only audiences can READ it ---------------------------

    public function test_a_supplier_can_read_the_settlement_state(): void
    {
        $supplier = $this->supplier();
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $this->signedIn($supplier)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);
    }

    public function test_finance_can_read_the_settlement_state(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $this->signedIn($finance)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);
    }

    // ---- 6-9. only an administrator writes it --------------------------------

    /**
     * @return array<string,array{0:string}>
     *
     * Finance is the one that matters. It already holds
     * `provider-billing.correct` and `.delete` — it can restate and remove
     * money on this page — and still may not declare that LEVANT has paid,
     * because that is a statement about a transfer nobody on this page made.
     */
    public static function rolesWithoutSettlementAuthority(): array
    {
        return [
            'the supplier' => ['supplier'],
            'finance' => [User::ROLE_FINANCE],
            'an ordinary employee' => [User::ROLE_EMPLOYEE],
        ];
    }

    #[DataProvider('rolesWithoutSettlementAuthority')]
    public function test_marking_a_day_paid_is_refused_without_the_permission(string $role): void
    {
        $actor = $role === 'supplier'
            ? $this->supplier()
            : User::factory()->create(['role' => $role]);

        $this->entry();

        $this->signedIn($actor)->postJson($this->settleUrl(self::DAY))->assertStatus(403);

        $this->assertSame(0, ProviderBillingDaySettlement::query()->count(),
            'a refused request still wrote a settlement');
    }

    #[DataProvider('rolesWithoutSettlementAuthority')]
    public function test_reverting_a_day_is_refused_without_the_permission(string $role): void
    {
        $actor = $role === 'supplier'
            ? $this->supplier()
            : User::factory()->create(['role' => $role]);

        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $this->signedIn($actor)->postJson($this->revertUrl(self::DAY))->assertStatus(403);

        $this->assertTrue(
            $this->settlement()->isPaid(),
            'a refused revert changed the state anyway',
        );
    }

    // ---- 10-11. idempotency --------------------------------------------------

    /**
     * A double-click is one settlement.
     *
     * The button writes financial state and people press buttons twice. The
     * second press returns the same row rather than creating a second one or
     * restating who paid it — the first declaration is the one that happened.
     */
    public function test_marking_a_paid_day_again_is_idempotent(): void
    {
        $this->travelTo('2026-09-12 10:30:00');
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();
        $first = $this->settlement()->paid_at?->toDateTimeString();

        $this->travelTo('2026-09-12 11:00:00');
        $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        /*
         * The ledger view is granted BY NAME now. `admin` stopped receiving it
         * as a role default, because reconciling the estate's supplier cost is a
         * job somebody is given rather than something every administrator gets
         * on the day their account is created. Without it this actor has no view
         * SCOPE, and `.correct` / `.delete` resolve no rows at all — which is
         * the production shape, so the fixtures say it out loud.
         */
        app(PlatformPermissionService::class)->bootstrapGrant(
            $other,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $other = $other->fresh();
        $this->signedIn($other)->postJson($this->settleUrl(self::DAY))
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);

        $this->assertSame(1, ProviderBillingDaySettlement::query()->count());
        $this->assertSame($first, $this->settlement()->paid_at?->toDateTimeString(),
            'the second press restated who paid the day');
    }

    /**
     * The database refuses a duplicate even when the service is bypassed.
     *
     * The idempotency guarantee is the unique index, not the service's own
     * check — a double-clicked button and two administrators pressing at once
     * both lose a check-then-insert race, and this is what catches them.
     *
     * The duplicate is built from the value the database ACTUALLY stored rather
     * than from the `Y-m-d` literal the API was given. Those differ: `paid_on`
     * is a cast date column, and SQLite keeps `2026-09-08 00:00:00` where MySQL
     * truncates to `2026-09-08`. Asserting against the literal passed on one
     * driver and proved nothing on the other — the index was never exercised.
     */
    public function test_the_database_refuses_a_second_settlement_for_one_day(): void
    {
        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $stored = DB::table('provider_billing_day_settlements')
            ->where('id', $this->settlement()->id)
            ->first();

        $this->expectException(QueryException::class);

        DB::table('provider_billing_day_settlements')->insert([
            'settlement_scope' => $stored->settlement_scope,
            'paid_on' => $stored->paid_on,
            'paid_at' => now(),
            'paid_by_user_id' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Every settlement the application writes carries the same stored form.
     *
     * The index above can only protect a day if two writes agree on how the
     * date is spelled. They do because every write goes through the model — and
     * this pins that, because a future raw insert somewhere else would silently
     * create a second settlement for the same day on SQLite.
     */
    public function test_the_stored_day_is_written_in_one_canonical_form(): void
    {
        $this->entry();
        $this->entry(['paid_on' => self::OTHER_DAY]);

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::OTHER_DAY))->assertOk();

        $stored = DB::table('provider_billing_day_settlements')->pluck('paid_on')->all();

        $this->assertCount(2, $stored);
        foreach ($stored as $value) {
            $this->assertStringStartsWith('2026-09-0', (string) $value);
        }
        // The two rows differ only in the day, never in the format.
        $this->assertSame(
            strlen((string) $stored[0]),
            strlen((string) $stored[1]),
            'two settlements were stored in different date formats',
        );
    }

    // ---- 12-15. undo ---------------------------------------------------------

    public function test_an_admin_reverts_an_accidental_settlement(): void
    {
        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $this->signedIn($this->admin)->postJson($this->revertUrl(self::DAY))
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', false);

        $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', false);
    }

    /**
     * The row survives the revert.
     *
     * "The current state may return to unpaid, but the audit trail must
     * preserve the fact that it changed." Deleting the row would leave a day
     * that looks as though it was never settled at all, which is a different
     * claim from "it was settled and that was a mistake".
     */
    public function test_a_reverted_day_keeps_its_record(): void
    {
        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();
        $this->signedIn($this->admin)->postJson($this->revertUrl(self::DAY))->assertOk();

        $row = $this->settlement();

        $this->assertNotNull($row->reverted_at);
        $this->assertSame($this->admin->id, $row->reverted_by_user_id);
        $this->assertFalse($row->isPaid());
    }

    /** And a day can be settled again afterwards, on the same row. */
    public function test_a_reverted_day_can_be_settled_again(): void
    {
        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();
        $this->signedIn($this->admin)->postJson($this->revertUrl(self::DAY))->assertOk();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', true);

        $this->assertSame(1, ProviderBillingDaySettlement::query()->count());
        $this->assertNull($this->settlement()->reverted_at);
    }

    /** Reverting an unsettled day changes nothing and does not error. */
    public function test_reverting_an_unpaid_day_is_a_no_op(): void
    {
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->revertUrl(self::DAY))
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', false);
    }

    // ---- 16. audit -----------------------------------------------------------

    public function test_both_directions_are_audited(): void
    {
        $this->entry();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();
        $this->signedIn($this->admin)->postJson($this->revertUrl(self::DAY))->assertOk();

        $this->assertDatabaseHas('audit_events', [
            'action' => 'provider_billing.day_marked_paid',
            'actor_user_id' => $this->admin->id,
            'result' => 'success',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'provider_billing.day_payment_reverted',
            'actor_user_id' => $this->admin->id,
            'result' => 'success',
        ]);
    }

    /** A refusal is audited too — an attempt is the interesting event. */
    public function test_a_refused_attempt_is_audited(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->entry();

        $this->signedIn($finance)->postJson($this->settleUrl(self::DAY))->assertStatus(403);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'provider_billing.day_marked_paid',
            'actor_user_id' => $finance->id,
            'result' => 'denied',
        ]);
    }

    // ---- 17-18. one day, one scope -------------------------------------------

    public function test_settling_one_day_does_not_settle_another(): void
    {
        $this->entry();
        $this->entry(['paid_on' => self::OTHER_DAY]);

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::OTHER_DAY.'&month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('settlement.is_paid', false);
    }

    /**
     * The key carries a SCOPE beside the day, and that is deliberate.
     *
     * There is no supplier entity in this database — a supplier is a set of
     * `provider_billing_capturers` mailbox assignments — so nothing in the
     * schema says today's single settlement pool is the only one there will
     * ever be. `UNIQUE(paid_on)` would be the schema in which onboarding a
     * second supplier silently makes one click settle both of their 8
     * Septembers, and no later migration could separate the history.
     *
     * The scope is server-derived and single today. This asserts the schema can
     * express the distinction, which is the part that cannot be added
     * retroactively.
     */
    public function test_two_scopes_can_hold_the_same_day_independently(): void
    {
        $this->entry();
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        DB::table('provider_billing_day_settlements')->insert([
            'settlement_scope' => 'another-supplier',
            'paid_on' => self::DAY,
            'paid_at' => now(),
            'paid_by_user_id' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(2, ProviderBillingDaySettlement::query()->count(),
            'the unique key collapsed two scopes into one settlement');
    }

    // ---- 19. the read is still scoped ---------------------------------------

    /**
     * A supplier learns nothing about a day they cannot see.
     *
     * The state is day-level and the day exists for everybody, so the temptation
     * is to answer it unconditionally. But a day with no rows this caller may
     * read is a day they have no business knowing LEVANT settled — the answer
     * would confirm that somebody else billed on it.
     */
    public function test_a_day_outside_the_callers_scope_discloses_no_settlement(): void
    {
        $supplier = $this->supplier();

        // Only a FOREIGN mailbox bills on this day.
        $this->entry(['billing_account' => 'bg.19']);
        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $day = $this->signedIn($supplier)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)
            ->assertOk();

        $this->assertSame(0, $day->json('entry_count'), 'the scope stopped working');
        $this->assertNull($day->json('settlement.is_paid'),
            'a supplier was told about a day they cannot see');
    }

    // ---- 20. the money is untouched -----------------------------------------

    public function test_marking_a_day_paid_changes_no_financial_figure(): void
    {
        $this->entry(['amount_usd' => '115.00']);
        $this->entry(['amount_usd' => '80.00']);

        $before = $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)->assertOk()->json();

        $this->signedIn($this->admin)->postJson($this->settleUrl(self::DAY))->assertOk();

        $after = $this->signedIn($this->admin)
            ->getJson(self::DAILY.'?date='.self::DAY.'&month='.self::MONTH)->assertOk()->json();

        foreach (['entry_count', 'grand_total_usd', 'distinct_amount_count', 'amounts', 'billing_accounts'] as $key) {
            $this->assertEquals($before[$key], $after[$key], "{$key} moved when a day was settled");
        }
    }

    // ---- what is refused -----------------------------------------------------

    public function test_a_malformed_date_is_refused(): void
    {
        foreach (['yesterday', '2026-09', '2026-02-31'] as $bad) {
            $this->signedIn($this->admin)
                ->postJson($this->settleUrl(urlencode($bad)))
                ->assertStatus(422)
                ->assertJsonPath('code', 'invalid_evidence_date');
        }
    }

    // ---- helpers -------------------------------------------------------------

    private function settlement(): ProviderBillingDaySettlement
    {
        return ProviderBillingDaySettlement::query()->sole();
    }

    private function supplier(): User
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id,
            'billing_account' => self::MAILBOX,
            'is_active' => true,
        ]);

        return $supplier;
    }

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-1',
            'billing_account' => self::MAILBOX,
            'amount_usd' => '115.00',
            'billing_month' => self::MONTH,
            'paid_on' => self::DAY,
            'due_date' => '2026-09-13',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->admin->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }
}
