<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\InvoiceAttribution;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDaySettlementService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingFullCorrectionService;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * تصحيح كامل — correcting a row's business fields by hand.
 *
 * ## The authority this is really about
 *
 * The supplier holds `provider-billing.correct`, and that is right for
 * restating an AMOUNT or applying a cycle the provider proved, where the server
 * computes the value and the actor asserts nothing. Typing an ACC, a mailbox or
 * a payment day restates which payment a row IS, and belongs to the people who
 * review the supplier. The boundary is `.correct` plus an UNRESTRICTED view
 * scope plus fresh 2FA — Finance-or-Admin, expressed in permissions that
 * already existed.
 *
 * ## The invariants that must survive every edit
 *
 * `billing_month` is always `Y-m` of `paid_on`; the cycle month is always `Y-m`
 * of the cycle start; a hand-typed cycle records `manual` provenance and clears
 * the provider's boundary. Those are single facts spread over two columns, and
 * a form that could post either half alone would let them disagree.
 */
final class ProviderBillingFullCorrectionTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const MAILBOX = 'bg.9';

    private const ACC = 'ACC-DF-10000001-20002-31';

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant(
            $this->finance,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $permissions->bootstrapGrant(
            $this->finance->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
            new GrantExplicitPermissionCommand,
        );
        /*
         * Full correction has its OWN key now. It used to be `.correct` plus an
         * unrestricted view scope, which made "may see every mailbox" silently
         * confer "may rewrite which payment this row is" — two different
         * authorities, and the second is the one that moves money between
         * suppliers and months. `.correct` alone no longer reaches this endpoint,
         * which `test_correct_without_correct_full_is_refused` states directly.
         */
        $permissions->bootstrapGrant(
            $this->finance->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT_FULL,
            new GrantExplicitPermissionCommand,
        );
        $this->finance = $this->finance->fresh();
    }

    // ---- authorization ------------------------------------------------------

    /**
     * The boundary that separates this from the supplier.
     *
     * A supplier holds `.correct` and a LIMITED scope by construction, so they
     * can never satisfy the second condition however their role table reads.
     * Asserted directly rather than inferred from the permission tiers.
     */
    public function test_a_supplier_holding_correct_still_cannot_correct_business_fields(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant(
            $supplier,
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        $permissions->bootstrapGrant(
            $supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id,
            'billing_account' => self::MAILBOX,
            'is_active' => true,
        ]);

        $entry = $this->entry();
        $this->signInVerified($supplier->fresh());

        $this->postJson($this->url($entry), [
            'reason' => 'trying it on',
            'changes' => ['acc' => 'ACC-SOMETHING-ELSE'],
        ])->assertStatus(403);

        $this->assertSame(self::ACC, $entry->fresh()->acc_snapshot);
    }

    /**
     * The new boundary, stated directly rather than inferred.
     *
     * This person holds `.view` unrestricted AND `.correct` — which is exactly
     * what used to satisfy full correction. It no longer does, and if this test
     * ever goes green without a `.correct-full` grant the derivation has crept
     * back in.
     */
    public function test_correct_without_correct_full_is_refused(): void
    {
        $person = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);
        foreach ([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
        ] as $key) {
            $permissions->bootstrapGrant($person->fresh(), $key, new GrantExplicitPermissionCommand);
        }

        $entry = $this->entry();
        $this->signInVerified($person->fresh());

        $this->postJson($this->url($entry), [
            'reason' => 'correct but not correct-full',
            'changes' => ['acc' => 'ACC-SOMETHING-ELSE'],
        ])->assertStatus(403);

        $this->assertSame(self::ACC, $entry->fresh()->acc_snapshot, 'the row was rewritten without correct-full');
    }

    public function test_an_admin_does_not_get_full_correction_by_role(): void
    {
        /*
         * The key is EXPLICIT_ONLY, so no role confers it — `admin` included.
         * An administrator is not automatically the person who decides which
         * payment a committed row is.
         */
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $entry = $this->entry();
        $this->signInVerified($admin->fresh());

        $this->postJson($this->url($entry), [
            'reason' => 'admin by role alone',
            'changes' => ['acc' => 'ACC-SOMETHING-ELSE'],
        ])->assertStatus(403);

        $this->assertSame(self::ACC, $entry->fresh()->acc_snapshot);
    }

    public function test_view_alone_is_not_enough_to_correct(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $viewer,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        $entry = $this->entry();
        $this->signInVerified($viewer->fresh());

        $this->postJson($this->url($entry), [
            'reason' => 'no correct permission',
            'changes' => ['supplier_note' => 'nope'],
        ])->assertStatus(403);
    }

    public function test_a_stale_two_factor_session_is_refused(): void
    {
        $entry = $this->entry();

        // Signed in and enrolled, but the fresh-2FA window has passed.
        $this->signInVerified($this->finance);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson($this->url($entry), [
            'reason' => 'stale session',
            'changes' => ['supplier_note' => 'nope'],
        ])->assertStatus(403);
    }

    // ---- the field-ownership boundary --------------------------------------

    /**
     * Values owned by `starlink_accounts` are read-only here. Editing them
     * through a billing row would turn a financial correction into a silent
     * master-data mutation in another bounded context.
     */
    #[DataProvider('foreignFields')]
    public function test_a_field_owned_elsewhere_is_not_writable(string $field): void
    {
        $entry = $this->entry();

        $this->correct($entry, [$field => 'anything'])->assertStatus(422);
    }

    /** @return array<string,array{string}> */
    public static function foreignFields(): array
    {
        return [
            'the ameen code' => ['ameen_code'],
            'the business number' => ['account_number'],
            'the linked account' => ['starlink_account_id'],
        ];
    }

    /** System metadata is not a business field and is never writable. */
    #[DataProvider('immutableFields')]
    public function test_system_metadata_is_not_writable(string $field): void
    {
        $entry = $this->entry();

        $this->correct($entry, [$field => 'anything'])->assertStatus(422);
    }

    /** @return array<string,array{string}> */
    public static function immutableFields(): array
    {
        return [
            'the public id' => ['public_id'],
            'the submission uuid' => ['submission_uuid'],
            'the recorder' => ['recorded_by_user_id'],
            'the derived filing month' => ['billing_month'],
            'the derived cycle month' => ['billing_period_month'],
        ];
    }

    // ---- the business fields that ARE correctable ---------------------------

    /**
     * The mailbox is cleared alongside the direct operation, and that is new.
     *
     * This case used to name `new_activation` while leaving `bg.9` standing,
     * which the row-coherence rule now refuses: the capture path decides the
     * operation from the MODE, so a mailbox row is always `billing_account` and
     * that pair could never have been captured. The correction states the whole
     * move instead of half of it — which is what an operator reclassifying a
     * mailbox payment as a direct one actually means.
     */
    public function test_the_business_fields_can_be_corrected(): void
    {
        $entry = $this->entry();

        $this->correct($entry, [
            'acc' => 'ACC-DF-99999999-11111-27',
            'billing_account' => '',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'amount_usd' => '95',
            'supplier_note' => 'باقة نادرة',
            'due_date' => '2026-08-14',
        ])->assertOk();

        $fresh = $entry->fresh();

        $this->assertSame('ACC-DF-99999999-11111-27', $fresh->acc_snapshot);
        $this->assertNull($fresh->billing_account);
        $this->assertSame(ProviderBillingEntry::OPERATION_NEW_ACTIVATION, $fresh->operation_type);
        $this->assertSame('95.00', $fresh->amount_usd);
        $this->assertSame('باقة نادرة', $fresh->supplier_note);
        $this->assertSame('2026-08-14', $fresh->due_date?->toDateString());
    }

    /**
     * `recorded_at` is one of the manager's eleven columns — تاريخ دفع المورد —
     * and a registration timestamp can itself be entered wrongly.
     */
    public function test_the_registration_timestamp_is_correctable(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['recorded_at' => '2026-08-30T21:15:00+00:00'])->assertOk();

        $this->assertStringStartsWith('2026-08-30', (string) $entry->fresh()->recorded_at?->toIso8601String());
    }

    /**
     * The ledger shows instants on the business calendar (+03:00), so that is
     * the offset an edited registration comes back in. It is stored as the
     * INSTANT it names: Eloquent writes a Carbon's wall clock, and without
     * `ProviderBillingBusinessTime::forStorage()` 00:30 at +03:00 was stored as
     * 00:30 UTC — three hours late, and on another business day.
     */
    public function test_a_registration_edited_on_the_business_calendar_is_stored_as_that_instant(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['recorded_at' => '2026-08-31T00:30:00+03:00'])->assertOk();

        $this->assertSame(
            CarbonImmutable::parse('2026-08-30 21:30:00', 'UTC')->getTimestamp(),
            $entry->fresh()->recorded_at?->getTimestamp(),
        );
        $this->signInVerified($this->finance);
        $this->assertSame(
            '2026-08-31T00:30:00+03:00',
            $this->getJson('/api/accounts/provider-billing/entries?month=2026-08')->assertOk()->json('data.0.recorded_at'),
        );
    }

    /**
     * And correcting it does NOT move the money — `paid_on` and `billing_month`
     * come from elsewhere. Correct behaviour, and a real UX trap, so it is
     * pinned rather than left to be rediscovered.
     */
    public function test_correcting_the_registration_timestamp_does_not_refile_the_payment(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['recorded_at' => '2026-01-05T10:00:00+00:00'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('2026-08-28', $fresh->paid_on?->toDateString());
        $this->assertSame('2026-08', $fresh->billing_month);
    }

    /**
     * The ordinary edit: open the form, change the amount, save.
     *
     * `recorded_at` is prefilled from the wire and posted back untouched, so
     * every correction of any other field carries it. If the wire shape and the
     * parser disagreed about the offset, a Finance user fixing a typo in an
     * amount would silently move the registration timestamp by hours — and
     * `recorded_at` is one of the eleven columns the manager reconciles.
     *
     * Driven through the ledger's own payload rather than a literal, because
     * the wire format is the half that would drift.
     */
    public function test_posting_the_prefilled_timestamp_back_unchanged_does_not_move_it(): void
    {
        $entry = $this->entry(['recorded_at' => '2026-08-30 21:10:45']);

        $this->signInVerified($this->finance);
        $wire = $this->getJson('/api/accounts/provider-billing/entries?month=2026-08')
            ->assertOk()->json('data.0.recorded_at');

        /*
         * The property that makes the round trip safe on any server: the wire
         * states an offset. Parsing a bare `2026-08-30 21:10:45` back would
         * resolve against whatever timezone the PHP process happens to run in,
         * so it is right today only because this one is UTC.
         */
        $this->assertMatchesRegularExpression('/(Z|[+-]\d{2}:\d{2})$/', (string) $wire);

        $this->correct($entry, [
            'amount_usd' => '80',
            'recorded_at' => $wire,
        ])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('80.00', $fresh->amount_usd);
        $this->assertSame(
            CarbonImmutable::parse('2026-08-30 21:10:45')->getTimestamp(),
            $fresh->recorded_at?->getTimestamp(),
            'the registration instant moved during a round trip',
        );
    }

    public function test_an_amount_with_cents_is_refused_exactly_as_on_capture(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['amount_usd' => '115.50'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_amount_usd');

        $this->assertSame('115.00', $entry->fresh()->amount_usd);
    }

    public function test_an_unknown_operation_type_is_refused(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['operation_type' => 'invented_operation'])->assertStatus(422);
    }

    // ---- the coupled facts --------------------------------------------------

    /**
     * `billing_month` is always `Y-m` of `paid_on`. The invariant the
     * 2026-09-08 refile migration established cannot be broken by a form.
     */
    public function test_moving_the_payment_day_moves_its_month_with_it(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['paid_on' => '2026-09-03'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('2026-09-03', $fresh->paid_on?->toDateString());
        $this->assertSame('2026-09', $fresh->billing_month, 'billing_month must stay Y-m of paid_on');
    }

    /**
     * A hand-typed cycle records `manual` provenance and CLEARS the provider's
     * boundary — a boundary is the provider's proof the cycle was current, and
     * a human typing a date has proved nothing of the kind.
     */
    public function test_a_hand_typed_cycle_is_marked_manual_and_drops_the_providers_proof(): void
    {
        $entry = $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_cycle_next_boundary_on' => '2026-09-28',
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
        ]);

        $this->correct($entry, ['billing_cycle_start' => '2026-07-14'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('2026-07-14', $fresh->billing_due_date?->toDateString());
        $this->assertSame('2026-07', $fresh->billing_period_month, 'the cycle month must follow its start');
        $this->assertSame(BillingCycle::SOURCE_MANUAL, $fresh->billing_period_source);
        $this->assertNull($fresh->billing_cycle_next_boundary_on, 'a stale provider boundary survived a manual cycle');
        $this->assertSame(BillingCycle::RESOLVED, $fresh->billing_period_state);
    }

    // ---- the settlement guard ----------------------------------------------

    /**
     * No accounting is invented. A date move onto or off a day an administrator
     * has declared paid to the supplier is REFUSED; the operator reverts,
     * corrects, and settles again.
     */
    public function test_moving_a_payment_off_a_settled_day_is_refused(): void
    {
        $entry = $this->entry();
        $this->settle('2026-08-28');

        $this->correct($entry, ['paid_on' => '2026-09-03'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'settlement_conflict');

        $this->assertSame('2026-08-28', $entry->fresh()->paid_on?->toDateString());
    }

    public function test_moving_a_payment_onto_a_settled_day_is_refused(): void
    {
        $entry = $this->entry();
        $this->settle('2026-09-03');

        $this->correct($entry, ['paid_on' => '2026-09-03'])->assertStatus(409);

        $this->assertSame('2026-08-28', $entry->fresh()->paid_on?->toDateString());
    }

    /** Reverting the settlement is what unblocks it — the approved workflow. */
    public function test_the_move_succeeds_once_the_settlement_is_reverted(): void
    {
        $entry = $this->entry();
        $this->settle('2026-08-28');

        app(ProviderBillingDaySettlementService::class)
            ->revert($this->finance, CarbonImmutable::parse('2026-08-28'));

        $this->correct($entry, ['paid_on' => '2026-09-03'])->assertOk();

        $this->assertSame('2026-09-03', $entry->fresh()->paid_on?->toDateString());
    }

    /** A settled day does not freeze the whole row — only date moves. */
    public function test_a_settled_day_does_not_block_a_non_date_correction(): void
    {
        $entry = $this->entry();
        $this->settle('2026-08-28');

        $this->correct($entry, ['supplier_note' => 'still editable'])->assertOk();

        $this->assertSame('still editable', $entry->fresh()->supplier_note);
    }

    // ---- concurrency --------------------------------------------------------

    /**
     * The case that became real once the ACC became writable: a correction
     * composed against one identity, applied after another correction moved it.
     */
    public function test_a_correction_composed_against_a_moved_identity_is_refused(): void
    {
        $entry = $this->entry();
        $stale = ProviderBillingEntry::query()->whereKey($entry->getKey())->firstOrFail();

        // Somebody else moves the ACC in between.
        $entry->forceFill(['acc_snapshot' => 'ACC-MOVED-ALREADY'])->save();

        $this->signInVerified($this->finance);
        $service = app(ProviderBillingFullCorrectionService::class);

        $this->expectExceptionMessage('state_conflict');
        $service->correct($this->finance, $stale, ['supplier_note' => 'late'], 'stale identity');
    }

    // ---- moving the ACC retires the old account's evidence -------------------

    /**
     * A cycle proved for ACC-A is not a fact about ACC-B.
     *
     * The resolver matches the provider's echoed account against the row's ACC
     * precisely so a cycle cannot be attached to the wrong device. Re-deriving
     * the account link while leaving `Aug 28 -> Sep 28, provider_cycle` in
     * place would rebuild that same defect by hand.
     */
    public function test_moving_the_acc_retires_a_cycle_proved_for_the_old_one(): void
    {
        $entry = $this->entry([
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_cycle_next_boundary_on' => '2026-09-28',
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_reason' => null,
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
            'billing_day_of_month' => 28,
        ]);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('ACC-DF-20000002-20002-31', $fresh->acc_snapshot);
        $this->assertNull($fresh->billing_period_month);
        $this->assertNull($fresh->billing_due_date);
        $this->assertNull($fresh->billing_cycle_next_boundary_on);
        $this->assertNull($fresh->billing_period_source);
        $this->assertNull($fresh->billing_day_of_month, 'the old account billing day survived');
        $this->assertSame(BillingCycle::UNRESOLVED, $fresh->billing_period_state);
        $this->assertSame(BillingCycle::REASON_EVIDENCE_ABSENT, $fresh->billing_period_reason);
    }

    /**
     * Stating the cycle in the SAME act is the operator answering the question,
     * so there is nothing stale to retire.
     */
    public function test_a_cycle_typed_in_the_same_correction_survives_the_acc_move(): void
    {
        $entry = $this->entry([
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
        ]);

        $this->correct($entry, [
            'acc' => 'ACC-DF-20000002-20002-31',
            'billing_cycle_start' => '2026-09-02',
        ])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('2026-09-02', $fresh->billing_due_date?->toDateString());
        $this->assertSame('2026-09', $fresh->billing_period_month);
        $this->assertSame(BillingCycle::RESOLVED, $fresh->billing_period_state);
        $this->assertSame(BillingCycle::SOURCE_MANUAL, $fresh->billing_period_source);
    }

    /**
     * A stored invoice that NAMES another account contradicts the new ACC.
     *
     * The capture path already calls that `conflict` and attaches nothing. The
     * contradiction arriving after the fact is the same contradiction, so it
     * reaches the same state through the same vocabulary — and the invoice rows
     * are KEPT, because provider evidence is what makes the disagreement
     * readable.
     */
    public function test_an_invoice_naming_another_account_becomes_a_conflict(): void
    {
        $entry = $this->entry(['invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED]);
        $this->invoice($entry, self::ACC);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();

        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            $entry->fresh()->invoice_attribution_state,
        );
        $this->assertSame(1, $entry->invoices()->count(), 'evidence was deleted instead of kept');
    }

    /**
     * A manual cycle is retired by an ACC move too, and that is deliberate.
     *
     * Decision 8 protects a human's answer from a later MACHINE observation.
     * This is neither: it is the same human, in the same request, changing
     * which device the row is about — so their earlier date was an answer about
     * the OLD device. Keeping it would be the silent write Decision 8 forbids,
     * and `unresolved` is a refusal to guess rather than a rival answer.
     *
     * Pinned explicitly so a later refactor cannot narrow the rule to
     * provider-sourced cycles without a test going red.
     */
    public function test_moving_the_acc_retires_a_manual_cycle_as_well(): void
    {
        $entry = $this->entry([
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_reason' => null,
            'billing_period_source' => BillingCycle::SOURCE_MANUAL,
            'billing_day_of_month' => 28,
        ]);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertNull($fresh->billing_period_month);
        $this->assertNull($fresh->billing_due_date);
        $this->assertNull($fresh->billing_period_source, 'a manual cycle survived an ACC move');
        $this->assertNull($fresh->billing_day_of_month);
        $this->assertSame(BillingCycle::UNRESOLVED, $fresh->billing_period_state);
        $this->assertSame(BillingCycle::REASON_EVIDENCE_ABSENT, $fresh->billing_period_reason);
    }

    /**
     * The correction of a correction.
     *
     * An ACC typed wrongly and then fixed would otherwise leave a row with a
     * right ACC, right invoices and a `conflict` that nothing contradicts —
     * stuck in Needs Review with no readable reason, which is the exact failure
     * the queue exists to prevent.
     */
    public function test_an_acc_induced_conflict_reverses_when_the_acc_comes_back(): void
    {
        $entry = $this->entry(['invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED]);
        $this->invoice($entry, self::ACC);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();
        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            $entry->fresh()->invoice_attribution_state,
        );

        $this->correct($entry->fresh(), ['acc' => self::ACC])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $fresh->invoice_attribution_state);
        $this->assertNull($fresh->invoice_attribution_note);
        $this->assertSame(1, $entry->invoices()->count());
    }

    /**
     * An invoice that never stated an account is a caveat worth keeping, so the
     * restored note is the resolver's own sentence for exactly that case rather
     * than an empty one.
     */
    public function test_a_reversal_keeps_the_caveat_when_an_invoice_named_no_account(): void
    {
        $entry = $this->entry(['invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED]);
        $this->invoice($entry, self::ACC);
        $this->invoice($entry, null);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();
        $this->correct($entry->fresh(), ['acc' => self::ACC])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $fresh->invoice_attribution_state);
        $this->assertSame(InvoiceAttribution::NOTE_ACC_NOT_STATED, $fresh->invoice_attribution_note);
    }

    /**
     * A conflict the RESOLVER raised means the provider's own payment and
     * invoice documents disagreed, and no amount of ACC editing makes that
     * untrue. Clearing it here would launder a provider contradiction into a
     * clean row.
     */
    public function test_a_conflict_this_path_did_not_create_is_left_alone(): void
    {
        $entry = $this->entry([
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            'invoice_attribution_note' => 'payment does not name this invoice',
        ]);
        $this->invoice($entry, 'ACC-DF-20000002-20002-31');

        // Corrected onto the ACC its own invoice names: still not this path's conflict.
        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $fresh->invoice_attribution_state);
        $this->assertSame('payment does not name this invoice', $fresh->invoice_attribution_note);
    }

    /** Silence is not a contradiction: an invoice naming no account says nothing. */
    public function test_an_invoice_naming_no_account_does_not_create_a_conflict(): void
    {
        $entry = $this->entry(['invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED]);
        $this->invoice($entry, null);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'])->assertOk();

        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED,
            $entry->fresh()->invoice_attribution_state,
        );
    }

    // ---- a row may not claim a workflow its own columns contradict -----------

    /**
     * The capture path decides the operation from the MODE and refuses a
     * contradicting claim, so a mailbox row is always `billing_account`.
     * Correcting the two columns independently could compose a row capture
     * could never produce — and `ProviderBillingAccountNumberResolver` reads
     * `operation_type` to decide whether a provider login may name a device, so
     * the contradiction changes what الرقم shows.
     */
    public function test_a_mailbox_row_may_not_claim_a_direct_operation(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION])
            ->assertStatus(422);

        $this->assertNull($entry->fresh()->operation_type);
    }

    public function test_a_direct_row_may_not_claim_the_mailbox_operation(): void
    {
        $entry = $this->entry(['billing_account' => null]);

        $this->correct($entry, ['operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT])
            ->assertStatus(422);
    }

    /** Clearing the mailbox and naming a direct operation together is coherent. */
    public function test_the_two_may_move_together_into_a_valid_pair(): void
    {
        $entry = $this->entry(['operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT]);

        $this->correct($entry, [
            'billing_account' => '',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
        ])->assertOk();

        $fresh = $entry->fresh();
        $this->assertNull($fresh->billing_account);
        $this->assertSame(ProviderBillingEntry::OPERATION_NEW_ACTIVATION, $fresh->operation_type);
    }

    /**
     * `null` stays legal, and is not a loophole.
     *
     * Rows captured before the classification existed carry it, and forcing a
     * guess onto them would put invented history into a reconciliation column.
     */
    public function test_a_historical_row_without_an_operation_is_still_correctable(): void
    {
        $entry = $this->entry(['operation_type' => null]);

        $this->correct($entry, ['amount_usd' => '80'])->assertOk();

        $this->assertSame('80.00', $entry->fresh()->amount_usd);
    }

    // ---- an unusable value fails the whole correction ------------------------

    /**
     * Silently dropping a value it could not parse was the worst thing this
     * service did. `banana` in the mailbox field parsed to null and was then
     * written as "the operator deliberately cleared the mailbox"; an
     * unparseable date simply vanished while every other edit in the same
     * submission succeeded. A typo became a different, confident instruction.
     */
    #[DataProvider('unusableValues')]
    public function test_an_unusable_value_fails_the_whole_correction(string $field, string $value): void
    {
        $entry = $this->entry();

        $this->correct($entry, [$field => $value, 'supplier_note' => 'this must not survive'])
            ->assertStatus(422);

        $fresh = $entry->fresh();
        $this->assertNull($fresh->supplier_note, 'a partial correction was applied');
        // And specifically: the mailbox was not "cleared" by an unreadable value.
        $this->assertSame(self::MAILBOX, $fresh->billing_account);
    }

    /** @return array<string,array{string,string}> */
    public static function unusableValues(): array
    {
        return [
            'a mailbox that does not parse' => ['billing_account', 'banana'],
            'a payment day that is not a date' => ['paid_on', 'not-a-date'],
            'an impossible payment day' => ['paid_on', '2026-02-31'],
            'a due date that is not a date' => ['due_date', 'soon'],
            'a cycle start that is not a date' => ['billing_cycle_start', 'whenever'],
            'a registration time that is not a time' => ['recorded_at', 'yesterday-ish'],
            /*
             * `Carbon::parse` is built to be forgiving, and every one of these
             * parsed happily before the boundary was tightened.
             *
             * A relative expression makes the stored instant depend on WHEN the
             * request was handled; an offset-less timestamp makes it depend on
             * WHERE the server is. Neither belongs on a column a manager
             * reconciles the supplier invoice against.
             */
            'a relative time' => ['recorded_at', 'tomorrow'],
            'a relative offset' => ['recorded_at', '+3 days'],
            'a named weekday' => ['recorded_at', 'next friday'],
            'a timestamp with no offset' => ['recorded_at', '2026-08-30 21:10:45'],
            'a timestamp with no time' => ['recorded_at', '2026-08-30'],
            'an hour that does not exist' => ['recorded_at', '2026-08-30T25:00:00Z'],
            'an impossible day with a real offset' => ['recorded_at', '2026-02-31T00:00:00Z'],
            /*
             * `ProviderCycleDate` accepts a suffix, because Starlink sends
             * `2026-08-28T00:00:00`. It is right for the provider and wrong for
             * a text box: the form prefills from `toDateString()`, so
             * `YYYY-MM-DD` is the only shape a real round trip produces.
             */
            'a day with something after it' => ['paid_on', '2026-08-28 nonsense'],
            'a day with a provider time suffix' => ['due_date', '2026-08-28T00:00:00'],
            'a day in another format' => ['billing_cycle_start', '28/08/2026'],
            'an impossible cycle start' => ['billing_cycle_start', '2026-02-31'],
        ];
    }

    /** A blank mailbox IS a value — a direct capture legitimately has none. */
    public function test_a_blank_mailbox_clears_it_deliberately(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['billing_account' => ''])->assertOk();

        $this->assertNull($entry->fresh()->billing_account);
    }

    public function test_a_blank_operation_type_clears_it_deliberately(): void
    {
        $entry = $this->entry(['operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION]);

        $this->correct($entry, ['operation_type' => ''])->assertOk();

        $this->assertNull($entry->fresh()->operation_type);
    }

    // ---- the derived link follows the identity -------------------------------

    /**
     * `ProviderBillingAccountNumberResolver` prefers the STORED
     * `starlink_account_id` over a live match, so an ACC corrected from device
     * A to device B would keep showing A's business number against B's payment
     * — a stale link that reads as a confident answer.
     */
    public function test_correcting_the_acc_relinks_the_row_to_the_account_it_now_names(): void
    {
        $acct = (new StarlinkAccount)->forceFill([
            'account_number' => '4321',
            'acc_number' => 'ACC-DF-77777777-22222-33',
            'billing_account' => self::MAILBOX,
        ]);
        tap($acct, fn ($a) => $a->save());

        $entry = $this->entry();

        $this->correct($entry, ['acc' => 'ACC-DF-77777777-22222-33'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame($acct->id, $fresh->starlink_account_id);
        $this->assertSame(self::MAILBOX, $fresh->account_billing_account_snapshot);
        $this->assertSame(ProviderBillingEntry::MATCHED, $fresh->match_state);
    }

    public function test_an_acc_that_matches_nothing_clears_the_link(): void
    {
        $entry = $this->entry(['starlink_account_id' => null, 'match_state' => ProviderBillingEntry::MATCHED]);

        $this->correct($entry, ['acc' => 'ACC-NOBODY-HAS-THIS'])->assertOk();

        $fresh = $entry->fresh();
        $this->assertNull($fresh->starlink_account_id);
        $this->assertNull($fresh->account_billing_account_snapshot);
        $this->assertSame(ProviderBillingEntry::UNMATCHED, $fresh->match_state);
    }

    /** The account's own mailbox disagreeing IS the review item. */
    public function test_a_corrected_mailbox_that_disagrees_becomes_a_mismatch(): void
    {
        $acct = (new StarlinkAccount)->forceFill([
            'account_number' => '9876',
            'acc_number' => 'ACC-DF-88888888-33333-44',
            'billing_account' => 'bg.18',
        ]);
        tap($acct, fn ($a) => $a->save());

        $entry = $this->entry();

        $this->correct($entry, ['acc' => 'ACC-DF-88888888-33333-44'])->assertOk();

        $this->assertSame(ProviderBillingEntry::MISMATCH, $entry->fresh()->match_state);
    }

    // ---- audit ---------------------------------------------------------------

    public function test_the_audit_reconstructs_every_field_it_says_changed(): void
    {
        $entry = $this->entry();

        $this->correct($entry, [
            'amount_usd' => '95',
            'paid_on' => '2026-09-03',
        ], 'invoice says 95 on the 3rd')->assertOk();

        $event = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.fully_corrected')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $meta = json_decode((string) $event->metadata, true);

        $this->assertSame('invoice says 95 on the 3rd', $meta['reason']);
        $this->assertSame($entry->public_id, $meta['entry_public_id']);

        foreach ($meta['changed_fields'] as $field) {
            $this->assertArrayHasKey($field, $meta['before'], $field.' has no before value');
            $this->assertArrayHasKey($field, $meta['after'], $field.' has no after value');
        }

        // The derived month is part of the recorded change, not a silent one.
        $this->assertContains('billing_month', $meta['changed_fields']);
        $this->assertSame('2026-08', $meta['before']['billing_month']);
        $this->assertSame('2026-09', $meta['after']['billing_month']);
    }

    /**
     * The note is the DIAGNOSTIC, and it is the only place the sentence lives.
     *
     * An audit naming `invoice_attribution_state` while dropping the note would
     * record that attribution changed and lose what it said before and after.
     */
    public function test_the_audit_records_the_attribution_note_it_writes(): void
    {
        $entry = $this->entry(['invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED]);
        $this->invoice($entry, self::ACC);

        $this->correct($entry, ['acc' => 'ACC-DF-20000002-20002-31'], 'wrong device')->assertOk();

        $meta = json_decode((string) DB::table('audit_events')
            ->where('action', 'provider_billing.entry.fully_corrected')
            ->latest('id')
            ->first()
            ->metadata, true);

        $this->assertContains('invoice_attribution_note', $meta['changed_fields']);
        $this->assertNull($meta['before']['invoice_attribution_note']);
        $this->assertSame(InvoiceAttribution::NOTE_FOREIGN_INVOICE, $meta['after']['invoice_attribution_note']);

        $this->assertContains('invoice_attribution_state', $meta['changed_fields']);
        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED,
            $meta['before']['invoice_attribution_state'],
        );
        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            $meta['after']['invoice_attribution_state'],
        );
    }

    /**
     * A manual cycle correction also clears the reason and the provider's
     * boundary. Leaving them out of the audit state made `changed_fields`
     * blind to two fields that really moved, on the very edit that moves them.
     */
    public function test_the_audit_records_the_cycle_boundary_and_reason_it_clears(): void
    {
        $entry = $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_cycle_next_boundary_on' => '2026-09-28',
            'billing_period_reason' => null,
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
        ]);

        $this->correct($entry, ['billing_cycle_start' => '2026-07-14'])->assertOk();

        $meta = json_decode((string) DB::table('audit_events')
            ->where('action', 'provider_billing.entry.fully_corrected')
            ->latest('id')->first()->metadata, true);

        $this->assertContains('billing_cycle_next_boundary_on', $meta['changed_fields']);
        $this->assertSame('2026-09-28', $meta['before']['billing_cycle_next_boundary_on']);
        $this->assertNull($meta['after']['billing_cycle_next_boundary_on']);
        $this->assertArrayHasKey('billing_period_reason', $meta['before']);
    }

    public function test_a_correction_that_changes_nothing_is_refused(): void
    {
        $entry = $this->entry();

        $this->correct($entry, ['amount_usd' => '115'])->assertStatus(422);
    }

    public function test_a_reason_is_required(): void
    {
        $entry = $this->entry();

        $this->signInVerified($this->finance);
        $this->postJson($this->url($entry), ['changes' => ['supplier_note' => 'x']])
            ->assertStatus(422);
    }

    // ---- helpers ------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        $entry->forceFill(array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC,
            'billing_account' => self::MAILBOX,
            'amount_usd' => '115.00',
            'billing_month' => '2026-08',
            'due_date' => '2026-08-28',
            'paid_on' => '2026-08-28',
            'match_state' => ProviderBillingEntry::MATCHED,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE,
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'billing_period_reason' => BillingCycle::REASON_EVIDENCE_ABSENT,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides))->save();

        return $entry;
    }

    /** One stored provider invoice, as the attribution service writes one. */
    private function invoice(ProviderBillingEntry $entry, ?string $accountSnapshot): void
    {
        $invoice = new ProviderBillingEntryInvoice;
        $invoice->forceFill([
            'provider_billing_entry_id' => $entry->id,
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'account_number_snapshot' => $accountSnapshot,
            'invoice_due_at' => '2026-08-28',
        ])->save();
    }

    /**
     * Settle a day through the real service rather than writing the row.
     *
     * The model's `$fillable` is empty by design, and more importantly a
     * hand-written settlement could drift from what `markPaid()` actually
     * stores — a fixture that fakes the thing under test proves nothing about
     * the guard reading it.
     */
    private function settle(string $day): void
    {
        app(ProviderBillingDaySettlementService::class)
            ->markPaid($this->finance, CarbonImmutable::parse($day));
    }

    /** @param array<string,mixed> $changes */
    private function correct(ProviderBillingEntry $entry, array $changes, string $reason = 'a correction'): TestResponse
    {
        $this->signInVerified($this->finance);

        return $this->postJson($this->url($entry), [
            'reason' => $reason,
            'changes' => $changes,
        ]);
    }

    private function url(ProviderBillingEntry $entry): string
    {
        return '/api/accounts/provider-billing/entries/'.$entry->public_id.'/full-corrections';
    }
}
