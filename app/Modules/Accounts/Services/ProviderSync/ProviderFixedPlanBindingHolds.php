<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which accounts a plan-change execution keeps out of the fixed-plan binding —
 * read-only, to review what the narrowed hold releases.
 *
 * `ProviderFixedPlanBinding` held an account as `plan_change_owned` whenever an
 * execution of it kept `active_slot` = 1, which every state but a refusal does,
 * a verified one included. This lists every account with such an execution and
 * says, from LEVANT's own rows, where it stands:
 *
 * - `still_owned` — a pending plan-change request, an execution not yet
 *   verified (granted, scheduled, of unknown outcome), or a verified one with
 *   no verification time (the binding cannot order a read against it) holds it
 *   before the fix and after. An old one is a request somebody has to resolve,
 *   not a defect.
 * - `released_by_fix` — only verified executions: the old rule holds it, the
 *   new one does not. POTENTIALLY affected; the next sync still runs every
 *   other gate before it binds anything.
 *
 * Present ownership (`hold`) is read from the rows as they are now — a
 * soft-deleted request owns nothing, as in the binding. Historical
 * attribution (`evidence`) is not: whether a past run was held by the old
 * rule depends on what existed WHILE it ran. `confirmed_held` needs its
 * latest evaluated binding to be `held / plan_change_owned` on a read taken at
 * least a second after its latest verification, and no other possible
 * holder: no plan-change request — soft-deleted ones included — and no
 * execution — refused ones included — that existed by the run and moved
 * (updated, refused, deleted) at or after its start, when it may still have
 * been pending or in flight. A missing time counts as possibly during the
 * run. Anything less is `not_confirmed`: unproven, not cleared. `plan_difference` comes from
 * `ProviderFixedPlanBindingReport`: true when the reviewed catalogue names
 * another plan for what the line was last read on (LEVANT holds a plan the
 * line was not last read on), false when it already matches, null when the
 * report has no verdict for it.
 *
 * Nothing is written, locked or audited. Rows carry internal ids, states,
 * times and plan keys — no account numbers, names, ACC numbers or prices.
 */
final readonly class ProviderFixedPlanBindingHolds
{
    public const STILL_OWNED = 'still_owned';

    public const RELEASED_BY_FIX = 'released_by_fix';

    public const CONFIRMED_HELD = 'confirmed_held';

    public const NOT_CONFIRMED = 'not_confirmed';

    public function __construct(private ProviderFixedPlanBindingReport $report) {}

    /** @return array{generated_at: string, mode: string, counts: array<string,int>, rows: list<array<string,mixed>>} */
    public function build(): array
    {
        $executions = IntakePlanChangeExecution::query()->whereNotNull('starlink_account_id')->where('active_slot', 1)
            ->orderBy('id')->get(['id', 'starlink_account_id', 'state', 'verified_at', 'verified_via', 'target_plan_id', 'execution_kind'])
            ->groupBy('starlink_account_id');
        $accountIds = array_map('intval', $executions->keys()->all());
        $numbers = StarlinkAccount::query()->whereIn('id', $accountIds)->pluck('account_number', 'id');
        // Account numbers only match requests to accounts; they are never reported.
        $requestQuery = static fn () => IntakeSubmission::query()->where('command', 'plan_change')->where('identifier_type', 'account_number')
            ->whereIn('identifier_value', $numbers->map(static fn ($n): string => (string) $n)->values()->all());
        $requests = $requestQuery()->get(['identifier_value', 'status'])->groupBy('identifier_value');
        // History, not ownership: a request deleted after a run may have held it.
        $requestHistory = $requestQuery()->withTrashed()->get(['identifier_value', 'created_at', 'updated_at', 'deleted_at'])->groupBy('identifier_value');
        $refused = IntakePlanChangeExecution::query()->whereIn('starlink_account_id', $accountIds)->where('state', IntakePlanChangeExecution::STATE_REFUSED)
            ->get(['starlink_account_id', 'claimed_at', 'created_at', 'updated_at'])->groupBy('starlink_account_id');
        $bindings = $this->lastBindings($accountIds);
        $verdicts = $accountIds === [] ? collect() : collect($this->report->build()['rows'])->keyBy('account_id');

        $rows = [];
        foreach ($executions as $accountId => $held) {
            $accountId = (int) $accountId;
            $accountRequests = $requests->get((string) ($numbers[$accountId] ?? ''), collect());
            $pending = $accountRequests->where('status', IntakeSubmission::STATUS_PENDING)->count();
            $unfinished = $held->filter(static fn (IntakePlanChangeExecution $e): bool => $e->state !== IntakePlanChangeExecution::STATE_VERIFIED)->count();
            // `ProviderFixedPlanBinding::executionOwns()` holds these too.
            $untimed = $held->filter(static fn (IntakePlanChangeExecution $e): bool => $e->state === IntakePlanChangeExecution::STATE_VERIFIED && $e->verified_at === null)->count();
            $verdict = $verdicts->get($accountId);
            $row = [
                'account_id' => $accountId,
                'hold' => $pending > 0 || $unfinished > 0 || $untimed > 0 ? self::STILL_OWNED : self::RELEASED_BY_FIX,
                'held_now_by' => array_values(array_filter([$pending > 0 ? 'pending_request' : null, $unfinished > 0 ? 'unfinished_execution' : null,
                    $untimed > 0 ? 'verification_time_missing' : null])),
                'executions' => $held->map(static fn (IntakePlanChangeExecution $e): array => [
                    'id' => (int) $e->id, 'state' => (string) $e->state,
                    'kind' => $e->execution_kind !== null ? 'data_block' : ($e->target_plan_id !== null ? 'plan' : 'package'),
                    'verified_at' => $e->verified_at?->toISOString(), 'verified_via' => $e->verified_via,
                ])->values()->all(),
                'pending_requests' => $pending,
                'last_binding' => $bindings[$accountId] ?? null,
                'evidence' => null,
                'plan_difference' => $verdict === null ? null : in_array($verdict['verdict'], [ProviderFixedPlanBindingReport::WOULD_REBIND, ProviderFixedPlanBindingReport::WOULD_BIND_UNLINKED], true),
                'current_plan_key' => $verdict['current_plan_key'] ?? null,
                'mapped_plan_key' => $verdict['mapped_plan_key'] ?? null,
            ];
            if ($row['hold'] === self::RELEASED_BY_FIX) {
                $row['evidence'] = $this->confirmedHeld($held, $requestHistory->get((string) ($numbers[$accountId] ?? ''), collect()),
                    $refused->get($accountId, collect()), $bindings[$accountId] ?? null) ? self::CONFIRMED_HELD : self::NOT_CONFIRMED;
            }
            $rows[] = $row;
        }

        $released = array_values(array_filter($rows, static fn (array $r): bool => $r['hold'] === self::RELEASED_BY_FIX));
        $confirmed = array_values(array_filter($released, static fn (array $r): bool => $r['evidence'] === self::CONFIRMED_HELD));

        return [
            'generated_at' => CarbonImmutable::now()->toISOString(),
            'mode' => ProviderFixedPlanComparison::mode(),
            'counts' => [
                'accounts_with_a_held_slot' => count($rows),
                self::STILL_OWNED => count($rows) - count($released),
                self::RELEASED_BY_FIX => count($released),
                'released_confirmed_held' => count($confirmed),
                'released_confirmed_held_with_plan_difference' => count(array_filter($confirmed, static fn (array $r): bool => $r['plan_difference'] === true)),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, IntakePlanChangeExecution>  $held  the account's slot-holding executions (all verified here)
     * @param  Collection<int, IntakeSubmission>  $requests  its plan-change requests, soft-deleted ones included
     * @param  Collection<int, IntakePlanChangeExecution>  $refused  its refused executions
     * @param  array{state: ?string, reason: ?string, observed_at: ?string, started_at: ?string, completed_at: ?string}|null  $binding
     */
    private function confirmedHeld(Collection $held, Collection $requests, Collection $refused, ?array $binding): bool
    {
        if ($binding === null || $binding['state'] !== 'held' || $binding['reason'] !== 'plan_change_owned'
            || $binding['observed_at'] === null || $binding['started_at'] === null || $binding['completed_at'] === null) {
            return false;
        }
        $latestVerified = $held->max(static fn (IntakePlanChangeExecution $e): ?int => $e->verified_at?->getTimestamp());
        $observed = CarbonImmutable::parse($binding['observed_at'])->getTimestamp();
        $started = CarbonImmutable::parse($binding['started_at'])->getTimestamp();
        $completed = CarbonImmutable::parse($binding['completed_at'])->getTimestamp();
        // The new rule would have released a read at least a second after the
        // verification.
        if ($latestVerified === null || $observed < $latestVerified + 1) {
            return false;
        }

        // Another row that existed by the run and moved at or after its start
        // may have been what held it.
        $mayHaveHeld = static fn (?int $existedAt, array $movedAt): bool => ($existedAt === null || $existedAt <= $completed)
            && (in_array(null, $movedAt, true) || max($movedAt) >= $started);
        foreach ($requests as $request) {
            $moved = [$request->updated_at?->getTimestamp()];
            if ($request->deleted_at !== null) {
                $moved[] = $request->deleted_at->getTimestamp();
            }
            if ($mayHaveHeld($request->created_at?->getTimestamp(), $moved)) {
                return false;
            }
        }
        foreach ($refused as $execution) {
            if ($mayHaveHeld(($execution->claimed_at ?? $execution->created_at)?->getTimestamp(), [$execution->updated_at?->getTimestamp()])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each account's latest completed sync that EVALUATED a binding (not off
     * mode's `disabled` marker), with the time its read was taken.
     *
     * @param  list<int>  $accountIds
     * @return array<int, array{state: ?string, reason: ?string, observed_at: ?string, started_at: ?string, completed_at: ?string}>
     */
    private function lastBindings(array $accountIds): array
    {
        $out = [];
        foreach (array_chunk($accountIds, 500) as $chunk) {
            $runs = ProviderSyncRun::query()->whereIn('starlink_account_id', $chunk)
                ->where('status', ProviderSyncRun::STATUS_COMPLETED)
                ->where('result', 'like', '%fixed_plan_binding%')
                ->select(['id', 'starlink_account_id', 'result', 'observed_at', 'started_at', 'completed_at'])
                ->lazyByIdDesc(500);
            foreach ($runs as $run) {
                $account = (int) $run->starlink_account_id;
                $binding = $run->result['fixed_plan_binding'] ?? null;
                if (isset($out[$account]) || ! is_array($binding) || ($binding['state'] ?? null) === 'disabled') {
                    continue;
                }
                $out[$account] = [
                    'state' => $binding['state'] ?? null,
                    'reason' => $binding['reason'] ?? null,
                    'observed_at' => $run->observed_at?->toISOString(),
                    'started_at' => $run->started_at?->toISOString(),
                    'completed_at' => $run->completed_at?->toISOString(),
                ];
            }
        }

        return $out;
    }
}
