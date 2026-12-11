<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\ValueObjects\ProviderSuspension;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Keeps the fact that a live sync READ a line suspended without being paused:
 * `service_billing_suspension_observed` for a hold over an unpaid bill,
 * `service_suspension_unconfirmed_observed` for a suspension LEVANT could not
 * confirm the reason of (`ProviderSuspension`).
 *
 * A suspension writes no status — LEVANT keeps what it held (team lead,
 * 2026-11-14; owner, 2026-11-15) — so without this nothing would remain to say
 * Starlink had the line suspended. And something must: a later return that
 * nobody in LEVANT made is otherwise read as a reactivation the supplier owes
 * for, when what happened is that Starlink lifted its own suspension — a bill
 * paid, a check passed — a policy nobody has decided (`ReactivationStopEvidence`
 * treats either reading as a doubt only a later stop somebody made — paused or
 * ended — clears).
 *
 * Like `ProviderStopReading`, a reading and not a change: no performer, the
 * syncing person as the observer, one per suspension. A billing reading is not
 * written while the account's latest state event is already one; an
 * unconfirmed reading is not written while it is either — the gap where
 * Starlink lifted the billing category before it restored the line is the
 * same hold, not a second suspension. A billing reading after an unconfirmed
 * one is news: the reason is known now. Called inside the sync's transaction,
 * under the account lock it holds, so two syncs of one line cannot both decide
 * it is news.
 */
final readonly class ProviderSuspensionReading
{
    private const STATE_OPERATIONS = [
        Event::OP_SERVICE_PAUSE,
        Event::OP_SERVICE_PAUSE_CANCELLED,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    public function __construct(private StarlinkOperationEventRecorder $recorder) {}

    /**
     * @param  array{service_line_id?:?string,serial_number?:?string,acc_number?:?string}  $identifiers
     * @return Event|null the reading recorded, or null when this suspension was already seen
     */
    public function record(
        StarlinkAccount $account,
        User $observer,
        string $syncOperationId,
        ProviderSuspension $suspension,
        array $identifiers = [],
        ?string $extensionVersion = null,
        ?string $correlationId = null,
    ): ?Event {
        $latest = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $state) => $state->whereIn('operation', self::STATE_OPERATIONS)->whereIn('result', self::EFFECTIVE))
                ->orWhereIn('operation', [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_SERVICE_STOP_OBSERVED, ...Event::SUSPENSION_READINGS]))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'operation']);
        $operation = $suspension->isBilling()
            ? Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED
            : Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED;
        $seen = $suspension->isBilling() ? [Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED] : Event::SUSPENSION_READINGS;
        if ($latest !== null && in_array($latest->operation, $seen, true)) {
            return null;
        }

        return $this->recorder->record(
            eventUuid: (string) Str::uuid(),
            operation: $operation,
            source: Event::SOURCE_PROVIDER_SYNC,
            result: Event::RESULT_OBSERVED,
            account: $account,
            observedBy: $observer,
            identifiers: $identifiers,
            extensionVersion: $extensionVersion,
            correlationId: $correlationId,
            details: [
                'sync_operation_id' => $syncOperationId,
                'suspension_evidence' => $suspension->evidence,
                'suspension_categories' => $suspension->categoryList(),
            ],
        );
    }
}
