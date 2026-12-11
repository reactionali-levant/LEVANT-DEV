<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The 28th, which is four billing days wearing one coat.
 *
 * ## Why this day and no other
 *
 * `BillingAccountKey::normalizeDay()` administers 28, 29, 30 and 31 all as the
 * 28th — February has no 29th in three years out of four, so an account that
 * bills on the 31st has to live somewhere stable. The consequence is that the
 * `bg.28` family carries roughly FOUR times the accounts of any other day, so
 * it is the family that fills, and it is the first place every sequential and
 * capacity rule gets exercised for real.
 *
 * That made it look like a day-28 bug. It is not: the day is allocator
 * metadata, and the assertions below hold it to that. A billing day decides
 * which mailbox family an account draws from and NOTHING about who may touch
 * the account — so the parity tests here are the important ones, and they would
 * fail loudly if anybody ever taught authorization about the calendar.
 *
 * ## What the operator actually saw
 *
 * «لا يوجد حساب مطابق ضمن نطاقك» — `account_not_matched` — for an administrator
 * and an employee alike. That wording reads like scope and never was: the
 * extension was reading the FIRST account under the Starlink login instead of
 * the account on screen, so the server was asked about an account nobody had
 * opened and answered honestly. That defect is fixed in
 * `extension/ops/account-context.js` and pinned by
 * `tests/Support/ops-account-context.mjs`; this file holds the server half —
 * that nothing about day 28 can produce that answer.
 */
final class BillingDayTwentyEightTest extends TestCase
{
    use RefreshDatabase;

    private const RESERVE = '/api/starlink/billing-account/reservations';

    private static int $sequence = 0;

    private User $operator;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        // Same reason as BillingAllocationApiTest: the limiter is keyed by user
        // id and the cache outlives the database, so a fresh user inherits an
        // exhausted key from whatever ran before.
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->operator = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->operator->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $this->token = $this->operator->createToken('t', [
            PairingService::TOKEN_ABILITY,
            PairingService::OPERATIONS_ABILITY,
        ])->plainTextToken;
    }

    // ---- the day is not an authorization input -------------------------------

    /**
     * The heart of it: two accounts identical but for the billing day get the
     * identical authorization answer.
     *
     * Written as a loop over the boundary days rather than one case, because
     * the interesting claim is "the same for all of them", not "28 works".
     */
    public function test_the_billing_day_never_changes_the_authorization_answer(): void
    {
        foreach ([27, 28, 29, 30, 31] as $day) {
            $number = (string) (700000 + $day);
            $this->account($number);

            $this->reserve($number, $day)
                ->assertStatus(201)
                ->assertJsonPath('outcome', 'reserved');
        }
    }

    /**
     * Day 28 is an ordinary day for the Extension rule too.
     *
     * This asserted that an out-of-scope day-28 account was refused exactly
     * like any other day. The website scope no longer bounds Extension
     * operations (owner, 2026-09-26), so what stays true is the same
     * comparison the other way round: with no website grant at all, both
     * days are reserved alike.
     */
    public function test_a_day_28_account_outside_the_website_scope_is_reserved_exactly_like_any_other_day(): void
    {
        $this->account('710028');
        $this->account('710027');
        $this->withdrawViewAll();

        $this->reserve('710028', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28');
        $this->reserve('710027', 27)->assertStatus(201)->assertJsonPath('billing_account', 'bg.27');

        $this->assertSame(2, BillingAccountReservation::query()->count());
    }

    public function test_a_day_28_account_with_an_incomplete_hierarchy_is_still_reachable(): void
    {
        /*
         * Much of the estate predates the hierarchy. An account carrying none of
         * it is a normal account for this purpose: `AccountScopeResolver` decides
         * visibility, and a viewer with `view.all` sees unassigned rows. Billing
         * has no opinion about where an account is filed.
         */
        $account = $this->account('710128');
        $this->assertNull($account->classification_id);

        $this->reserve('710128', 28)->assertStatus(201);
    }

    // ---- one identifier, one account, whatever the day -----------------------

    /**
     * The DEVICE identifier resolves identically on day 28 — and ACC does not
     * resolve at all.
     *
     * This asserted the opposite: that `ACC-2828282-28282-28` found its
     * account. That rule is gone. A device can be transferred and the
     * provider's `accountReferenceId` changes when it is, so ACC identified an
     * account only until the device moved — and the failure surfaced as
     * `account_not_matched`, which reads like a permissions problem.
     *
     * What is preserved is the point the test was always making: day 28 is a
     * BILLING grouping and not an identity rule, so the same resolution
     * behaviour applies on day 28 as on day 3.
     */
    public function test_the_device_identifier_resolves_identically_on_day_28(): void
    {
        $twentyEight = $this->account('710228');
        $twentyEight->forceFill(['acc_number' => 'ACC-2828282-28282-28'])->saveQuietly();

        $third = $this->account('710203');
        $third->forceFill(['acc_number' => 'ACC-3333333-33333-33'])->saveQuietly();

        // The device resolves on both days.
        $this->reserve('710228', 28)->assertStatus(201);
        $this->reserve('710203', 3)->assertStatus(201);

        $this->assertSame(
            $twentyEight->id,
            BillingAccountReservation::query()->where('billing_day', 28)->firstOrFail()->starlink_account_id,
            'the day-28 reservation was filed against the wrong account',
        );
    }

    /** And the ACC those accounts carry resolves nothing, on either day. */
    public function test_an_account_reference_is_not_an_identity_on_day_28_either(): void
    {
        $account = $this->account('710229');
        $account->forceFill(['acc_number' => 'ACC-2929292-29292-29'])->saveQuietly();

        foreach ([28, 3] as $day) {
            $this->withToken($this->token)->postJson(self::RESERVE, [
                // Sent in the identity slots as well, to prove the columns are
                // not consulted rather than that the key name is unknown.
                'dish_serial_number' => 'ACC-2929292-29292-29',
                'kit_number' => 'ACC-2929292-29292-29',
                'user_terminal_id' => 'ACC-2929292-29292-29',
                'account_reference_id' => 'ACC-2929292-29292-29',
                'billing_day' => $day,
            ])->assertStatus(404)->assertJsonPath('code', 'account_not_matched');
        }

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    /**
     * A billing account key is not an account identity.
     *
     * `bg.28.03` names a MAILBOX. Sending it where an account identifier belongs
     * must find nothing — it is not an account number, a serial, a UT, a KIT or
     * an ACC, and a resolver that ever matched it would let a caller address a
     * mailbox as though it were an account.
     */
    public function test_a_billing_key_is_never_accepted_as_an_account_identifier(): void
    {
        $account = $this->account('710328');
        $account->forceFill(['billing_account' => 'bg.28.03'])->saveQuietly();

        /*
         * Both spellings now reach the resolver, and neither matches.
         *
         * The old version leaned on a `[A-Za-z0-9-]` shape gate to refuse the
         * dot spelling before it was looked up. That gate belonged to
         * `account_number`, which is no longer an identity input — so the
         * stronger assertion is available: send the mailbox key in every device
         * identity slot and watch all three columns decline it. A mailbox is
         * not a device.
         */
        foreach (['bg.28.03', 'bg-28-03'] as $mailbox) {
            $this->withToken($this->token)->postJson(self::RESERVE, [
                'dish_serial_number' => $mailbox,
                'kit_number' => $mailbox,
                'user_terminal_id' => $mailbox,
                'billing_day' => 28,
            ])->assertStatus(404)->assertJsonPath('code', 'account_not_matched');
        }

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    // ---- the family walk ------------------------------------------------------

    public function test_the_base_key_is_chosen_while_it_has_room(): void
    {
        $this->account('710428');
        $this->fill('bg.28', 74);

        $this->reserve('710428', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28');
    }

    /**
     * The sequential walk, one full mailbox at a time.
     *
     * A dataProvider rather than four near-identical methods: the claim is that
     * the walk does not stop, and each row is one more step it must take.
     *
     * @param  list<string>  $full
     */
    #[DataProvider('fullPrefixes')]
    public function test_the_walk_steps_past_every_full_mailbox(array $full, string $expected): void
    {
        $this->account('710528');
        foreach ($full as $mailbox) {
            $this->fill($mailbox, BillingAccountAllocator::CAPACITY);
        }

        $this->reserve('710528', 28)->assertStatus(201)->assertJsonPath('billing_account', $expected);
    }

    /** @return array<string,array{list<string>,string}> */
    public static function fullPrefixes(): array
    {
        return [
            'base full' => [['bg.28'], 'bg.28.01'],
            'base and .01 full' => [['bg.28', 'bg.28.01'], 'bg.28.02'],
            'through .02' => [['bg.28', 'bg.28.01', 'bg.28.02'], 'bg.28.03'],
            'through .03' => [['bg.28', 'bg.28.01', 'bg.28.02', 'bg.28.03'], 'bg.28.04'],
        ];
    }

    /**
     * Historical over-capacity is history, not an error to correct.
     *
     * `bg.28.03` has been observed holding more than the ceiling. Those
     * assignments are valid — they were made before the rule, by hand — and the
     * allocator's only job is to stop adding to them. Nothing here normalises
     * the count down, moves an account, or clears a mailbox.
     */
    public function test_an_over_capacity_historical_mailbox_is_skipped_and_left_alone(): void
    {
        $this->account('710628');
        $this->fill('bg.28', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.28.01', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.28.02', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.28.03', BillingAccountAllocator::CAPACITY + 10);

        $this->reserve('710628', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28.04');

        // Untouched: same count, same mailbox, on every row.
        $this->assertSame(
            BillingAccountAllocator::CAPACITY + 10,
            StarlinkAccount::query()->where('billing_account', 'bg.28.03')->count(),
        );
    }

    public function test_a_gap_in_the_sequence_is_filled_rather_than_stepped_over(): void
    {
        // `.01` empty, `.02` occupied: density beats recency, so the empty one
        // wins. A walk that remembered "the last one I used" would not do this.
        $this->account('710728');
        $this->fill('bg.28', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.28.02', 10);

        $this->reserve('710728', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28.01');
    }

    public function test_the_family_runs_to_99_and_not_to_some_smaller_ceiling(): void
    {
        // The grammar's ceiling is the sequence width, deliberately not a
        // product limit — the extension's old `-05` stop is exactly the kind of
        // arbitrary bound this must not reacquire.
        $this->assertSame(99, BillingAccountKey::MAX_SEQUENCE);

        $candidates = BillingAccountKey::candidatesForDay(28);

        $this->assertCount(100, $candidates);
        $this->assertSame('bg.28', $candidates[0]->value);
        $this->assertSame('bg.28.05', $candidates[5]->value);
        $this->assertSame('bg.28.99', $candidates[99]->value);
    }

    public function test_the_canonical_output_is_the_dot_spelling(): void
    {
        $this->account('710828');
        // The estate holds both spellings; a hyphenated stored value still
        // counts toward the family it names, and what the server ANSWERS with
        // is always the dot form.
        $this->fill('bg-28', BillingAccountAllocator::CAPACITY);

        $this->reserve('710828', 28)
            ->assertStatus(201)
            ->assertJsonPath('billing_account', 'bg.28.01');
    }

    public function test_days_29_to_31_are_administered_as_the_28th(): void
    {
        foreach ([29, 30, 31] as $day) {
            $number = (string) (710900 + $day);
            $this->account($number);

            $this->reserve($number, $day)
                ->assertStatus(201)
                ->assertJsonPath('billing_account', 'bg.28')
                // The response reports the mailbox, and the mailbox is the 28th's.
                ->assertJsonPath('outcome', 'reserved');
        }

        // All three landed in one family, which is the whole point of the clamp.
        $this->assertSame(3, BillingAccountReservation::query()->where('billing_day', 28)->count());
        $this->assertSame(0, BillingAccountReservation::query()->where('billing_day', '>', 28)->count());
    }

    // ---- reservations are capacity --------------------------------------------

    public function test_a_live_reservation_fills_the_last_slot(): void
    {
        $this->fill('bg.28', BillingAccountAllocator::CAPACITY - 1);
        $this->account('711028');
        $this->account('711029');

        // 74 persisted + this one = 75. The base is now full.
        $this->reserve('711028', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28');

        // The next caller must not be handed the same slot.
        $this->reserve('711029', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28.01');
    }

    public function test_an_expired_reservation_releases_its_slot(): void
    {
        $this->fill('bg.28', BillingAccountAllocator::CAPACITY - 1);
        $this->account('711128');
        $this->account('711129');

        $this->reserve('711128', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28');

        // Time passes and nobody committed. The slot is the family's again.
        BillingAccountReservation::query()->update(['expires_at' => now()->subMinute()]);

        $this->reserve('711129', 28)->assertStatus(201)->assertJsonPath('billing_account', 'bg.28');
    }

    /**
     * Two callers, one slot, under the family lock.
     *
     * Genuinely parallel processes need MySQL, and the suite's default driver is
     * SQLite — so this proves the property the lock exists for rather than the
     * scheduling: the count that decides the answer is taken INSIDE the
     * transaction, so the second caller sees the first one's reservation and is
     * sent to the next mailbox. A read taken before the lock would hand both the
     * same key, which is what this fails on.
     */
    public function test_two_callers_cannot_both_take_the_last_slot(): void
    {
        $this->fill('bg.28', BillingAccountAllocator::CAPACITY - 1);
        $first = $this->account('711228');
        $second = $this->account('711229');

        $allocator = app(BillingAccountAllocator::class);
        $a = $allocator->reserve($this->operator, $first, 28);
        $b = $allocator->reserve($this->operator, $second, 28);

        $this->assertSame('bg.28', $a->billingAccount);
        $this->assertNotSame($a->billingAccount, $b->billingAccount, 'both callers were handed the same slot');
        $this->assertSame('bg.28.01', $b->billingAccount);

        // And the mailbox holds exactly its ceiling, never one more.
        $this->assertSame(
            BillingAccountAllocator::CAPACITY,
            StarlinkAccount::query()->where('billing_account', 'bg.28')->count()
                + BillingAccountReservation::query()->where('billing_account', 'bg.28')->holding()->count(),
        );
    }

    public function test_repeating_the_same_request_returns_the_same_reservation(): void
    {
        $this->account('711328');

        $first = $this->reserve('711328', 28)->assertStatus(201);
        $again = $this->reserve('711328', 28)->assertStatus(201);

        $this->assertSame($first->json('reservation_id'), $again->json('reservation_id'));
        $this->assertSame(1, BillingAccountReservation::query()->count());
    }

    // ---- both buttons, one authority -------------------------------------------

    /**
     * "إضافة حساب فوترة" and "تنفيذ الكل" are the same request.
     *
     * Execute All runs the same reservation step per account rather than a
     * bulk route of its own, so there is one authority and one answer. Asserted
     * against the route table rather than described, because "they use the same
     * endpoint" is the claim that would quietly stop being true.
     */
    public function test_there_is_exactly_one_reservation_route_for_both_buttons(): void
    {
        $routes = collect(app('router')->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'billing-account/reservations'))
            ->map(fn ($route) => $route->methods()[0].' /'.$route->uri())
            ->values()
            ->all();

        sort($routes);

        $this->assertSame([
            'DELETE /api/starlink/billing-account/reservations/{reservation}',
            'POST /api/starlink/billing-account/reservations',
            'POST /api/starlink/billing-account/reservations/{reservation}/commit',
        ], $routes);
    }

    // ---- helpers ----------------------------------------------------------------

    private function reserve(string $identifier, int $day): TestResponse
    {
        return $this->withToken($this->token)
            ->postJson(self::RESERVE, [
                'dish_serial_number' => $this->serialFor($identifier),
                'billing_day' => $day,
            ]);
    }

    private function account(string $number, ?string $billing = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        // Identity is the DEVICE now, so every fixture account carries one.
        $account->forceFill(['serial_number' => self::serial($account->id)])->saveQuietly();
        $account->forceFill(['billing_account' => $billing])->saveQuietly();

        return $account->fresh();
    }

    private function fill(string $mailbox, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->account((string) (800000 + (++self::$sequence)), $mailbox);
        }
    }

    private function withdrawViewAll(): void
    {
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', 'starlink-accounts.view.all')
            ->delete();
    }

    /**
     * A device serial for a fixture account, derived from its id so it is
     * unique without a counter.
     *
     * Identity moved from the provider's ACC to the physical device: an ACC
     * changes when a device is transferred, the dish does not. These suites
     * still speak in operational account numbers because that is what they are
     * about; `serialFor()` is the translation to what the API now takes.
     */
    private static function serial(int|string $id): string
    {
        return '4PBA'.str_pad((string) $id, 8, '0', STR_PAD_LEFT);
    }

    /** The serial of the account with this operational number. */
    private function serialFor(string $number): string
    {
        $account = StarlinkAccount::query()->where('account_number', $number)->first();

        // A number no fixture created resolves to nothing, which is what a test
        // asking about an unknown account wants.
        return $account?->serial_number ?? '4PBA99999999';
    }
}
