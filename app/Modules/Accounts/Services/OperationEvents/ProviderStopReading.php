<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Keeps the fact that a live sync READ a line stopped: `service_stop_observed`.
 *
 * A sync that reads «إيقاف مؤقت» leaves an event only when nothing explains
 * the change (`external_service_state_observed`). A scheduled pause landing
 * is explained, and a line LEVANT already held stopped is no change at all,
 * so in both cases the one fact a later reactivation payment needs — Starlink
 * really had this line stopped, at this time — was kept nowhere (Tech Lead,
 * review of #47). The pause itself says only that the line was SCHEDULED to
 * stop.
 *
 * This is a reading, not a change: no performer, the syncing person as the
 * observer, Starlink's value as `new_value` and no `previous_value`, because
 * LEVANT's column before the sync is not what was observed. One per stop:
 * none is written while the account's latest service-state event already
 * says the line was seen stopped. Any later state operation (a pause, a
 * cancellation, a reactivation, an update) or an observed return means the
 * line may have run again, and the next stopped reading is recorded anew.
 * Called inside the sync's transaction, under the account lock it holds, so
 * two syncs of one line cannot both decide it is news.
 *
 * A suspension reading in between (`ProviderSuspensionReading`) is news too:
 * the line was read suspended, which is no stop anybody made, so the next
 * stop read after it is the one the suspension waits for.
 *
 * One exception, for a stop kept as a SUSPENSION (`stop_cause: suspended`):
 * a line last seen stopped that way and now read paused or ended was stopped
 * by somebody since. That is news, and it was lost while the suspension
 * counted as the same stop seen again — the hold's gap (category lifted, line
 * still suspended) followed by a real pause owed nothing forever (review of
 * #146). No sync writes such a stop any more — a suspension writes no status
 * at all — but one written before that still has to give way to a real stop.
 *
 * And one more, for the order (review of #147): a suspension is cleared only
 * by a stop read fresh, more than the ordering tolerance after it. A stop read
 * sooner — a minute after the suspension — or read long before LEVANT
 * received it (an answer lost and retried, or a read made before the
 * suspension and delivered after it) cannot be ordered after it, and was the
 * stop every later read of the same stop was dropped as: the genuine stop was
 * lost for good. While such a stop is the latest, the first fresh read of a
 * stop somebody made, clearly after the suspension, is news. Once one is
 * kept, the next is the same stop seen again.
 */
final readonly class ProviderStopReading
{
    private const STATE_OPERATIONS = [
        Event::OP_SERVICE_PAUSE,
        Event::OP_SERVICE_PAUSE_CANCELLED,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    private const SOMEBODY_MADE = [Event::STOP_CAUSE_PAUSED, Event::STOP_CAUSE_INACTIVE];

    /**
     * A read is fresh when the browser read the line at most this long before
     * LEVANT received it, and at most FRESH_AHEAD_SECONDS after — the window
     * a «تغيير الباقة» proof is held to (`PlanChangeExecutionService`).
     */
    public const FRESH_BEHIND_SECONDS = ClientOperationTime::MAX_CLOCK_SKEW_SECONDS;

    public const FRESH_AHEAD_SECONDS = 30;

    public function __construct(private StarlinkOperationEventRecorder $recorder) {}

    /**
     * Whether this event says a sync saw the line stopped: a stop it read, or
     * one it found nobody had explained.
     */
    public static function isSeenStop(Event $event): bool
    {
        return $event->operation === Event::OP_SERVICE_STOP_OBSERVED
            || ($event->operation === Event::OP_EXTERNAL_SERVICE_STATE
                && ServiceStatus::canonical($event->new_value) === ServiceStatus::Suspended->value);
    }

    /**
     * A seen stop read as one somebody made — the line paused, or ended (a
     * company «إيقاف» is a DELETE) — on either event that keeps a stop. Not a
     * suspension, and not a stop recorded before 0.22.0 said what it saw.
     */
    public static function isStopSomebodyMade(Event $event): bool
    {
        return self::isSeenStop($event) && in_array(self::causeOf($event), self::SOMEBODY_MADE, true);
    }

    /**
     * Read fresh: the browser's `read_at` within the window of when LEVANT
     * recorded the stop. A stop recorded without one — before this change —
     * or a read delivered late is not.
     */
    public static function isFreshlyRead(Event $event): bool
    {
        $value = is_array($event->details) ? ($event->details['read_at'] ?? null) : null;
        if (! is_string($value) || $value === '') {
            return false;
        }
        try {
            $readAt = CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return false;
        }

        return self::isFresh($readAt, $event->occurred_at);
    }

    /** The stop a suspension waits for: one somebody made, read fresh. */
    public static function clearsSuspension(Event $event): bool
    {
        return self::isStopSomebodyMade($event) && self::isFreshlyRead($event);
    }

    /** `details.read_at` as it is kept: UTC, to the second. */
    public static function readAtText(?CarbonInterface $readAt): ?string
    {
        return $readAt?->toImmutable()->utc()->toIso8601ZuluString();
    }

    private static function isFresh(?CarbonInterface $readAt, CarbonInterface $receivedAt): bool
    {
        return $readAt !== null && $readAt->betweenIncluded(
            $receivedAt->copy()->subSeconds(self::FRESH_BEHIND_SECONDS),
            $receivedAt->copy()->addSeconds(self::FRESH_AHEAD_SECONDS),
        );
    }

    private static function causeOf(Event $event): ?string
    {
        return is_array($event->details) ? ($event->details['stop_cause'] ?? null) : null;
    }

    /**
     * @param  array{service_line_id?:?string,serial_number?:?string,acc_number?:?string}  $identifiers
     * @return Event|null the reading recorded, or null when the stop was already seen
     */
    public function record(
        StarlinkAccount $account,
        User $observer,
        string $syncOperationId,
        array $identifiers = [],
        ?string $extensionVersion = null,
        ?string $correlationId = null,
        ?string $cause = null,
        ?CarbonImmutable $readAt = null,
    ): ?Event {
        // A suspension read in between is news too: after it, only a stop
        // read anew — and a pause above all — says the line stopped again.
        $latest = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $state) => $state->whereIn('operation', self::STATE_OPERATIONS)->whereIn('result', self::EFFECTIVE))
                ->orWhereIn('operation', [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_SERVICE_STOP_OBSERVED, ...Event::SUSPENSION_READINGS]))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'operation', 'new_value', 'details', 'occurred_at']);
        $stoppedSinceSuspension = $latest !== null && self::causeOf($latest) === Event::STOP_CAUSE_SUSPENDED
            && in_array($cause, self::SOMEBODY_MADE, true);
        if ($latest !== null && self::isSeenStop($latest) && ! $stoppedSinceSuspension
            && ! $this->firstOrderedAfterSuspension($account, $latest, $cause, $readAt)) {
            return null;
        }

        return $this->recorder->record(
            eventUuid: (string) Str::uuid(),
            operation: Event::OP_SERVICE_STOP_OBSERVED,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $account,
            observedBy: $observer,
            identifiers: $identifiers,
            newValue: ServiceStatus::Suspended->value,
            extensionVersion: $extensionVersion,
            correlationId: $correlationId,
            details: ['sync_operation_id' => $syncOperationId, 'stop_cause' => $cause, 'read_at' => self::readAtText($readAt)],
        );
    }

    /**
     * This read is the first that can clear the suspension the line stands
     * under: a stop somebody made, read fresh, received more than the ordering
     * tolerance after the suspension — while the stop kept since cannot.
     */
    private function firstOrderedAfterSuspension(StarlinkAccount $account, Event $latest, ?string $cause, ?CarbonImmutable $readAt): bool
    {
        $now = CarbonImmutable::now();
        if (! in_array($cause, self::SOMEBODY_MADE, true) || ! self::isFresh($readAt, $now)) {
            return false;
        }
        $suspension = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', Event::SUSPENSION_READINGS)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'occurred_at']);
        if ($suspension === null) {
            return false;
        }
        // Standing: the line has not come back since it was read suspended.
        $returned = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->where('occurred_at', '>=', $suspension->occurred_at)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $r) => $r->where('operation', Event::OP_SERVICE_REACTIVATE)->whereIn('result', self::EFFECTIVE))
                ->orWhere('operation', Event::OP_EXTERNAL_SERVICE_STATE))
            ->get(['operation', 'new_value'])
            ->contains(fn (Event $e): bool => $e->operation === Event::OP_SERVICE_REACTIVATE
                || ServiceStatus::canonical($e->new_value) === ServiceStatus::Active->value);
        if ($returned) {
            return false;
        }
        $after = $suspension->occurred_at->getTimestamp() + ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS;

        return $now->getTimestamp() > $after
            && ! (self::clearsSuspension($latest) && $latest->occurred_at->getTimestamp() > $after);
    }
}
