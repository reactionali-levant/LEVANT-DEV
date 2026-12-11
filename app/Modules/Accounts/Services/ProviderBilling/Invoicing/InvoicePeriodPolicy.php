<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\ProviderBillingInvoiceSplitPolicy;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Which split day a month uses, and the row that fixes it.
 *
 * ## The rule
 *
 * Changing the split from 15 to 10 during October must not reinterpret
 * October: it stays 1-15 / 16-31, and November becomes 1-10 / 11-30. A month
 * already being invoiced under one boundary cannot have that boundary moved
 * underneath it, because days 11-15 would then appear in both an existing
 * invoice and the next one.
 *
 * ## Why the split policy is effective-dated
 *
 * The first version of this class held the split day in a singleton and, on
 * change, pinned the CURRENT month at its existing value. That covers the month
 * in progress and nothing else.
 *
 * Take September, October and November all running at 15 with none of them
 * invoiced yet, and a change to 10 made during November. The singleton version
 * anchors November at 15 and stores 10 — then Finance generates October for the
 * first time in January, October has no anchor, the resolver falls through to
 * the live setting, and October comes back as 1-10 / 11-31. A closed period
 * redefined by a policy written after it ended, with nothing in the data saying
 * so.
 *
 * So the policy is a small history keyed by the month it takes effect FROM, and
 * resolution is the latest policy whose `effective_from_month <= billingMonth`.
 * October asks what was in force for October and gets the same answer forever,
 * anchored or not.
 *
 * ## The effective month is derived, never supplied
 *
 * `changeSplitDay()` takes no month. A change made now governs the NEXT calendar
 * month, and there is no arbitrary scheduling feature — a caller able to name
 * the month would be able to schedule one. It previously took `$currentMonth`,
 * which was a hole rather than a convenience: passing `2027-05` created a policy
 * effective June 2027, a product decision nobody made. Deriving it makes the
 * invariant structural — the effective month IS the server's current month plus
 * one — rather than a rule about what callers ought to pass.
 *
 * ## The anchor is the mutex, for BOTH writers
 *
 * `provider_billing_invoice_months` fixes a month's split the moment it is first
 * invoiced, and it is the serialization point for generation. It is now the
 * serialization point for a policy change too, because otherwise the two
 * interleave into a state where each half is individually correct and the system
 * as a whole is not:
 *
 *     A: generate November for the first time     B: change split to 10
 *     -----------------------------------------   ----------------------
 *     resolve November policy -> 15
 *                                                  write November policy -> 10
 *     insert November anchor -> 15
 *
 * The anchor wins forever, so November is invoiced 1-15 while the settings
 * screen reports 10. The change was accepted and governs nothing.
 *
 * The first attempt at this took `SELECT … FOR UPDATE` on the anchor row in
 * both paths and assumed that serialised them. It does not, and the MySQL
 * concurrency test said so: InnoDB gap locks are PURELY INHIBITIVE. A
 * `FOR UPDATE` matching no row locks the gap so that nobody may INSERT into it,
 * but two transactions may hold that same gap lock at once — they do not
 * exclude each other. So both workers locked the gap, both read, and the stale
 * reader still wrote its anchor:
 *
 *     the anchor ignored a policy that committed before it
 *     Failed asserting that 15 is identical to 10.
 *
 * What is needed is mutual exclusion over a month that may not have a row yet,
 * which is precisely what a row lock cannot provide. So both paths take a NAMED
 * lock keyed by the month:
 *
 *     GET_LOCK('levent:pb-invoice-month:<db-hash>:2026-11', …)
 *
 * The `<db-hash>` is load-bearing and is not decoration. A GET_LOCK name is
 * SERVER-global, not schema-scoped, so without it every database on one MySQL
 * server contends for one name — the dev database and the concurrency-test
 * database would serialise against each other, and a test run would block on a
 * developer's browser tab. Twelve characters of sha1 of the database name keep
 * them apart. Do not shorten this to the month alone to match an older comment.
 *
 * It is the smallest mechanism that actually excludes: it does not depend on a
 * row existing, on the isolation level, or on which gaps InnoDB decides to lock
 * for a given index and query plan — and resting a financial invariant on that
 * last one is how this was wrong the first time. Only two orderings remain:
 *
 *   - generation first    -> the month is anchored, and the policy change is
 *                            REFUSED as `invoice_month_already_anchored`;
 *   - policy change first -> the anchor resolves the new policy.
 *
 * Both are coherent. What cannot happen is a policy change reporting success
 * while a freshly-created anchor disagrees with it.
 *
 * One named lock, one month, in both paths — so there is no cycle to deadlock
 * on. The lock is released in a `finally`, because unlike a row lock it does not
 * end with the transaction.
 */
final readonly class InvoicePeriodPolicy
{
    public const ERR_INVALID_SPLIT_DAY = 'invalid_invoice_split_day';

    /** The month a change would govern is already fixed and cannot be moved. */
    public const ERR_MONTH_ALREADY_ANCHORED = 'invoice_month_already_anchored';

    /** Another writer held this month for longer than we were willing to wait. */
    public const ERR_MONTH_LOCK_TIMEOUT = 'invoice_month_lock_timeout';

    /**
     * Namespaced, because MySQL named locks are global to the SERVER.
     *
     * The database identity is part of the key: staging and production on one
     * instance must not block each other over a month they do not share. It is
     * deliberately NOT keyed by application instance — several app servers
     * pointing at the SAME database must contend on the same lock, which is the
     * entire point.
     *
     * Hashed rather than spelled out so a long database name cannot push the
     * key past MySQL's 64-character limit and start silently colliding.
     */
    private const LOCK_PREFIX = 'levent:pb-invoice-month:';

    /**
     * Long enough for the other writer's short transaction, short enough that a
     * stuck one surfaces as an error rather than a hung request.
     */
    private const LOCK_TIMEOUT_SECONDS = 10;

    /**
     * The usable range for a split day.
     *
     * Bounded by the SHORTEST month rather than by 31: a split of 28 tiles
     * January perfectly and leaves February's period B with no days at all, and
     * a boundary that is only valid eleven months a year is not a boundary.
     */
    private const MIN_SPLIT_DAY = 1;

    private const MAX_SPLIT_DAY = 27;

    /**
     * The split a month not yet anchored resolves to.
     *
     * The latest policy effective ON OR BEFORE that month — never the newest
     * policy in the table, which is the distinction the whole effective-dating
     * exists to make.
     */
    public function policySplitDayFor(string $billingMonth): int
    {
        self::guardMonth($billingMonth);

        return ProviderBillingInvoiceSplitPolicy::query()
            ->where('effective_from_month', '<=', $billingMonth)
            ->orderByDesc('effective_from_month')
            ->value('split_day') ?? ProviderBillingInvoiceSplitPolicy::DEFAULT_SPLIT_DAY;
    }

    /**
     * The split in force for one month: its anchor if it has one, else the
     * policy that was effective for it.
     */
    public function splitDayFor(string $billingMonth): int
    {
        self::guardMonth($billingMonth);

        return ProviderBillingInvoiceMonth::query()
            ->where('billing_month', $billingMonth)
            ->value('split_day') ?? $this->policySplitDayFor($billingMonth);
    }

    /** @return array{0:InvoicePeriod,1:InvoicePeriod} */
    public function periodsFor(string $billingMonth): array
    {
        return InvoicePeriod::bothFor($billingMonth, $this->splitDayFor($billingMonth));
    }

    /**
     * The anchor for this month, created if absent, locked for update.
     *
     * MUST be called inside a transaction — the lock is meaningless otherwise.
     *
     * The lock is taken BEFORE the policy is resolved, and that ordering is the
     * whole point. Resolve-then-insert left a window in which a concurrent
     * `changeSplitDay()` could commit a new policy between the read and the
     * write, producing an anchor that contradicts it permanently. Under the lock
     * the pair is atomic.
     */
    public function lockMonth(string $billingMonth, ?User $actor): ProviderBillingInvoiceMonth
    {
        self::guardMonth($billingMonth);

        return $this->withMonthLock($billingMonth, function () use ($billingMonth, $actor): ProviderBillingInvoiceMonth {
            $anchored = $this->lockAnchor($billingMonth);
            if ($anchored !== null) {
                return $anchored;
            }

            /*
             * `insertOrIgnore` then re-read, rather than insert-and-use. The
             * named lock already excludes the other writer; this keeps a racing
             * insert from any other source losing harmlessly to the unique index
             * rather than raising a duplicate-key error.
             */
            DB::table('provider_billing_invoice_months')->insertOrIgnore([
                'billing_month' => $billingMonth,
                'split_day' => $this->policySplitDayFor($billingMonth),
                'pinned_by_user_id' => $actor?->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ProviderBillingInvoiceMonth::query()
                ->where('billing_month', $billingMonth)
                ->lockForUpdate()
                ->firstOrFail();
        });
    }

    /**
     * Record a split day, effective from next month.
     *
     * A second change in the same month updates the same row, since
     * `effective_from_month` is unique and two policies governing one month would
     * leave row order deciding which counts.
     *
     * It anchors nothing. An earlier version pinned the current month here,
     * carried over from the singleton design where that pin was the only
     * protection; under effective dating it protects nothing, because the policy
     * is dated from next month and the current month already resolves to its old
     * value.
     *
     * @throws InvalidArgumentException `ERR_MONTH_ALREADY_ANCHORED` when the
     *                                  month this would govern has already been
     *                                  fixed by a generation. Refused rather than
     *                                  written, because an anchor outranks a
     *                                  policy forever — the row would sit in the
     *                                  table describing a boundary that month
     *                                  will never use, while the operator was
     *                                  told the change took effect.
     */
    public function changeSplitDay(int $splitDay, User $actor): void
    {
        if ($splitDay < self::MIN_SPLIT_DAY || $splitDay > self::MAX_SPLIT_DAY) {
            throw new InvalidArgumentException(self::ERR_INVALID_SPLIT_DAY);
        }

        $effectiveFrom = self::nextEffectiveMonth();

        $this->withMonthLock($effectiveFrom, function () use ($splitDay, $actor, $effectiveFrom): void {
            DB::transaction(function () use ($splitDay, $actor, $effectiveFrom): void {
                // Under the same named lock generation takes, so the two cannot
                // interleave and this answer cannot go stale before it is used.
                if ($this->lockAnchor($effectiveFrom) !== null) {
                    throw new InvalidArgumentException(self::ERR_MONTH_ALREADY_ANCHORED);
                }

                $policy = ProviderBillingInvoiceSplitPolicy::query()
                    ->where('effective_from_month', $effectiveFrom)
                    ->first() ?? new ProviderBillingInvoiceSplitPolicy;

                $policy->forceFill([
                    'effective_from_month' => $effectiveFrom,
                    'split_day' => $splitDay,
                    'updated_by_user_id' => $actor->getKey(),
                ])->save();
            });
        });
    }

    /**
     * Run a callback holding the named lock for one month.
     *
     * A row lock cannot serialise these two writers, because the row they are
     * racing to create does not exist yet and InnoDB's gap locks coexist rather
     * than exclude. A named lock does not care whether the row exists.
     *
     * Released in a `finally`: unlike a row lock it does not end with the
     * transaction, so an exception on the way out — including the deliberate
     * `ERR_MONTH_ALREADY_ANCHORED` refusal — must not leave it held for the rest
     * of the connection's life.
     *
     * Outside MySQL this is a straight pass-through. SQLite serialises writers
     * anyway, and inventing a second mechanism for the engine that cannot
     * exhibit the defect would be machinery with nothing to hold.
     *
     * @template T
     *
     * @param  callable():T  $callback
     * @return T
     */
    private function withMonthLock(string $billingMonth, callable $callback): mixed
    {
        if (DB::getDriverName() !== 'mysql') {
            return $callback();
        }

        $name = self::LOCK_PREFIX.substr(sha1((string) DB::connection()->getDatabaseName()), 0, 12).':'.$billingMonth;

        if ((int) DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, self::LOCK_TIMEOUT_SECONDS])->acquired !== 1) {
            throw new RuntimeException(self::ERR_MONTH_LOCK_TIMEOUT);
        }

        try {
            return $callback();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    /**
     * Lock one month's anchor row, if it exists.
     *
     * THIS IS NOT THE MUTEX, and the comment that once said it was is the
     * reason this one is emphatic. A `FOR UPDATE` matching no row takes an
     * InnoDB gap lock, and gap locks are purely inhibitive: they stop INSERTs
     * into the gap but coexist with each other, so two writers both "held" it
     * and the race went through anyway. `withMonthLock()` is the mutex.
     *
     * What this still does is read the anchor under the caller's transaction —
     * for an EXISTING row that is a genuine row lock, and it is how both paths
     * learn whether the month is already fixed.
     */
    private function lockAnchor(string $billingMonth): ?ProviderBillingInvoiceMonth
    {
        return ProviderBillingInvoiceMonth::query()
            ->where('billing_month', $billingMonth)
            ->lockForUpdate()
            ->first();
    }

    private static function guardMonth(string $billingMonth): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billingMonth) !== 1) {
            throw new InvalidArgumentException('invalid_billing_month');
        }
    }

    /**
     * `Y-m` of today on the business calendar — the month a UI defaults to,
     * and the calendar `billing_month` is filed in.
     */
    public static function currentMonth(): string
    {
        return ProviderBillingBusinessTime::currentMonth();
    }

    /**
     * The month a change made now would govern, for a UI to display.
     *
     * From the first of the business month, so the 31st never overflows into
     * the month after next.
     */
    public static function nextEffectiveMonth(): string
    {
        return ProviderBillingBusinessTime::local(CarbonImmutable::now())->startOfMonth()->addMonth()->format('Y-m');
    }
}
