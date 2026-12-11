<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAttention;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The supplier fallback, driven through the payload the EXTENSION actually sends.
 *
 * ## Why this exists beside ProviderBillingSupplierCycleFallbackTest
 *
 * That file proves the RULE: which evidence qualifies, which is refused, and
 * what a qualifying capture stores. Every one of its payloads is minimal — the
 * five keys the rule needs and nothing else.
 *
 * The extension does not send five keys. It sends the invoice attribution
 * blocks, the provider payment snapshot, the supplier note, the currency, and
 * the whole TRANSITIONAL payload of the withdrawn payment-attempt rule
 * (`provider_payment_history`, `provider_history_note`, `billing_day_of_month`)
 * which the current server is supposed to ignore for the cycle decision. A rule
 * that is right in isolation and wrong beside its neighbours is still wrong, and
 * the neighbour here is a retired rule that used to decide this exact column.
 *
 * So these cases post the real shape, composed from `content.js`, and assert the
 * whole row rather than one field.
 */
final class ProviderBillingSupplierCycleFallbackIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.9';

    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

    /** The day the supplier states the cycle began. */
    private const CHOSEN = '2026-08-28';

    private User $supplier;

    private string $token;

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

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier,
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
        ], now()->addYear())->plainTextToken;
    }

    // ---- the path this feature was built for ---------------------------------

    /**
     * Starlink publishes no cycle, the supplier states the start, the row resolves.
     *
     * The assertions are deliberately the WHOLE row: a feature that sets the
     * month correctly and leaves a boundary behind from somewhere else would
     * pass a narrower test while telling the ledger that Starlink proved an end
     * date it never published.
     */
    public function test_the_extension_payload_with_no_cycle_and_a_manual_start_resolves_from_the_supplier(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertNull($entry->billing_period_reason);

        // Starlink published no end date, so the row may not carry one. This is
        // the column a reader treats as the provider's own word.
        $this->assertNull($entry->billing_cycle_next_boundary_on);

        // No cycle document existed, so there is no provider billing day to
        // snapshot — and the supplier's chosen date must never become one.
        $this->assertNull($entry->billing_day_of_month);

        // The money is the point of the request and is untouched by any of it.
        $this->assertSame('115.00', $entry->amount_usd);
    }

    /**
     * The retired payment-attempt rule cannot reach the month any more.
     *
     * Until this workstream the cycle was inferred from the attempt history —
     * the previous success, then the OLDEST failure after it — and the
     * extension still SENDS that history so one build works against both
     * servers. The history here would have resolved to 2026-06 under the old
     * rule. If it can still move the answer, the fallback is decorative on every
     * real capture, because the real capture always carries this block.
     */
    public function test_the_transitional_payment_history_cannot_move_the_chosen_month(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
            'provider_payment_history' => [
                ['status' => 'Settled', 'paidDate' => '2026-05-20T10:00:00', 'paymentDate' => '2026-05-20T10:00:00'],
                ['status' => 'Failed', 'paidDate' => null, 'paymentDate' => '2026-06-03T10:00:00'],
                ['status' => 'Failed', 'paidDate' => null, 'paymentDate' => '2026-06-09T10:00:00'],
            ],
            'billing_day_of_month' => 3,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);

        // The top-level key belongs to the withdrawn rule. The snapshot column
        // is filled from the provider's own cycle document or not at all, so a
        // client cannot write it by sending the transitional field.
        $this->assertNull($entry->billing_day_of_month);
    }

    /**
     * The other eligible shape: a start with no boundary after it.
     *
     * Here a cycle document DOES exist, so the provider's own `billingDayOfMonth`
     * is real evidence and is snapshotted exactly as it is on the ordinary path.
     * Nothing about it is derived from the supplier's date.
     */
    public function test_a_cycle_with_no_boundary_keeps_the_providers_own_billing_day(): void
    {
        $this->capture([
            'provider_current_cycle' => [
                'customerAccountId' => self::ACC,
                'subscriptionNumber' => self::ACC,
                'previousDueDate' => '2026-07-28T00:00:00',
                'nextDueDate' => null,
                'billingDayOfMonth' => 28,
            ],
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);

        // The SUPPLIER's date, not the provider's stale `previousDueDate`. The
        // provider's start is precisely the value we refused to trust.
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertNull($entry->billing_cycle_next_boundary_on);
        $this->assertSame(28, $entry->billing_day_of_month);
    }

    /** A resolved row has nothing left to review about its cycle. */
    public function test_a_resolved_fallback_row_is_not_queued_for_an_unresolved_cycle(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertNotContains(
            'billing_cycle_unresolved',
            app(ProviderBillingAttention::class)->forMany([$entry])[(int) $entry->id],
        );
    }

    // ---- the control: a failed read is not permission to invent anything ------

    /**
     * A provider read that FAILED, with no assertion, records exactly as today.
     *
     * This is the case that must not regress, and it is not hypothetical: the
     * extension installed in the field is 0.8.5 and sends no cycle and no note
     * on every single capture. A refusal here would lose real payments.
     */
    public function test_a_failed_provider_read_without_an_assertion_still_records_the_money(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_read_failed:500',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertSame('cycle_read_failed:500', $entry->billing_period_reason);
        $this->assertNull($entry->billing_period_month);
        $this->assertNull($entry->billing_due_date);

        // No provenance, because nobody decided anything.
        $this->assertNull($entry->billing_period_source);

        $this->assertContains(
            'billing_cycle_unresolved',
            app(ProviderBillingAttention::class)->forMany([$entry])[(int) $entry->id],
        );
    }

    /**
     * The same failed read WITH an assertion writes nothing at all.
     *
     * The refusal is about the assertion, never about the evidence — the case
     * above proves the money still lands without it. A 201 here would tell the
     * client it had filed the payment under August while the row carried no
     * period and sat in a queue nobody was expecting it in.
     */
    public function test_a_failed_provider_read_with_an_assertion_writes_nothing(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_read_failed:500',
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /** A published, current cycle is still the authority, assertion or not. */
    public function test_a_published_cycle_still_wins_and_refuses_a_rival_assertion(): void
    {
        $this->capture([
            'provider_current_cycle' => [
                'customerAccountId' => self::ACC,
                'subscriptionNumber' => self::ACC,
                'previousDueDate' => '2026-09-13T00:00:00',
                'nextDueDate' => '2026-10-13T00:00:00',
                'billingDayOfMonth' => 13,
            ],
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, ProviderBillingEntry::query()->count());

        // And without the rival assertion the very same evidence resolves from
        // the provider, which is what makes the refusal above about the
        // assertion rather than about this account.
        $this->capture([
            'provider_current_cycle' => [
                'customerAccountId' => self::ACC,
                'subscriptionNumber' => self::ACC,
                'previousDueDate' => '2026-09-13T00:00:00',
                'nextDueDate' => '2026-10-13T00:00:00',
                'billingDayOfMonth' => 13,
            ],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $entry->billing_period_source);
        $this->assertSame('2026-09-13', $entry->billing_due_date?->toDateString());
    }

    // ---- helpers ------------------------------------------------------------------

    /**
     * The payload `content.js` composes, minus the keys under test.
     *
     * Kept in the order the extension writes it so a divergence is visible when
     * somebody reads the two side by side. `operation_type` is absent on
     * purpose: this is the mailbox path, where the server assigns it and the
     * extension sends nothing.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function capture(array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => self::LOGIN,
            'provider_subject_id' => 'sub-9',
            'amount_usd' => '115',
            'due_date' => '2026-09-13',
            'provider_currency' => 'EUR',
            'supplier_note' => 'باقة نادرة',
            'provider_payment' => [
                'publicId' => 'PAY-1001',
                'status' => 'Captured',
                'amount' => '115',
                'currencyCode' => 'EUR',
                'paymentDate' => '2026-09-13T21:35:00',
                'appliedInvoiceNumbers' => ['INV-5001'],
            ],
            'provider_invoices' => [[
                'payableEntityReferenceId' => 'INV-5001',
                'accountNumber' => self::ACC,
                'paymentDueDate' => '2026-09-13T00:00:00',
                'payableEntityCreatedDate' => '2026-09-01T00:00:00',
                'totalAmount' => '115',
                'isoCurrencyCode' => 'EUR',
                'payableEntityType' => 1,
                'payableEntityStatus' => 2,
            ]],
            // The transition payload of the withdrawn rule, sent on every real
            // capture by the shipped build.
            'provider_payment_history' => [
                ['status' => 'Captured', 'paidDate' => '2026-09-13T21:35:00', 'paymentDate' => '2026-09-13T21:35:00'],
            ],
            'billing_day_of_month' => 13,
        ], $overrides));
    }
}
