<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderSyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The operation id, claimed once.
 *
 * The extension mints a UUID per logical sync and re-sends it — with the same
 * snapshot — when it cannot tell whether LEVANT received the first attempt.
 * So "this request arrived twice" is ordinary and must never apply anything
 * twice:
 *
 *     same id, same person, same evidence, finished   replay the stored answer
 *     same id, same person, same evidence, running    in progress — retry later
 *     same id, different evidence                     refused
 *     same id, different person                       refused
 *     new id, evidence already current                an ordinary no-op sync
 *
 * The claim is a UNIQUE insert, not a check-then-insert: two copies arriving
 * together both try, one wins, and the loser reads the winner's row.
 *
 * A run whose request died mid-way (the process, not the sync) is left
 * `processing`. Its whole effect was one transaction, so it either committed
 * — and the row says `completed` — or left nothing; after a short window the
 * same person with the same evidence may take it over and run it again.
 */
final readonly class ProviderSyncRunStore
{
    public const STALE_AFTER_SECONDS = 120;

    public function claim(
        string $operationId,
        User $actor,
        string $digest,
        string $mode,
        ?string $extensionVersion,
        ?CarbonImmutable $observedAt = null,
    ): ProviderSyncClaim {
        $existing = ProviderSyncRun::query()->where('client_operation_id', $operationId)->first();
        if ($existing !== null) {
            return $this->against($existing, $actor, $digest, $mode);
        }

        try {
            $run = new ProviderSyncRun;
            $run->forceFill([
                'client_operation_id' => $operationId,
                'actor_user_id' => $actor->getKey(),
                'snapshot_digest' => $digest,
                'mode' => $mode,
                'status' => ProviderSyncRun::STATUS_PROCESSING,
                'extension_version' => $extensionVersion,
                'observed_at' => $observedAt,
                'started_at' => now(),
            ])->save();

            return ProviderSyncClaim::fresh($run);
        } catch (UniqueConstraintViolationException) {
            return $this->against(
                ProviderSyncRun::query()->where('client_operation_id', $operationId)->firstOrFail(),
                $actor,
                $digest,
                $mode,
            );
        }
    }

    /**
     * @param  array<string,mixed>  $result  what the caller was told, without field values
     * @param  list<string>  $changedFields
     * @param  list<string>  $warnings
     */
    public function complete(
        ProviderSyncRun $run,
        string $outcome,
        ?int $accountId,
        ?string $providerAccountNumber,
        array $changedFields,
        array $warnings,
        array $result,
    ): void {
        $run->forceFill([
            'status' => ProviderSyncRun::STATUS_COMPLETED,
            'outcome' => $outcome,
            'starlink_account_id' => $accountId,
            'provider_account_number' => $providerAccountNumber,
            'changed_fields' => $changedFields,
            'warnings' => $warnings,
            'result' => $result,
            'completed_at' => now(),
        ])->save();
    }

    /** The operation threw; nothing it did survived, so the same request may run again. */
    public function fail(ProviderSyncRun $run): void
    {
        ProviderSyncRun::query()
            ->whereKey($run->getKey())
            ->where('status', ProviderSyncRun::STATUS_PROCESSING)
            ->update(['status' => ProviderSyncRun::STATUS_FAILED, 'updated_at' => now()]);
    }

    private function against(ProviderSyncRun $run, User $actor, string $digest, string $mode): ProviderSyncClaim
    {
        if ((int) $run->actor_user_id !== (int) $actor->getKey()) {
            return ProviderSyncClaim::refused(ProviderSyncClaim::ACTOR_MISMATCH);
        }
        if (! hash_equals($run->snapshot_digest, $digest)) {
            return ProviderSyncClaim::refused(ProviderSyncClaim::DIGEST_MISMATCH);
        }
        if ($run->status === ProviderSyncRun::STATUS_COMPLETED) {
            return ProviderSyncClaim::replay($run);
        }

        $abandoned = $run->status === ProviderSyncRun::STATUS_FAILED
            || $run->started_at->lessThan(now()->subSeconds(self::STALE_AFTER_SECONDS));
        if (! $abandoned) {
            return ProviderSyncClaim::refused(ProviderSyncClaim::IN_PROGRESS);
        }

        // Taken over only if nobody else took it over first: the update names
        // the state it read, so two retries of an abandoned run cannot both win.
        $taken = ProviderSyncRun::query()
            ->whereKey($run->getKey())
            ->where('status', $run->status)
            ->where('started_at', $run->started_at)
            ->update([
                'status' => ProviderSyncRun::STATUS_PROCESSING,
                'mode' => $mode,
                'started_at' => now(),
                'updated_at' => now(),
            ]);

        return $taken === 1
            ? ProviderSyncClaim::fresh($run->refresh())
            : ProviderSyncClaim::refused(ProviderSyncClaim::IN_PROGRESS);
    }
}
