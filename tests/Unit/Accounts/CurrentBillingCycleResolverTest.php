<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\ProviderBilling\CurrentBillingCycleResolver;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\BillingPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which billing cycle a supplier payment is FOR, read from the provider.
 *
 * ## Why this replaced the payment-attempt walk
 *
 * The previous rule inferred the cycle from the account's failed payment
 * attempts — the oldest failure after the last success. Direct read-only
 * inspection of real Starlink accounts established that the cycle and the
 * attempt history are different concepts and that the provider publishes the
 * cycle directly:
 *
 * - a reactivation on 13 September RESUMED the cycle anchored 28 August; the
 *   provider's own invoice PDF proved the service period 13 -> 28 September. It
 *   did not open a September cycle, which the attempt walk had no way to know.
 * - a terminated account kept publishing a rolling `previousDueDate` a year
 *   past the end of real billing, with `nextDueDate` null.
 *
 * So `previousDueDate` alone proves nothing and `nextDueDate` is what separates
 * a live cycle from a rolling ghost.
 *
 * ## The five conditions, and nothing else
 *
 *     the echoed ACC matches the ACC being captured
 *     previousDueDate is a readable calendar date
 *     nextDueDate is a readable calendar date
 *     nextDueDate > previousDueDate
 *
 * `status` is not read: its enum is not understood, so a rule built on it would
 * be a guess wearing a number. `billingDayOfMonth` and `subscriptionNumber` are
 * diagnostic only and can never make an otherwise valid cycle unresolved —
 * `subscriptionNumber` in particular has always equalled the ACC, so treating a
 * disagreement as a refusal would dress one signal up as two.
 *
 * Everything else is unresolved, and unresolved is an ordinary outcome that
 * never blocks the money.
 */
final class CurrentBillingCycleResolverTest extends TestCase
{
    private const ACC = 'ACC-DF-12985940-93382-59';

    private function resolver(): CurrentBillingCycleResolver
    {
        return new CurrentBillingCycleResolver;
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function evidence(array $overrides = []): array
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
     * Two classes still name the state of ONE column, and they must agree.
     *
     * `BillingPeriod` is the withdrawn payment-attempt vocabulary, kept because
     * its REASON codes are live on production rows that are never rewritten.
     * `BillingCycle` is what every new reader compares against. Both define
     * `resolved` / `unresolved` for `billing_period_state`, and
     * `RepairSeptember2026ProviderBillingCommand` still WRITES the column
     * through the old one.
     *
     * So a rename on either side would have the repair command writing a state
     * the review queue, the ledger and the correction guards do not recognise
     * — a row that is neither in review nor readable as resolved. Nothing
     * enforced the agreement; this does, and it costs two assertions.
     */
    public function test_the_two_state_vocabularies_have_not_drifted(): void
    {
        $this->assertSame(BillingPeriod::RESOLVED, BillingCycle::RESOLVED);
        $this->assertSame(BillingPeriod::UNRESOLVED, BillingCycle::UNRESOLVED);
    }

    public function test_a_healthy_cycle_resolves_to_its_start(): void
    {
        $cycle = $this->resolver()->resolve($this->evidence(), self::ACC);

        $this->assertTrue($cycle->isResolved());
        $this->assertSame('2026-08', $cycle->month);
        $this->assertSame('2026-08-28', $cycle->startsOn?->toDateString());
        $this->assertSame('2026-09-28', $cycle->nextBoundaryOn?->toDateString());
        $this->assertNull($cycle->reason);
    }

    /**
     * The foundational business fact, from `ACC-DF-12985940-93382-59`.
     *
     * The reactivation happened on 13 September and created an Order invoice due
     * 13 September, and the cycle it resumed still started on 28 August. The
     * operation date and the invoice date are both evidence and neither decides
     * the month.
     */
    public function test_a_reactivation_resumes_the_cycle_it_happened_inside(): void
    {
        $cycle = $this->resolver()->resolve($this->evidence(), self::ACC);

        $this->assertSame('2026-08', $cycle->month);
        $this->assertSame('2026-08-28', $cycle->startsOn?->toDateString());
    }

    /** From the genuinely new activation `ACC-DF-16020911-11711-27`. */
    public function test_a_new_activation_opens_its_own_cycle(): void
    {
        $cycle = $this->resolver()->resolve($this->evidence([
            'customerAccountId' => 'ACC-DF-16020911-11711-27',
            'subscriptionNumber' => 'ACC-DF-16020911-11711-27',
            'previousDueDate' => '2026-09-13T00:00:00',
            'nextDueDate' => '2026-10-13T00:00:00',
            'billingDayOfMonth' => 13,
        ]), 'ACC-DF-16020911-11711-27');

        $this->assertTrue($cycle->isResolved());
        $this->assertSame('2026-09', $cycle->month);
        $this->assertSame('2026-09-13', $cycle->startsOn?->toDateString());
    }

    /**
     * The terminated account `ACC-6762176-14515-16`.
     *
     * Its `previousDueDate` kept rolling a year past the end of real billing, so
     * a rule that read it alone would have filed money under a cycle that does
     * not exist. `nextDueDate` being null is the whole guard.
     */
    public function test_a_rolling_previous_date_with_no_boundary_is_not_a_cycle(): void
    {
        $cycle = $this->resolver()->resolve($this->evidence([
            'previousDueDate' => '2026-08-14T00:00:00',
            'nextDueDate' => null,
        ]), self::ACC);

        $this->assertFalse($cycle->isResolved());
        $this->assertSame(BillingCycle::REASON_NOT_CURRENT, $cycle->reason);
        $this->assertNull($cycle->month);
        $this->assertNull($cycle->startsOn);
    }

    public function test_a_missing_boundary_key_is_refused_like_a_null_one(): void
    {
        $evidence = $this->evidence();
        unset($evidence['nextDueDate']);

        $cycle = $this->resolver()->resolve($evidence, self::ACC);

        $this->assertSame(BillingCycle::REASON_NOT_CURRENT, $cycle->reason);
    }

    /**
     * Every account in a billing group was observed sharing the SAME cycle
     * dates, so a wrong-account response is plausible by date and has to be
     * refused on identity instead.
     */
    public function test_another_accounts_response_is_refused_even_with_identical_dates(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['customerAccountId' => 'ACC-DF-99999999-11111-11']),
            self::ACC,
        );

        $this->assertFalse($cycle->isResolved());
        $this->assertSame(BillingCycle::REASON_ACCOUNT_MISMATCH, $cycle->reason);
    }

    public function test_the_identity_check_ignores_surrounding_whitespace(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['customerAccountId' => '  '.self::ACC.' ']),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
    }

    /** ACCs are case-stable provider identifiers; a different case is a different string. */
    public function test_the_identity_check_is_case_sensitive(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['customerAccountId' => strtolower(self::ACC)]),
            self::ACC,
        );

        $this->assertSame(BillingCycle::REASON_ACCOUNT_MISMATCH, $cycle->reason);
    }

    public function test_a_missing_echoed_account_is_a_mismatch_not_a_pass(): void
    {
        $evidence = $this->evidence();
        unset($evidence['customerAccountId']);

        $cycle = $this->resolver()->resolve($evidence, self::ACC);

        $this->assertSame(BillingCycle::REASON_ACCOUNT_MISMATCH, $cycle->reason);
    }

    public function test_no_evidence_at_all_is_named_as_absent(): void
    {
        $this->assertSame(
            BillingCycle::REASON_EVIDENCE_ABSENT,
            $this->resolver()->resolve(null, self::ACC)->reason,
        );
        $this->assertSame(
            BillingCycle::REASON_EVIDENCE_ABSENT,
            $this->resolver()->resolve([], self::ACC)->reason,
        );
        $this->assertSame(
            BillingCycle::REASON_EVIDENCE_ABSENT,
            $this->resolver()->resolve('a string', self::ACC)->reason,
        );
    }

    #[DataProvider('backwardsCycles')]
    public function test_a_boundary_at_or_before_the_start_is_not_a_cycle(string $previous, string $next): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['previousDueDate' => $previous, 'nextDueDate' => $next]),
            self::ACC,
        );

        $this->assertFalse($cycle->isResolved());
        $this->assertSame(BillingCycle::REASON_DATES_INVALID, $cycle->reason);
    }

    /** @return array<string,array{string,string}> */
    public static function backwardsCycles(): array
    {
        return [
            'equal' => ['2026-08-28T00:00:00', '2026-08-28T00:00:00'],
            'reversed' => ['2026-09-28T00:00:00', '2026-08-28T00:00:00'],
            'one day back' => ['2026-08-28T00:00:00', '2026-08-27T00:00:00'],
        ];
    }

    /**
     * `createFromFormat('Y-m-d', '2026-02-31')` silently yields 3 March.
     *
     * Without a round-trip check a cycle that cannot exist resolves confidently,
     * which is the precise shape of defect this whole workstream exists to stop.
     */
    #[DataProvider('unreadableDates')]
    public function test_an_unreadable_start_date_resolves_nothing(mixed $raw): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['previousDueDate' => $raw]),
            self::ACC,
        );

        $this->assertFalse($cycle->isResolved());
        $this->assertSame(BillingCycle::REASON_DATES_UNREADABLE, $cycle->reason);
    }

    /** @return array<string,array{mixed}> */
    public static function unreadableDates(): array
    {
        return [
            'february 31st' => ['2026-02-31T00:00:00'],
            'month thirteen' => ['2026-13-01T00:00:00'],
            'day zero' => ['2026-08-00T00:00:00'],
            'not a date' => ['not-a-date'],
            'empty' => [''],
            'null' => [null],
            'a number' => [20260828],
            'month only' => ['2026-08'],
            'slashes' => ['28/08/2026'],
        ];
    }

    /** The boundary is parsed by the same reader, so it refuses the same shapes. */
    public function test_an_impossible_boundary_date_resolves_nothing(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['nextDueDate' => '2026-02-31T00:00:00']),
            self::ACC,
        );

        $this->assertSame(BillingCycle::REASON_DATES_UNREADABLE, $cycle->reason);
    }

    /** The provider may send a bare calendar date; it is the same fact. */
    public function test_a_bare_calendar_date_reads_identically(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['previousDueDate' => '2026-08-28', 'nextDueDate' => '2026-09-28']),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
        $this->assertSame('2026-08-28', $cycle->startsOn?->toDateString());
    }

    /**
     * A provider midnight must not become the previous day.
     *
     * `config/app.php` defaults `APP_TIMEZONE` to UTC, so a naive parse happens
     * to be right today — because of an environment variable rather than because
     * of the code. The date is constructed explicitly so the answer does not
     * depend on a setting nobody reviewing a billing change would think to check.
     */
    public function test_the_answer_does_not_depend_on_the_application_timezone(): void
    {
        $original = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati');

        try {
            $cycle = $this->resolver()->resolve($this->evidence(), self::ACC);
            $this->assertSame('2026-08-28', $cycle->startsOn?->toDateString());
            $this->assertSame('2026-08', $cycle->month);
        } finally {
            date_default_timezone_set($original);
        }
    }

    /**
     * The ceiling guards a COMPOSITION from month + day, which this no longer
     * does. A provider that publishes a cycle starting on the 29th is stating
     * its own cycle, not failing a validation.
     */
    public function test_a_cycle_starting_after_the_28th_is_accepted(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['previousDueDate' => '2026-08-31', 'nextDueDate' => '2026-09-30']),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
        $this->assertSame('2026-08-31', $cycle->startsOn?->toDateString());
    }

    /** Diagnostic only. A disagreement is not a sixth validity rule. */
    public function test_a_disagreeing_billing_day_never_invalidates_a_cycle(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['billingDayOfMonth' => 7]),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
        $this->assertSame('2026-08-28', $cycle->startsOn?->toDateString());
    }

    /**
     * `subscriptionNumber` has always equalled `customerAccountId`, so it is one
     * signal and not two. Refusing on a disagreement would add an unapproved
     * sixth condition and claim a defence in depth that does not exist.
     */
    public function test_a_disagreeing_subscription_number_never_invalidates_a_cycle(): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['subscriptionNumber' => 'ACC-SOMETHING-ELSE']),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
    }

    /** The enum is not understood, so nothing may be built on it. */
    #[DataProvider('everyStatus')]
    public function test_the_provider_status_decides_nothing(mixed $status): void
    {
        $cycle = $this->resolver()->resolve(
            $this->evidence(['status' => $status]),
            self::ACC,
        );

        $this->assertTrue($cycle->isResolved());
    }

    /** @return array<string,array{mixed}> */
    public static function everyStatus(): array
    {
        return ['active' => [1], 'suspended' => [3], 'unknown' => [99], 'absent' => [null]];
    }

    /** A resolved cycle records that the provider decided it; an unresolved one claims nothing. */
    public function test_the_provenance_of_the_answer_is_recorded(): void
    {
        $this->assertSame(
            BillingCycle::SOURCE_PROVIDER_CYCLE,
            $this->resolver()->resolve($this->evidence(), self::ACC)->source,
        );
        $this->assertNull(
            $this->resolver()->resolve(null, self::ACC)->source,
        );
    }

    /** Every reason has to survive `billing_period_reason`, which is `varchar(48)`. */
    public function test_every_reason_fits_the_column(): void
    {
        foreach (BillingCycle::REASONS as $reason) {
            $this->assertLessThanOrEqual(48, strlen($reason), $reason.' would be truncated');
        }
    }

    /** The month is always `Y-m` of the start date — one fact, never two answers. */
    public function test_the_month_is_always_the_months_of_the_start_date(): void
    {
        foreach (['2026-01-01', '2026-12-31', '2027-02-28'] as $start) {
            $cycle = $this->resolver()->resolve(
                $this->evidence([
                    'previousDueDate' => $start,
                    'nextDueDate' => '2099-01-01',
                ]),
                self::ACC,
            );

            $this->assertSame(substr($start, 0, 7), $cycle->month);
        }
    }
}
