<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * Which data-entry work item provider data may close, and closing it.
 *
 * Shared by the two paths that deliver provider data — the pasted Telegram
 * block and direct Starlink sync — so "which item" has one answer.
 *
 * The newest PENDING item, never the newest item: a lookup of the latest task
 * whatever its state once left an activation waiting for its details
 * unreachable behind a later stop that had already been entered. A completed
 * — or superseded — item is never reopened and never re-stamped.
 *
 * Callers hold the account's row lock; this takes the task's (account, then
 * task — the order the data-entry path has always used).
 */
final readonly class DataEntryTaskCompleter
{
    /**
     * The newest pending item, of any operation — or of one operation when
     * named: a sync delivers a new activation's provider details and nothing
     * else, so it asks for that item alone (see `ProviderSyncService::task()`).
     */
    public function pendingFor(StarlinkAccount $account, ?string $operation = null): ?ActivationDataEntryTask
    {
        return ActivationDataEntryTask::query()
            ->where('starlink_account_id', $account->getKey())
            ->where('status', ActivationDataEntryTask::STATUS_PENDING)
            ->when($operation !== null, fn ($q) => $q->where('operation', $operation))
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /** Whether any item for this account is still waiting for Data Entry. */
    public function hasPending(StarlinkAccount $account): bool
    {
        return ActivationDataEntryTask::query()
            ->where('starlink_account_id', $account->getKey())
            ->where('status', ActivationDataEntryTask::STATUS_PENDING)
            ->exists();
    }

    /** The newest item in any state — for telling "already done" from "never queued". */
    public function latestFor(StarlinkAccount $account): ?ActivationDataEntryTask
    {
        return ActivationDataEntryTask::query()
            ->where('starlink_account_id', $account->getKey())
            ->orderByDesc('id')
            ->first();
    }

    public function complete(ActivationDataEntryTask $task, User $actor): void
    {
        $task->forceFill([
            'status' => ActivationDataEntryTask::STATUS_COMPLETED,
            'completed_at' => now(),
            'completed_by_user_id' => $actor->getKey(),
        ])->save();
    }
}
