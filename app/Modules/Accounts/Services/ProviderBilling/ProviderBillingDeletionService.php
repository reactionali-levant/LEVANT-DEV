<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Removing a payment record from the ledger without destroying it.
 *
 * From the product's side the row is gone: it leaves the table, the monthly
 * total, the daily breakdown, the supplier's view, Finance's view and the
 * export. From the data's side it is still there, marked with who removed it,
 * when, and why — because a financial row that vanished entirely would take its
 * own audit trail with it, and "there is no record of the record" is not an
 * answer anybody can give an accountant.
 *
 * ## Why the whole correction family
 *
 * Production holds legacy append-only chains: an original marked
 * `superseded_at`, and a later row carrying the corrected amount.
 *
 * Deleting only the row that currently counts would leave the predecessor
 * sitting there with its old, larger amount and nothing but `superseded_at`
 * keeping it out of the totals. That is one stray `UPDATE`, one restore, or one
 * future query that forgets a clause away from resurrecting a number nobody
 * approved — into a month that has already been reconciled.
 *
 * So the whole family is marked in one transaction: the row asked for, every
 * ancestor it corrects, and every descendant that corrects it. After this there
 * is nothing left in the chain that could become current again, which is a
 * stronger guarantee than "the filter is correct today".
 *
 * ## What it does NOT touch
 *
 * Invoice evidence. Images belong to a billing DATE and are shared by every
 * payment on it, so cascading a row's deletion into them would destroy another
 * entry's proof — for a different supplier, on a different account. Evidence is
 * withdrawn through its own audited route by somebody who meant to.
 */
final readonly class ProviderBillingDeletionService
{
    public const ERR_ALREADY_DELETED = 'state_conflict';

    public function __construct(private AuditLogger $audit) {}

    /**
     * @return int how many rows of the family were marked
     *
     * @throws InvalidArgumentException ERR_ALREADY_DELETED
     */
    public function delete(User $actor, ProviderBillingEntry $entry, string $reason): int
    {
        return DB::transaction(function () use ($actor, $entry, $reason): int {
            $locked = ProviderBillingEntry::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isDeleted()) {
                throw new InvalidArgumentException(self::ERR_ALREADY_DELETED);
            }

            $family = $this->familyOf($locked);
            $now = now();

            $marked = ProviderBillingEntry::query()
                ->whereIn('id', $family)
                ->whereNull('deleted_at')
                ->update([
                    'deleted_at' => $now,
                    'deleted_by_user_id' => $actor->id,
                    'deletion_reason' => $reason,
                    'updated_at' => $now,
                ]);

            $this->audit->success('accounts', 'provider_billing.entry.deleted', $actor, [
                'entry_public_id' => $locked->public_id,
                'acc' => $locked->acc_snapshot,
                'billing_month' => $locked->billing_month,
                'billing_account' => $locked->billing_account,
                'operation_type' => $locked->operation_type,
                // The amount that stopped counting, recorded because after this
                // the row is invisible to every ordinary read.
                'amount_usd' => $locked->amount_usd,
                'reason' => $reason,
                // More than one means a legacy chain went with it, which is
                // worth seeing in the log rather than inferring later.
                'rows_marked' => $marked,
            ]);

            return $marked;
        });
    }

    /**
     * Every row in this payment's correction chain, as ids.
     *
     * Walked in both directions from the row given, and bounded: a chain is a
     * list by construction — the old service refused to correct an already
     * superseded row — but this walks live data, and live data is where a cycle
     * would be discovered rather than assumed away. The visited set makes a
     * malformed chain terminate instead of hanging a transaction that holds a
     * lock on financial rows.
     *
     * @return list<int>
     */
    private function familyOf(ProviderBillingEntry $entry): array
    {
        $visited = [(int) $entry->id => true];
        $frontier = [(int) $entry->id];

        while ($frontier !== []) {
            $rows = ProviderBillingEntry::query()
                ->where(function ($query) use ($frontier): void {
                    $query->whereIn('corrects_entry_id', $frontier)
                        ->orWhereIn('superseded_by_entry_id', $frontier);
                })
                ->pluck('id');

            $ancestors = ProviderBillingEntry::query()
                ->whereIn('id', $frontier)
                ->pluck('corrects_entry_id')
                ->filter()
                ->all();

            $next = [];
            foreach ([...$rows->all(), ...$ancestors] as $id) {
                $id = (int) $id;
                if ($id > 0 && ! isset($visited[$id])) {
                    $visited[$id] = true;
                    $next[] = $id;
                }
            }

            $frontier = $next;
        }

        return array_keys($visited);
    }
}
