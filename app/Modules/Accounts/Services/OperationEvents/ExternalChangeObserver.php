<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\ProviderWritePlan;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Str;

/**
 * A change a live sync just wrote that no recorded operation explains.
 *
 * Somebody paused, reactivated or changed the plan of this line — in
 * Starlink's page with no Extension installed, from a phone, through
 * Starlink's support — and LEVANT only learns of it because a sync read the
 * line afterwards. That is recorded as an OBSERVATION: no performer, because
 * nobody in LEVANT did it, and the person whose sync found it as the
 * observer. Two kinds, and only these transitions:
 *
 *     فعال ↔ إيقاف مؤقت      external_service_state_observed
 *     65 ↔ 130               external_plan_change_observed
 *
 * A first value (nothing before) is not a change anybody made, and a move out
 * of a LEVANT decision such as جاهز للتفعيل is LEVANT's own workflow; neither
 * is recorded here.
 *
 * ## Explained, and therefore not recorded twice
 *
 * A change is explained — and nothing is written — in two ways only.
 *
 *  1. **A correlated operation.** The sync carries a CORRELATION id naming an
 *     operation this same person recorded in the last day, on this same
 *     account, whose effect is this change: a pause explains a stop, a
 *     reactivation a resume, an unclassified update either. A reactivation
 *     FROM STANDBY also explains the plan change it made — the employee chose
 *     the plan — while an ended-line reactivation, which keeps its product,
 *     does not.
 *  2. **A scheduled effect landing.** A pause accepted with `is_immediate`
 *     false stops the line at its `effective_at`, weeks later, and the sync
 *     that finally sees the stop carries no correlation. It is explained only
 *     while that pause is the account's LATEST state operation — a later
 *     `service_pause_cancelled` (Starlink's own Resume), reactivation or
 *     update supersedes it — only from a day before its effective time, and
 *     only for 45 days after it. A scheduled plan change is held to the same
 *     rule: `schedule` true, an `effective_at`, the same product, still the
 *     latest plan operation.
 *
 * Explained is not forgotten: when a sync reads the line stopped — the
 * scheduled stop landing included — `ProviderStopReading` keeps that it was
 * READ stopped (`service_stop_observed`), a reading rather than a change, so
 * a later return can prove the stop really happened.
 *
 * A line read «فعال» is recorded even when the «إيقاف مؤقت» LEVANT held may
 * never have been a stop — a pause still waiting for its date, or cancelled
 * before it (ACC-01). That disagreement between Starlink and LEVANT is worth
 * keeping. What an observation is NOT is proof that money is owed: whether a
 * return may make the supplier pay is decided by one rule,
 * `ReactivationStopEvidence`, never by hiding the observation here.
 *
 * An IMMEDIATE operation never explains anything by standing: it took effect
 * when it was made and its own correlated sync saw it. It used to — any pause
 * or reactivation in the last 45 days explained a later change in its
 * direction — so an old reactivation hid a real external resume weeks later,
 * and an old immediate pause hid an unrelated stop (finding B).
 *
 * Only an operation that succeeded — or was accepted and could not be
 * verified — explains anything. A failed one changed nothing. Events are
 * append-only: supersession is read from their order, never written back.
 *
 * ## Order is OPERATION order, and it must be proven
 *
 * The Extension's outbox can deliver an event days late, and two employees'
 * browsers deliver independently. So order is `occurred_at` — the operation's
 * own time — never arrival. A pause scheduled at 20:00 in browser A and
 * delivered at 22:00 stays EARLIER than a cancellation made at 20:10 in
 * browser B and recorded at once; by arrival it would have come last and
 * outlived the cancellation that ended it.
 *
 * Only an event whose time LEVANT trusts (`occurred_at_source = client`,
 * ClientOperationTime) may explain anything, correlated or scheduled. And a
 * scheduled pause explains its stop only when it is PROVABLY the latest state
 * operation: no other effective one sits at or after it, or less than
 * ORDERING_TOLERANCE before it — two trusted clocks may each be off by
 * ClientOperationTime::MAX_CLOCK_SKEW_SECONDS, and an untrusted event's
 * receipt time is only an upper bound on when it happened. Whatever cannot be
 * ordered with certainty is recorded as an observation: an extra observation
 * is a question on the page, while a wrongly hidden change is invisible.
 *
 * The correlation is not a way to hide a change: it matches only an event the
 * same person recorded ON THIS ACCOUNT, and that event is itself on the page,
 * under this account, with their name. An operation that resolved to no
 * account explains nothing — it used to explain a change on ANY account for a
 * day, so one identifier-less report could silence every observation its
 * author's syncs made (security review, 2026-09-27).
 */
final readonly class ExternalChangeObserver
{
    public const CORRELATION_WINDOW_HOURS = 24;

    /** How long after a scheduled effect's own date a sync may still find it. */
    public const AFTER_EFFECT_DAYS = 45;

    /** A stop seen this long before its scheduled time is still that stop (timezones, provider lag). */
    public const EARLY_EFFECT_HOURS = 24;

    /** How far back a scheduled operation is looked for: one billing cycle ahead, plus the window after it. */
    public const LOOKBACK_DAYS = 90;

    /** Two operations closer than this cannot be ordered: each trusted clock may be off by the allowed skew. */
    public const ORDERING_TOLERANCE_SECONDS = 2 * ClientOperationTime::MAX_CLOCK_SKEW_SECONDS;

    /** Operations a correlation may name, for each kind of change. */
    private const CORRELATED = [
        Event::OP_EXTERNAL_SERVICE_STATE => [Event::OP_SERVICE_PAUSE, Event::OP_SERVICE_REACTIVATE, Event::OP_SUBSCRIPTION_UPDATE],
        Event::OP_EXTERNAL_PLAN_CHANGE => [Event::OP_SERVICE_PLAN_CHANGE, Event::OP_SUBSCRIPTION_UPDATE, Event::OP_SERVICE_REACTIVATE],
    ];

    /** The operations that decide what a line's service state is heading for; the latest one wins. */
    private const STATE_OPERATIONS = [
        Event::OP_SERVICE_PAUSE,
        Event::OP_SERVICE_PAUSE_CANCELLED,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    /** The operations that decide which product a line is heading for; the latest one wins. */
    private const PLAN_OPERATIONS = [
        Event::OP_SERVICE_PLAN_CHANGE,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    public function __construct(private StarlinkOperationEventRecorder $recorder) {}

    /**
     * `$stopCause` is what a stopped line was read as (paused, suspended,
     * inactive; null for any other read), kept on an observed stop as
     * `details.stop_cause` — never on a plan observation of the same read: this
     * observation is then the only event of that stop (`ProviderStopReading`
     * records none over it), and a billing hold is cleared only by a stop
     * somebody made (review of #146). `$readAt` is when the browser says it
     * read the line, kept beside it as `details.read_at`: a suspension is
     * cleared only by a stop read fresh (`ProviderStopReading::isFreshlyRead`;
     * review of #147).
     *
     * @param  array{service_line_id?:?string,serial_number?:?string,acc_number?:?string}  $identifiers
     * @return list<Event> the observations recorded
     */
    public function observe(
        StarlinkAccount $account,
        ProviderWritePlan $plan,
        User $actor,
        ?string $correlationId,
        string $syncOperationId,
        array $identifiers = [],
        ?string $productId = null,
        ?string $extensionVersion = null,
        ?string $stopCause = null,
        ?CarbonImmutable $readAt = null,
    ): array {
        $recorded = [];
        foreach ($this->changes($plan) as [$kind, $from, $to]) {
            if ($this->correlated($kind, $to, $account, $actor, $correlationId)
                || $this->scheduled($kind, $to, $account, $productId)) {
                continue;
            }

            $recorded[] = $this->recorder->record(
                eventUuid: (string) Str::uuid(),
                operation: $kind,
                source: Event::SOURCE_PROVIDER_SYNC,
                result: Event::RESULT_OBSERVED,
                account: $account,
                observedBy: $actor,
                identifiers: $identifiers,
                previousValue: $from,
                newValue: $to,
                productId: $kind === Event::OP_EXTERNAL_PLAN_CHANGE ? $productId : null,
                extensionVersion: $extensionVersion,
                correlationId: $correlationId,
                details: [
                    'sync_operation_id' => $syncOperationId,
                    'stop_cause' => $kind === Event::OP_EXTERNAL_SERVICE_STATE ? $stopCause : null,
                    'read_at' => $kind === Event::OP_EXTERNAL_SERVICE_STATE && $stopCause !== null ? ProviderStopReading::readAtText($readAt) : null,
                ],
            );
        }

        return $recorded;
    }

    /** @return list<array{string,string,string}> kind, from, to */
    private function changes(ProviderWritePlan $plan): array
    {
        $out = [];

        $status = $plan->changes['service_status'] ?? null;
        if ($status !== null) {
            $from = ServiceStatus::canonical(is_string($status['from']) ? $status['from'] : null);
            $to = ServiceStatus::canonical(is_string($status['to']) ? $status['to'] : null);
            $pair = [ServiceStatus::Active->value, ServiceStatus::Suspended->value];
            if ($from !== null && $to !== null && $from !== $to && in_array($from, $pair, true) && in_array($to, $pair, true)) {
                $out[] = [Event::OP_EXTERNAL_SERVICE_STATE, $from, $to];
            }
        }

        $value = $plan->changes['financial_value_amount'] ?? null;
        if ($value !== null) {
            $pair = [ProviderPlanValue::ONE_HUNDRED_GB, ProviderPlanValue::UNLIMITED];
            $from = $value['from'];
            $to = $value['to'];
            if ($from !== $to && in_array($from, $pair, true) && in_array($to, $pair, true)) {
                $out[] = [Event::OP_EXTERNAL_PLAN_CHANGE, (string) $from, (string) $to];
            }
        }

        return $out;
    }

    /** Operation 1: this person's correlated operation on this account, in the last day, with this effect. */
    private function correlated(string $kind, string $to, StarlinkAccount $account, User $actor, ?string $correlationId): bool
    {
        if ($correlationId === null) {
            return false;
        }

        $events = Event::query()
            ->where('correlation_id', strtolower($correlationId))
            ->where('performed_by_user_id', $actor->getKey())
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', self::CORRELATED[$kind])
            ->whereIn('result', self::EFFECTIVE)
            // A time LEVANT cannot vouch for cannot place the operation in the window.
            ->where('occurred_at_source', Event::TIME_CLIENT)
            ->where('occurred_at', '>=', CarbonImmutable::now()->subHours(self::CORRELATION_WINDOW_HOURS))
            ->get(['operation', 'details']);

        foreach ($events as $event) {
            if ($this->produces($event, $kind, $to)) {
                return true;
            }
        }

        return false;
    }

    /** Whether this operation's own effect is this change. */
    private function produces(Event $event, string $kind, string $to): bool
    {
        if ($event->operation === Event::OP_SUBSCRIPTION_UPDATE) {
            return true;
        }

        if ($kind === Event::OP_EXTERNAL_SERVICE_STATE) {
            return match ($event->operation) {
                Event::OP_SERVICE_PAUSE => $to === ServiceStatus::Suspended->value,
                Event::OP_SERVICE_REACTIVATE => $to === ServiceStatus::Active->value,
                default => false,
            };
        }

        return match ($event->operation) {
            Event::OP_SERVICE_PLAN_CHANGE => true,
            // The plan a Standby reactivation lands is the one the employee
            // chose; an ended line comes back on the product it already had,
            // so a plan difference there is LEVANT's, not the operation's.
            Event::OP_SERVICE_REACTIVATE => ($this->detailsOf($event)['reactivation_path'] ?? null) === Event::PATH_STANDBY,
            default => false,
        };
    }

    /** Operation 2: a scheduled effect landing, while nothing later — or unorderable — superseded it. */
    private function scheduled(string $kind, string $to, StarlinkAccount $account, ?string $productId): bool
    {
        $now = CarbonImmutable::now();
        $operations = $kind === Event::OP_EXTERNAL_SERVICE_STATE ? self::STATE_OPERATIONS : self::PLAN_OPERATIONS;

        // Latest by OPERATION time, not by arrival: a delayed delivery does not move an event.
        $latest = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', $operations)
            ->whereIn('result', self::EFFECTIVE)
            ->where('occurred_at', '>=', $now->subDays(self::LOOKBACK_DAYS))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'operation', 'details', 'product_id', 'occurred_at', 'occurred_at_source']);

        if ($latest === null || $latest->occurred_at_source !== Event::TIME_CLIENT) {
            return false;
        }

        // Latest must be PROVEN: nothing else close enough that a clock could have swapped them.
        $contested = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', $operations)
            ->whereIn('result', self::EFFECTIVE)
            ->whereKeyNot($latest->getKey())
            ->where('occurred_at', '>', $latest->occurred_at->copy()->subSeconds(self::ORDERING_TOLERANCE_SECONDS))
            ->exists();
        if ($contested) {
            return false;
        }
        $details = $this->detailsOf($latest);

        $scheduled = $kind === Event::OP_EXTERNAL_SERVICE_STATE
            ? $latest->operation === Event::OP_SERVICE_PAUSE
                && ($details['is_immediate'] ?? null) === false
                && $to === ServiceStatus::Suspended->value
            : $latest->operation === Event::OP_SERVICE_PLAN_CHANGE
                && ($details['schedule'] ?? null) === true
                && $productId !== null && $latest->product_id === $productId;

        $effectiveAt = $this->instant($details['effective_at'] ?? null);
        if (! $scheduled || $effectiveAt === null) {
            return false;
        }

        return $now->greaterThanOrEqualTo($effectiveAt->subHours(self::EARLY_EFFECT_HOURS))
            && $now->lessThanOrEqualTo($effectiveAt->addDays(self::AFTER_EFFECT_DAYS));
    }

    /** @return array<string,mixed> */
    private function detailsOf(Event $event): array
    {
        return is_array($event->details) ? $event->details : [];
    }

    private function instant(mixed $value): ?CarbonImmutable
    {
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
