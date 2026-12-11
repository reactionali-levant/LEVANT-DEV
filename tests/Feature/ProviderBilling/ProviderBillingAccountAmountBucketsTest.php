<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * What a Billing Account's devices actually cost, one amount at a time.
 *
 * «bg.10 — 66 جهاز — $6,430» is an aggregate the supplier cannot act on. What
 * they reconcile against is the COMPOSITION: twenty at $115, twenty-six at $80,
 * twenty at $55 — and then the twenty rows behind one of those numbers.
 *
 * ## Two halves, and only one of them is new
 *
 * The per-mailbox amount grouping ALREADY exists.
 * `ProviderBillingDailyBreakdown::mailboxRows()` has emitted
 * `billing_accounts[].amounts[]` since the daily breakdown shipped; the page
 * simply never rendered it. The tests in the first section are therefore
 * characterisation rather than red-first — they were green when written, and
 * they are here because a screen is about to depend on this aggregation and it
 * had almost no coverage of its own.
 *
 * What is new is the DRILL-DOWN: the rows behind one bucket. Those tests were
 * red.
 *
 * ## Why the rows are not simply filtered in the browser
 *
 * The ledger table is paginated — twenty, fifty or a hundred rows of a month.
 * A mailbox holding sixty-six entries on one day would be filtered from
 * whichever twenty-five happened to be loaded, and the answer would look
 * authoritative while being a quarter of the truth.
 */
final class ProviderBillingAccountAmountBucketsTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const DAILY = '/api/accounts/provider-billing/daily';

    private const BUCKET = '/api/accounts/provider-billing/daily/entries';

    private const DAY = '2026-09-08';

    private const MONTH = '2026-09';

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- 1-2. the composition of one mailbox --------------------------------

    /** One amount: the bucket is the whole account. */
    public function test_a_mailbox_with_one_amount_reports_one_bucket(): void
    {
        $this->seedRows('bg.10', '115.00', 10);

        $group = $this->mailbox('bg.10');

        $this->assertSame(10, $group['entry_count']);
        $this->assertCount(1, $group['amounts']);
        $this->assertSame('115.00', $group['amounts'][0]['amount_usd']);
        $this->assertSame(10, $group['amounts'][0]['count']);
        $this->assertSame('1150.00', $group['amounts'][0]['subtotal_usd']);
    }

    public function test_a_mailbox_with_several_amounts_reports_each_with_its_own_count(): void
    {
        $this->seedRows('bg.10', '115.00', 20);
        $this->seedRows('bg.10', '55.00', 10);

        $group = $this->mailbox('bg.10');

        $this->assertSame(30, $group['entry_count']);
        // Commonest first, which is how `mailboxRows()` orders them.
        $this->assertSame(
            [['115.00', 20], ['55.00', 10]],
            array_map(
                static fn (array $row): array => [$row['amount_usd'], $row['count']],
                $group['amounts'],
            ),
        );
    }

    /**
     * The buckets add up to the number printed beside the mailbox.
     *
     * The property the whole feature rests on: a breakdown computed over a
     * different set from its own aggregate is worse than no breakdown, because
     * it looks like an explanation.
     */
    public function test_the_buckets_reconcile_with_the_mailbox_count(): void
    {
        $this->seedRows('bg.10', '115.00', 20);
        $this->seedRows('bg.10', '80.00', 26);
        $this->seedRows('bg.10', '55.00', 20);

        $group = $this->mailbox('bg.10');

        $this->assertSame(66, $group['entry_count']);
        $this->assertSame(
            $group['entry_count'],
            array_sum(array_column($group['amounts'], 'count')),
        );
    }

    // ---- 3-4. nothing leaks --------------------------------------------------

    public function test_the_same_amount_in_two_mailboxes_stays_in_its_own_mailbox(): void
    {
        $this->seedRows('bg.10', '115.00', 20);
        $this->seedRows('bg.6', '115.00', 3);

        $this->assertSame(20, $this->mailbox('bg.10')['amounts'][0]['count']);
        $this->assertSame(3, $this->mailbox('bg.6')['amounts'][0]['count']);
    }

    public function test_another_payment_day_does_not_enter_this_days_buckets(): void
    {
        $this->seedRows('bg.10', '115.00', 20);
        $this->seedRows('bg.10', '115.00', 7, day: '2026-09-09');

        $this->assertSame(20, $this->mailbox('bg.10')['amounts'][0]['count']);
        $this->assertSame(7, $this->mailbox('bg.10', day: '2026-09-09')['amounts'][0]['count']);
    }

    // ---- 7. money that is the same is one bucket -----------------------------

    /**
     * `115`, `115.0` and `115.00` are one amount, not three.
     *
     * The grouping key is integer CENTS (`MoneyCents`), never the stored
     * string, because the two drivers hand DECIMAL back with different trailing
     * zeros. Keying by the text would split one package price into separate
     * buckets depending on which database answered.
     */
    public function test_the_same_amount_spelled_differently_is_one_bucket(): void
    {
        $this->seedRows('bg.10', '115.00', 4);
        $this->seedRows('bg.10', '115', 3);
        $this->seedRows('bg.10', '115.0', 2);

        $group = $this->mailbox('bg.10');

        $this->assertCount(1, $group['amounts'], 'one price became several buckets');
        $this->assertSame('115.00', $group['amounts'][0]['amount_usd']);
        $this->assertSame(9, $group['amounts'][0]['count']);
    }

    // ---- 6. the breakdown obeys the page's filters ---------------------------

    /**
     * The buckets narrow with a workspace filter. This used `match_state`
     * until that filter was retired with the capture-time state it read
     * (2026-10-14); `acc` is a workspace filter that remains.
     */
    public function test_the_buckets_honour_the_pages_workspace_filters(): void
    {
        $this->seedRows('bg.10', '115.00', 5, acc: 'ACC-KEEP');
        $this->seedRows('bg.10', '115.00', 4, acc: 'ACC-DROP');

        $this->assertSame(9, $this->mailbox('bg.10')['amounts'][0]['count']);
        $this->assertSame(
            5,
            $this->mailbox('bg.10', query: '&acc=KEEP')['amounts'][0]['count'],
        );
    }

    // ---- the drill-down: the rows behind one bucket --------------------------

    public function test_a_bucket_returns_exactly_its_own_rows(): void
    {
        $this->seedRows('bg.10', '115.00', 3, acc: 'ACC-KEEP');
        $this->seedRows('bg.10', '55.00', 2, acc: 'ACC-OTHER-AMOUNT');
        $this->seedRows('bg.6', '115.00', 4, acc: 'ACC-OTHER-BOX');
        $this->seedRows('bg.10', '115.00', 5, acc: 'ACC-OTHER-DAY', day: '2026-09-09');

        $body = $this->bucket('bg.10', '115.00');

        $this->assertSame(3, $body['meta']['total']);
        foreach ($body['data'] as $row) {
            $this->assertSame('ACC-KEEP', $row['acc']);
            $this->assertSame('bg.10', $row['billing_account']);
            $this->assertSame('115.00', $row['amount_usd']);
            $this->assertSame(self::DAY, $row['provider_paid_on']);
        }
    }

    /** The count on the chip is the count of rows the chip opens. */
    public function test_the_drill_down_total_equals_the_bucket_count(): void
    {
        $this->seedRows('bg.10', '115.00', 20);
        $this->seedRows('bg.10', '80.00', 26);

        foreach ($this->mailbox('bg.10')['amounts'] as $bucket) {
            $this->assertSame(
                $bucket['count'],
                $this->bucket('bg.10', $bucket['amount_usd'])['meta']['total'],
                "the {$bucket['amount_usd']} chip does not open its own rows",
            );
        }
    }

    /** The same decimal tolerance as the grouping, or a chip opens nothing. */
    public function test_a_bucket_is_reachable_by_any_spelling_of_its_amount(): void
    {
        $this->seedRows('bg.10', '115.00', 6);

        foreach (['115.00', '115', '115.0'] as $spelling) {
            $this->assertSame(6, $this->bucket('bg.10', $spelling)['meta']['total'], $spelling);
        }
    }

    /**
     * The direct bucket: entries with no mailbox at all.
     *
     * A direct capture has a NULL `billing_account` by contract, and the daily
     * breakdown groups those under an empty key. The chip that opens them has
     * to be able to ask for exactly that, and it must not become "any mailbox".
     */
    public function test_the_empty_mailbox_bucket_opens_only_the_direct_entries(): void
    {
        $this->seedRows('bg.10', '115.00', 4, acc: 'ACC-MAILBOX');
        $this->seedRows(null, '115.00', 2, acc: 'ACC-DIRECT');

        $body = $this->bucket('', '115.00');

        $this->assertSame(2, $body['meta']['total']);
        foreach ($body['data'] as $row) {
            $this->assertSame('ACC-DIRECT', $row['acc']);
            $this->assertNull($row['billing_account']);
        }
    }

    public function test_the_drill_down_composes_with_the_pages_filters(): void
    {
        $this->seedRows('bg.10', '115.00', 3, acc: 'ACC-KEEP', state: ProviderBillingEntry::MATCHED);
        $this->seedRows('bg.10', '115.00', 4, acc: 'ACC-DROP', state: ProviderBillingEntry::UNMATCHED);

        // `search` stands where the retired `match_state` filter stood.
        $this->assertSame(3, $this->bucket('bg.10', '115.00', '&search=KEEP')['meta']['total']);
        $this->assertSame(3, $this->bucket('bg.10', '115.00', '&acc=KEEP')['meta']['total']);
        $this->assertSame(7, $this->bucket('bg.10', '115.00')['meta']['total']);
    }

    public function test_the_drill_down_is_paginated(): void
    {
        $this->seedRows('bg.10', '115.00', 30);

        $body = $this->bucket('bg.10', '115.00', '&per_page=20');

        $this->assertSame(30, $body['meta']['total']);
        $this->assertCount(20, $body['data']);
        $this->assertSame(2, $body['meta']['last_page']);
    }

    /**
     * The server says which bucket it opened, canonically.
     *
     * The client may send any valid spelling; what comes back is the one the
     * breakdown printed on the chip. Without this echo the canonicalisation
     * would be a transformation nothing could observe — and a normalisation no
     * test can see is one a later edit can delete silently.
     */
    public function test_the_response_names_the_bucket_it_opened(): void
    {
        $this->seedRows('bg.10', '115.00', 2);
        $this->seedRows(null, '115.00', 1);

        $meta = $this->bucket('bg.10', '115')['meta']['bucket'];
        $this->assertSame('bg.10', $meta['billing_account']);
        $this->assertSame('115.00', $meta['amount_usd'], 'the spelling was not canonicalised');

        // The direct bucket names itself as null rather than as an empty
        // string, which is what the rows it opens actually carry.
        $this->assertNull($this->bucket('', '115.0')['meta']['bucket']['billing_account']);
    }

    // ---- 5. authorization ----------------------------------------------------

    /**
     * A supplier cannot read another supplier's bucket by naming their mailbox.
     *
     * The drill-down takes a mailbox as a parameter, which is exactly the shape
     * that turns a filter into an authorization if it is applied instead of
     * `ProviderBillingViewScope` rather than beside it.
     */
    public function test_a_bucket_cannot_reach_a_mailbox_outside_the_callers_scope(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => 'bg.10', 'is_active' => true,
        ]);

        $this->seedRows('bg.10', '115.00', 3);
        $this->seedRows('bg.6', '115.00', 9);

        $this->assertSame(3, $this->bucket('bg.10', '115.00', actor: $supplier)['meta']['total']);
        // Not a 403 and not their rows: the mailbox is simply not in the set
        // this caller may read, so the bucket is empty.
        $this->assertSame(0, $this->bucket('bg.6', '115.00', actor: $supplier)['meta']['total']);
    }

    public function test_the_drill_down_is_refused_without_the_permission(): void
    {
        $plain = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signedIn($plain)
            ->getJson(self::BUCKET.'?date='.self::DAY.'&billing_account=bg.10&amount_usd=115.00')
            ->assertStatus(403);
    }

    // ---- what is refused -----------------------------------------------------

    public function test_a_malformed_date_is_refused(): void
    {
        foreach (['', 'yesterday', '2026-09', '2026-02-31'] as $bad) {
            $this->signedIn($this->finance)
                ->getJson(self::BUCKET.'?date='.urlencode($bad).'&billing_account=bg.10&amount_usd=115.00')
                ->assertStatus(422)
                ->assertJsonPath('code', 'invalid_evidence_date');
        }
    }

    public function test_a_malformed_amount_is_refused(): void
    {
        foreach (['', 'abc', '-5', '1e5', '115.005', '0'] as $bad) {
            $this->signedIn($this->finance)
                ->getJson(self::BUCKET.'?date='.self::DAY.'&billing_account=bg.10&amount_usd='.urlencode($bad))
                ->assertStatus(422)
                ->assertJsonPath('code', 'invalid_amount_usd');
        }
    }

    /**
     * The mailbox must be SENT, even when it is empty.
     *
     * An absent parameter reading as "every mailbox" would make a chip on one
     * account silently open the whole day, which is the one thing this feature
     * must not do.
     */
    public function test_an_absent_mailbox_is_refused_rather_than_meaning_all(): void
    {
        $this->signedIn($this->finance)
            ->getJson(self::BUCKET.'?date='.self::DAY.'&amount_usd=115.00')
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array<string,mixed> the group for one mailbox on one day */
    private function mailbox(string $mailbox, string $day = self::DAY, string $query = ''): array
    {
        $groups = $this->signedIn($this->finance)
            ->getJson(self::DAILY.'?date='.$day.'&month='.self::MONTH.$query)
            ->assertOk()
            ->json('billing_accounts');

        foreach ($groups as $group) {
            if ($group['billing_account'] === $mailbox) {
                return $group;
            }
        }

        $this->fail("no billing_accounts group for {$mailbox} on {$day}");
    }

    /** @return array<string,mixed> */
    private function bucket(
        string $mailbox,
        string $amount,
        string $query = '',
        ?User $actor = null,
    ): array {
        return $this->signedIn($actor ?? $this->finance)
            ->getJson(self::BUCKET.'?date='.self::DAY
                .'&billing_account='.urlencode($mailbox)
                .'&amount_usd='.urlencode($amount).$query)
            ->assertOk()
            ->json();
    }

    private function seedRows(
        ?string $mailbox,
        string $amount,
        int $count,
        string $day = self::DAY,
        string $acc = 'ACC-DF-1',
        string $state = ProviderBillingEntry::MATCHED,
    ): void {
        for ($i = 0; $i < $count; $i++) {
            $entry = new ProviderBillingEntry;
            $entry->public_id = (string) Str::ulid();
            $entry->submission_uuid = (string) Str::uuid();
            $entry->acc_snapshot = $acc;
            $entry->billing_account = $mailbox;
            $entry->amount_usd = $amount;
            $entry->billing_month = substr($day, 0, 7);
            $entry->due_date = $day;
            $entry->paid_on = $day;
            $entry->match_state = $state;
            $entry->recorded_by_user_id = $this->finance->id;
            $entry->recorded_at = now();
            $entry->save();
        }
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }
}
