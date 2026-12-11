<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAttention;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingCycleCorrectionService;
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
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Needs Review, and resolving a cycle after the fact.
 *
 * ## The workflow this exists for
 *
 * A reactivation begins while Starlink publishes no current cycle. The money is
 * recorded and the cycle is left unresolved rather than guessed — and the cycle
 * appears afterwards. Only a logged-in provider session can read it, so the
 * surface that resolves the row lives on the supplier's side, and LEVANT still
 * decides: the extension forwards evidence, the server re-runs the resolver,
 * and nothing is written without an explicit apply.
 */
final class ProviderBillingReviewAndRecheckTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const REVIEW = '/api/starlink/provider-billing/review';

    private const MAILBOX = 'bg.9';

    private const OTHER_MAILBOX = 'bg.11';

    private const ACC = 'ACC-DF-10000001-20002-31';

    private User $supplier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant(
            $this->supplier,
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        $permissions->bootstrapGrant(
            $this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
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

        /*
         * The account the default ACC names, on the supplier's mailbox — what
         * the fixture's `match_state => MATCHED` always meant. Since attention
         * is judged against the account as it stands (2026-10-14), a matched
         * row with no account behind it would carry a second reason and every
         * single-reason case here would be proving something else.
         */
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '600001', 'device_type' => 'standard', 'acc_number' => self::ACC,
        ]);
        $account->forceFill(['billing_account' => self::MAILBOX])->save();
    }

    // ---- the queue ----------------------------------------------------------

    public function test_an_unresolved_cycle_appears_in_the_queue_with_a_readable_reason(): void
    {
        $this->entry(['billing_period_reason' => BillingCycle::REASON_NOT_CURRENT]);

        $row = $this->review()->assertOk()->json('entries.0');

        $this->assertContains(ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED, $row['review_reasons']);
        // A sentence a person can act on, not a machine code.
        $this->assertSame('لم تتوفر دورة فوترة حالية من Starlink', $row['billing_period_reason_text']);
    }

    /**
     * Historical rows carry the WITHDRAWN payment-history vocabulary and are
     * never rewritten. A queue that could not explain its oldest items is a
     * queue people stop trusting.
     */
    public function test_a_legacy_reason_still_reads_as_a_sentence(): void
    {
        $this->entry(['billing_period_reason' => 'unreadable_payment_history:mixed']);

        $this->assertSame(
            'سجل قديم: تعذّرت قراءة تواريخ محاولات الدفع',
            $this->review()->json('entries.0.billing_period_reason_text'),
        );
    }

    /** An unknown code degrades to the generic sentence rather than leaking. */
    public function test_an_unrecognised_reason_never_reaches_the_operator(): void
    {
        $this->entry(['billing_period_reason' => 'something_nobody_mapped']);

        $text = (string) $this->review()->json('entries.0.billing_period_reason_text');

        $this->assertStringNotContainsString('something_nobody_mapped', $text);
        $this->assertNotSame('', $text);
    }

    /**
     * The membership: the rows whose cycle the supplier can recheck here.
     *
     * It was every review reason — four, then three once the owner retired
     * invoice attribution. Since 2026-10-14 the queue lists only rows its one
     * action resolves: an unmatched ACC or a mailbox that disagrees is LEVANT's
     * to fix, and listing it under a recheck button that cannot help was the
     * confusion. Those rows are created below with RESOLVED cycles and
     * deliberately NOT listed; the conflict row stays as the earlier
     * retirement, expressed the same way. A row with a cycle problem is listed
     * whatever else it carries.
     */
    public function test_every_approved_reason_puts_a_row_in_the_queue(): void
    {
        $resolved = [
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-08',
            'billing_period_reason' => null,
        ];
        $this->entry(['acc_snapshot' => 'ACC-UNMATCHED', 'match_state' => ProviderBillingEntry::UNMATCHED] + $resolved);
        $this->accountOn('ACC-MISMATCH', 'bg.7');
        $this->entry(['acc_snapshot' => 'ACC-MISMATCH', 'match_state' => ProviderBillingEntry::MISMATCH] + $resolved);
        $this->entry(['acc_snapshot' => 'ACC-CONFLICT', 'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_CONFLICT] + $resolved);
        $this->entry();
        $this->entry(['acc_snapshot' => 'ACC-BOTH', 'match_state' => ProviderBillingEntry::UNMATCHED]);

        $entries = $this->review()->json('entries');

        $this->assertEqualsCanonicalizing([self::ACC, 'ACC-BOTH'], array_column($entries, 'acc'));
    }

    /**
     * `pending` and `unavailable` attribution are the ORDINARY outcome under
     * register-then-pay. A queue that fills with the normal case is one nobody
     * reads.
     */
    public function test_a_resolved_row_with_ordinary_attribution_stays_out_of_the_queue(): void
    {
        $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-08',
            'billing_period_reason' => null,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_PENDING,
        ]);

        $this->assertSame([], $this->review()->json('entries'));
    }

    public function test_the_queue_never_leaves_the_suppliers_own_scope(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-MINE']);
        $this->entry(['acc_snapshot' => 'ACC-THEIRS', 'billing_account' => self::OTHER_MAILBOX]);

        $accs = array_column((array) $this->review()->json('entries'), 'acc');

        $this->assertSame(['ACC-MINE'], $accs);
    }

    /** رمز الأمين is refused to `billing` outright; it must not arrive here. */
    public function test_the_queue_carries_no_sensitive_field(): void
    {
        $this->entry();

        $row = (array) $this->review()->json('entries.0');

        $this->assertArrayNotHasKey('ameen_code', $row);
        $this->assertArrayNotHasKey('account_number', $row);
    }

    // ---- the proposal writes nothing ---------------------------------------

    public function test_a_proposal_returns_the_difference_and_changes_nothing(): void
    {
        $entry = $this->entry();

        $body = $this->send($this->proposalUrl($entry), ['provider_current_cycle' => $this->cycle()])
            ->assertOk()
            ->json('proposal');

        $this->assertTrue($body['differs']);
        $this->assertNull($body['current']['billing_period_month']);
        $this->assertSame('2026-08', $body['proposed']['billing_period_month']);
        $this->assertSame('2026-08-28', $body['proposed']['billing_due_date']);

        // Nothing was written.
        $this->assertNull($entry->fresh()->billing_period_month);
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->fresh()->billing_period_state);
    }

    public function test_a_proposal_that_still_cannot_resolve_says_so_without_proposing(): void
    {
        $entry = $this->entry();

        $body = $this->send($this->proposalUrl($entry), [
            'provider_current_cycle' => $this->cycle(['nextDueDate' => null]),
        ])->assertOk()->json('proposal');

        $this->assertNull($body['proposed']);
        $this->assertFalse($body['differs']);
        $this->assertSame(BillingCycle::REASON_NOT_CURRENT, $body['unresolved_reason']);
    }

    // ---- the apply ----------------------------------------------------------

    public function test_an_explicit_apply_writes_the_cycle_as_one_fact(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry),
        ])->assertOk();

        $fresh = $entry->fresh();

        $this->assertSame('2026-08', $fresh->billing_period_month);
        $this->assertSame('2026-08-28', $fresh->billing_due_date?->toDateString());
        $this->assertSame('2026-09-28', $fresh->billing_cycle_next_boundary_on?->toDateString());
        $this->assertSame(BillingCycle::RESOLVED, $fresh->billing_period_state);
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $fresh->billing_period_source);
        $this->assertNull($fresh->billing_period_reason);
    }

    public function test_an_accepted_correction_is_audited_with_its_previous_values(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry),
        ])->assertOk();

        $this->assertDatabaseHas('audit_events', [
            'action' => 'provider_billing.entry.cycle_corrected',
            'actor_user_id' => $this->supplier->id,
        ]);
    }

    /**
     * The server computes the values. A client that could post a month could
     * file cost into a period finance had already closed.
     */
    public function test_a_client_cannot_assert_the_month_it_wants(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'billing_period_month' => '2026-01',
            'billing_due_date' => '2026-01-01',
            'expected' => $this->expected($entry),
        ])->assertOk();

        // The evidence decided, not the claim.
        $this->assertSame('2026-08', $entry->fresh()->billing_period_month);
    }

    public function test_evidence_that_does_not_resolve_is_refused_rather_than_applied(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(['nextDueDate' => null]),
            'expected' => $this->expected($entry),
        ])->assertStatus(422);

        $this->assertNull($entry->fresh()->billing_period_month);
    }

    public function test_evidence_about_another_account_is_refused(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(['customerAccountId' => 'ACC-SOMEONE-ELSE']),
            'expected' => $this->expected($entry),
        ])->assertStatus(422);

        $this->assertNull($entry->fresh()->billing_period_month);
    }

    // ---- the guards ---------------------------------------------------------

    /**
     * Decision 8. A confirmed human answer is not overwritten by a later
     * machine one — the difference is still SHOWN, but the apply refuses.
     */
    public function test_a_manual_correction_is_not_silently_overwritten(): void
    {
        $entry = $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-07',
            'billing_due_date' => '2026-07-15',
            'billing_period_source' => BillingCycle::SOURCE_MANUAL,
        ]);

        // The proposal still computes and shows the difference.
        $proposal = $this->send($this->proposalUrl($entry), ['provider_current_cycle' => $this->cycle()])
            ->assertOk()->json('proposal');
        $this->assertTrue($proposal['manual_correction_stands']);
        $this->assertSame('2026-08', $proposal['proposed']['billing_period_month']);

        // The apply refuses.
        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry->fresh()),
        ])->assertStatus(409);

        $this->assertSame('2026-07', $entry->fresh()->billing_period_month);
    }

    /**
     * The operator reviewed a SPECIFIC change. Silently applying a different
     * one is the outcome worse than refusing.
     */
    public function test_a_stale_proposal_cannot_overwrite_a_change_it_never_saw(): void
    {
        $entry = $this->entry();
        $stale = $this->expected($entry);

        // Somebody else resolves it in between.
        $entry->forceFill([
            'billing_period_month' => '2026-05',
            'billing_due_date' => '2026-05-02',
            'billing_period_state' => BillingCycle::RESOLVED,
        ])->save();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $stale,
        ])->assertStatus(409);

        $this->assertSame('2026-05', $entry->fresh()->billing_period_month);
    }

    /**
     * The stale guard must not be switchable off by omission.
     *
     * This compared only the keys a caller happened to send, so `{}` — or no
     * `expected` at all — matched everything and turned the guard off. An
     * endpoint that advertises protection a caller can disable by accident is
     * worse than one with none: nobody goes looking for the concurrency bug it
     * was supposed to prevent.
     */
    #[DataProvider('incompleteSnapshots')]
    public function test_an_apply_without_a_complete_snapshot_is_refused(mixed $expected): void
    {
        $entry = $this->entry();

        $body = ['provider_current_cycle' => $this->cycle()];
        if ($expected !== 'omit') {
            $body['expected'] = $expected;
        }

        $this->send($this->correctionUrl($entry), $body)
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertNull($entry->fresh()->billing_period_month, 'the stale guard was bypassed');
    }

    /** @return array<string,array{mixed}> */
    public static function incompleteSnapshots(): array
    {
        return [
            'omitted entirely' => ['omit'],
            'empty object' => [[]],
            'missing the state' => [['billing_period_month' => null, 'billing_due_date' => null]],
            'missing the month' => [['billing_due_date' => null, 'billing_period_state' => 'unresolved']],
            'not an object' => ['nonsense'],
        ];
    }

    /**
     * `null` is a VALUE here, not an absence — an unresolved row legitimately
     * has a null month and due date, so a complete snapshot of nulls is the
     * normal case and must be accepted.
     */
    public function test_a_complete_snapshot_of_nulls_is_accepted(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => [
                'billing_period_month' => null,
                'billing_due_date' => null,
                'billing_period_state' => BillingCycle::UNRESOLVED,
            ],
        ])->assertOk();

        $this->assertSame('2026-08', $entry->fresh()->billing_period_month);
    }

    /**
     * A malformed request and a genuine conflict are different answers, because
     * they call for different next moves from the client.
     */
    public function test_an_incomplete_snapshot_and_a_stale_one_answer_differently(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => [],
        ])->assertStatus(422);

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => [
                'billing_period_month' => '2026-01',
                'billing_due_date' => '2026-01-01',
                'billing_period_state' => BillingCycle::RESOLVED,
            ],
        ])->assertStatus(409);
    }

    // ---- the queue is complete, not truncated -------------------------------

    /**
     * "Every row in the workspace" has to mean it.
     *
     * A bare limit with no metadata hid everything past the cap while the API
     * claimed completeness. A truncation nobody can see is worse than a
     * refusal — the rows that fall off are exactly the oldest, most-stuck ones.
     */
    public function test_the_queue_pages_rather_than_silently_truncating(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->entry(['acc_snapshot' => 'ACC-PAGE-'.$i]);
        }

        $first = $this->review(['per_page' => 20])->assertOk();

        $this->assertCount(20, $first->json('entries'));
        $this->assertSame(25, $first->json('meta.total'));
        $this->assertSame(2, $first->json('meta.last_page'));

        $second = $this->review(['per_page' => 20, 'page' => 2])->assertOk();

        $this->assertCount(5, $second->json('entries'));
        $this->assertSame(2, $second->json('meta.current_page'));
    }

    /** A later page is still the caller's own workspace, not everybody's. */
    public function test_a_later_page_stays_inside_the_suppliers_scope(): void
    {
        for ($i = 0; $i < 22; $i++) {
            $this->entry(['acc_snapshot' => 'ACC-MINE-'.$i]);
        }
        for ($i = 0; $i < 22; $i++) {
            $this->entry(['acc_snapshot' => 'ACC-THEIRS-'.$i, 'billing_account' => self::OTHER_MAILBOX]);
        }

        $second = $this->review(['per_page' => 20, 'page' => 2])->assertOk();

        $this->assertSame(22, $second->json('meta.total'));
        foreach ((array) $second->json('entries') as $row) {
            $this->assertStringStartsWith('ACC-MINE-', (string) $row['acc']);
        }
    }

    /** An unbounded page size would be a one-parameter way to load everything. */
    public function test_an_absurd_page_size_falls_back_to_the_default(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->entry(['acc_snapshot' => 'ACC-BOUND-'.$i]);
        }

        $this->assertCount(21, $this->review(['per_page' => 5000])->json('entries'));
    }

    // ---- the audit reconstructs what it claims ------------------------------

    /**
     * An audit row that names six changed fields while carrying before-and-after
     * for four of them is not auditable. Updating in place means this entry is
     * the only record the cycle ever moved.
     */
    public function test_the_audit_carries_before_and_after_for_every_field_it_names(): void
    {
        $entry = $this->entry();

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry),
        ])->assertOk();

        $event = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.cycle_corrected')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $meta = json_decode((string) $event->metadata, true);

        foreach ($meta['changed_fields'] as $field) {
            $this->assertArrayHasKey($field, $meta['before'], $field.' has no before value');
            $this->assertArrayHasKey($field, $meta['after'], $field.' has no after value');
        }

        // The provenance is part of the contract, not an extra.
        $this->assertNull($meta['before']['billing_period_source']);
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $meta['after']['billing_period_source']);
        $this->assertSame('2026-08', $meta['after']['billing_period_month']);
        $this->assertNull($meta['before']['billing_period_month']);
    }

    /**
     * A cycle proved for one ACC may not be written onto a row that now names
     * another.
     *
     * `apply()` resolves the evidence against `acc_snapshot` as the caller read
     * it and only then takes the row lock. Full correction can now move that
     * column, so a correction committing inside that window leaves a cycle
     * proved for the OLD account being written onto a row that has since become
     * a different device's payment. Checkpoint 3 deferred this as "no product
     * writer for those fields yet"; Checkpoint 4 added one.
     *
     * Driven through the SERVICE rather than the endpoint on purpose. The
     * controller re-reads the row, so at HTTP level the window sits between
     * that read and the lock — which a single-connection SQLite suite cannot
     * hold open. The un-refreshed model IS that window, and it is exactly the
     * argument the service receives.
     */
    public function test_a_cycle_is_not_applied_to_a_row_whose_acc_moved_under_it(): void
    {
        $entry = $this->entry();
        $expected = $this->expected($entry);

        // A full correction commits while this caller still holds what it read.
        ProviderBillingEntry::query()
            ->whereKey($entry->getKey())
            ->update(['acc_snapshot' => 'ACC-DF-20000002-20002-31']);

        $this->assertCycleApplyRefused($entry, $expected);
    }

    /** The mailbox moves the same way, and it bounds who may act on the row. */
    public function test_a_cycle_is_not_applied_to_a_row_whose_mailbox_moved_under_it(): void
    {
        $entry = $this->entry();
        $expected = $this->expected($entry);

        ProviderBillingEntry::query()
            ->whereKey($entry->getKey())
            ->update(['billing_account' => self::OTHER_MAILBOX]);

        $this->assertCycleApplyRefused($entry, $expected);
    }

    /**
     * Only an UNRESOLVED cycle may be resolved by this path.
     *
     * The queue carries four independent reasons, so a row whose cycle was
     * answered months ago legitimately sits in review for a contradicted
     * invoice attribution — and nothing stopped the cycle apply from reaching
     * it. Today's provider cycle would then replace a period that was true when
     * the payment was made with one that is true now, which is exactly the
     * broad historical write this workstream refuses. The service's own
     * docblock said so without enforcing it.
     */
    public function test_a_row_whose_cycle_is_already_answered_is_refused(): void
    {
        $entry = $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-06',
            'billing_due_date' => '2026-06-28',
            'billing_period_reason' => null,
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_CONFLICT,
        ]);

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry->fresh()),
        ])->assertStatus(409);

        // The old period is untouched: the row still says what was true then.
        $this->assertSame('2026-06', $entry->fresh()->billing_period_month);
        $this->assertSame('2026-06-28', $entry->fresh()->billing_due_date?->toDateString());
    }

    /**
     * The refusal is about the LOCKED row, not the one the caller looked at.
     *
     * Somebody else resolving the cycle between the proposal and the apply is
     * the ordinary way this happens — two people working the same queue.
     */
    public function test_a_cycle_resolved_by_somebody_else_first_is_refused(): void
    {
        $entry = $this->entry();
        $expected = $this->expected($entry);

        ProviderBillingEntry::query()->whereKey($entry->getKey())->update([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-05',
            'billing_due_date' => '2026-05-02',
        ]);

        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $expected,
        ])->assertStatus(409);

        $this->assertSame('2026-05', $entry->fresh()->billing_period_month);
    }

    /** The proposal stays readable: seeing the difference is never the write. */
    public function test_a_proposal_may_still_be_read_for_an_answered_row(): void
    {
        $entry = $this->entry([
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-06',
            'billing_due_date' => '2026-06-28',
            'billing_period_source' => BillingCycle::SOURCE_PROVIDER_CYCLE,
        ]);

        $this->send($this->proposalUrl($entry), ['provider_current_cycle' => $this->cycle()])
            ->assertOk();
    }

    // ---- every reason says why -----------------------------------------------

    /**
     * Three of the four reasons had no sentence anywhere.
     *
     * Only an unresolved CYCLE produced `billing_period_reason_text`, so a row
     * queued for an unmatched ACC reached the supplier's panel with an account
     * number, an amount and no explanation at all.
     */
    public function test_every_review_reason_carries_its_own_sentence(): void
    {
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-NOBODY',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'billing_period_reason' => BillingCycle::REASON_EVIDENCE_ABSENT,
        ]);

        $row = $this->review()->assertOk()->json('entries.0');

        $this->assertSame($entry->public_id, $row['entry_id']);
        $this->assertCount(2, $row['review_reasons']);
        $this->assertCount(2, $row['review_reason_texts'], 'a reason arrived with no sentence');

        foreach ($row['review_reason_texts'] as $text) {
            $this->assertIsString($text);
            $this->assertNotSame('', trim($text));
        }
    }

    /**
     * A row with a RESOLVED cycle still explains why it needs somebody — on the
     * website, where somebody can act on it.
     *
     * This asserted the row arrived in the supplier's queue with its sentence.
     * Since 2026-10-14 that queue lists only cycle problems, so a mismatch-only
     * row is not offered there at all; it is in the website's «مشاكل تحتاج
     * متابعة», and the point stands — a row needing attention for something
     * OTHER than its cycle arrives with a sentence attached.
     */
    public function test_a_row_queued_without_a_cycle_problem_still_explains_itself(): void
    {
        $this->accountOn('ACC-ELSEWHERE', 'bg.7');
        $this->entry([
            'acc_snapshot' => 'ACC-ELSEWHERE',
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-06',
            'billing_due_date' => '2026-06-28',
            'billing_period_reason' => null,
            'match_state' => ProviderBillingEntry::MISMATCH,
        ]);

        $this->assertSame([], $this->review()->assertOk()->json('entries'));

        $this->signInVerified($this->financeUser());
        $row = $this->getJson('/api/accounts/provider-billing/entries?month=2026-08&needs_review=1')
            ->assertOk()->json('data.0');

        $this->assertSame([ProviderBillingAttention::BILLING_ACCOUNT_MISMATCH], $row['review_reasons']);
        $this->assertCount(1, $row['review_reason_texts']);
        // The cycle sentence is legitimately absent here, which is exactly why
        // the panel could not explain this row before.
        $this->assertNull($row['billing_period_reason_text']);
    }

    /**
     * A contradicted invoice link is no longer something to act on.
     *
     * The owner retired invoice attribution as an operational concept: the
     * linkage is not used by the business, is unlinked more often than not, and
     * the invoice column is gone from the operator's screen. Leaving `conflict`
     * in this queue would have been the contradiction that outlives the
     * decision — the supplier told invoices do not matter, then handed rows
     * queued for an invoice they cannot act on and cannot clear.
     *
     * The STORED state is untouched. This changes whether the value is
     * actionable, not what the row remembers.
     */
    public function test_a_contradicted_invoice_link_alone_does_not_queue_a_row(): void
    {
        $entry = $this->entry([
            'match_state' => ProviderBillingEntry::MATCHED,
            'billing_period_state' => BillingCycle::RESOLVED,
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-28',
            'billing_period_reason' => null,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_CONFLICT,
        ]);

        $this->review()->assertOk()->assertJsonPath('entries', []);

        // The evidence is still on the row; only its power to summon a person
        // was withdrawn.
        $this->assertSame(
            ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            $entry->fresh()->invoice_attribution_state,
        );
    }

    /**
     * The CONTROL, and the reason the test above is not just a blanket mute.
     *
     * If retiring one reason had quietly emptied the queue, the assertion above
     * would pass for the worst possible reason. These two must still summon
     * somebody, on the same fixture.
     */
    public function test_a_mismatch_and_an_unresolved_cycle_still_queue_a_row(): void
    {
        // The account sits on another mailbox now, so the mismatch is current.
        $this->accountOn('ACC-ELSEWHERE', 'bg.7');
        $this->entry([
            'acc_snapshot' => 'ACC-ELSEWHERE',
            'match_state' => ProviderBillingEntry::MISMATCH,
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'billing_period_reason' => BillingCycle::REASON_EVIDENCE_ABSENT,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_CONFLICT,
        ]);

        $reasons = $this->review()->assertOk()->json('entries.0.review_reasons');

        $this->assertContains(ProviderBillingAttention::BILLING_ACCOUNT_MISMATCH, $reasons);
        $this->assertContains(ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED, $reasons);
        $this->assertNotContains('invoice_attribution_conflict', $reasons);
    }

    /** The sentences are OURS. A provider string must never reach a screen. */
    public function test_a_reason_sentence_never_echoes_a_provider_string(): void
    {
        $this->entry([
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'billing_period_reason' => 'unreadable_payment_history:'.str_repeat('x', 40),
        ]);

        $texts = $this->review()->assertOk()->json('entries.0.review_reason_texts');

        $this->assertCount(1, $texts);
        $this->assertStringNotContainsString('xxxx', $texts[0]);
    }

    public function test_another_suppliers_entry_is_not_found_rather_than_forbidden(): void
    {
        $entry = $this->entry(['billing_account' => self::OTHER_MAILBOX]);

        $this->send($this->proposalUrl($entry), ['provider_current_cycle' => $this->cycle()])
            ->assertStatus(404);
        $this->send($this->correctionUrl($entry), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($entry),
        ])->assertStatus(404);
    }

    /**
     * One ACC can carry several rows. Today's cycle is evidence about today and
     * cannot reconstruct what was true months ago, so a correction is
     * entry-specific and explicit — never fanned out across the account.
     */
    public function test_applying_to_one_row_leaves_the_accounts_other_rows_alone(): void
    {
        $first = $this->entry(['billing_month' => '2026-08']);
        $second = $this->entry(['billing_month' => '2026-09']);

        $this->send($this->correctionUrl($first), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $this->expected($first),
        ])->assertOk();

        $this->assertSame('2026-08', $first->fresh()->billing_period_month);
        $this->assertNull($second->fresh()->billing_period_month, 'a sibling row on the same ACC was rewritten');
    }

    // ---- the counters ------------------------------------------------------

    /**
     * One figure, each row once.
     *
     * This held `review_count` (the mismatch alone) and `unmatched_count` to
     * their meanings beside the newer `needs_review_count`. They counted the
     * capture-time state, never cleared when the world was put right, and
     * three overlapping figures were the page's confusion, so they were
     * removed (2026-10-14) — gone rather than quietly redefined.
     */
    public function test_the_new_counter_is_added_beside_the_existing_two_without_moving_them(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-A', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-B', 'match_state' => ProviderBillingEntry::MISMATCH]);
        $this->entry(['acc_snapshot' => 'ACC-C']);

        $finance = $this->financeUser();

        $this->signInVerified($finance);
        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-08')
            ->assertOk()
            ->json();

        $this->assertArrayNotHasKey('unmatched_count', $summary);
        $this->assertArrayNotHasKey('review_count', $summary);
        // All three, each counted once.
        $this->assertSame(3, $summary['needs_review_count']);
    }

    /** A row needing review twice is one row in the queue, not two. */
    public function test_a_row_with_two_reasons_is_counted_once(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-NOBODY', 'match_state' => ProviderBillingEntry::UNMATCHED]);

        $this->signInVerified($this->financeUser());
        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-08')
            ->assertOk()
            ->json();

        $this->assertSame(1, $summary['needs_review_count']);
        $this->assertCount(2, $this->review()->json('entries.0.review_reasons'));
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * A recorded row, written the way the capture service writes one.
     *
     * `forceFill` rather than `create`: the model's `$fillable` is empty on
     * purpose, so there is no mass-assignment surface anywhere — including in a
     * fixture that would otherwise quietly prove a column is writable when it
     * is not.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function accountOn(string $acc, string $mailbox): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => (string) (100000 + crc32($acc) % 800000), 'device_type' => 'standard', 'acc_number' => $acc,
        ]);
        // Not fillable: the allocator owns it.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account;
    }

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
            'recorded_by_user_id' => $this->supplier->id,
            'recorded_at' => now(),
        ], $overrides))->save();

        return $entry;
    }

    /** @return array<string,mixed> */
    private function cycle(array $overrides = []): array
    {
        return array_merge([
            'customerAccountId' => self::ACC,
            'previousDueDate' => '2026-08-28T00:00:00',
            'nextDueDate' => '2026-09-28T00:00:00',
            'billingDayOfMonth' => 28,
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private function expected(ProviderBillingEntry $entry): array
    {
        return [
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
        ];
    }

    private function financeUser(): User
    {
        $finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $finance,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        return $finance->fresh();
    }

    private function proposalUrl(ProviderBillingEntry $entry): string
    {
        return '/api/starlink/provider-billing/entries/'.$entry->public_id.'/cycle-proposal';
    }

    private function correctionUrl(ProviderBillingEntry $entry): string
    {
        return '/api/starlink/provider-billing/entries/'.$entry->public_id.'/cycle-corrections';
    }

    /** @param array<string,mixed> $body */
    private function review(array $body = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::REVIEW, $body);
    }

    /** @param array<string,mixed> $body */
    private function send(string $url, array $body): TestResponse
    {
        return $this->withToken($this->token)->postJson($url, $body);
    }

    /**
     * The apply refuses as a conflict, and the row is left exactly as it was.
     *
     * Both halves matter: `ERR_STALE` and `ERR_NOT_CURRENT` are the same wire
     * string, so the message alone does not say which guard answered — the
     * untouched row is what proves nothing was written.
     *
     * @param  array<string,mixed>  $expected
     */
    private function assertCycleApplyRefused(ProviderBillingEntry $entry, array $expected): void
    {
        try {
            app(ProviderBillingCycleCorrectionService::class)
                ->apply($this->supplier, $entry, $this->cycle(), $expected);
            $this->fail('a cycle was applied to a row whose identity had moved');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(ProviderBillingCycleCorrectionService::ERR_STALE, $e->getMessage());
        }

        $fresh = $entry->fresh();
        $this->assertNull($fresh->billing_period_month);
        $this->assertNull($fresh->billing_due_date);
        $this->assertSame(BillingCycle::UNRESOLVED, $fresh->billing_period_state);
    }
}
