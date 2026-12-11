<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\DueDates;

use App\Modules\Accounts\ValueObjects\CurrentMonthDueDate;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps `payment_due_date` in the current calendar month for every account.
 *
 * `payment_due_date` is the account's Starlink billing day projected into the
 * CURRENT month (`CurrentMonthDueDate`). Provider Sync writes it, but only for
 * an account somebody opens — so without this, a line nobody touched since
 * October still said October in November. This projects it again, from the
 * one recurring source: `payment_date`, the billing day as Starlink states it
 * (`1` … `31`). Never from the previous due date — November's 30 would then
 * be December's 30 for a day-31 account, for ever — and never from anything
 * else either (activation, today's day, payments, the browser's clock).
 *
 * ## Which rows
 *
 * Every row whose `payment_date` `CurrentMonthDueDate` accepts — archived or
 * not, any status, any hierarchy, synced or not: this is calendar
 * maintenance, not anybody's scoped work. A row with no billing day, or one
 * that is not a day (`0`, `32`, `2026-10-15`, text), is left exactly as it is
 * and counted; its due date is not a source and nothing is guessed from it.
 *
 * ## Set-based, and safe beside Provider Sync
 *
 * One read of the distinct `payment_date` spellings with their counts, then
 * one UPDATE per valid spelling — a few dozen statements for the whole
 * estate, no model loaded. Each UPDATE names the exact spelling its target
 * was computed from, inside the statement:
 *
 *     UPDATE … SET payment_due_date = '2026-11-15'
 *      WHERE payment_date = '15'
 *        AND (payment_due_date IS NULL OR DATE(payment_due_date) <> '2026-11-15')
 *
 * so the pair cannot split. If Provider Sync rewrites `payment_date` and
 * `payment_due_date` first, the row no longer matches and is left alone; if
 * this writes first, Provider Sync's later write lands whole. Reading the ids
 * first and updating by id would let an old day's date overwrite a fresh one.
 * Each statement commits on its own, so no lock outlives it.
 *
 * ## Not an edit
 *
 * The query builder writes `payment_due_date` and nothing else: no
 * `updated_at`, no `updated_by_user_id`, no model events, no per-row audit. A
 * calendar rollover is not a person's change or a provider observation, and
 * must not make the estate look freshly edited every month. A run is audited
 * once (`account.payment_due_dates_refreshed`, no actor). A row already in
 * this month is not written, so a second run in the same month writes nothing.
 */
final readonly class CurrentMonthDueDateRefresher
{
    public const AUDIT_ACTION = 'account.payment_due_dates_refreshed';

    /** Enough rows to find the legacy values, not a listing of them. */
    private const INVALID_SAMPLE = 10;

    public function __construct(private AuditLogger $audit) {}

    public function refresh(CarbonImmutable $now, bool $dryRun = false): CurrentMonthDueDateRefresh
    {
        // The month as the rule itself sees it, so its timezone has one home.
        $month = substr((string) CurrentMonthDueDate::for(1, $now), 0, 7);
        $examined = $valid = $changed = $current = $missing = $invalid = 0;
        $invalidValues = [];

        foreach ($this->billingDays() as $raw => $rows) {
            $examined += $rows;
            $raw = (string) $raw;
            if (trim($raw) === '') {
                $missing += $rows;

                continue;
            }

            $target = CurrentMonthDueDate::for($raw, $now);
            if ($target === null) {
                $invalid += $rows;
                $invalidValues[] = $raw;

                continue;
            }

            $valid += $rows;
            $stale = $this->stale($raw, $target);
            $written = $dryRun ? $stale->count() : $stale->update(['payment_due_date' => $target]);
            $changed += $written;
            $current += max(0, $rows - $written);
        }

        $result = new CurrentMonthDueDateRefresh(
            month: $month,
            dryRun: $dryRun,
            examined: $examined,
            valid: $valid,
            changed: $changed,
            current: $current,
            missing: $missing,
            invalid: $invalid,
            invalidSample: $this->sample($invalidValues),
        );

        if (! $dryRun) {
            $this->audit->success('accounts', self::AUDIT_ACTION, null, [
                'month' => $month,
                'changed' => $changed,
                'unchanged' => $current,
                'skipped_missing' => $missing,
                'skipped_invalid' => $invalid,
            ]);
        }

        return $result;
    }

    /**
     * Each distinct `payment_date` spelling and how many rows hold it. Null
     * and blank both come back as `''`: neither is a day.
     *
     * @return array<string,int>
     */
    private function billingDays(): array
    {
        $days = [];
        $groups = DB::table('starlink_accounts')
            ->select('payment_date')
            ->selectRaw('COUNT(*) AS n')
            ->groupBy('payment_date')
            ->get();
        foreach ($groups as $group) {
            $key = (string) ($group->payment_date ?? '');
            $days[$key] = ($days[$key] ?? 0) + (int) $group->n;
        }

        return $days;
    }

    /** Rows holding exactly this spelling whose due date is not yet `$target`. */
    private function stale(string $raw, string $target): Builder
    {
        return DB::table('starlink_accounts')
            ->where('payment_date', $raw)
            ->where(fn (Builder $q): Builder => $q->whereNull('payment_due_date')->orWhereDate('payment_due_date', '<>', $target));
    }

    /**
     * @param  list<string>  $values
     * @return list<array{id:int,account_number:string,payment_date:string}>
     */
    private function sample(array $values): array
    {
        if ($values === []) {
            return [];
        }

        return DB::table('starlink_accounts')
            ->whereIn('payment_date', $values)
            ->orderBy('id')
            ->limit(self::INVALID_SAMPLE)
            ->get(['id', 'account_number', 'payment_date'])
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'account_number' => (string) $row->account_number,
                'payment_date' => (string) $row->payment_date,
            ])
            ->all();
    }
}
