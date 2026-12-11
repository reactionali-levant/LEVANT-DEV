<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Which billing mailbox an account gets, and who holds the slot meanwhile.
 *
 * Today the decision is made in the browser: `pickFirstAllowed`
 * (extensions/levant-ops-report/content.js:1163) walks six hard-coded
 * candidates and takes the first one absent from a 29-entry deny-list edited by
 * hand. Nothing counts anything, because a client cannot count — it can see one
 * Starlink account, not the seventy-five sharing its mailbox.
 *
 * These tests describe the server-side replacement: capacity from the database,
 * sequential fill with no ceiling, and a reservation that holds the slot across
 * the window where the extension is talking to Starlink and we are not.
 *
 * The single number this file exists to defend is 75. A mailbox reaching 76 is
 * the defect; everything else here is in service of that.
 */
final class BillingAccountAllocationTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = 2;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create();
    }

    // ---- capacity and sequencing --------------------------------------------

    public function test_an_empty_family_gets_the_base_mailbox(): void
    {
        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_a_base_with_room_keeps_taking_accounts(): void
    {
        $this->fill('bg.2', 74);

        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_a_full_base_hands_over_to_the_first_child(): void
    {
        $this->fill('bg.2', BillingAccountAllocator::CAPACITY);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_a_mailbox_over_capacity_is_still_full(): void
    {
        /*
         * Legacy data holds mailboxes past 75. `>= 75` is the rule, not `== 75`,
         * so 76 and 90 never receive a seventy-seventh account — a `> 75` test
         * would let them.
         */
        $this->fill('bg.2', 80);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_a_child_with_room_is_chosen_over_a_later_one(): void
    {
        $this->fill('bg.2', 75);
        $this->fill('bg.2.01', 74);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_the_walk_continues_past_a_full_child(): void
    {
        // The owner's worked example: 75 / 75 / 64 / 2 must answer `.02`, never
        // the emptier `.03`. We fill sequentially.
        $this->fill('bg.2', 75);
        $this->fill('bg.2.01', 75);
        $this->fill('bg.2.02', 64);
        $this->fill('bg.2.03', 2);

        $this->assertSame('bg.2.02', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_a_missing_child_is_used_rather_than_skipped(): void
    {
        /*
         * `bg.2.01` has never existed and `bg.2.02` already holds ten. The gap
         * is filled: a mailbox is created by being chosen, so "does not exist"
         * and "is empty" are the same fact.
         */
        $this->fill('bg.2', 75);
        $this->fill('bg.2.02', 10);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_there_is_no_five_child_ceiling(): void
    {
        /*
         * The defect: `buildCandidates` (content.js:1146) stops at `bg-D-05`,
         * so the sixth mailbox for a busy day needs a code change, a rebuilt
         * ZIP and every employee reinstalling. Six full mailboxes must produce
         * a seventh here without anyone editing anything.
         */
        foreach (['bg.2', 'bg.2.01', 'bg.2.02', 'bg.2.03', 'bg.2.04', 'bg.2.05'] as $full) {
            $this->fill($full, 75);
        }

        $this->assertSame('bg.2.06', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_the_two_stored_spellings_of_one_mailbox_count_as_one(): void
    {
        /*
         * The audit's central finding. `billing_account` is free text and the
         * estate holds both `bg.2` (the workbook / data-entry spelling) and
         * `bg-2` (the mailbox spelling the extension writes). Counted apart,
         * one mailbox holding 76 accounts reads as two holding 38, and the
         * allocator would keep feeding a mailbox that is already over.
         */
        $this->fill('bg.2', 40);
        $this->fill('bg-2', 35);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_day_two_is_not_confused_with_day_twenty(): void
    {
        // A prefix match would read `bg.20`'s hundred accounts as `bg.2`'s.
        $this->fill('bg.20', 75);
        $this->fill('bg.20.01', 75);

        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_the_billing_day_rule_is_applied_at_the_boundary(): void
    {
        // 29 is administered as 28 — content.js:1137, preserved.
        $this->assertSame('bg.28', $this->reserveFor($this->account(), 29)->billingAccount);
        $this->assertSame('bg.28', $this->reserveFor($this->account(), 31)->billingAccount);
    }

    public function test_the_ceiling_is_not_configurable(): void
    {
        /*
         * 75 is a business invariant, not an operational setting.
         *
         * The TTL and the mailbox domain are configuration — how long a slot is
         * held, where the mailbox lives — and an operator may reasonably move
         * them. This one is the agreement about how many accounts a billing
         * mailbox carries, and an env var able to raise it to 80 would let a
         * `.env` edit make a business decision that nobody reviewed and nothing
         * audits.
         *
         * Both halves are asserted: that the reported ceiling ignores a config
         * value, and that the allocator BEHAVES that way — a getter that
         * returned 75 while the walk read something else would pass the first
         * assertion alone.
         */
        config(['accounts.billing.capacity' => 3]);

        $this->assertSame(75, BillingAccountAllocator::CAPACITY);
        $this->assertSame(75, $this->allocator()->capacity());

        $this->fill('bg.2', 3);
        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_an_unusable_billing_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(BillingAccountKey::ERR_INVALID_DAY);

        $this->reserveFor($this->account(), 0);
    }

    // ---- reservations --------------------------------------------------------

    public function test_persisted_rows_alone_leave_the_base_available(): void
    {
        $this->fill('bg.2', 74);

        $this->assertSame(74, $this->effective('bg.2'));
        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_an_active_reservation_consumes_the_last_slot(): void
    {
        /*
         * 74 persisted + 1 held = 75. The next caller must be sent elsewhere,
         * or the two of them make 76 between them — the whole reason a
         * reservation exists.
         */
        $this->fill('bg.2', 74);
        $this->reserveFor($this->account());

        $this->assertSame(75, $this->effective('bg.2'));
        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_an_expired_reservation_consumes_nothing(): void
    {
        /*
         * Chrome closed, the laptop slept, the employee wandered off. Expiry is
         * lazy on purpose: `routes/console.php:26` records that cron has never
         * been pointed at `schedule:run` on this server, so a design needing a
         * scheduled sweep to stay correct would be wrong on arrival.
         */
        $this->fill('bg.2', 74);
        $reservation = $this->reserveFor($this->account())->reservation;
        $this->assertNotNull($reservation);

        $reservation->forceFill(['expires_at' => now()->subMinute()])->saveQuietly();

        $this->assertSame(74, $this->effective('bg.2'));
        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_release_frees_the_slot(): void
    {
        $this->fill('bg.2', 74);
        $reservation = $this->reserveFor($this->account())->reservation;
        $this->assertNotNull($reservation);
        $this->assertSame(75, $this->effective('bg.2'));

        $this->allocator()->release($this->actor, $reservation);

        $this->assertSame(74, $this->effective('bg.2'));
        $this->assertSame(BillingAccountReservation::STATUS_RELEASED, $reservation->fresh()->status);
        $this->assertSame('bg.2', $this->reserveFor($this->account())->billingAccount);
    }

    public function test_release_is_idempotent(): void
    {
        /*
         * The extension releases on failure, and a failure is exactly when a
         * retry, a double-click or a reload is most likely. Releasing twice
         * must not throw — nor must releasing something already expired or
         * already committed.
         */
        $reservation = $this->reserveFor($this->account())->reservation;
        $this->assertNotNull($reservation);

        $this->allocator()->release($this->actor, $reservation);
        $this->allocator()->release($this->actor, $reservation->fresh());
        $this->allocator()->release($this->actor, $reservation->fresh());

        $this->assertSame(BillingAccountReservation::STATUS_RELEASED, $reservation->fresh()->status);
    }

    public function test_only_one_active_reservation_may_exist_for_an_account(): void
    {
        /*
         * Enforced by `UNIQUE (starlink_account_id, active_slot)` — the same
         * idiom `intake_activation_jobs` uses for the account and the serial.
         * A read-based check alone would pass whether or not the index exists.
         */
        $account = $this->account();
        $first = $this->reserveFor($account)->reservation;

        $this->expectExceptionMessageMatches('/[Uu]nique|UNIQUE|constraint/');

        BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(),
            'billing_account' => 'bg.2.01',
            'billing_day' => self::DAY,
            'starlink_account_id' => $account->id,
            'user_id' => $this->actor->id,
            'status' => BillingAccountReservation::STATUS_ACTIVE,
            'active_slot' => 1,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->assertNotNull($first);
    }

    public function test_reserving_twice_for_one_account_returns_the_same_reservation(): void
    {
        $account = $this->account();

        $first = $this->reserveFor($account);
        $second = $this->reserveFor($account);

        $this->assertSame($first->reservation?->public_id, $second->reservation?->public_id);
        $this->assertSame(BillingAccountAllocator::OUTCOME_RESERVED, $second->outcome);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        // And the repeat consumed nothing extra.
        $this->assertSame(1, $this->effective('bg.2'));
    }

    public function test_an_already_assigned_account_consumes_nothing(): void
    {
        $account = $this->account();
        $account->forceFill(['billing_account' => 'bg.2.01'])->saveQuietly();

        $result = $this->reserveFor($account);

        $this->assertSame(BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED, $result->outcome);
        $this->assertSame('bg.2.01', $result->billingAccount);
        $this->assertNull($result->reservation);
        $this->assertTrue($result->canonical);
        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_an_unreadable_existing_assignment_is_reported_not_overwritten(): void
    {
        /*
         * `bg:28:03` is a value the data-entry block parser will store today
         * (ActivationDataEntryTest.php:231). The server does not understand it,
         * does not repair it, and above all does not hand the account a second
         * mailbox on top of whatever that one means.
         */
        $account = $this->account();
        $account->forceFill(['billing_account' => 'bg:28:03'])->saveQuietly();

        $result = $this->reserveFor($account);

        $this->assertSame(BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED, $result->outcome);
        $this->assertSame('bg:28:03', $result->billingAccount);
        $this->assertFalse($result->canonical);
        $this->assertNull($result->billingEmail);
        $this->assertSame(0, BillingAccountReservation::query()->count());
        $this->assertSame('bg:28:03', $account->fresh()->billing_account);
    }

    public function test_the_live_billing_day_replaces_a_stale_assignment_using_capacity_for_that_day(): void
    {
        $account = $this->account('bg.16.01');
        $account->forceFill(['payment_date' => '16'])->saveQuietly();
        $this->fill('bg.17', BillingAccountAllocator::CAPACITY);

        $result = $this->reserveFor($account, 17);

        $this->assertSame(BillingAccountAllocator::OUTCOME_RESERVED, $result->outcome);
        $this->assertSame('bg.17.01', $result->billingAccount);
        $this->assertNotNull($result->reservation);
        $this->assertSame('bg.16.01', $result->reservation->previous_billing_account);
        $this->assertSame(17, $result->reservation->billing_day);
        $this->assertSame('bg.16.01', $account->fresh()->billing_account, 'reserve cannot pretend Starlink already accepted the replacement');
        $this->assertSame(75, $this->effective('bg.17'));
        $this->assertSame(1, $this->effective('bg.17.01'));
    }

    public function test_a_repeated_replacement_keeps_the_same_reservation_and_previous_assignment(): void
    {
        $account = $this->account('bg-16-01');

        $first = $this->reserveFor($account, 17);
        $second = $this->reserveFor($account->fresh(), 17);

        $this->assertNotNull($first->reservation);
        $this->assertSame($first->reservation->public_id, $second->reservation?->public_id);
        $this->assertSame('bg-16-01', $second->reservation?->previous_billing_account);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(1, $this->effective('bg.17'));
    }

    public function test_a_held_reservation_for_another_day_is_refused_without_releasing_it(): void
    {
        $account = $this->account();
        $first = $this->reserveFor($account, 16);

        try {
            $this->reserveFor($account->fresh(), 17);
            $this->fail('the old billing-day reservation was returned for a different live day');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $first->reservation?->fresh()->status);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(1, $this->effective('bg.16'));
        $this->assertSame(0, $this->effective('bg.17'));
        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_a_repeated_replacement_refuses_a_changed_previous_assignment(): void
    {
        $account = $this->account('bg.16.01');
        $first = $this->reserveFor($account, 17);
        $account->forceFill(['billing_account' => 'bg.15.02'])->saveQuietly();

        try {
            $this->reserveFor($account->fresh(), 17);
            $this->fail('a previous provider write may be in flight; a different stored assignment cannot reuse its handle');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame('bg.15.02', $account->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $first->reservation?->fresh()->status);
        $this->assertSame(1, BillingAccountReservation::query()->count());
    }

    public function test_a_same_day_concurrent_assignment_cannot_bypass_an_active_replacement(): void
    {
        $account = $this->account('bg.16.01');
        $first = $this->reserveFor($account, 17);
        $this->assertSame('bg.17', $first->billingAccount);
        $account->forceFill(['billing_account' => 'bg.17.02'])->saveQuietly();

        try {
            $this->reserveFor($account->fresh(), 17);
            $this->fail('an existing assignment bypassed an in-flight replacement and could create a different provider contact');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame('bg.17.02', $account->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $first->reservation?->fresh()->status);
        $this->assertSame('bg.16.01', $first->reservation?->fresh()->previous_billing_account);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(1, $this->effective('bg.17'));
    }

    public function test_an_assignment_matching_the_new_day_cannot_bypass_a_hold_for_the_old_day(): void
    {
        $account = $this->account('bg.17.02');
        $first = $this->reserveFor($account, 16);

        try {
            $this->reserveFor($account->fresh(), 17);
            $this->fail('a matching assignment hid a reservation whose provider write belongs to another billing day');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame('bg.17.02', $account->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $first->reservation?->fresh()->status);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(1, $this->effective('bg.16'));
    }

    public function test_an_assignment_already_equal_to_the_held_target_remains_idempotent(): void
    {
        $account = $this->account('bg.16.01');
        $first = $this->reserveFor($account, 17);
        $this->assertNotNull($first->reservation);
        $account->forceFill(['billing_account' => $first->billingAccount])->saveQuietly();

        $again = $this->reserveFor($account->fresh(), 17);

        $this->assertSame(BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED, $again->outcome);
        $this->assertSame($first->billingAccount, $again->billingAccount);
        $this->assertNull($again->reservation);
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $first->reservation->fresh()->status);

        $this->allocator()->commit($this->actor, $first->reservation, $account->fresh());
        $this->assertSame(BillingAccountReservation::STATUS_COMMITTED, $first->reservation->fresh()->status);
        $this->assertSame(1, $this->effective('bg.17'));
    }

    public function test_a_same_day_assignment_is_kept_even_when_its_mailbox_is_full(): void
    {
        $this->fill('bg.17.01', BillingAccountAllocator::CAPACITY);
        $account = $this->account('bg-17-01');

        $result = $this->reserveFor($account, 17);

        $this->assertSame(BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED, $result->outcome);
        $this->assertSame('bg.17.01', $result->billingAccount);
        $this->assertNull($result->reservation);
        $this->assertSame('bg-17-01', $account->fresh()->billing_account);
    }

    public function test_replacement_keeps_the_established_late_month_mailbox_family_rule(): void
    {
        $account = $this->account('bg.31.01');

        $result = $this->reserveFor($account, 31);

        $this->assertSame('bg.28', $result->billingAccount);
        $this->assertSame(28, $result->reservation?->billing_day);
        $this->assertSame('bg.31.01', $result->reservation?->previous_billing_account);
        $this->assertSame('bg.31.01', $account->fresh()->billing_account);
        $kept = $this->reserveFor($this->account('bg.28.01'), 29);
        $this->assertSame(BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED, $kept->outcome);
        $this->assertSame('bg.28.01', $kept->billingAccount);
    }

    // ---- commit --------------------------------------------------------------

    public function test_commit_writes_the_canonical_value_and_consumes_the_reservation(): void
    {
        $account = $this->account();
        $reservation = $this->reserveFor($account)->reservation;
        $this->assertNotNull($reservation);
        $this->assertSame(1, $this->effective('bg.2'), 'the reservation should hold one slot');

        $this->allocator()->commit($this->actor, $reservation, $account);

        $this->assertSame('bg.2', $account->fresh()->billing_account);

        $settled = $reservation->fresh();
        $this->assertSame(BillingAccountReservation::STATUS_COMMITTED, $settled->status);
        $this->assertNull($settled->active_slot);
        $this->assertNotNull($settled->committed_at);

        /*
         * The invariant that matters: the slot never blinks. One before, one
         * after — held by the reservation first and by the account row second,
         * never by neither. A commit that released the reservation outside the
         * write would show 0 here, and that zero is a stolen 75th slot.
         */
        $this->assertSame(1, $this->effective('bg.2'));
    }

    public function test_commit_is_idempotent(): void
    {
        $account = $this->account();
        $reservation = $this->reserveFor($account)->reservation;
        $this->assertNotNull($reservation);

        $this->allocator()->commit($this->actor, $reservation, $account);
        $this->allocator()->commit($this->actor, $reservation->fresh(), $account->fresh());

        $this->assertSame('bg.2', $account->fresh()->billing_account);
        $this->assertSame(1, $this->effective('bg.2'));
    }

    public function test_commit_replaces_only_the_assignment_reserved_against_and_is_idempotent(): void
    {
        $account = $this->account('bg.16.01');
        $reservation = $this->reserveFor($account, 17)->reservation;
        $this->assertNotNull($reservation);

        $this->allocator()->commit($this->actor, $reservation, $account);
        $this->allocator()->commit($this->actor, $reservation->fresh(), $account->fresh());

        $this->assertSame('bg.17', $account->fresh()->billing_account);
        $this->assertSame(0, $this->effective('bg.16.01'));
        $this->assertSame(1, $this->effective('bg.17'));
        $this->assertSame(BillingAccountReservation::STATUS_COMMITTED, $reservation->fresh()->status);
        $this->assertNull($reservation->fresh()->active_slot);
        $this->assertSame('bg.16.01', $reservation->fresh()->previous_billing_account);
    }

    public function test_releasing_a_replacement_leaves_the_previous_assignment_untouched(): void
    {
        $account = $this->account('bg.16.01');
        $reservation = $this->reserveFor($account, 17)->reservation;
        $this->assertNotNull($reservation);

        $this->allocator()->release($this->actor, $reservation, 'provider_write_failed');

        $this->assertSame('bg.16.01', $account->fresh()->billing_account);
        $this->assertSame(1, $this->effective('bg.16.01'));
        $this->assertSame(0, $this->effective('bg.17'));
    }

    public function test_replacement_commit_refuses_a_concurrent_edit_even_if_it_is_also_the_wrong_day(): void
    {
        $account = $this->account('bg.16.01');
        $reservation = $this->reserveFor($account, 17)->reservation;
        $this->assertNotNull($reservation);
        $account->forceFill(['billing_account' => 'bg.15.03'])->saveQuietly();

        try {
            $this->allocator()->commit($this->actor, $reservation, $account->fresh());
            $this->fail('replacement overwrote a concurrent back-office edit');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame('bg.15.03', $account->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $reservation->fresh()->status);
        $this->assertSame(1, $this->effective('bg.17'));
    }

    public function test_replacement_commit_refuses_a_concurrent_clear_instead_of_treating_it_as_the_original_blank(): void
    {
        $account = $this->account('bg.16.01');
        $reservation = $this->reserveFor($account, 17)->reservation;
        $this->assertNotNull($reservation);
        $account->forceFill(['billing_account' => null])->saveQuietly();

        try {
            $this->allocator()->commit($this->actor, $reservation, $account->fresh());
            $this->fail('replacement ignored that the original stored assignment was cleared meanwhile');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertNull($account->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $reservation->fresh()->status);
    }

    public function test_an_expired_reservation_cannot_commit(): void
    {
        $account = $this->account();
        $reservation = $this->reserveFor($account)->reservation;
        $this->assertNotNull($reservation);
        $reservation->forceFill(['expires_at' => now()->subMinute()])->saveQuietly();

        try {
            $this->allocator()->commit($this->actor, $reservation->fresh(), $account);
            $this->fail('an expired reservation was committed');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_RESERVATION_EXPIRED, $e->getMessage());
        }

        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_a_reservation_cannot_commit_onto_another_account(): void
    {
        /*
         * The binding check. Without it a client holding any valid reservation
         * id could stamp a mailbox onto an account it never reserved — and the
         * capacity it consumed would stay charged to the first one.
         */
        $mine = $this->account();
        $theirs = $this->account();
        $reservation = $this->reserveFor($mine)->reservation;
        $this->assertNotNull($reservation);

        try {
            $this->allocator()->commit($this->actor, $reservation, $theirs);
            $this->fail('a reservation committed onto the wrong account');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_ACCOUNT_MISMATCH, $e->getMessage());
        }

        $this->assertNull($theirs->fresh()->billing_account);
        $this->assertNull($mine->fresh()->billing_account);
        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, $reservation->fresh()->status);
    }

    public function test_a_released_reservation_cannot_commit(): void
    {
        $account = $this->account();
        $reservation = $this->reserveFor($account)->reservation;
        $this->assertNotNull($reservation);
        $this->allocator()->release($this->actor, $reservation);

        try {
            $this->allocator()->commit($this->actor, $reservation->fresh(), $account);
            $this->fail('a released reservation was committed');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_RESERVATION_NOT_ACTIVE, $e->getMessage());
        }

        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_commit_refuses_when_the_account_gained_a_different_mailbox(): void
    {
        $account = $this->account();
        $reservation = $this->reserveFor($account)->reservation;
        $this->assertNotNull($reservation);

        // Somebody else assigned it meanwhile — an import, the workbook, a
        // data-entry block. Ours is not the last word by default.
        $account->forceFill(['billing_account' => 'bg.2.07'])->saveQuietly();

        try {
            $this->allocator()->commit($this->actor, $reservation, $account->fresh());
            $this->fail('commit overwrote a different assignment');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountAllocator::ERR_CONFLICT, $e->getMessage());
        }

        $this->assertSame('bg.2.07', $account->fresh()->billing_account);
    }

    public function test_the_allocator_reaches_no_external_service(): void
    {
        /*
         * Stated as a test because the behaviour it replaces did the opposite:
         * the extension asks Starlink for the billing day and for the contact
         * list on every click. Allocation is a database operation; a candidate
         * walk that made an HTTP call per mailbox would take ten round trips to
         * answer a question one GROUP BY answers.
         */
        Http::preventStrayRequests();

        $this->fill('bg.2', 75);

        $this->assertSame('bg.2.01', $this->reserveFor($this->account())->billingAccount);
    }

    // ---- helpers -------------------------------------------------------------

    private function allocator(): BillingAccountAllocator
    {
        return app(BillingAccountAllocator::class);
    }

    private function reserveFor(StarlinkAccount $account, mixed $day = self::DAY): object
    {
        return $this->allocator()->reserve($this->actor, $account, $day);
    }

    /** Effective occupancy: persisted rows plus reservations still holding. */
    private function effective(string $key): int
    {
        $parsed = BillingAccountKey::parse($key);
        $occupancy = $this->allocator()->occupancyForDay($parsed->day);

        return ($occupancy[$parsed->value]['accounts'] ?? 0)
            + ($occupancy[$parsed->value]['reservations'] ?? 0);
    }

    private static int $sequence = 0;

    private function account(?string $billing = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => (string) (100000 + (++self::$sequence))]);
        if ($billing !== null) {
            $account->forceFill(['billing_account' => $billing])->saveQuietly();
        }

        return $account->fresh();
    }

    private function fill(string $billing, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->account($billing);
        }
    }
}
