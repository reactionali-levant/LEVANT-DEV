<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderReconciliationCase;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a sync that could not safely write where somebody can find it.
 *
 * A mismatch that only reached a log is a mismatch nobody fixes. This writes
 * one durable row per open finding, and a repeat of the same finding — the
 * same outcome about the same number, accounts and device — adds a sighting
 * to that row instead of opening another.
 *
 * Nothing here resolves anything. There is no renumber, no merge, no create;
 * the row is evidence for an administrator.
 */
final readonly class ReconciliationCaseRecorder
{
    public function record(
        ProviderReconciliation $reconciliation,
        ProviderSyncFacts $facts,
        User $actor,
        ProviderSyncRun $run,
    ): ?ProviderReconciliationCase {
        if (! ProviderSyncOutcome::isReviewable($reconciliation->outcome)) {
            return null;
        }

        $number = $facts->alias->accountNumber();
        $related = $reconciliation->relatedAccountIds;
        sort($related);
        $identifiers = $this->identifiers($facts);

        $key = hash('sha256', (string) json_encode([
            $reconciliation->outcome,
            $number,
            $reconciliation->target?->getKey(),
            $related,
            $identifiers,
            $facts->alias->candidateNumbers,
        ]));

        return $this->upsert(
            $reconciliation->outcome,
            $key,
            $number,
            $reconciliation->target?->getKey(),
            $related,
            ['identifiers' => $identifiers] + $reconciliation->evidence,
            $actor,
            $run,
        );
    }

    /**
     * Starlink's billing contact and LEVANT's mailbox disagree.
     *
     * Never a refusal — the sync goes on and the employee sees a warning,
     * whether they pressed KEEP or simply synced — but a warning alone
     * vanishes with the toast, and the billing mailbox is the one thing sync
     * may NOT correct (it belongs to the allocator). So the difference is kept
     * as a case, deduplicated like every other finding: the same account, the
     * same LEVANT mailbox and the same Starlink mailboxes is one case seen
     * again.
     *
     * @param  list<string>  $starlinkMailboxes  canonical keys (`bg.14`), sorted
     */
    public function recordBillingMismatch(
        StarlinkAccount $target,
        ?string $leventMailbox,
        array $starlinkMailboxes,
        ProviderSyncFacts $facts,
        User $actor,
        ProviderSyncRun $run,
        ?string $warning = null,
        ?int $billingDay = null,
    ): ProviderReconciliationCase {
        // Which side holds what — never "mismatch" for a mailbox Starlink
        // simply does not list. A contact from another billing day is its own
        // kind: the fix is a replacement, whatever LEVANT holds.
        $wrongDay = $warning === ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY;
        $kind = match (true) {
            $wrongDay => 'wrong_day',
            $leventMailbox === null => 'not_in_levent',
            $starlinkMailboxes === [] => 'not_in_starlink',
            default => 'mismatch',
        };
        // The day joins the key only for its own kind, so every case recorded
        // before it keeps deduplicating against the key it was stored under.
        $key = hash('sha256', (string) json_encode([
            ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH,
            $target->getKey(),
            $leventMailbox,
            $starlinkMailboxes,
            ...($wrongDay ? [$billingDay] : []),
        ]));

        return $this->upsert(
            ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH,
            $key,
            $facts->alias->accountNumber(),
            (int) $target->getKey(),
            [],
            ['kind' => $kind, 'levent_mailbox' => $leventMailbox, 'starlink_mailboxes' => $starlinkMailboxes, ...($wrongDay ? ['billing_day' => $billingDay] : [])],
            $actor,
            $run,
        );
    }

    /**
     * @param  list<int>  $related
     * @param  array<string,mixed>  $evidence
     */
    private function upsert(
        string $outcome,
        string $key,
        ?string $number,
        ?int $targetId,
        array $related,
        array $evidence,
        User $actor,
        ProviderSyncRun $run,
    ): ProviderReconciliationCase {
        /*
         * One statement, not a read and then a write.
         *
         * `INSERT … ON DUPLICATE KEY UPDATE` (ON CONFLICT on SQLite) inserts
         * the first sighting and counts every later one, under the unique
         * `open_key`. The obvious shape — look, insert, catch the duplicate,
         * then update — deadlocks on MySQL: a refused insert keeps a SHARED
         * lock on the winner's row, so two refused syncs each hold one and
         * each wait for the other's before they can update. This one takes an
         * exclusive lock on the duplicate instead, so concurrent sightings
         * queue and every one is counted. MySqlProviderSyncConcurrencyTest
         * sends the same finding four times at once to hold that.
         */
        $now = now();
        ProviderReconciliationCase::query()->upsert([[
            'outcome' => $outcome,
            'status' => ProviderReconciliationCase::STATUS_OPEN,
            'open_key' => $key,
            'provider_account_number' => $number,
            'target_account_id' => $targetId,
            'related_account_ids' => json_encode($related),
            'evidence' => json_encode($evidence),
            'occurrences' => 1,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'last_sync_run_id' => $run->getKey(),
            'last_actor_user_id' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['open_key'], [
            'occurrences' => DB::raw('occurrences + 1'),
            'last_seen_at' => $now,
            'last_sync_run_id' => $run->getKey(),
            'last_actor_user_id' => $actor->getKey(),
            'updated_at' => $now,
        ]);

        // This transaction's own write, so a plain read sees it.
        return ProviderReconciliationCase::query()->where('open_key', $key)->firstOrFail();
    }

    /**
     * The provider identifiers, canonical, so the same device spelled two
     * ways is one finding.
     *
     * @return array<string,?string>
     */
    private function identifiers(ProviderSyncFacts $facts): array
    {
        $serial = SerialNumber::normalize((string) $facts->device->dishSerialNumber);
        $ut = $facts->device->userTerminalId;

        return [
            'serial_number' => $serial === '' ? null : $serial,
            'kit_number' => $facts->device->kitNumber,
            'ut_number' => $ut === null ? null : (UserTerminalId::canonical($ut) ?? $ut),
            'acc_number' => $facts->accountReference,
        ];
    }
}
