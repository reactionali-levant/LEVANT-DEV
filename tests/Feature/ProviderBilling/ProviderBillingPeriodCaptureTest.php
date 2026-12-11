<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The billing cycle, snapshotted at registration from what the provider publishes.
 *
 * ## What this file used to assert, and why it changed
 *
 * It asserted the payment-ATTEMPT rule: previous success, then the block of
 * failures after it, then the oldest of them. That rule is withdrawn, not
 * moved — direct read-only inspection of real accounts established that the
 * cycle is something Starlink states outright and that the attempt walk was
 * reconstructing it badly. A reactivation on 13 September resumed a cycle
 * anchored on 28 August, which no walk over failed payments could have known.
 *
 * The cases below are the ones that were never about the algorithm. A replayed
 * submission keeps its stored answer, a client may never assert a period, an
 * unreadable response still records the money, and two accounts captured in one
 * session keep their own cycles — those are properties of the FEATURE and they
 * hold whatever decides the month. They are rewritten against the new contract
 * rather than deleted.
 *
 * ## The trust boundary is unchanged
 *
 * This server cannot reach Starlink. The cycle is evidence the extension
 * discovered from the logged-in provider session, exactly like the invoice
 * blocks beside it. What stays on the server is the DECISION: a client sends
 * the provider's own fields and may never send a month, a due date or a state.
 */
final class ProviderBillingPeriodCaptureTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.9';

    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

    /** A standalone Starlink login: no billing mailbox behind it. */
    private const DIRECT_LOGIN = 'shamstar.site@example.test';

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * Inside the fixture cycle (28 August – 28 September 2026), and the day a
     * capture is filed on is the Europe/Istanbul day of the moment it is made:
     * on the real clock `billing_month` was `2026-09` only while the suite ran
     * in September 2026. 12:00 UTC is 15:00 in Istanbul: one day on both
     * calendars.
     */
    private const NOW = '2026-09-09 12:00:00';

    private User $supplier;

    private string $token;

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

    // ---- the cycle is read from the provider --------------------------------

    public function test_a_healthy_cycle_is_stored_as_the_provider_published_it(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame('2026-09-28', $entry->billing_cycle_next_boundary_on?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $entry->billing_period_source);
        $this->assertNull($entry->billing_period_reason);
    }

    /**
     * The foundational business fact.
     *
     * `ACC-DF-12985940-93382-59` was reactivated on 13 September and the
     * provider issued an Order invoice due 13 September — and the cycle it
     * resumed still started on 28 August, which the invoice PDF confirmed by
     * stating the service period as 13 -> 28 September. The operation date and
     * the invoice date are both evidence and neither decides the month.
     */
    public function test_a_reactivation_files_under_the_cycle_it_happened_inside(): void
    {
        $this->capture([
            'due_date' => '2026-09-13',
            'provider_current_cycle' => $this->cycle(),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
    }

    /** A genuinely new activation opens its own cycle, and the provider says so. */
    public function test_a_new_activation_files_under_the_cycle_it_opened(): void
    {
        $this->grantDirect();

        $this->directCapture([
            'operation_type' => 'new_activation',
            'provider_current_cycle' => $this->cycle([
                'previousDueDate' => '2026-09-13T00:00:00',
                'nextDueDate' => '2026-10-13T00:00:00',
                'billingDayOfMonth' => 13,
            ]),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-09', $entry->billing_period_month);
        $this->assertSame('2026-09-13', $entry->billing_due_date?->toDateString());
    }

    /**
     * The operation no longer branches the rule.
     *
     * The withdrawn design needed a separate path for a new activation, because
     * that is the one operation paid BEFORE it is registered and so had no
     * failure block to anchor on. Reading the published cycle makes the
     * distinction unnecessary: the provider states the same answer either way.
     */
    #[DataProvider('everyOperation')]
    public function test_the_same_cycle_resolves_identically_for_every_operation(string $operation): void
    {
        $this->grantDirect();

        $this->directCapture([
            'operation_type' => $operation,
            'provider_current_cycle' => $this->cycle(),
        ])->assertStatus(201);

        $this->assertSame('2026-08', ProviderBillingEntry::query()->firstOrFail()->billing_period_month);
    }

    /** @return array<string,array{string}> */
    public static function everyOperation(): array
    {
        return [
            'new activation' => ['new_activation'],
            'transfer or renewal' => ['transfer_or_renewal'],
        ];
    }

    // ---- fail closed --------------------------------------------------------

    /**
     * The terminated-account shape, and the reason the boundary is required.
     *
     * `ACC-6762176-14515-16` kept publishing a `previousDueDate` that rolled a
     * year past the end of real billing, with `nextDueDate` null. A rule reading
     * the start alone would have filed money under a cycle that does not exist.
     */
    public function test_a_rolling_start_with_no_boundary_records_the_money_and_resolves_nothing(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle([
                'previousDueDate' => '2026-08-14T00:00:00',
                'nextDueDate' => null,
            ]),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertSame(BillingCycle::REASON_NOT_CURRENT, $entry->billing_period_reason);
        $this->assertNull($entry->billing_period_month);
        $this->assertNull($entry->billing_due_date);
        $this->assertNull($entry->billing_period_source);

        // The money is never lost to an unusable provider response.
        $this->assertSame('115.00', $entry->amount_usd);
    }

    /**
     * Every account in a billing group shares the same cycle dates, so a
     * wrong-account response is plausible by date and is refused on identity.
     */
    public function test_another_accounts_cycle_is_refused_even_though_its_dates_look_right(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['customerAccountId' => 'ACC-DF-99999999-11111-11']),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::REASON_ACCOUNT_MISMATCH, $entry->billing_period_reason);
        $this->assertNull($entry->billing_due_date);
    }

    public function test_an_impossible_calendar_date_resolves_nothing(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['previousDueDate' => '2026-02-31T00:00:00']),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::REASON_DATES_UNREADABLE, $entry->billing_period_reason);
        // Never 3 March, which is what an unchecked parse would have produced.
        $this->assertNull($entry->billing_due_date);
        $this->assertNull($entry->billing_period_month);
    }

    public function test_a_backwards_cycle_resolves_nothing(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['nextDueDate' => '2026-08-01T00:00:00']),
        ])->assertStatus(201);

        $this->assertSame(
            BillingCycle::REASON_DATES_INVALID,
            ProviderBillingEntry::query()->firstOrFail()->billing_period_reason,
        );
    }

    public function test_a_capture_with_no_cycle_evidence_records_the_money_and_resolves_nothing(): void
    {
        $this->capture()->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertSame(BillingCycle::REASON_EVIDENCE_ABSENT, $entry->billing_period_reason);
        $this->assertSame('115.00', $entry->amount_usd);
    }

    // ---- the client's diagnostic note ---------------------------------------

    /**
     * A provider that published no cycle and an extension whose own code threw
     * must stay distinguishable, even though both fail closed the same way.
     * Collapsing those two is what let a `ReferenceError` survive three
     * releases behind an empty column.
     */
    #[DataProvider('allowedNotes')]
    public function test_an_allowed_client_note_is_kept(string $note): void
    {
        $this->capture(['provider_current_cycle_note' => $note])->assertStatus(201);

        $this->assertSame($note, ProviderBillingEntry::query()->firstOrFail()->billing_period_reason);
    }

    /** @return array<string,array{string}> */
    public static function allowedNotes(): array
    {
        return [
            'provider published none' => ['cycle_absent'],
            'the request failed' => ['cycle_read_failed:HTTP 500'],
            'our own code threw' => ['cycle_script_error:TypeError'],
        ];
    }

    /** A note may report what the client saw. It may never state the conclusion. */
    #[DataProvider('rejectedNotes')]
    public function test_a_note_can_never_claim_a_resolution(string $note): void
    {
        $this->capture(['provider_current_cycle_note' => $note])->assertStatus(201);

        $this->assertSame(
            BillingCycle::REASON_EVIDENCE_ABSENT,
            ProviderBillingEntry::query()->firstOrFail()->billing_period_reason,
        );
    }

    /** @return array<string,array{string}> */
    public static function rejectedNotes(): array
    {
        return [
            'a resolver reason' => [BillingCycle::REASON_NOT_CURRENT],
            'a resolved state' => ['resolved'],
            'free text' => ['whatever it likes'],
            'a near miss' => ['cycle_absent_probably'],
        ];
    }

    /** Real evidence always wins; a note beside a resolved cycle says nothing. */
    public function test_a_note_is_ignored_when_evidence_arrived(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(),
            'provider_current_cycle_note' => 'cycle_absent',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertNull($entry->billing_period_reason);
    }

    // ---- the trust boundary -------------------------------------------------

    #[DataProvider('serverOwnedKeys')]
    public function test_a_client_may_not_assert_the_billing_period(string $key, mixed $value): void
    {
        $this->capture([$key => $value])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonPath('errors.'.$key.'.0', fn (?string $m): bool => $m !== null);

        $this->assertSame(0, ProviderBillingEntry::query()->count());
    }

    /** @return array<string,array{string,mixed}> */
    public static function serverOwnedKeys(): array
    {
        return [
            'the month' => ['billing_period_month', '2026-08'],
            'the state' => ['billing_period_state', 'resolved'],
            'the reason' => ['billing_period_reason', 'anything'],
            'the due date' => ['billing_due_date', '2026-08-28'],
            'the boundary' => ['billing_cycle_next_boundary_on', '2026-09-28'],
            'the provenance' => ['billing_period_source', 'manual'],
            'the old anchor' => ['billing_period_anchor_failed_at', '2026-08-01T00:00:00'],
            'the old previous paid' => ['billing_period_previous_paid_at', '2026-07-01T00:00:00'],
        ];
    }

    // ---- diagnostics that must never decide ---------------------------------

    /**
     * `subscriptionNumber` has always equalled the ACC, so it is one signal and
     * not two. Refusing on a disagreement would add an unapproved sixth
     * condition while claiming a defence in depth that does not exist.
     */
    public function test_a_disagreeing_subscription_number_never_invalidates_a_cycle(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['subscriptionNumber' => 'ACC-SOMETHING-ELSE']),
        ])->assertStatus(201);

        $this->assertSame('2026-08', ProviderBillingEntry::query()->firstOrFail()->billing_period_month);
    }

    /** The billing day is snapshotted from the cycle response, and decides nothing. */
    public function test_the_billing_day_is_snapshotted_from_the_cycle_response(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $this->assertSame(28, ProviderBillingEntry::query()->firstOrFail()->billing_day_of_month);
    }

    public function test_a_disagreeing_billing_day_never_invalidates_a_cycle(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(['billingDayOfMonth' => 7]),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame(7, $entry->billing_day_of_month);
    }

    /**
     * The day-28 ceiling guarded a COMPOSITION from `Y-m` + a day number, which
     * this no longer does. A provider publishing a cycle that starts on the 31st
     * is stating its own cycle, not failing a validation.
     */
    public function test_a_cycle_starting_after_the_28th_is_accepted(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle([
                'previousDueDate' => '2026-08-31T00:00:00',
                'nextDueDate' => '2026-09-30T00:00:00',
                'billingDayOfMonth' => 31,
            ]),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08-31', $entry->billing_due_date?->toDateString());
        // The day is out of the provider's own stated range, so it is not
        // snapshotted — but it never had a say in the cycle either way.
        $this->assertNull($entry->billing_day_of_month);
    }

    // ---- the payment history is deprecated, not fatal ------------------------

    /**
     * The staged rollout depends on this.
     *
     * The transition extension sends BOTH the cycle and the old history so it
     * can ship BEFORE the server that reads the cycle. If the new server
     * refused the old payload, that ordering would be impossible and every
     * field release would produce a review storm.
     */
    public function test_a_transition_payload_carrying_both_shapes_still_resolves(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(),
            'billing_day_of_month' => 7,
            'provider_payment_history' => [
                ['status' => 'Settled', 'paidDate' => '2026-07-07T10:00:00', 'paymentDate' => ''],
                ['status' => 'Failed', 'paidDate' => '', 'paymentDate' => '2026-08-07T10:00:00'],
            ],
            'provider_history_note' => 'history_empty',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        // The cycle decided it, not the attempts — the old rule would have
        // anchored on the 7 August failure and said 2026-08-07.
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame(28, $entry->billing_day_of_month);
    }

    /** No financial value reads the attempt history any more. */
    public function test_payment_history_alone_no_longer_resolves_anything(): void
    {
        $this->capture([
            'provider_payment_history' => [
                ['status' => 'Settled', 'paidDate' => '2026-07-07T10:00:00', 'paymentDate' => ''],
                ['status' => 'Failed', 'paidDate' => '', 'paymentDate' => '2026-08-07T10:00:00'],
            ],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertNull($entry->billing_period_month);
        $this->assertNull($entry->billing_due_date);
    }

    /** The withdrawn rule's anchor columns are no longer written. */
    public function test_the_retired_anchor_columns_are_left_alone(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertNull($entry->billing_period_anchor_failed_at);
        $this->assertNull($entry->billing_period_previous_paid_at);
    }

    // ---- properties of the feature, not of the algorithm --------------------

    public function test_a_replay_never_recomputes_the_stored_cycle(): void
    {
        $uuid = (string) Str::uuid();

        $this->capture([
            'submission_uuid' => $uuid,
            'provider_current_cycle' => $this->cycle(),
        ])->assertStatus(201);

        // The same submission, replayed after the provider moved on a cycle.
        $this->capture([
            'submission_uuid' => $uuid,
            'provider_current_cycle' => $this->cycle([
                'previousDueDate' => '2026-09-28T00:00:00',
                'nextDueDate' => '2026-10-28T00:00:00',
            ]),
        ])->assertStatus(200);

        $this->assertSame(1, ProviderBillingEntry::query()->count());
        $this->assertSame('2026-08', ProviderBillingEntry::query()->firstOrFail()->billing_period_month);
    }

    public function test_two_accounts_captured_in_one_session_keep_their_own_cycles(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $second = 'ACC-DF-10000002-20002-32';
        $this->capture([
            'acc' => $second,
            'provider_current_cycle' => $this->cycle([
                'customerAccountId' => $second,
                'subscriptionNumber' => $second,
                'previousDueDate' => '2026-09-13T00:00:00',
                'nextDueDate' => '2026-10-13T00:00:00',
                'billingDayOfMonth' => 13,
            ]),
        ])->assertStatus(201);

        $this->assertSame(
            '2026-08',
            ProviderBillingEntry::query()->where('acc_snapshot', self::ACC)->firstOrFail()->billing_period_month,
        );
        $this->assertSame(
            '2026-09',
            ProviderBillingEntry::query()->where('acc_snapshot', $second)->firstOrFail()->billing_period_month,
        );
    }

    /**
     * The cycle is a different fact from where the money is FILED.
     *
     * `billing_month` and `paid_on` drive the daily cards, the month filter and
     * the export totals, and a cycle in another month must not move them.
     */
    public function test_the_cycle_does_not_move_the_existing_grouping_fields(): void
    {
        $this->capture([
            'due_date' => '2026-09-13',
            'provider_current_cycle' => $this->cycle(),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-09', $entry->billing_month);
        $this->assertSame(
            $entry->billing_month,
            $entry->paid_on?->format('Y-m'),
            'billing_month must stay Y-m of paid_on',
        );
    }

    /** `billing_period_reason` is `varchar(48)`; a truncated reason is a corrupt one. */
    public function test_every_reason_fits_the_column(): void
    {
        foreach (BillingCycle::REASONS as $reason) {
            $this->assertLessThanOrEqual(48, strlen($reason), $reason.' would be truncated');
        }
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * The provider's `/subscriptions/query` content, in the shape really observed.
     *
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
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

    /**
     * A standalone account is a SECOND ability, never implied by the first.
     *
     * `provider-billing.capture` says the person may record a payment;
     * `provider-billing.direct-capture` says they may do it for an account with
     * no billing mailbox behind it. Both are EXPLICIT_ONLY.
     */
    private function grantDirect(): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
    }

    /**
     * A standalone-account capture: no mailbox, operation named explicitly.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function directCapture(array $overrides = []): TestResponse
    {
        return $this->capture(array_merge([
            'provider_billing_email' => self::DIRECT_LOGIN,
        ], $overrides));
    }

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
}
