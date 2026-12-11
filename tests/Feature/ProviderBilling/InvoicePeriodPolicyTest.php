<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\ProviderBillingInvoiceSplitPolicy;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Which split day a month uses, and when a policy change is allowed to matter.
 *
 * ## The rule the owner settled
 *
 * Changing the split from 15 to 10 on 20 October must NOT reinterpret October.
 * October stays 1-15 / 16-31; November becomes 1-10 / 11-30.
 *
 * ## Why the split policy is a HISTORY and not a current value
 *
 * This shipped first as a singleton plus "pin the current month at its old value
 * on change". That handles the month in progress and silently fails every older
 * month nobody has invoiced yet: with no anchor to protect it, such a month
 * resolved against the LIVE setting, so a policy written in November redefined
 * the October that closed before it.
 *
 * Resolution is therefore "the latest policy effective on or before this month",
 * which is a question about the past and so has a stable answer.
 *
 * ## The clock is frozen in every test that changes a policy
 *
 * `changeSplitDay()` takes no month — it derives the effective month from the
 * server clock, because a caller able to name the month could schedule an
 * arbitrary future policy, which is not a feature anyone asked for. So a test
 * that wants a change to land in a particular month has to say what "now" is,
 * and the frozen clock IS the setup rather than incidental noise.
 */
final class InvoicePeriodPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function policy(): InvoicePeriodPolicy
    {
        return app(InvoicePeriodPolicy::class);
    }

    /** Freeze "now" inside a month, so a change lands in the month after it. */
    private function duringMonth(string $month): void
    {
        $this->travelTo(CarbonImmutable::parse($month.'-20 10:00:00'));
    }

    // ---- the default ---------------------------------------------------------

    public function test_with_no_policy_written_the_split_day_is_fifteen(): void
    {
        $this->assertSame(15, $this->policy()->policySplitDayFor('2026-09'));
        $this->assertSame(15, $this->policy()->splitDayFor('2026-09'));
    }

    // ---- the effective month is derived, not supplied ------------------------

    public function test_a_change_takes_effect_from_the_month_after_the_current_one(): void
    {
        $this->duringMonth('2026-09');

        $this->policy()->changeSplitDay(10, $this->admin());

        $policy = ProviderBillingInvoiceSplitPolicy::query()->sole();
        $this->assertSame('2026-10', $policy->effective_from_month);
        $this->assertSame(10, $policy->split_day);
    }

    /**
     * Replaces `test_a_change_dated_from_a_future_month_does_not_freeze_it`.
     *
     * That test existed because `changeSplitDay()` accepted the current month as
     * an ARGUMENT, so a caller could pass `2027-05` and create a policy effective
     * June 2027 — arbitrary future scheduling, which is not a product decision
     * anybody made. The argument is gone, so the hole is unreachable and the case
     * it guarded can no longer be written.
     *
     * What replaces it is the invariant itself: the effective month follows the
     * clock and nothing else, so the same call at two different "nows" lands in
     * two different months and neither is chosen by the caller.
     */
    public function test_the_effective_month_follows_the_clock_and_nothing_else(): void
    {
        $this->duringMonth('2026-09');
        $this->policy()->changeSplitDay(10, $this->admin());
        $this->assertSame('2026-10', ProviderBillingInvoiceSplitPolicy::query()->sole()->effective_from_month);

        $this->duringMonth('2027-04');
        $this->policy()->changeSplitDay(12, $this->admin());

        $months = ProviderBillingInvoiceSplitPolicy::query()
            ->orderBy('effective_from_month')->pluck('effective_from_month')->all();
        $this->assertSame(['2026-10', '2027-05'], $months);
        $this->assertSame('2027-05', InvoicePeriodPolicy::nextEffectiveMonth());
    }

    // ---- a change does not reinterpret the current month ---------------------

    public function test_changing_the_split_leaves_the_current_month_alone(): void
    {
        // The owner's example, exactly: changed during October.
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        $this->assertSame(15, $this->policy()->splitDayFor('2026-10'), 'October was reinterpreted');
        $this->assertSame(10, $this->policy()->splitDayFor('2026-11'), 'November did not take the new split');
    }

    public function test_octobers_periods_stay_whole_after_the_change(): void
    {
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        [$a, $b] = $this->policy()->periodsFor('2026-10');

        // The double-billing case this rule exists to prevent: if October had
        // been reinterpreted, B would start on the 11th and days 11-15 would be
        // invoiced twice.
        $this->assertSame('2026-10-01', $a->start->toDateString());
        $this->assertSame('2026-10-15', $a->end->toDateString());
        $this->assertSame('2026-10-16', $b->start->toDateString());
        $this->assertSame('2026-10-31', $b->end->toDateString());
    }

    public function test_novembers_periods_take_the_new_split(): void
    {
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        [$a, $b] = $this->policy()->periodsFor('2026-11');

        $this->assertSame('2026-11-10', $a->end->toDateString());
        $this->assertSame('2026-11-11', $b->start->toDateString());
        $this->assertSame('2026-11-30', $b->end->toDateString());
    }

    public function test_a_second_change_in_the_same_month_replaces_the_pending_one(): void
    {
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());
        $this->policy()->changeSplitDay(12, $this->admin());

        // October is untouched either way; November takes the latest decision
        // rather than gaining a second rival policy for the same month.
        $this->assertSame(15, $this->policy()->splitDayFor('2026-10'));
        $this->assertSame(12, $this->policy()->splitDayFor('2026-11'));
        $this->assertSame(1, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    public function test_changing_the_policy_creates_no_anchor(): void
    {
        /*
         * An earlier version pinned the current month here too, carried over
         * from the singleton design where that pin was the only protection.
         * Under effective dating it protects nothing — the policy is dated from
         * next month, so the current month already resolves to its old value.
         */
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        $this->assertSame(0, ProviderBillingInvoiceMonth::query()->count(), 'a policy change anchored a month');
        $this->assertSame(15, $this->policy()->splitDayFor('2026-10'));
    }

    // ---- the history, which is the whole reason this is not a setting --------

    /**
     * The defect the singleton design had, stated as its own case.
     *
     * October was never generated and therefore never anchored. A change made in
     * November must not reach back and redefine it.
     */
    public function test_an_old_unpinned_month_is_not_reinterpreted_by_a_later_policy(): void
    {
        $this->assertSame(0, ProviderBillingInvoiceMonth::query()->where('billing_month', '2026-10')->count());

        // Management changes the split during November; it governs December on.
        $this->duringMonth('2026-11');
        $this->policy()->changeSplitDay(10, $this->admin());

        // Finance opens October for the first time in January.
        $this->assertSame(15, $this->policy()->splitDayFor('2026-10'), 'a closed month was redefined by a later policy');
        $this->assertSame(10, $this->policy()->splitDayFor('2026-12'));

        [$a, $b] = $this->policy()->periodsFor('2026-10');
        $this->assertSame('2026-10-15', $a->end->toDateString());
        $this->assertSame('2026-10-16', $b->start->toDateString());
    }

    public function test_each_month_resolves_the_policy_that_was_effective_for_it(): void
    {
        // default -> 15, then 10 from 2026-11, then 12 from 2027-03.
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());
        $this->duringMonth('2027-02');
        $this->policy()->changeSplitDay(12, $this->admin());

        $this->assertSame(15, $this->policy()->splitDayFor('2026-10'));
        $this->assertSame(10, $this->policy()->splitDayFor('2026-11'));
        // Four months later and still governed by the 2026-11 policy: the
        // resolver takes the latest one effective ON OR BEFORE the month, not
        // the latest one in the table.
        $this->assertSame(10, $this->policy()->splitDayFor('2027-02'));
        $this->assertSame(12, $this->policy()->splitDayFor('2027-03'));
    }

    public function test_a_month_before_every_policy_takes_the_business_default(): void
    {
        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        // 2025 predates the first policy entirely. It is not governed by the
        // oldest one that happens to exist; it is governed by the default.
        $this->assertSame(15, $this->policy()->splitDayFor('2025-06'));
    }

    // ---- an anchored month outranks the policy -------------------------------

    public function test_an_anchored_month_ignores_later_policy_changes(): void
    {
        $this->policy()->lockMonth('2026-09', $this->admin());

        $this->duringMonth('2026-12');
        $this->policy()->changeSplitDay(10, $this->admin());

        $this->assertSame(15, $this->policy()->splitDayFor('2026-09'));
    }

    /**
     * A change is REFUSED when the month it would govern is already fixed.
     *
     * The anchor outranks a policy forever, so writing the row would leave the
     * table describing a boundary that month will never use, while the operator
     * was told the change took effect. Refusing says the true thing.
     */
    public function test_a_change_is_refused_when_next_month_is_already_anchored(): void
    {
        $this->duringMonth('2026-10');
        // November generated early, which fixes it at the split then in force.
        DB::transaction(fn () => $this->policy()->lockMonth('2026-11', $this->admin()));

        try {
            $this->policy()->changeSplitDay(10, $this->admin());
            $this->fail('a policy was written for a month already anchored');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(InvoicePeriodPolicy::ERR_MONTH_ALREADY_ANCHORED, $e->getMessage());
        }

        // Nothing was written, and November still means what the anchor says.
        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
        $this->assertSame(15, $this->policy()->splitDayFor('2026-11'));
    }

    public function test_a_change_is_allowed_when_a_different_month_is_anchored(): void
    {
        // The control for the refusal above: anchoring September says nothing
        // about November, and a blanket refusal would be indistinguishable from
        // the rule working.
        DB::transaction(fn () => $this->policy()->lockMonth('2026-09', $this->admin()));

        $this->duringMonth('2026-10');
        $this->policy()->changeSplitDay(10, $this->admin());

        $this->assertSame(10, $this->policy()->splitDayFor('2026-11'));
    }

    // ---- pinning and locking -------------------------------------------------

    public function test_locking_a_month_creates_its_anchor_once(): void
    {
        $first = DB::transaction(fn () => $this->policy()->lockMonth('2026-09', $this->admin()));
        $second = DB::transaction(fn () => $this->policy()->lockMonth('2026-09', $this->admin()));

        $this->assertSame($first->id, $second->id, 'a second lock created a second anchor');
        $this->assertSame(1, ProviderBillingInvoiceMonth::query()->where('billing_month', '2026-09')->count());
    }

    /*
     * NOT TESTED HERE, AND DELIBERATELY SAID SO: the row lock itself.
     *
     * `lockMonth()` and `changeSplitDay()` both call `lockForUpdate()`, and
     * nothing in this file can prove it. SQLite has no row locks and compiles
     * the clause to NOTHING, so the SQL string cannot be asserted either.
     * Deleting either call leaves every test here green, verified by mutation
     * rather than assumed.
     *
     * A line with no test that can fail is worse than an untested line, because
     * it reads as covered. The real coverage is the two-process MySQL suite,
     * which races a generation against a policy change and asserts the two
     * cannot disagree — the only place the lock's behaviour is observable.
     */

    public function test_the_anchor_records_the_split_the_policy_gave_it(): void
    {
        $this->duringMonth('2026-09');
        $this->policy()->changeSplitDay(10, $this->admin());

        $anchor = DB::transaction(fn () => $this->policy()->lockMonth('2026-10', $this->admin()));

        $this->assertSame(10, $anchor->split_day);
    }

    public function test_an_anchor_takes_the_policy_effective_for_its_month(): void
    {
        /*
         * Anchoring an OLD month must not stamp TODAY's policy onto it. Same
         * defect as the resolver's, one layer down and worse: the anchor is
         * written from the resolution and then outranks it forever, so a wrong
         * answer here is permanent.
         *
         * The clock is moved twice because the assertion is about the gap
         * between "the month being anchored" and "the month it is now". Without
         * that gap the two coincide and the test proves nothing — which is
         * exactly what it did before: the mutation resolving the CURRENT month
         * here left it green.
         */
        $this->duringMonth('2026-11');
        $this->policy()->changeSplitDay(10, $this->admin());

        // December has since arrived, so 10 governs the month it is now.
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00:00'));
        $this->assertSame(10, $this->policy()->splitDayFor(InvoicePeriodPolicy::currentMonth()));

        $anchor = DB::transaction(fn () => $this->policy()->lockMonth('2026-09', $this->admin()));

        $this->assertSame(15, $anchor->split_day, "September was anchored at today's split");
    }

    // ---- refusals ------------------------------------------------------------

    public function test_a_split_day_outside_the_usable_range_is_refused(): void
    {
        // 28 would leave February's period B with no days at all, so the ceiling
        // is the shortest month rather than 31.
        $this->expectException(InvalidArgumentException::class);
        $this->policy()->changeSplitDay(28, $this->admin());
    }

    public function test_a_zero_split_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy()->changeSplitDay(0, $this->admin());
    }

    public function test_a_malformed_month_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy()->splitDayFor('2026-13');
    }

    // ---- helpers -------------------------------------------------------------

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }
}
