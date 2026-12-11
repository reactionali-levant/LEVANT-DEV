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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The supplier's manual cycle start, for accounts Starlink publishes no cycle for.
 *
 * ## Why this exists, and why it is narrow
 *
 * The provider's published current cycle stays the authority. But some accounts
 * genuinely have no current cycle to publish, and the supplier still pays for
 * them — so every one of those payments landed `unresolved` and the month's
 * ledger grew a gap nobody could close from inside the product. This lets the
 * supplier state the cycle START for exactly those accounts, and nothing else.
 *
 * ## The eligibility is the whole feature
 *
 * Two provider situations qualify, and both mean "Starlink is not publishing a
 * current cycle for this account":
 *
 *   - the extension got no cycle at all AND said so with `cycle_absent`;
 *   - the response identified the right ACC with a readable start and NO
 *     boundary — the resolver's own `cycle_not_current`.
 *
 * Everything else is refused, and the reason matters more than the list: a
 * request that FAILED, a script that THREW, a response about another account,
 * dates that could not be read — none of those are evidence that the provider
 * published nothing. They are evidence that we do not know. A supplier may not
 * invent a billing period because a fetch failed.
 *
 * The server enforces this. The extension's own check decides what to SHOW, and
 * a client is never the boundary.
 */
final class ProviderBillingSupplierCycleFallbackTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.9';

    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

    /** The supplier's chosen cycle start, in the one shape the API takes. */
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

    // ---- the provider still wins whenever it has an answer --------------------

    /** Nothing about the ordinary path moves. */
    public function test_a_published_cycle_is_unchanged_when_no_fallback_is_sent(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame('2026-09-28', $entry->billing_cycle_next_boundary_on?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $entry->billing_period_source);
    }

    /**
     * A manual date may not override a cycle the provider published.
     *
     * Refused rather than ignored. Ignoring it would let a stale or crafted
     * client believe it had set the period while the row said something else —
     * and silence is how a client learns the wrong contract.
     */
    public function test_a_manual_start_cannot_override_a_published_cycle(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(),
            'supplier_cycle_start' => '2026-01-05',
        ])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count(), 'a refused capture still wrote a row');
    }

    // ---- the two eligible situations ------------------------------------------

    /** The provider answered and published no cycle, and the client said so. */
    public function test_an_absent_cycle_with_a_manual_start_resolves_from_the_supplier(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);

        // Nothing about the provider is manufactured.
        $this->assertNull($entry->billing_cycle_next_boundary_on, 'a boundary the provider never published');
        $this->assertNull($entry->billing_period_reason, 'a resolved row kept a refusal reason');
        $this->assertNull($entry->billing_day_of_month, 'a provider billing day was invented');
    }

    /**
     * A start with no boundary after it — the resolver's `cycle_not_current`.
     *
     * The account whose `previousDueDate` keeps rolling while `nextDueDate`
     * stays null. The provider is answering, and what it says is that there is
     * no current cycle.
     */
    public function test_a_missing_boundary_with_a_manual_start_resolves_from_the_supplier(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['nextDueDate' => null]),
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);
        $this->assertNull($entry->billing_cycle_next_boundary_on);
    }

    /** The month follows the chosen date, and is never today's. */
    public function test_the_month_is_derived_from_the_chosen_date(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => '2026-02-03',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-02', $entry->billing_period_month);
        $this->assertSame('2026-02-03', $entry->billing_due_date?->toDateString());
    }

    // ---- everything else is refused -------------------------------------------

    /**
     * A failure to READ the provider is not evidence about what it publishes.
     *
     * This is the case the whole eligibility rule exists for. A fetch that
     * failed, a script that threw, a response about another account and dates
     * that could not be parsed all mean "we do not know" — and a supplier may
     * not turn "we do not know" into a billing period.
     *
     * ## Refused, not ignored — and that changed after review
     *
     * The first version ACCEPTED these and quietly dropped the date, recording
     * the money with no month. That is the same silent divergence that makes a
     * manual date beside a valid provider cycle a refusal: a client that sent a
     * date and got a 201 believes it filed the payment under August while the
     * row carries no period at all. Two defects follow — the supplier thinks
     * the gap is closed, and the row sits in Needs Review with nobody expecting
     * it there.
     *
     * Refusing does not lose the payment. The assertion is refused; the capture
     * without it still records exactly as it does today, which is the control
     * below.
     *
     * @param  array<string,mixed>  $evidence
     */
    #[DataProvider('ineligibleEvidence')]
    public function test_a_manual_start_is_refused_for_evidence_that_proves_nothing(array $evidence): void
    {
        $this->capture($evidence + ['supplier_cycle_start' => self::CHOSEN])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count(), 'a refused assertion still wrote a row');
    }

    /**
     * The control, and the reason the refusal above is about the ASSERTION.
     *
     * Exactly the same ineligible evidence, with no date sent: the money is
     * recorded and the row stays unresolved and reviewable. Without this, a
     * blanket "ineligible evidence is a 422" — which WOULD lose payments from
     * the installed 0.8.5 client on every failed provider read — would look
     * identical to the correct rule.
     *
     * @param  array<string,mixed>  $evidence
     */
    #[DataProvider('ineligibleEvidence')]
    public function test_the_same_evidence_without_an_assertion_still_records_the_money(array $evidence): void
    {
        $this->capture($evidence)->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertNull($entry->billing_period_month);
        $this->assertNull($entry->billing_due_date);
        $this->assertNull($entry->billing_period_source, 'an ineligible row claimed a provenance');
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function ineligibleEvidence(): array
    {
        $cycle = [
            'customerAccountId' => self::ACC,
            'subscriptionNumber' => self::ACC,
            'previousDueDate' => '2026-08-28T00:00:00',
            'nextDueDate' => '2026-09-28T00:00:00',
            'billingDayOfMonth' => 28,
        ];

        return [
            'the provider request failed' => [[
                'provider_current_cycle' => null,
                'provider_current_cycle_note' => 'cycle_read_failed:timeout',
            ]],
            'the extension threw' => [[
                'provider_current_cycle' => null,
                'provider_current_cycle_note' => 'cycle_script_error:TypeError',
            ]],
            /*
             * No evidence and NO note. Indistinguishable from an older
             * extension that never read a cycle at all — and `0.8.5` is exactly
             * that, so this is the live case rather than a hypothetical.
             */
            'nothing was said at all' => [[
                'provider_current_cycle' => null,
            ]],
            'the response was about another account' => [[
                'provider_current_cycle' => ['customerAccountId' => 'ACC-SOMEBODY-ELSE'] + $cycle,
            ]],
            'the start could not be read' => [[
                'provider_current_cycle' => ['previousDueDate' => 'not-a-date'] + $cycle,
            ]],
            'the boundary could not be read' => [[
                'provider_current_cycle' => ['nextDueDate' => 'not-a-date'] + $cycle,
            ]],
            'the provider contradicted itself' => [[
                'provider_current_cycle' => ['nextDueDate' => '2026-07-28T00:00:00'] + $cycle,
            ]],
        ];
    }

    // ---- the date itself --------------------------------------------------------

    /**
     * A date this code will not guess at, refused before anything is written.
     *
     * `2026-02-31` is the one that matters: it is the shape a day/month/year
     * picker produces and the shape a tolerant parser silently turns into
     * 3 March.
     */
    #[DataProvider('unusableDates')]
    public function test_an_unusable_manual_date_is_refused_with_no_financial_write(string $date): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => $date,
        ])->assertStatus(422);

        $this->assertSame(0, ProviderBillingEntry::query()->count(), 'a refused date still recorded a payment');
    }

    /** @return array<string,array{string}> */
    public static function unusableDates(): array
    {
        return [
            'a day that does not exist' => ['2026-02-31'],
            'a month that does not exist' => ['2026-13-01'],
            'an unpadded day' => ['2026-2-8'],
            'a relative expression' => ['tomorrow'],
            'a provider timestamp' => ['2026-08-28T00:00:00'],
            'a different order' => ['28-08-2026'],
        ];
    }

    /**
     * A blank picker is "not chosen yet", never a refusal.
     *
     * `TrimStrings` and `ConvertEmptyStringsToNull` are global, so whitespace
     * arrives as null and the field reads as absent. That is the behaviour the
     * contract wants: an operator who opens the form and submits without
     * choosing must not lose the payment. This started life as an assertion
     * that a blank value returns 422 — which would have refused a real capture
     * over an empty box, the exact failure the optional field exists to avoid.
     */
    public function test_a_blank_manual_date_is_treated_as_absent_and_keeps_the_money(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => '   ',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertNull($entry->billing_period_source);
    }

    /**
     * An eligible row with NO manual date keeps working exactly as it does now.
     *
     * The field is optional at the API on purpose: an older extension, or one
     * whose operator simply has not chosen yet, must never lose the payment.
     * Fail closed means unresolved and reviewable — not refused.
     */
    public function test_an_eligible_capture_without_a_manual_date_still_records_the_money(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('115.00', $entry->amount_usd);
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertSame('cycle_absent', $entry->billing_period_reason);
        $this->assertNull($entry->billing_period_source);
    }

    // ---- the row keeps its answer ------------------------------------------------

    /** A replay returns what was stored, fallback provenance included. */
    public function test_a_replayed_submission_keeps_its_supplier_fallback_result(): void
    {
        $uuid = (string) Str::uuid();
        $body = [
            'submission_uuid' => $uuid,
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
        ];

        $this->capture($body)->assertStatus(201);

        // The retry names a DIFFERENT date. The original answer stands.
        $this->capture($body + ['supplier_cycle_start' => '2026-01-01'])->assertStatus(200);

        $this->assertSame(1, ProviderBillingEntry::query()->count());

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame(self::CHOSEN, $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $entry->billing_period_source);
    }

    /**
     * The provenance is in the audit, because the row alone cannot say WHO
     * chose the date or that a human chose it at all.
     */
    public function test_the_audit_records_the_fallback_provenance_and_the_chosen_date(): void
    {
        $this->capture([
            'provider_current_cycle' => null,
            'provider_current_cycle_note' => 'cycle_absent',
            'supplier_cycle_start' => self::CHOSEN,
        ])->assertStatus(201);

        $event = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.recorded')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($this->supplier->id, (int) $event->actor_user_id);

        $meta = json_decode((string) $event->metadata, true);
        $this->assertSame(BillingCycle::SOURCE_SUPPLIER_FALLBACK, $meta['billing_period_source']);
        $this->assertSame(self::CHOSEN, $meta['billing_cycle_start']);
    }

    /** And an ordinary provider capture is auditable the same way. */
    public function test_the_audit_records_the_provider_cycle_provenance_too(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $meta = json_decode((string) DB::table('audit_events')
            ->where('action', 'provider_billing.entry.recorded')
            ->latest('id')
            ->first()
            ->metadata, true);

        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $meta['billing_period_source']);
        $this->assertSame('2026-08-28', $meta['billing_cycle_start']);
    }

    /**
     * A fallback row is not a Needs Review row for its cycle.
     *
     * Resolving it is the entire point; if it still queued for
     * `billing_cycle_unresolved` the supplier would have done the work twice.
     */
    public function test_a_fallback_row_is_not_queued_for_an_unresolved_cycle(): void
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

    // ---- helpers ------------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function capture(array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => self::LOGIN,
            'amount_usd' => '115',
            'due_date' => '2026-09-13',
        ], $overrides));
    }

    /** @return array<string,mixed> */
    private function cycle(array $overrides = []): array
    {
        return array_merge([
            'customerAccountId' => self::ACC,
            'subscriptionNumber' => self::ACC,
            'previousDueDate' => '2026-08-28T00:00:00',
            'nextDueDate' => '2026-09-28T00:00:00',
            'billingDayOfMonth' => 28,
        ], $overrides);
    }
}
