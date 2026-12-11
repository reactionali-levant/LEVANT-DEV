<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ExternalChangeObserver;
use App\Modules\Accounts\Services\OperationEvents\ProviderStopReading;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Whether the line was STOPPED before an observed return — the one rule that
 * lets an observation owe the supplier money.
 *
 * An observed return is a live sync reading «فعال» where LEVANT held
 * «إيقاف مؤقت», with no LEVANT reactivation behind it. That «إيقاف مؤقت» is
 * often LEVANT's own record — a stop request marked done, the workbook — and
 * it is accepted as the stop only while the line's events do not contradict
 * it. Two do:
 *
 *  - a pause Starlink accepted for LATER (`is_immediate` false): the line was
 *    running when it was scheduled, and stops only at its `effective_at`;
 *  - a cancellation of one (`service_pause_cancelled`, Starlink's Resume): the
 *    line was running, and a stop was called off.
 *
 * Either says the stop LEVANT recorded may be one that had not happened yet,
 * or never did (ACC-01). Such an event counts when it came after the line last
 * came back — a scheduled pause still pending at the return counts whenever it
 * was made. From the latest one on, a payment needs AFFIRMATIVE evidence that
 * the line stopped after it, and after the line last came back: a live sync
 * that READ it stopped — `service_stop_observed` (`ProviderStopReading`), or
 * an unexplained `external_service_state_observed` to «إيقاف مؤقت».
 *
 * Nothing else turns the doubt back into money (Tech Lead, review of #47):
 *
 *  - not a scheduled pause whose `effective_at` has passed, with or without a
 *    known cancellation — it says the line was SCHEDULED to stop; a
 *    cancellation by phone or support never reaches LEVANT;
 *  - not a pause sent as immediate — `is_immediate` is what the page ASKED
 *    for, and no immediate pause has ever been captured; when it took effect,
 *    the sync after it reads the line stopped, and that reading is the proof;
 *  - not a Resume after a seen stop — the proven Resume cancels a stop that
 *    has not happened; after one that did, the evidence contradicts itself.
 *
 * Only an order LEVANT can prove counts: the reading must come later than the
 * doubt, and than the last return, by more than ORDERING_TOLERANCE. A time
 * LEVANT does not trust is an upper bound — the event happened no later — so
 * it can raise a doubt, and a return at such a time spends nothing.
 * UNCERTAIN evidence never creates a payment.
 *
 * A suspension is a doubt of its own. A sync that read the line held over an
 * unpaid bill (`service_billing_suspension_observed`; team lead, 2026-11-14),
 * or suspended for a reason it could not confirm
 * (`service_suspension_unconfirmed_observed`; owner, 2026-11-15), kept
 * LEVANT's status, and the return after it is most likely Starlink lifting
 * its own suspension — a bill paid, a check passed. Whether the supplier owes
 * anything for that is not decided, so it creates nothing. Only a stop READ
 * as one somebody made after the suspension clears it — the line paused, or
 * ended (a company «إيقاف» is a DELETE that ends the line; `stop_cause`
 * paused or inactive), on whichever event kept it: a stop reading, or the
 * outside observation a sync writes when LEVANT held «فعال» through the
 * suspension (review of #146 — only the reading counted, so a real stop after
 * a hold owed nothing). A stop kept without a cause, or as a suspension, is
 * not: either may be the suspension itself. Nor is a stop read long before
 * LEVANT received it (`ProviderStopReading::isFreshlyRead`): its time is
 * LEVANT's receipt, and a read made a minute after the suspension — or before
 * it — and delivered ten minutes later would otherwise look ordered after it
 * (review of #147).
 *
 * This decides eligibility and nothing else. The observation is recorded
 * either way — it is what Starlink and LEVANT disagreed about — and the audit
 * row says why nothing was owed.
 */
final readonly class ReactivationStopEvidence
{
    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    private const TOLERANCE = ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS;

    /**
     * The latest doubt — a scheduled pause, a cancellation or a suspension —
     * that no qualifying seen stop came after: the reason `$return` owes
     * nothing, or null when the stop stands.
     */
    public function doubtFor(Event $return): ?Event
    {
        $events = Event::query()
            ->where('starlink_account_id', $return->starlink_account_id)
            ->whereKeyNot($return->getKey())
            ->where('occurred_at', '<=', $return->occurred_at)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $state) => $state
                    ->whereIn('operation', [Event::OP_SERVICE_PAUSE, Event::OP_SERVICE_PAUSE_CANCELLED, Event::OP_SERVICE_REACTIVATE])
                    ->whereIn('result', self::EFFECTIVE))
                ->orWhereIn('operation', [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_SERVICE_STOP_OBSERVED, ...Event::SUSPENSION_READINGS]))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get(['id', 'operation', 'result', 'new_value', 'details', 'occurred_at', 'occurred_at_source']);

        $lastReturn = $events
            ->filter(fn (Event $e): bool => $this->isReturn($e) && $this->isOrdered($e))
            ->max(fn (Event $e): int => $e->occurred_at->getTimestamp());

        $doubts = $events->filter(fn (Event $e): bool => $this->isDoubt($e, $lastReturn, $return->occurred_at));
        // Each doubt needs its own stop after it AND after the line last came
        // back; the latest one standing is the reason given.
        $standing = $doubts->reject(fn (Event $doubt): bool => $this->clearedAfter($events, $doubt, $lastReturn));

        return $standing->isEmpty() ? null : $standing->last();
    }

    /**
     * Seen stopped after the doubt and after the last return. A suspension
     * needs a stop somebody made (paused or ended), read fresh — when LEVANT
     * received it, not minutes before (review of #147); any other doubt, any
     * seen stop.
     *
     * @param  Collection<int,Event>  $events
     */
    private function clearedAfter(Collection $events, Event $doubt, ?int $lastReturn): bool
    {
        $after = max($doubt->occurred_at->getTimestamp(), $lastReturn ?? PHP_INT_MIN) + self::TOLERANCE;
        $suspension = in_array($doubt->operation, Event::SUSPENSION_READINGS, true);

        return $events->contains(fn (Event $e): bool => $e->occurred_at->getTimestamp() > $after && ($suspension
            ? ProviderStopReading::clearsSuspension($e)
            : ProviderStopReading::isSeenStop($e)));
    }

    private function isReturn(Event $event): bool
    {
        return $event->operation === Event::OP_SERVICE_REACTIVATE
            || ($event->operation === Event::OP_EXTERNAL_SERVICE_STATE
                && ServiceStatus::canonical($event->new_value) === ServiceStatus::Active->value);
    }

    /** A scheduled pause, a cancellation or a suspension after the line last came back — or a pause still pending at the return. */
    private function isDoubt(Event $event, ?int $lastReturn, CarbonInterface $returnAt): bool
    {
        $doubt = $event->operation === Event::OP_SERVICE_PAUSE_CANCELLED
            || in_array($event->operation, Event::SUSPENSION_READINGS, true)
            || $this->isScheduledPause($event);
        if (! $doubt) {
            return false;
        }
        if ($lastReturn === null || $event->occurred_at->getTimestamp() > $lastReturn - self::TOLERANCE) {
            return true;
        }
        $effectiveAt = $this->isScheduledPause($event) ? $this->effectiveAt($event) : null;

        return $effectiveAt !== null && $effectiveAt->greaterThan($returnAt);
    }

    /**
     * The «إيقاف مؤقت» this return comes back from is one LEVANT wrote ITSELF
     * when a provider service-end date passed (owner, 2026-11-20;
     * ProviderServiceScheduleService::markDue), and no read has seen the line
     * stopped since. A date is not a stop: a Resume made where no extension
     * saw it (the Starlink app, support) leaves the line running, and the
     * next sync's «فعال» is then no return at all. Like every doubt here, only
     * a stop READ after it clears it.
     */
    public function appliedByDateUnread(Event $return): bool
    {
        $appliedAt = ProviderServiceSchedule::query()
            ->where('starlink_account_id', $return->starlink_account_id)
            ->value('status_applied_at');
        if ($appliedAt === null) {
            return false;
        }
        $applied = CarbonImmutable::parse($appliedAt, 'UTC');
        if ($applied->greaterThan($return->occurred_at)) {
            return false;
        }
        $after = $applied->getTimestamp() + self::TOLERANCE;

        return ! Event::query()
            ->where('starlink_account_id', $return->starlink_account_id)
            ->whereKeyNot($return->getKey())
            ->where('occurred_at', '<=', $return->occurred_at)
            ->whereIn('operation', [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_SERVICE_STOP_OBSERVED])
            ->get(['id', 'operation', 'new_value', 'details', 'occurred_at'])
            ->contains(fn (Event $e): bool => $e->occurred_at->getTimestamp() > $after && ProviderStopReading::isSeenStop($e));
    }

    /** LEVANT's own clock, or a client clock it trusts: a time it can order by. */
    private function isOrdered(Event $event): bool
    {
        return in_array($event->occurred_at_source, [Event::TIME_CLIENT, Event::TIME_SERVER], true);
    }

    /** A pause Starlink accepted to take effect later — the observer's own test for one. */
    private function isScheduledPause(Event $event): bool
    {
        return $event->operation === Event::OP_SERVICE_PAUSE
            && (is_array($event->details) ? ($event->details['is_immediate'] ?? null) : null) === false;
    }

    private function effectiveAt(Event $event): ?CarbonImmutable
    {
        $value = is_array($event->details) ? ($event->details['effective_at'] ?? null) : null;
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
