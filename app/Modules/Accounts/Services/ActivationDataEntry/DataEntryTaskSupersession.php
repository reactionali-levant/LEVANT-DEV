<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask as Task;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which lifecycle follow-ups a clean Starlink reading has made stale, and
 * marking them so.
 *
 * A completed stop owes Data Entry the workbook line «stopped»; a reactivation
 * owes «active». The workbook is LEVANT's bridge to the business until the
 * Excel retirement, and a sync does not touch it — so a sync that MATCHES the
 * follow-up proves nothing about the workbook and leaves the item pending for
 * Data Entry. A sync that CONTRADICTS it is different: a stop's line read
 * active means somebody reactivated it since, and entering «stopped» would
 * record what is no longer true. That item is SUPERSEDED — a third state, with
 * the reason, the sync run and its correlation — never completed (nobody did
 * it) and never left pending (nobody should).
 *
 *   device_stop / device_temporary_stop  + Starlink reads فعال      → superseded
 *   stopped_device_reactivation          + Starlink reads إيقاف مؤقت → superseded
 *   new_activation                        never — a sync delivers its details
 *
 * «إيقاف مؤقت» is a line read paused or ended. A line Starlink suspended on
 * its own writes no status at all (`ProviderEvidenceInterpreter`, 2026-11-15),
 * so it contradicts nothing here.
 *
 * ## Only on evidence the reading can bear
 *
 * Called from the sync for a LIVE, CLEAN outcome with a readable status only —
 * a failed, refused, conflicting, Standby or shadow sync, or one whose status
 * could not be read, infers nothing. On top of that:
 *
 *   * the line was observed after the follow-up existed, and at least
 *     `GRACE_MINUTES` after: an Operator may file «تم الإيقاف» a moment before
 *     doing it at Starlink, and a sync in between reads the line still
 *     active — that is ordering, not a reactivation;
 *   * a stop is not contradicted by «active» while LEVANT's own operations
 *     log says a pause was SCHEDULED and is not yet in effect — Starlink keeps
 *     the line active until its effective date, and the stop stands. A pause
 *     scheduled outside anything LEVANT recorded cannot be seen here.
 *
 * Runs inside the sync's transaction, which already holds the account's row
 * lock; the items are locked after it (account, then task — the order every
 * data-entry path takes), so a person closing one by hand at the same moment
 * serialises with this: whichever commits first decides, and the other finds
 * it no longer pending.
 */
final readonly class DataEntryTaskSupersession
{
    /** How long after a follow-up a contradicting reading may supersede it. */
    public const GRACE_MINUTES = 60;

    /** How far back a scheduled pause is looked for. */
    private const PAUSE_LOOKBACK_DAYS = 90;

    private const STATE_OPERATIONS = [
        Event::OP_SERVICE_PAUSE,
        Event::OP_SERVICE_PAUSE_CANCELLED,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    public function __construct(private AuditLogger $audit) {}

    /**
     * @return list<Task> the items superseded by this reading
     */
    public function supersedeContradicted(
        StarlinkAccount $account,
        ServiceStatus|string|null $providerStatus,
        ProviderSyncRun $run,
        ?string $correlationId,
        User $actor,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Data-entry supersession runs inside the sync transaction that holds the account.');
        }

        $status = $providerStatus instanceof ServiceStatus ? $providerStatus : ServiceStatus::tryFrom((string) $providerStatus);
        [$operations, $reason] = match ($status) {
            ServiceStatus::Active => [[RequestLifecycleEffect::OPERATION_STOP, RequestLifecycleEffect::OPERATION_TEMPORARY_STOP], Task::SUPERSEDED_PROVIDER_ACTIVE],
            ServiceStatus::Suspended => [[RequestLifecycleEffect::OPERATION_REACTIVATION], Task::SUPERSEDED_PROVIDER_SUSPENDED],
            default => [[], null],
        };
        if ($operations === [] || $reason === null) {
            return [];
        }
        if ($status === ServiceStatus::Active && $this->stopStillScheduled($account)) {
            return [];
        }

        // When the line was read: the client's claim, but never later than
        // LEVANT received it — a client clock cannot move a reading past the
        // grace.
        $received = CarbonImmutable::instance($run->created_at ?? now());
        $claimed = $run->observed_at === null ? $received : CarbonImmutable::instance($run->observed_at);
        $observed = $claimed->lessThan($received) ? $claimed : $received;
        $tasks = Task::query()
            ->where('starlink_account_id', $account->getKey())
            ->where('status', Task::STATUS_PENDING)
            ->whereIn('operation', $operations)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $superseded = [];
        foreach ($tasks as $task) {
            if (! $this->readingPostDates($task->created_at, $observed)) {
                continue;
            }
            $task->forceFill([
                'status' => Task::STATUS_SUPERSEDED,
                'superseded_at' => now(),
                'superseded_reason' => $reason,
                'superseded_by_user_id' => $actor->getKey(),
                'superseded_by_sync_run_id' => $run->getKey(),
                'superseded_correlation_id' => $correlationId ?? $run->client_operation_id,
            ])->save();

            $this->audit->success('accounts', 'activation.data_entry.superseded', $actor, [
                'starlink_account_id' => (int) $account->getKey(),
                'activation_data_entry_task_id' => (int) $task->getKey(),
                'operation' => (string) $task->operation,
                'reason' => $reason,
                'provider_sync_run_id' => (int) $run->getKey(),
                'correlation_id' => $correlationId ?? $run->client_operation_id,
            ]);
            $superseded[] = $task;
        }

        return $superseded;
    }

    private function readingPostDates(?CarbonInterface $created, CarbonImmutable $observed): bool
    {
        return $created !== null && $observed->greaterThanOrEqualTo(CarbonImmutable::instance($created)->addMinutes(self::GRACE_MINUTES));
    }

    /**
     * Is the account's latest recorded state operation a pause that Starlink
     * has not put into effect yet? Fail closed: a pause not proven immediate,
     * with no readable effective time, still counts as scheduled.
     */
    private function stopStillScheduled(StarlinkAccount $account): bool
    {
        $latest = Event::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', self::STATE_OPERATIONS)
            ->whereIn('result', [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN])
            ->where('occurred_at', '>=', now()->subDays(self::PAUSE_LOOKBACK_DAYS))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'operation', 'details']);
        if ($latest === null || $latest->operation !== Event::OP_SERVICE_PAUSE) {
            return false;
        }
        $details = is_array($latest->details) ? $latest->details : [];
        if (($details['is_immediate'] ?? null) === true) {
            return false;
        }
        $effectiveAt = $this->instant($details['effective_at'] ?? null);

        return $effectiveAt === null || $effectiveAt->isFuture();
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
