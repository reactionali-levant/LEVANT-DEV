<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The month a payment belongs to is the month it was PAID, not the month it was due.
 *
 * `billing_month` was `Y-m` of `due_date`. The supplier records payments today —
 * September — against Starlink invoices due `2026-10-08`, so every one of those
 * payments landed under October. The monthly workspace says
 * "ما دفعناه فعلياً للمورد شهراً بشهر", and it was answering a different
 * question than the one it asks.
 *
 * Two concepts, kept apart:
 *
 *   `billing_month`  when we actually recorded/paid it — the workspace's month.
 *   `due_date`       which Starlink invoice was being paid — provider metadata,
 *                    unchanged, still its own column.
 *
 * The month is still derived server-side and still never accepted from a
 * client; only its SOURCE moves, from the invoice's due date to the accepted
 * capture instant. That keeps "arbitrary month" off the threat list — a client
 * that could name its own month could file this month's spending into a period
 * finance had already closed.
 */
final class ProviderBillingPaymentMonthTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.8';

    private const MAILBOX_EMAIL = 'bg-8@example.test';

    private const ACC = 'ACC-DF-73864940-28416-27';

    private User $supplier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->supplier->id,
            'billing_account' => self::MAILBOX,
            'is_active' => true,
        ]);

        $this->token = $this->supplier->createToken('supplier', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addYears(5))->plainTextToken;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- 1-3. the month follows the payment ---------------------------------

    /**
     * The exact case the supplier hit.
     *
     * Paying on the 8th of September against an invoice due the 8th of October
     * is ordinary — Starlink bills ahead — and it used to file the payment in
     * October, where nobody reconciling September would find it.
     */
    public function test_a_september_capture_of_an_october_invoice_is_september_money(): void
    {
        $this->at('2026-09-08 11:00:00');

        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-09', $entry->billing_month);
        // The invoice is untouched. It is still the thing that was paid.
        $this->assertSame('2026-10-08', $entry->due_date->toDateString());
    }

    public function test_an_october_capture_of_an_october_invoice_is_october_money(): void
    {
        $this->at('2026-10-01 09:30:00');

        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $this->assertSame('2026-10', ProviderBillingEntry::query()->firstOrFail()->billing_month);
    }

    /**
     * A LATE payment lands in the month it was actually made.
     *
     * The old rule sent it backwards into a month finance may already have
     * closed. The new rule states the plain fact: the money left in October.
     */
    public function test_a_late_payment_belongs_to_the_month_it_was_paid(): void
    {
        $this->at('2026-10-20 16:00:00');

        $this->capture(['due_date' => '2026-09-08'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('2026-10', $entry->billing_month);
        $this->assertSame('2026-09-08', $entry->due_date->toDateString());
    }

    // ---- 4-5. the client still cannot name it -------------------------------

    public function test_a_client_supplied_billing_month_is_still_refused(): void
    {
        $this->at('2026-09-08 11:00:00');

        $this->capture(['billing_month' => '2026-01'])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /**
     * The month comes from the SERVER's clock, not the browser's.
     *
     * A supplier whose laptop is set to another month must not file their
     * payments there, and nothing in the request carries a capture time — the
     * only instant that counts is the one the server stamped.
     */
    public function test_the_month_matches_the_servers_recorded_at_not_anything_sent(): void
    {
        $this->at('2026-09-08 23:30:00');

        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(
            ProviderBillingBusinessTime::month($entry->recorded_at),
            $entry->billing_month,
            'the stored month disagrees with the timestamp it is supposed to come from',
        );
    }

    /**
     * Deterministic across a day boundary, on the BUSINESS calendar.
     *
     * This asserted the application's own timezone until the business
     * calendar (Europe/Istanbul, UTC+3) took over: in UTC, 23:59:30 on 30
     * September is 02:59 on 1 October for the supplier and for the daily
     * invoice they send, so it is October money. `recorded_at` still stores
     * the instant; `billing_month` is always the business month of it, and
     * the two cannot disagree about which month a capture belongs to.
     */
    public function test_a_month_boundary_capture_is_filed_consistently(): void
    {
        $this->at('2026-09-30 23:59:30');

        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('2026-10', $entry->billing_month, '02:59 on 1 October in Istanbul');
        $this->assertSame('2026-10-01', $entry->paid_on->toDateString());
        $this->assertSame(ProviderBillingBusinessTime::month($entry->recorded_at), $entry->billing_month);
    }

    /** One second before local midnight is still the last day of the month. */
    public function test_a_capture_just_before_local_midnight_stays_in_its_month(): void
    {
        // 20:59:30 UTC = 23:59:30 in Europe/Istanbul.
        $this->at('2026-09-30 20:59:30');

        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('2026-09', $entry->billing_month);
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString());
    }

    // ---- 6-9. every consumer reads the corrected month ----------------------

    public function test_the_finance_monthly_view_finds_a_september_payment_in_september(): void
    {
        $this->at('2026-09-08 11:00:00');
        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->signInVerified($finance);

        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/accounts/provider-billing/entries?month=2026-10')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_supplier_scoped_view_uses_the_same_month(): void
    {
        $this->at('2026-09-08 11:00:00');
        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $this->signInVerified($this->supplier);

        $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()
            ->assertJsonPath('entry_count', 1);
    }

    public function test_the_export_filters_by_payment_month_and_keeps_the_due_date(): void
    {
        $this->at('2026-09-08 11:00:00');
        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->signInVerified($finance);

        $response = $this->get('/api/accounts/provider-billing/export?month=2026-09');
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pb-month-');
        file_put_contents($path, $response->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
        @unlink($path);

        $flat = json_encode($rows) ?: '';
        $this->assertStringContainsString(self::ACC, $flat, 'the September export missed a September payment');
        /*
         * The INVOICE date used to be asserted here, in its own column.
         *
         * The file is now the manager's eleven and the legacy invoice scalar is
         * not among them — it named the invoice a payment often provably did
         * not settle, and sat under a heading sharing a word with the
         * operational due date. It is still stored and still shown as invoice
         * evidence on the website.
         *
         * The property this test is about — a payment made in September is in
         * the September file whatever its invoice date says — is unchanged and
         * asserted above.
         */
        $this->assertStringNotContainsString('2026-10-08', $flat, 'the legacy invoice date is still exported');
    }

    /**
     * The two time dimensions, and why they deliberately disagree.
     *
     * This has now been rewritten twice, and the reason is worth keeping: each
     * version encoded a different guess about what "the day" means, and only
     * the third asked the supplier.
     *
     *  1. the day was the CAPTURE day — wrong for anything registered late;
     *  2. the day was the INVOICE DUE DATE — "يوم الدفع is the day they owe
     *     the provider". Wrong in the opposite direction: an April invoice
     *     settled in September was filed in April, months from the money;
     *  3. the day is the day the PROVIDER TOOK THE PAYMENT. The supplier sends
     *     LEVANT one invoice per day listing what they actually paid that day,
     *     so that is the reconciliation unit and there is nothing to infer.
     *
     * The MONTH follows it, because they are the same fact at two resolutions.
     *
     * With no verified provider payment there is nothing to follow, and the
     * capture instant still decides — which is this test, since it captures
     * without an attribution block.
     */
    public function test_without_a_provider_payment_the_capture_instant_decides_both(): void
    {
        $this->at('2026-09-08 11:00:00');
        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);

        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->signInVerified($finance);

        // The MONTH is September — when LEVANT recorded the cost.
        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->assertJsonCount(1, 'data');

        // The DAY is the capture day, for want of anything better.
        $this->getJson('/api/accounts/provider-billing/daily?date=2026-09-08')
            ->assertOk()->assertJsonPath('entry_count', 1);

        // And NOT the invoice due date. That says which invoice was settled;
        // it never said when the supplier paid, and filing a day's money
        // months away from the day it moved is what this stopped.
        $this->getJson('/api/accounts/provider-billing/daily?date=2026-10-08')
            ->assertOk()->assertJsonPath('entry_count', 0);
    }

    // ---- 10. corrections still belong to the original payment ---------------

    /**
     * A correction inherits the month it corrects, not the month it was typed.
     *
     * Correcting a September payment in October must not move that money into
     * October — the payment happened in September and the correction is a
     * restatement of it. The service already inherited `billing_month`; this
     * pins that it keeps doing so now that the source has changed.
     */
    public function test_a_correction_stays_in_the_month_of_the_payment_it_corrects(): void
    {
        $this->at('2026-09-08 11:00:00');
        $this->capture(['due_date' => '2026-10-08'])->assertStatus(201);
        $original = ProviderBillingEntry::query()->firstOrFail();

        $finance = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        foreach ([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
        ] as $key) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $finance->fresh(), $key, new GrantExplicitPermissionCommand,
            );
        }

        // Corrected a month later.
        $this->at('2026-10-14 10:00:00');
        $this->signInFresh($finance->fresh());

        $this->postJson("/api/accounts/provider-billing/entries/{$original->public_id}/corrections", [
            'amount_usd' => '90',
            'reason' => 'أعيد احتسابه',
        ])->assertOk();

        /*
         * The same property, now guaranteed by construction rather than by
         * copying.
         *
         * The append-only version had to INHERIT `billing_month` onto a new row
         * and could have got it wrong; the correction edits the row, so there
         * is no month to carry across and none to mis-carry. `recorded_at` is
         * likewise untouched — it records when the payment was registered, not
         * when somebody last fixed a typo in it.
         */
        $corrected = $original->fresh();

        $this->assertSame('2026-09', $corrected->billing_month,
            'the correction moved the money into the month it was corrected in');
        $this->assertSame('2026-09', $corrected->recorded_at->format('Y-m'),
            'the registration month belongs to the capture, not to the correction');
        $this->assertSame('90.00', $corrected->amount_usd);

        // And September now totals the corrected amount, once.
        $this->signInVerified($finance->fresh());
        $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()
            ->assertJsonPath('entry_count', 1)
            ->assertJsonPath('total_amount_usd', '90.00');
    }

    // ---- 11. the historical backfill -----------------------------------------

    /**
     * The one-time re-file moves the drawer and nothing in it.
     *
     * Rows captured under the old rule carry the wrong month. This asserts the
     * migration on a fixture built the way production data was built: an
     * original filed under its due month, a correction that inherited it, and a
     * row that was already correct.
     *
     * Every financial value is checked afterwards, because the failure that
     * matters here is not "the month is wrong" — it is "something else changed
     * while we were fixing the month".
     */
    public function test_the_backfill_refiles_only_the_month_and_preserves_everything_else(): void
    {
        // Captured 8 Sep, invoice due 8 Oct — filed under October by the old
        // rule. Written directly so the fixture is the OLD shape, not the new.
        $original = $this->legacyEntry([
            'billing_month' => '2026-10',
            'due_date' => '2026-10-08',
            'recorded_at' => '2026-09-08 11:00:00',
            'amount_usd' => '115.00',
        ]);

        // Corrected a month later; it inherited the parent's (wrong) month.
        $correction = $this->legacyEntry([
            'billing_month' => '2026-10',
            'due_date' => '2026-10-08',
            'recorded_at' => '2026-10-14 09:00:00',
            'amount_usd' => '90.00',
            'corrects_entry_id' => $original->id,
        ]);
        $original->forceFill([
            'superseded_at' => '2026-10-14 09:00:00',
            'superseded_by_entry_id' => $correction->id,
        ])->save();

        // Already right: captured and due in the same month.
        $untouched = $this->legacyEntry([
            'billing_month' => '2026-08',
            'due_date' => '2026-08-20',
            'recorded_at' => '2026-08-19 10:00:00',
            'amount_usd' => '50.00',
        ]);

        $before = [
            'acc' => $original->acc_snapshot,
            'mailbox' => $original->billing_account,
            'amount' => $original->amount_usd,
            'due' => $original->due_date->toDateString(),
            'recorded' => $original->recorded_at->toDateTimeString(),
        ];

        $affected = $this->runBackfill();

        $this->assertSame(2, $affected, 'expected exactly the original and its correction to move');

        $original = $original->fresh();
        $correction = $correction->fresh();
        $untouched = $untouched->fresh();

        // The month moved to the month the money was actually paid...
        $this->assertSame('2026-09', $original->billing_month);
        // ...and the correction followed its PARENT, not its own October stamp.
        $this->assertSame('2026-09', $correction->billing_month);
        $this->assertSame('2026-10', $correction->recorded_at->format('Y-m'));
        // A row that was already right was not touched.
        $this->assertSame('2026-08', $untouched->billing_month);

        // And the payment DAY was filled from the same timestamp, so the daily
        // calculator agrees with the monthly one.
        $this->assertSame('2026-09-08', $original->paid_on->toDateString());
        $this->assertSame('2026-09-08', $correction->paid_on->toDateString(),
            'the correction did not adopt the day of the payment it restates');

        // Nothing else moved.
        $this->assertSame($before['acc'], $original->acc_snapshot);
        $this->assertSame($before['mailbox'], $original->billing_account);
        $this->assertSame($before['amount'], $original->amount_usd);
        $this->assertSame($before['due'], $original->due_date->toDateString());
        $this->assertSame($before['recorded'], $original->recorded_at->toDateTimeString());

        // The supersession chain survives intact.
        $this->assertSame($correction->id, (int) $original->superseded_by_entry_id);
        $this->assertNotNull($original->superseded_at);
        $this->assertSame($original->id, (int) $correction->corrects_entry_id);
        $this->assertNull($correction->superseded_at);
    }

    // ---- helpers -------------------------------------------------------------

    /** Runs the one-time re-file and reports how many rows it moved. */
    private function runBackfill(): int
    {
        $before = ProviderBillingEntry::query()->pluck('billing_month', 'id')->all();

        $migration = require base_path(
            'app/Modules/Accounts/Database/migrations/'
            .'2026_09_08_000001_refile_provider_billing_entries_by_payment_month.php',
        );
        $migration->up();

        $after = ProviderBillingEntry::query()->pluck('billing_month', 'id')->all();

        $moved = 0;
        foreach ($after as $id => $month) {
            if (($before[$id] ?? null) !== $month) {
                $moved++;
            }
        }

        return $moved;
    }

    /** A row in the shape the OLD rule produced, written straight to the table. */
    private function legacyEntry(array $overrides): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        $entry->forceFill(array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC,
            'billing_account' => self::MAILBOX,
            'amount_usd' => '115.00',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $this->supplier->id,
        ], $overrides))->save();

        return $entry->fresh();
    }

    private function at(string $instant): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($instant, config('app.timezone')));
    }

    private function signInFresh(User $user): void
    {
        $this->signInVerified($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_last_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
    }

    /** @param  array<string,mixed>  $overrides */
    private function capture(array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => self::MAILBOX_EMAIL,
            'amount_usd' => '115',
            'due_date' => '2026-10-08',
        ], $overrides));
    }
}
