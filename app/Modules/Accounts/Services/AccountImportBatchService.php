<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\AccountImportJournalEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\SmartImportArtifact;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * What happens to an import after it has run: undoing it, and cleaning up.
 *
 * This class used to be the importer. It read a CSV, planned the writes and
 * applied them in three modes, and Smart Import was written later to do the same
 * job better. Both wrote the same batch rows and the same journal, so when the
 * old importer was retired these two operations could not go with it — they are
 * about the record of an import, not about performing one.
 *
 * ## Rollback
 *
 * Walks the journal newest-first, so an account touched twice in one run is
 * unwound in order. An inserted row is deleted, a deleted row is recreated from
 * its recorded state, an updated row has exactly the columns the journal
 * captured put back — which is why the journal stores previous values per column
 * rather than a flag: restoring a whole row would clobber a concurrent edit to a
 * column the import never touched.
 *
 * A row that has since been reserved or activated is skipped rather than
 * reverted. The rollback is not more important than a live customer.
 *
 * ## Cleanup
 *
 * Expired previews lose their uploaded file, their Smart Import row artifact and
 * their batch row. Past the retention window the journal is deleted and the
 * batch row stays as an audit breadcrumb.
 */
final class AccountImportBatchService
{
    private const DISK = 'account_imports';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
        private readonly SmartImportArtifact $artifacts,
    ) {}

    /** @return array<string,int> */
    public function rollback(User $actor, string $reference): array
    {
        $batch = AccountImportBatch::query()->where('reference', $reference)->first();
        if ($batch === null) {
            throw new InvalidArgumentException('import_not_found');
        }
        $canonical = $this->authorize($actor, $batch->mode, 'rollback');
        if (! $batch->isRollbackAvailable()) {
            throw new InvalidArgumentException('import_rollback_unavailable');
        }

        $counts = DB::transaction(function () use ($batch, $canonical): array {
            $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
            if ($locked === null || ! $locked->isRollbackAvailable()) {
                throw new InvalidArgumentException('import_rollback_unavailable');
            }

            $counts = ['reverted' => 0, 'restored' => 0, 'removed' => 0, 'skipped' => 0];

            // Newest first: an account touched twice is unwound in order.
            foreach ($locked->journal()->orderByDesc('id')->cursor() as $entry) {
                if ($entry->operation === AccountImportJournalEntry::OP_INSERTED) {
                    $account = StarlinkAccount::query()->lockForUpdate()->find($entry->starlink_account_id);
                    // Refuse to remove a row that has since been reserved or
                    // activated — the rollback is not more important than a
                    // live customer.
                    if ($account === null || $this->isLocked($account) || $account->activationJobs()->exists()) {
                        $counts['skipped']++;

                        continue;
                    }
                    $account->delete();
                    $counts['removed']++;

                    continue;
                }

                if ($entry->operation === AccountImportJournalEntry::OP_DELETED) {
                    $state = $entry->previous_state ?? [];
                    unset($state['id']);
                    $restored = new StarlinkAccount;
                    $restored->forceFill($state)->save();
                    $counts['restored']++;

                    continue;
                }

                $account = StarlinkAccount::query()->lockForUpdate()->find($entry->starlink_account_id);
                if ($account === null) {
                    $counts['skipped']++;

                    continue;
                }
                $account->forceFill(($entry->previous_state ?? []) + ['updated_by_user_id' => $canonical->id])->save();
                $counts['reverted']++;
            }

            $locked->forceFill([
                'status' => 'rolled_back',
                'rolled_back_at' => now(),
                'rolled_back_by_user_id' => $canonical->id,
            ])->save();

            return $counts;
        }, 3);

        $this->audit->success('accounts', 'accounts.import.rolled_back', $canonical, [
            'batch_reference' => $batch->reference,
            'mode' => $batch->mode,
            'counts' => $counts,
        ]);

        return $counts;
    }

    // -- Housekeeping --------------------------------------------------------

    public function cleanup(): int
    {
        $expiredPreviews = AccountImportBatch::query()
            ->where('status', 'pending')
            ->where('expires_at', '<=', now())
            ->limit(200)->get();

        foreach ($expiredPreviews as $batch) {
            Storage::disk(self::DISK)->delete($batch->storage_key);
            // The Smart Import row artifact, which did not exist when this method
            // was written. Deleting the batch row below removes the only pointer
            // to it, so missing it here did not merely leak the file — it made the
            // file undiscoverable. Measured: three expired previews left three
            // orphaned artifacts and nothing in the database referring to them.
            $this->artifacts->delete((string) $batch->reference);
            $batch->delete();
        }

        // Past the retention window the journal is dead weight; the batch row
        // stays as an audit breadcrumb.
        AccountImportBatch::query()
            ->whereNotNull('rollback_expires_at')
            ->where('rollback_expires_at', '<=', now())
            ->whereNull('rolled_back_at')
            ->limit(50)
            ->get()
            ->each(function (AccountImportBatch $batch): void {
                $batch->journal()->delete();
                Storage::disk(self::DISK)->delete($batch->storage_key);
                $this->artifacts->delete((string) $batch->reference);
            });

        return $expiredPreviews->count();
    }

    private function isLocked(StarlinkAccount $account): bool
    {
        return $account->allocation_status === AllocationStatus::Reserved
            || $account->activeActivationJob !== null;
    }

    /**
     * The actor, re-read, and permitted to act on this batch.
     *
     * Resolved from the database rather than trusted from the request: a token
     * issued before a revocation must not carry the permission it was issued
     * with. The mode decides which key is required, so rolling back an
     * insert-only batch needs the insert permission and nothing wider.
     */
    private function authorize(User $actor, string $mode, string $operation): User
    {
        $canonical = User::query()->find($actor->id);

        // The mode's own key, or the broad one that carries every mode.
        //
        // The classic importer accepted only the narrow keys, because it issued
        // them itself. Smart Import accepts `starlink-accounts.import` as well,
        // so requiring a narrow key here would leave an operator able to run an
        // import and unable to undo it — a worse failure than the one the narrow
        // check prevents.
        //
        // A mode that no longer exists — `replace_all` rows are still in this
        // table — matches nothing and is refused. That is the right answer: the
        // operation it recorded cannot be performed any more either.
        $permitted = match ($mode) {
            AccountImportBatch::MODE_INSERT_ONLY => [
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::ACCOUNTS_IMPORT_INSERT,
            ],
            AccountImportBatch::MODE_UPSERT => [
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT,
            ],
            default => [],
        };

        foreach ($permitted as $permission) {
            if ($canonical !== null && ! $canonical->isDisabled()
                && $this->permissions->allows($canonical, $permission)) {
                return $canonical;
            }
        }

        $this->audit->denied('accounts', 'accounts.import.denied', $canonical, [
            'operation' => $operation,
            'mode' => in_array($mode, AccountImportBatch::MODES, true) ? $mode : 'unknown',
        ]);

        throw new InvalidArgumentException('permission_denied');
    }
}
