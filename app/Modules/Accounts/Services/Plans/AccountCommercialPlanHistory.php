<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which commercial plan and price an account was on, and since when.
 *
 * ## Why it exists
 *
 * The month export priced every row it had not issued from the account's
 * CURRENT plan, so a plan changed in November re-priced October's payments if
 * October was issued after it. The ruling (team lead, 2026-11-14): a previous
 * month keeps the plan and price in effect during it; an issued invoice never
 * changes. The account row holds only "now", so the history has to be kept.
 *
 * ## Recording
 *
 * Every writer of `commercial_plan_id` / `commercial_plan_price_id` /
 * `commercial_price_quote_id` calls `record()` inside its own transaction,
 * after its account write, holding the account row lock it already takes
 * (this class takes no account lock: adding one here would put the account
 * after locks some callers take first — the order the execution report and the
 * sync deadlocked on once). `PlanHistoryWriterCensusTest` lists the writers.
 *
 * The instant is the moment LEVANT recorded the change, never earlier: no
 * writer may backdate a plan. A Starlink change the sync observes later than it
 * happened takes effect in LEVANT when it was observed. Moving a change earlier
 * would be a manual correction of a past month, which has no ruling yet.
 *
 * ## History is evidence only from when it was recorded
 *
 * Nothing is back-filled and nothing is guessed. The table starts empty, so
 * for every account that existed before it, history knows nothing at all; and
 * the first change recorded for an account also writes the state it replaced,
 * from an unknown start (`effective_from` null) — read off the row, true at the
 * instant of that change, and silent about how long it had held. Neither is
 * evidence of the plan in any earlier month: the account may have changed any
 * number of times before anything recorded it.
 *
 * So `stateAt()` answers a closed month only from a row whose start was
 * recorded. No row, an instant before the first recorded start, or the
 * replaced state with its unknown start is `plan_history_unknown` — refused by
 * name, never answered with the plan the account carries now or with the last
 * state history happens to hold. A month still running is not a history
 * question: it is priced on the plan in force at issue (the current-month
 * rule), and is answered as that, marked so.
 *
 * ## A change nobody recorded
 *
 * If the state a writer replaces is not the one history last recorded,
 * something changed the account without recording it — a missed writer, a
 * hand edit. The change is still recorded, flagged; the stretch before it is
 * unknown and a closed month that falls in it is refused by name, never billed
 * on either plan.
 */
final readonly class AccountCommercialPlanHistory
{
    public const SOURCE_PRIOR_STATE = 'prior_state';

    public const SOURCE_ACCOUNT_EDIT = 'account_edit';

    /** The same change, made to several selected accounts at once (AccountBulkEditService). */
    public const SOURCE_ACCOUNT_BULK_EDIT = 'account_bulk_edit';

    public const SOURCE_PROVIDER_SYNC = 'provider_sync';

    public const SOURCE_PLAN_CHANGE_COMPLETION = 'plan_change_completion';

    public const SOURCE_PLAN_CHANGE_EXECUTION = 'plan_change_execution';

    public const SOURCE_NEW_ACTIVATION = 'new_activation';

    public const SOURCE_LEGACY_BACKFILL = 'legacy_backfill';

    /** Refusal reasons the month export names an account with. */
    public const OUT_OF_STEP = 'plan_history_out_of_step';

    public const UNKNOWN = 'plan_history_unknown';

    /** The month was still running: the plan in force at issue, not a history fact. */
    public const COVERAGE_IN_FORCE_AT_ISSUE = 'in_force_at_issue';

    /** A row whose start was recorded covers the instant. */
    public const COVERAGE_RECORDED = 'recorded';

    private const FIELDS = ['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * Record that `$account` moved from `$before` to the plan it now carries.
     *
     * @param  array<string,mixed>  $before  the three plan fields as they were before the caller's write
     */
    public function record(StarlinkAccount $account, array $before, string $source, ?string $reference = null, ?User $actor = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A plan history row belongs to the transaction that changed the account.');
        }
        $from = self::normalize($before);
        $to = self::stateOf($account);
        if ($from === $to) {
            return;
        }

        $now = ProviderBillingBusinessTime::forStorage(CarbonImmutable::now());
        $open = AccountCommercialPlanPeriod::query()
            ->where('starlink_account_id', $account->id)
            ->where('open_slot', 1)
            ->lockForUpdate()
            ->first();

        $unrecorded = false;
        if ($open === null) {
            // The first change this account has had recorded: keep what it
            // replaced, since an unknown start. It is what the account carried
            // at this instant — kept as evidence of the replaced state, never
            // read as the plan of an earlier month (`stateAt()`).
            AccountCommercialPlanPeriod::query()->create($from + [
                'starlink_account_id' => $account->id,
                'effective_from' => null,
                'effective_to' => $now,
                'open_slot' => null,
                'source' => self::SOURCE_PRIOR_STATE,
                'recorded_by_user_id' => $actor?->id,
                'recorded_at' => $now,
            ]);
        } else {
            $unrecorded = $open->state() !== $from;
            $open->forceFill(['effective_to' => $now, 'open_slot' => null])->save();
        }

        AccountCommercialPlanPeriod::query()->create($to + [
            'starlink_account_id' => $account->id,
            'effective_from' => $now,
            'effective_to' => null,
            'open_slot' => 1,
            'source' => $source,
            'source_reference' => $reference === null ? null : mb_substr($reference, 0, 64),
            'after_unrecorded_change' => $unrecorded,
            'recorded_by_user_id' => $actor?->id,
            'recorded_at' => $now,
        ]);

        if ($unrecorded) {
            $this->audit->error('accounts', 'account.commercial_plan_history_gap', $actor, [
                'account_id' => $account->id,
                'source' => $source,
                'recorded' => $open->state(),
                'replaced' => $from,
            ]);
        }
    }

    /**
     * Each account's history, oldest first.
     *
     * @param  list<int>  $accountIds
     * @return array<int,list<AccountCommercialPlanPeriod>>
     */
    public function periodsFor(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($accountIds)), 500) as $chunk) {
            foreach (AccountCommercialPlanPeriod::query()->whereIn('starlink_account_id', $chunk)->orderBy('id')->get() as $period) {
                $out[$period->starlink_account_id][] = $period;
            }
        }

        return $out;
    }

    /**
     * When `$period` closed (the start of the next business day after its last
     * day), or null while it was still running at `$at`.
     *
     * A month still running is priced on the plan in force at issue, exactly
     * as before — including a plan changed earlier in the same month. That is
     * the open question of the change month (proration, a downgrade, payments
     * made before the change); this keeps today's answer until it is decided.
     * `$at` is the instant the month was chosen, so an issue that waited past
     * midnight for the month lock still prices the month it chose as running.
     */
    public static function closedAt(InvoicePeriod $period, CarbonImmutable $at): ?CarbonImmutable
    {
        $close = CarbonImmutable::createFromFormat('Y-m-d', $period->end->toDateString(), ProviderBillingBusinessTime::zone())
            ->startOfDay()
            ->addDay();

        return $close->lessThan($at) ? $close : null;
    }

    /**
     * The plan fields in effect for `$account` when a month closed, or the
     * reason they cannot be known.
     *
     * `$closedAt` null is a month still running: the account's own row is the
     * answer, marked `in_force_at_issue` — the current-month rule, not a claim
     * about history. Otherwise only a row whose start was recorded answers
     * (`recorded`); everything history does not reach is `plan_history_unknown`
     * (see the class note), and history that disagrees with the account is
     * `plan_history_out_of_step`.
     *
     * @param  list<AccountCommercialPlanPeriod>  $periods  oldest first
     * @return array{state:array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int},coverage:string}|array{reason:string}
     */
    public static function stateAt(StarlinkAccount $account, array $periods, ?CarbonImmutable $closedAt): array
    {
        $current = self::stateOf($account);
        if ($closedAt === null) {
            return ['state' => $current, 'coverage' => self::COVERAGE_IN_FORCE_AT_ISSUE];
        }

        $at = ProviderBillingBusinessTime::forStorage($closedAt);
        $hit = null;
        $next = null;
        foreach ($periods as $index => $period) {
            // Strictly before: a change made at the very instant a month closed
            // belongs to the month after it.
            if ($period->effective_from === null || $period->effective_from->lessThan($at)) {
                $hit = $period;
                $next = $periods[$index + 1] ?? null;
            }
        }

        // No row at all, an instant before the first recorded start, or the
        // state the first recorded change replaced (true at that change, from
        // a start nobody recorded): history does not reach this month.
        if ($hit === null || $hit->effective_from === null) {
            return ['reason' => self::UNKNOWN];
        }
        if ($next?->after_unrecorded_change === true
            || ($hit->effective_to === null && $hit->state() !== $current)) {
            return ['reason' => self::OUT_OF_STEP];
        }

        return ['state' => $hit->state(), 'coverage' => self::COVERAGE_RECORDED];
    }

    /** @return array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int} */
    public static function stateOf(StarlinkAccount $account): array
    {
        return self::normalize($account->only(self::FIELDS));
    }

    /**
     * @param  array<string,mixed>  $fields
     * @return array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int}
     */
    private static function normalize(array $fields): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? null;
            $out[$field] = $value === null ? null : (int) $value;
        }

        return $out;
    }
}
