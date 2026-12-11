<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Which billing mailbox an account gets, decided on the server.
 *
 * ## What this replaces
 *
 * `pickFirstAllowed` (extensions/levant-ops-report/content.js:1163) walks six
 * hard-coded candidates and returns the first one absent from a 29-entry
 * deny-list somebody maintains by hand. It counts nothing, because a browser
 * cannot: it can see the one Starlink account in front of it, not the
 * seventy-five others sharing the mailbox. So "at most 75 per mailbox" was
 * never enforced — it was approximated by a human editing an array and
 * reshipping the extension.
 *
 * ## The two things this class exists to guarantee
 *
 * **75 is a ceiling, not a target.** Effective occupancy is persisted rows plus
 * reservations still holding, and `>= 75` is full. Legacy mailboxes already
 * past 75 are full too; they are never topped up and never "corrected".
 *
 * **Two employees clicking together cannot both take the 75th slot.** Every
 * allocation for one billing day runs under `SELECT … FOR UPDATE` on that day's
 * row in `billing_allocation_locks`. Counting and reserving happen inside that
 * lock, so the second worker counts what the first one wrote. A cache lock
 * would depend on a driver this codebase does not control; locking the
 * reservation rows themselves would lock nothing in the one case that produces
 * the defect — a family with no reservations yet.
 *
 * ## Deliberately not here
 *
 * **No authorization.** This is domain code with no HTTP surface. Its writing
 * caller, the billing reservation controller, decides the person and resolves
 * the target account first, through the operations module's own authority,
 * and only then calls in, the way every other write path on this table does
 * (the operations capabilities read only `capacity()`). Naming that authority here would make this class one of its
 * askers (ExtensionOperationsBoundaryTest).
 *
 * **No external call, ever.** Allocation is a database operation: two grouped
 * queries per attempt, independent of estate size.
 */
final readonly class BillingAccountAllocator
{
    /**
     * The business ceiling. A rule, not a setting.
     *
     * Deliberately NOT config-backed, unlike the TTL and the domain below it.
     * Those are operational — how long a slot is held, where the mailbox lives
     * — and an operator may reasonably move them. This one is the agreement
     * about how many accounts a billing mailbox may carry, and an environment
     * variable that could quietly raise it to 80 would let a `.env` edit make
     * a business decision that nobody reviewed and nothing audits.
     *
     * The only override is the constructor argument, which exists for the
     * concurrency harness and is documented there. Production constructs this
     * through the container and therefore always gets 75.
     */
    public const CAPACITY = 75;

    public const OUTCOME_RESERVED = 'reserved';

    public const OUTCOME_ALREADY_ASSIGNED = 'already_assigned';

    public const ERR_FAMILY_EXHAUSTED = 'billing_family_exhausted';

    public const ERR_RESERVATION_NOT_ACTIVE = 'reservation_not_active';

    public const ERR_RESERVATION_EXPIRED = 'reservation_expired';

    public const ERR_ACCOUNT_MISMATCH = 'reservation_account_mismatch';

    public const ERR_CONFLICT = 'billing_account_conflict';

    private const MODULE = 'accounts';

    public function __construct(
        private AuditLogger $audit,
        private ProviderDetailsWriter $details,
        /*
         * The test seam, and the only way this number can be anything else.
         *
         * `tests/Support/run-billing-reservation.php` binds an instance with a
         * small ceiling so that eight racing workers can actually cross it —
         * eight cannot cross 75, and a concurrency test that never reaches the
         * boundary proves nothing about it. The rule under test is "never more
         * than the ceiling", not the number.
         *
         * A primitive with a default, so the container autowires the constant
         * and no production code path can pass anything.
         */
        private int $capacity = self::CAPACITY,
    ) {}

    public function capacity(): int
    {
        return $this->capacity;
    }

    public function emailDomain(): string
    {
        return (string) config('accounts.billing.email_domain');
    }

    /**
     * Hold a mailbox slot for this account's billing day.
     *
     * @param  mixed  $rawDay  as the provider reports it; normalised here
     *
     * @throws InvalidArgumentException ERR_INVALID_DAY | ERR_FAMILY_EXHAUSTED | ERR_CONFLICT
     */
    public function reserve(User $actor, StarlinkAccount $account, mixed $rawDay): BillingAllocation
    {
        $day = BillingAccountKey::normalizeDay($rawDay);
        if ($day === null) {
            throw new InvalidArgumentException(BillingAccountKey::ERR_INVALID_DAY);
        }

        // Outside the transaction on purpose: an INSERT IGNORE that loses the
        // race still takes locks, and doing it here keeps the transaction's
        // lock order to exactly one row.
        DB::table('billing_allocation_locks')->insertOrIgnore(['billing_day' => $day]);

        return DB::transaction(function () use ($actor, $account, $day): BillingAllocation {
            DB::table('billing_allocation_locks')->where('billing_day', $day)->lockForUpdate()->first();

            $this->settleLapsed($day, (int) $account->getKey());

            $fresh = StarlinkAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $previous = trim((string) $fresh->billing_account);

            // Check the hold before reusing an existing assignment: a prior
            // provider write may still be in flight even if a back-office
            // edit put the account onto another mailbox in this same family.
            // Only the exact held target is an idempotent baseline change,
            // matching commit(). The hold's day must still match either way.
            $held = BillingAccountReservation::query()
                ->where('starlink_account_id', $fresh->getKey())
                ->holding()
                ->first();
            if ($held !== null && ($held->billing_day !== $day
                || (trim((string) $held->previous_billing_account) !== $previous && $previous !== $held->billing_account))) {
                throw new InvalidArgumentException(self::ERR_CONFLICT);
            }

            $assigned = $this->existingAssignment($fresh, $day);
            if ($assigned !== null) {
                return $assigned;
            }

            // Repeated clicks return the same reservation rather than
            // consuming a second slot.
            if ($held !== null) {
                return BillingAllocation::reserved($held, $held->key()->email($this->emailDomain()), $this->capacity());
            }

            $key = $this->firstAvailable($day);

            $reservation = BillingAccountReservation::query()->create([
                'public_id' => (string) Str::ulid(),
                'billing_account' => $key->value,
                'billing_day' => $day,
                'previous_billing_account' => $previous === '' ? null : $previous,
                'starlink_account_id' => $fresh->getKey(),
                'user_id' => $actor->getKey(),
                'status' => BillingAccountReservation::STATUS_ACTIVE,
                'active_slot' => 1,
                'expires_at' => now()->addMinutes($this->ttlMinutes()),
            ]);

            $this->audit->success(self::MODULE, 'billing_account.reserved', $actor, [
                'account_id' => $fresh->getKey(),
                'account_number' => $fresh->account_number,
                'billing_account' => $key->value,
                'billing_day' => $day,
                'previous_billing_account' => $previous === '' ? null : $previous,
                'reservation_id' => $reservation->public_id,
                'expires_at' => $reservation->expires_at->toIso8601String(),
            ]);

            return BillingAllocation::reserved($reservation, $key->email($this->emailDomain()), $this->capacity());
        }, 3);
    }

    /**
     * The Starlink contact exists: make the assignment permanent.
     *
     * The write and the settling happen in ONE transaction, and that is the
     * whole design. If the reservation were released first, there would be an
     * instant where the slot is held by nothing — and another worker counting
     * in that instant would take the same 75th slot the account is about to
     * occupy. Reservation or account row; never neither.
     *
     * @throws InvalidArgumentException ERR_ACCOUNT_MISMATCH | ERR_RESERVATION_NOT_ACTIVE
     *                                  | ERR_RESERVATION_EXPIRED | ERR_CONFLICT
     */
    public function commit(
        User $actor,
        BillingAccountReservation $reservation,
        StarlinkAccount $account,
    ): StarlinkAccount {
        return DB::transaction(function () use ($actor, $reservation, $account): StarlinkAccount {
            $held = BillingAccountReservation::query()
                ->whereKey($reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $target = StarlinkAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            // Before anything else. A reservation is bound to the account it
            // consumed capacity for; committing it elsewhere would stamp a
            // mailbox on an account that never reserved one while leaving the
            // slot charged to the account that did.
            if ((int) $held->starlink_account_id !== (int) $target->getKey()) {
                throw new InvalidArgumentException(self::ERR_ACCOUNT_MISMATCH);
            }

            $current = trim((string) $target->billing_account);

            if ($held->status === BillingAccountReservation::STATUS_COMMITTED) {
                // Already done. The extension retries, and a retry of a
                // completed step is a success, not an error.
                if ($current === $held->billing_account) {
                    return $target;
                }
                throw new InvalidArgumentException(self::ERR_CONFLICT);
            }

            if ($held->status !== BillingAccountReservation::STATUS_ACTIVE || $held->active_slot === null) {
                throw new InvalidArgumentException(self::ERR_RESERVATION_NOT_ACTIVE);
            }
            if ($held->hasLapsed()) {
                throw new InvalidArgumentException(self::ERR_RESERVATION_EXPIRED);
            }

            // The live billing day can replace a stale mailbox family, but
            // only the value observed while reserving. An import, workbook or
            // human edit meanwhile must not lose merely because this commit
            // arrived last. Old reservations have a null snapshot and retain
            // the original blank-or-already-committed rule.
            if ($current !== trim((string) $held->previous_billing_account) && $current !== $held->billing_account) {
                throw new InvalidArgumentException(self::ERR_CONFLICT);
            }

            // The existing allow-listed, event-quiet writer for this column
            // (ProviderDetailsWriter::WRITABLE includes `billing_account`), so
            // a fifth writer is not invented for a field that already has a
            // canonical one that is known not to move allocation.
            $this->details->updateWithoutAllocationMutation(
                $target,
                ['billing_account' => $held->billing_account],
                $actor,
            );

            $held->forceFill([
                'status' => BillingAccountReservation::STATUS_COMMITTED,
                'active_slot' => null,
                'committed_at' => now(),
            ])->save();

            $this->audit->success(self::MODULE, 'billing_account.committed', $actor, [
                'account_id' => $target->getKey(),
                'account_number' => $target->account_number,
                'billing_account' => $held->billing_account,
                'reservation_id' => $held->public_id,
            ]);

            return $target->fresh();
        }, 3);
    }

    /**
     * Give the slot back. Idempotent in every direction.
     *
     * Called when the Starlink write fails — which is exactly when a retry, a
     * double-click or a reload is most likely, so a second release must be a
     * quiet success. A reservation that has already lapsed, been released or
     * been committed is left as it is.
     */
    public function release(User $actor, BillingAccountReservation $reservation, string $reason = 'client_release'): void
    {
        DB::transaction(function () use ($actor, $reservation, $reason): void {
            $held = BillingAccountReservation::query()
                ->whereKey($reservation->getKey())
                ->lockForUpdate()
                ->first();

            if ($held === null || $held->active_slot === null) {
                return;
            }

            $held->forceFill([
                'status' => $held->hasLapsed()
                    ? BillingAccountReservation::STATUS_EXPIRED
                    : BillingAccountReservation::STATUS_RELEASED,
                'active_slot' => null,
            ])->save();

            $this->audit->success(self::MODULE, 'billing_account.released', $actor, [
                'reservation_id' => $held->public_id,
                'billing_account' => $held->billing_account,
                'status' => $held->status,
                'reason' => $reason,
            ]);
        }, 3);
    }

    /**
     * Occupancy for one billing-day family, keyed by canonical mailbox.
     *
     * Two grouped queries, bounded to the family and independent of how many
     * accounts exist. Read-only: it never settles a lapsed reservation, so the
     * diagnostic command can call it without writing.
     *
     * @return array<string,array{accounts:int,reservations:int}>
     */
    public function occupancyForDay(int $day): array
    {
        $out = [];

        foreach ($this->groupedAccountCounts($day) as $stored => $count) {
            $key = BillingAccountKey::tryParse((string) $stored);
            if ($key === null) {
                // Text inside the family's shape that the grammar cannot read.
                // Not counted as capacity — it names no mailbox. The census
                // reports it instead.
                continue;
            }
            $out[$key->value]['accounts'] = ($out[$key->value]['accounts'] ?? 0) + (int) $count;
        }

        $reservations = BillingAccountReservation::query()
            ->where('billing_day', $day)
            ->holding()
            ->selectRaw('billing_account, COUNT(*) as aggregate')
            ->groupBy('billing_account')
            ->pluck('aggregate', 'billing_account');

        foreach ($reservations as $stored => $count) {
            $key = BillingAccountKey::tryParse((string) $stored);
            if ($key === null) {
                continue;
            }
            $out[$key->value]['reservations'] = ($out[$key->value]['reservations'] ?? 0) + (int) $count;
        }

        foreach ($out as $mailbox => $counts) {
            $out[$mailbox] = [
                'accounts' => $counts['accounts'] ?? 0,
                'reservations' => $counts['reservations'] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * The persisted side of the count, as stored — both spellings, one query.
     *
     * `.` and `-` are literals in `LIKE`; the wildcards are `%` and `_`, and
     * neither appears in a generated pattern. So `bg.2.%` matches `bg.2.01` and
     * cannot match `bg.20`, which needs no separator after the `2`. That
     * distinction is the reason this is built from anchored terms rather than
     * `LIKE 'bg.2%'`.
     *
     * @return array<string,int>
     */
    private function groupedAccountCounts(int $day): array
    {
        return StarlinkAccount::query()
            ->where(function ($query) use ($day): void {
                $terms = BillingAccountKey::familyMatchTerms($day);
                $query->whereIn('billing_account', $terms['exact']);
                foreach ($terms['prefixes'] as $prefix) {
                    $query->orWhere('billing_account', 'like', $prefix.'%');
                }
            })
            ->selectRaw('billing_account, COUNT(*) as aggregate')
            ->groupBy('billing_account')
            ->pluck('aggregate', 'billing_account')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * The first mailbox in the family with room.
     *
     * A candidate nobody has used yet counts zero and is therefore chosen — so
     * a gap in the sequence is filled rather than stepped over, and `bg.2.01`
     * wins over an existing `bg.2.02` holding ten.
     *
     * @throws InvalidArgumentException ERR_FAMILY_EXHAUSTED
     */
    private function firstAvailable(int $day): BillingAccountKey
    {
        $occupancy = $this->occupancyForDay($day);
        $capacity = $this->capacity();

        foreach (BillingAccountKey::candidatesForDay($day) as $candidate) {
            $counts = $occupancy[$candidate->value] ?? ['accounts' => 0, 'reservations' => 0];
            if ($capacity > $counts['accounts'] + $counts['reservations']) {
                return $candidate;
            }
        }

        // 100 mailboxes × 75 on one billing day. Reaching this means something
        // is wrong upstream, and inventing a mailbox outside the grammar would
        // hide it.
        throw new InvalidArgumentException(self::ERR_FAMILY_EXHAUSTED);
    }

    /**
     * Settle reservations whose time is up.
     *
     * Capacity is already correct without this — every count filters on
     * `expires_at` — so this exists for the unique index, which would otherwise
     * keep an abandoned reservation blocking its account forever.
     *
     * Lazy rather than scheduled, and that is not a preference:
     * `routes/console.php:26` records that cron has never been pointed at
     * `schedule:run` on this server, so a design whose correctness needed a
     * scheduled sweep would have been broken the day it shipped.
     */
    private function settleLapsed(int $day, int $accountId): void
    {
        BillingAccountReservation::query()
            ->where('active_slot', 1)
            ->where('expires_at', '<=', now())
            ->where(function ($query) use ($day, $accountId): void {
                $query->where('billing_day', $day)->orWhere('starlink_account_id', $accountId);
            })
            ->update([
                'status' => BillingAccountReservation::STATUS_EXPIRED,
                'active_slot' => null,
            ]);
    }

    /**
     * What the account already has for the provider's billing day, or null
     * when that day needs a new allocation.
     *
     * A readable mailbox from another day is stale, not authority to recreate
     * it on Starlink. The live day selects the family; reserve holds its new
     * capacity, and commit replaces the old value only after provider success.
     * Unreadable text still counts as "has something": several writers reach
     * this column, and guessing which mailbox a human meant would be unsafe.
     */
    private function existingAssignment(StarlinkAccount $account, int $day): ?BillingAllocation
    {
        $stored = trim((string) $account->billing_account);
        if ($stored === '') {
            return null;
        }

        $key = BillingAccountKey::tryParse($stored);
        if ($key !== null && ! $key->servesBillingDay($day)) {
            return null;
        }

        return BillingAllocation::alreadyAssigned(
            $key?->value ?? $stored,
            $key?->email($this->emailDomain()),
            $this->capacity(),
        );
    }

    private function ttlMinutes(): int
    {
        return (int) config('accounts.billing.reservation_ttl_minutes', 10);
    }
}
