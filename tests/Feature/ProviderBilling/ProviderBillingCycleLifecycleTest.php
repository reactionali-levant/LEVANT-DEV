<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAttention;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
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
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * One payment, from capture to resolved, through the real routes.
 *
 * ## Why this exists beside the per-checkpoint suites
 *
 * Every stage of this workstream is already covered on its own: the resolver,
 * the capture, the review queue, the proposal, the apply, the audit. What none
 * of them proves is that the stages CONNECT — that the row a fail-closed
 * capture writes is the row the queue lists, that the evidence the queue's row
 * accepts is what the apply consumes, and that resolving one reason removes
 * exactly that reason from the queue and leaves the others standing.
 *
 * Those are the seams where this project has actually been bitten: a guard in
 * the wrong function, a filter reaching a surface it was never meant to narrow,
 * a proposal answering a question its row had stopped asking. Each component
 * was right; the composition was not.
 *
 * ## Through the routes, not the services
 *
 * The capture goes through the supplier's bearer token and the review path
 * through the same, because authorization and payload shaping are part of what
 * is being integrated. This is deliberately NOT a browser test — the extension
 * side has its own harness — and it asserts business state rather than pixels.
 */
final class ProviderBillingCycleLifecycleTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const REVIEW = '/api/starlink/provider-billing/review';

    private const MAILBOX = 'bg.9';

    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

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
         * The account the ACC names, on the mailbox that captures it.
         *
         * Without it every capture is `unmatched` and therefore in the review
         * queue for a SECOND reason — which is a real state, and the subject of
         * its own test below, but it would quietly turn "the cycle resolved and
         * the row left the queue" into an assertion that could never pass.
         */
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '600001',
            'device_type' => 'standard',
            'acc_number' => self::ACC,
        ]);
        /*
         * `billing_account` is NOT fillable — the allocator owns it. Passing it
         * to `create()` drops it silently, which leaves the account on no
         * mailbox and every capture reading as `billing_account_mismatch`: a
         * fixture that looks right and proves something else entirely.
         */
        $account->forceFill(['billing_account' => self::MAILBOX])->save();
    }

    /**
     * The happy path, end to end: the provider published a cycle and the row
     * carries it with the provenance to say where it came from.
     */
    public function test_a_capture_with_a_published_cycle_is_resolved_and_stays_out_of_review(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle()])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::RESOLVED, $entry->billing_period_state);
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $entry->billing_period_source);

        // And it does not land on somebody's desk.
        $this->assertSame([], $this->review()->assertOk()->json('entries'));
    }

    /**
     * The whole reason this workstream exists, in one test.
     *
     * A reactivation is recorded while Starlink publishes no current cycle. The
     * money is kept, the cycle is refused rather than guessed, the row surfaces
     * for a person, the provider answers later, and a HUMAN applies it.
     */
    public function test_an_unresolved_capture_is_reviewed_rechecked_and_resolved(): void
    {
        // 1. The provider has no cycle to publish. The money is still recorded.
        $this->capture(['provider_current_cycle' => null])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('115.00', $entry->amount_usd, 'the payment was lost to an unreadable cycle');
        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertNull($entry->billing_period_month);
        $this->assertNull($entry->billing_due_date);

        // 2. It appears in the queue, with a sentence a person can act on.
        $row = $this->review()->assertOk()->json('entries.0');
        $this->assertSame($entry->public_id, $row['entry_id']);
        $this->assertContains(ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED, $row['review_reasons']);
        $this->assertNotEmpty($row['review_reason_texts']);

        // 3. The provider now publishes one. The proposal writes nothing.
        $proposal = $this->send($this->url($entry, 'cycle-proposal'), [
            'provider_current_cycle' => $this->cycle(),
        ])->assertOk()->json('proposal');

        $this->assertTrue($proposal['differs']);
        $this->assertSame('2026-08', $proposal['proposed']['billing_period_month']);
        $this->assertNull($entry->fresh()->billing_period_month, 'the proposal wrote to the row');

        // 4. A person applies it, echoing the snapshot they were shown.
        $this->send($this->url($entry, 'cycle-corrections'), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => $proposal['current'],
        ])->assertOk();

        $resolved = $entry->fresh();
        $this->assertSame(BillingCycle::RESOLVED, $resolved->billing_period_state);
        $this->assertSame('2026-08', $resolved->billing_period_month);
        $this->assertSame('2026-08-28', $resolved->billing_due_date?->toDateString());
        $this->assertSame('2026-09-28', $resolved->billing_cycle_next_boundary_on?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $resolved->billing_period_source);
        $this->assertNull($resolved->billing_period_reason);

        // 5. The queue no longer holds it, and the audit records the move.
        $this->assertSame([], $this->review()->assertOk()->json('entries'));

        $event = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.cycle_corrected')
            ->latest('id')
            ->first();

        $this->assertNotNull($event, 'a financial state change was not audited');
        $meta = json_decode((string) $event->metadata, true);
        $this->assertNull($meta['before']['billing_period_month']);
        $this->assertSame('2026-08', $meta['after']['billing_period_month']);
    }

    /**
     * Resolving ONE reason removes exactly that reason — and the job left over
     * moves to the people who can do it.
     *
     * The cycle correction answers the cycle and says nothing about whether the
     * ACC names an account LEVANT knows. This used to assert the row STAYED in
     * the supplier's queue for that second reason, under a recheck button that
     * could not help with it. Since 2026-10-14 the supplier's queue lists only
     * what its recheck resolves, so the row leaves it — and the website's
     * «مشاكل تحتاج متابعة» still lists it for the unmatched ACC alone. Nothing
     * is hidden; it is shown where Data Entry can act.
     */
    public function test_resolving_the_cycle_leaves_an_independent_review_reason_standing(): void
    {
        // An ACC no account carries, so the row is unmatched AND unresolved:
        // two independent jobs on one row.
        $this->capture([
            'acc' => 'ACC-DF-70000007-70000-77',
            'provider_current_cycle' => null,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame(ProviderBillingEntry::UNMATCHED, $entry->match_state);

        $before = $this->review()->assertOk()->json('entries.0');
        $this->assertContains(ProviderBillingAttention::ACCOUNT_NOT_MATCHED, $before['review_reasons']);
        $this->assertContains(ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED, $before['review_reasons']);
        // The job that is not the supplier's says so, in the supplier's queue.
        $this->assertCount(1, array_filter(
            $before['review_reason_texts'],
            fn (string $text): bool => str_contains($text, 'تتابعه إدارة LEVANT'),
        ));

        // The provider echoes the ACC the ROW carries; the resolver matches them.
        $evidence = $this->cycle(['customerAccountId' => 'ACC-DF-70000007-70000-77']);

        $proposal = $this->send($this->url($entry, 'cycle-proposal'), [
            'provider_current_cycle' => $evidence,
        ])->assertOk()->json('proposal');

        $this->send($this->url($entry, 'cycle-corrections'), [
            'provider_current_cycle' => $evidence,
            'expected' => $proposal['current'],
        ])->assertOk();

        $this->assertSame([], $this->review()->assertOk()->json('entries'), 'the supplier still holds a job only LEVANT can do');

        $workspace = $this->workspaceAttention($entry->fresh());
        $this->assertSame([$entry->public_id], array_column($workspace, 'entry_id'), 'the row left the workspace with work outstanding');
        $this->assertSame([ProviderBillingAttention::ACCOUNT_NOT_MATCHED], $workspace[0]['review_reasons']);
        $this->assertCount(1, $workspace[0]['review_reason_texts']);
        $this->assertSame(BillingCycle::RESOLVED, $entry->fresh()->billing_period_state);
    }

    /**
     * The safety boundary Checkpoint 5.1 established, proved end to end.
     *
     * A historical row whose cycle was answered months ago needs attention for
     * a different reason. Today's cycle cannot reconstruct what was true then,
     * and the apply refuses rather than overwriting it.
     *
     * The row is no longer OFFERED in the supplier's queue at all (2026-10-14:
     * that queue lists only cycle problems); the refusal is proved by calling
     * the apply directly, which is what a stale client would do.
     */
    public function test_a_resolved_historical_row_in_review_refuses_a_cycle_apply(): void
    {
        $this->capture(['provider_current_cycle' => $this->cycle([
            'previousDueDate' => '2026-06-28T00:00:00',
            'nextDueDate' => '2026-07-28T00:00:00',
        ])])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();
        $this->assertSame('2026-06', $entry->billing_period_month);

        // It needs attention for an unrelated reason. That reason used to be a
        // contradicted invoice link, which is no longer actionable now the
        // invoice workflow is retired; a mailbox mismatch carries the case —
        // recorded at capture AND still true of the account now.
        $entry->forceFill([
            'match_state' => ProviderBillingEntry::MISMATCH,
        ])->save();
        StarlinkAccount::query()->where('acc_number', self::ACC)->firstOrFail()
            ->forceFill(['billing_account' => 'bg.7'])->save();

        $reasons = $this->workspaceAttention($entry->fresh())[0]['review_reasons'];
        $this->assertContains(ProviderBillingAttention::BILLING_ACCOUNT_MISMATCH, $reasons);
        $this->assertNotContains(ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED, $reasons);
        $this->assertSame([], $this->review()->assertOk()->json('entries'), 'a row with no cycle problem was offered a recheck');

        $this->send($this->url($entry, 'cycle-corrections'), [
            'provider_current_cycle' => $this->cycle(),
            'expected' => [
                'billing_period_month' => '2026-06',
                'billing_due_date' => '2026-06-28',
                'billing_period_state' => BillingCycle::RESOLVED,
            ],
        ])->assertStatus(409);

        // The period that was true when the payment was made is untouched.
        $this->assertSame('2026-06', $entry->fresh()->billing_period_month);
        $this->assertSame('2026-06-28', $entry->fresh()->billing_due_date?->toDateString());
    }

    // ---- transition compatibility --------------------------------------------

    /**
     * The rollout is staged, so BOTH payload shapes have to be safe.
     *
     * The transitional extension sends the withdrawn payment history and the
     * billing day ALONGSIDE the current cycle, so it can ship to the supplier
     * before this server does. The cycle decides; the deprecated evidence
     * cannot move the answer.
     */
    public function test_a_transitional_payload_is_decided_by_the_cycle_and_not_the_history(): void
    {
        $this->capture([
            'provider_current_cycle' => $this->cycle(),
            // A history that, under the WITHDRAWN rule, would have filed this
            // payment in a different month entirely.
            'provider_payment_history' => [
                ['status' => 'Settled', 'paidDate' => '2026-03-02T00:00:00', 'paymentDate' => null],
                ['status' => 'Failed', 'paidDate' => null, 'paymentDate' => '2026-04-05T00:00:00'],
                ['status' => 'Failed', 'paidDate' => null, 'paymentDate' => '2026-04-11T00:00:00'],
            ],
            'billing_day_of_month' => 11,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        // August, from the cycle — not April, which the history would have said.
        $this->assertSame('2026-08', $entry->billing_period_month);
        $this->assertSame('2026-08-28', $entry->billing_due_date?->toDateString());
        $this->assertSame(BillingCycle::SOURCE_PROVIDER_CYCLE, $entry->billing_period_source);
    }

    /** The same payload minus the cycle fails CLOSED rather than falling back. */
    public function test_the_deprecated_history_alone_resolves_nothing(): void
    {
        $this->capture([
            'provider_payment_history' => [
                ['status' => 'Settled', 'paidDate' => '2026-03-02T00:00:00', 'paymentDate' => null],
                ['status' => 'Failed', 'paidDate' => null, 'paymentDate' => '2026-04-05T00:00:00'],
            ],
            'billing_day_of_month' => 11,
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->firstOrFail();

        $this->assertSame(BillingCycle::UNRESOLVED, $entry->billing_period_state);
        $this->assertNull($entry->billing_period_month, 'the withdrawn history still decided a month');
        $this->assertNull($entry->billing_due_date);
    }

    // ---- authorization, across the whole path --------------------------------

    /** The queue is the supplier's whole workspace, not only their own rows. */
    public function test_the_queue_shows_rows_this_supplier_did_not_record(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $entry = new ProviderBillingEntry;
        $entry->forceFill([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-SOMEBODY-ELSE',
            // Same mailbox: inside this supplier's authorized workspace.
            'billing_account' => self::MAILBOX,
            'amount_usd' => '80.00',
            'billing_month' => '2026-08',
            // NOT NULL on the table: the legacy invoice scalar predates this
            // work and every row still carries one.
            'due_date' => '2026-08-28',
            'paid_on' => '2026-08-28',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'billing_period_reason' => BillingCycle::REASON_EVIDENCE_ABSENT,
            'recorded_by_user_id' => $other->id,
            'recorded_at' => now(),
        ])->save();

        $accs = array_column((array) $this->review()->assertOk()->json('entries'), 'acc');

        $this->assertContains('ACC-SOMEBODY-ELSE', $accs, 'the queue hid work recorded by somebody else');
    }

    /** And never a row outside it, indistinguishably from one that is absent. */
    public function test_an_out_of_scope_entry_is_not_found_rather_than_forbidden(): void
    {
        $entry = new ProviderBillingEntry;
        $entry->forceFill([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-OTHER-SUPPLIER',
            'billing_account' => 'bg.11',
            'amount_usd' => '80.00',
            'billing_month' => '2026-08',
            // NOT NULL on the table: the legacy invoice scalar predates this
            // work and every row still carries one.
            'due_date' => '2026-08-28',
            'paid_on' => '2026-08-28',
            'match_state' => ProviderBillingEntry::MATCHED,
            'billing_period_state' => BillingCycle::UNRESOLVED,
            'recorded_by_user_id' => $this->supplier->id,
            'recorded_at' => now(),
        ])->save();

        $this->assertSame([], $this->review()->assertOk()->json('entries'));

        // The same answer an unknown id gets: an id cannot confirm a payment.
        $this->send($this->url($entry, 'cycle-proposal'), [
            'provider_current_cycle' => $this->cycle(),
        ])->assertStatus(404);
    }

    /** The supplier's cycle authority is not full-correction authority. */
    public function test_the_cycle_correction_does_not_confer_full_correction(): void
    {
        $this->capture(['provider_current_cycle' => null])->assertStatus(201);
        $entry = ProviderBillingEntry::query()->firstOrFail();

        // The same person, holding `.correct`, on the website's own route.
        $this->signInVerified($this->supplier->fresh());

        $this->postJson('/api/accounts/provider-billing/entries/'.$entry->public_id.'/full-corrections', [
            'reason' => 'trying it on',
            'changes' => ['acc' => 'ACC-SOMETHING-ELSE'],
        ])->assertStatus(403);

        $this->assertSame(self::ACC, $entry->fresh()->acc_snapshot);
    }

    /** رمز الأمين and the resolved business number never reach the supplier. */
    public function test_the_review_payload_carries_no_sensitive_field(): void
    {
        $this->capture(['provider_current_cycle' => null])->assertStatus(201);

        $row = (array) $this->review()->assertOk()->json('entries.0');

        foreach (['ameen_code', 'account_number', 'account_number_source', 'provider_login'] as $field) {
            $this->assertArrayNotHasKey($field, $row, $field.' reached the supplier');
        }
    }

    // ---- helpers --------------------------------------------------------------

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

    /**
     * The website workspace's «مشاكل تحتاج متابعة» for the supplier, through the
     * ledger the page's route uses, in the supplier's own scope.
     *
     * @return list<array<string,mixed>>
     */
    private function workspaceAttention(ProviderBillingEntry $entry): array
    {
        $ledger = app(ProviderBillingLedger::class);
        $query = $ledger->query([
            'month' => $entry->billing_month,
            'scope' => app(ProviderBillingAuthorizer::class)->viewScopeFor($this->supplier->fresh()),
            'needs_review' => true,
        ]);

        return $ledger->presentMany($query->get()->all());
    }

    private function review(): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::REVIEW, []);
    }

    private function url(ProviderBillingEntry $entry, string $action): string
    {
        return '/api/starlink/provider-billing/entries/'.$entry->public_id.'/'.$action;
    }

    /** @param array<string,mixed> $body */
    private function send(string $url, array $body): TestResponse
    {
        return $this->withToken($this->token)->postJson($url, $body);
    }
}
