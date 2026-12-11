<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\IntakeSlaPolicy;
use App\Platform\Dashboard\AnalyticsPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How requests move: who is waiting on a Supervisor, what Operators
 * re-classified, and how long finishing takes.
 */
final readonly class RequestWorkflowAnalytics
{
    public function __construct(
        private RequestOperationsAnalytics $operations,
        private IntakeSlaPolicy $sla,
    ) {}

    /**
     * Supervisor decisions.
     *
     * Only the Classification this person SUPERVISES — an Operator assignment
     * beside it widens the request numbers, never whose approvals they see.
     *
     * `approved` counts decisions a Supervisor made (a trusted initiator's own
     * request commits with no approver at all, and is not an approval), and
     * reads the request as it is now: a conversion re-evaluates the gate, so an
     * approval an Operator later superseded is no longer on the row.
     *
     * @return array{pending_now:int,approved:int,rejected:int,oldest_pending_hours:?float,wait:array{count:int,median_hours:?float,p90_hours:?float,p95_hours:?float}}
     */
    public function approvals(RequestAnalyticsScope $scope, AnalyticsPeriod $period, CarbonImmutable $now): array
    {
        $base = fn (): Builder => $this->approvalScope($scope);
        $between = [$period->startForQuery(), $period->endForQuery()];

        $pending = $base()->toBase()
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('approval_status', IntakeSubmission::APPROVAL_PENDING)
            ->selectRaw('COUNT(*) as n, MIN(approval_requested_at) as oldest')
            ->first();

        $approved = $base()
            ->where('approval_status', IntakeSubmission::APPROVAL_APPROVED)
            ->where(fn (Builder $q) => $q->whereNotNull('approved_by_supervisor_id')->orWhereNotNull('approved_by_operator_id'))
            ->whereBetween('approved_at', $between);

        return [
            'pending_now' => (int) ($pending->n ?? 0),
            'approved' => (clone $approved)->count(),
            'rejected' => $base()
                ->where('approval_status', IntakeSubmission::APPROVAL_REJECTED)
                ->whereBetween('rejected_at', $between)
                ->count(),
            'oldest_pending_hours' => DurationStatistics::hoursSince($pending->oldest ?? null, $now),
            'wait' => DurationStatistics::fromTimestampPairs(
                (clone $approved)->toBase()->get(['approval_requested_at', 'approved_at'])
                    ->map(fn ($row): array => [$row->approval_requested_at, $row->approved_at]),
                $now->getTimezone()->getName(),
            ),
        ];
    }

    /**
     * Operator re-classifications.
     *
     * A conversion is its own event, recorded once per change in
     * `intake_submission_conversions`. A request converted twice counts twice
     * here and once — as its final type, if it finished — among operations.
     *
     * A conversion the Classification Supervisor REJECTED changed nothing —
     * the request went back to its type — so it is not counted; one still
     * waiting for them is, as a gated conversion always was.
     *
     * The rate is a cohort: of the requests FILED in the period, how many have
     * been converted at least once by now — a conversion that stood, not one
     * that was rejected (`command_revision` alone moves on a rejection too).
     *
     * @return array{total:int,requests:int,pairs:list<array{from:string,to:string,count:int}>,filed:int,filed_converted:int,by_you:?int}
     */
    public function conversions(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $between = [$period->startForQuery(), $period->endForQuery()];
        $inScope = $scope->apply(IntakeSubmission::query())->select('id');

        $events = IntakeSubmissionConversion::query()
            ->whereIn('submission_id', $inScope)
            ->whereBetween('created_at', $between)
            ->whereDoesntHave('decision', fn ($q) => $q->where('decision', IntakeSubmissionConversionDecision::REJECTED));

        $pairs = (clone $events)->toBase()
            ->select('from_command', 'to_command', DB::raw('COUNT(*) as n'))
            ->groupBy('from_command', 'to_command')
            ->get()
            ->map(fn ($row): array => ['from' => (string) $row->from_command, 'to' => (string) $row->to_command, 'count' => (int) $row->n])
            ->sortByDesc('count')
            ->values()
            ->all();

        $filed = $scope->apply(IntakeSubmission::query())->whereBetween('created_at', $between);

        return [
            'total' => array_sum(array_column($pairs, 'count')),
            'requests' => (clone $events)->distinct()->count('submission_id'),
            'pairs' => $pairs,
            'filed' => (clone $filed)->count(),
            'filed_converted' => (clone $filed)
                ->whereHas('conversions', fn ($q) => $q->whereDoesntHave('decision', fn ($d) => $d->where('decision', IntakeSubmissionConversionDecision::REJECTED)))
                ->count(),
            'by_you' => $scope->operatorUserId === null
                ? null
                : (clone $events)->where('converted_by_user_id', $scope->operatorUserId)->count(),
        ];
    }

    /**
     * How long finishing took, and what is waiting too long now.
     *
     * Lead time runs from filing to the moment the request reached its final
     * status, for requests that finished in the period — done or not done,
     * never a Supervisor's refusal. It includes any wait for approval, because
     * that is the time the requester waited.
     *
     * @return array{lead_time:array{count:int,median_hours:?float,p90_hours:?float,p95_hours:?float},oldest_open_hours:?float,overdue_now:int}
     */
    public function performance(RequestAnalyticsScope $scope, AnalyticsPeriod $period, CarbonImmutable $now): array
    {
        $finished = $scope->apply(IntakeSubmission::query())
            ->toBase()
            ->whereIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->where('approval_status', '<>', IntakeSubmission::APPROVAL_REJECTED)
            ->whereBetween('status_updated_at', [$period->startForQuery(), $period->endForQuery()])
            ->get(['created_at', 'status_updated_at'])
            ->map(fn ($row): array => [$row->created_at, $row->status_updated_at]);

        $open = $scope->apply(IntakeSubmission::query())
            ->toBase()
            ->where('status', IntakeSubmission::STATUS_PENDING);

        return [
            'lead_time' => DurationStatistics::fromTimestampPairs($finished, $now->getTimezone()->getName()),
            'oldest_open_hours' => DurationStatistics::hoursSince((clone $open)->min('created_at'), $now),
            'overdue_now' => $this->overdue(clone $open, $now),
        ];
    }

    /**
     * Open requests older than their type's SLA — the definition the SLA page
     * uses, from `IntakeSlaPolicy`, in one conditional count.
     */
    private function overdue(\Illuminate\Database\Query\Builder $open, CarbonImmutable $now): int
    {
        $types = $this->operations->types();
        $clauses = [];
        $bindings = [];
        foreach ($types as $type) {
            $clauses[] = '(command = ? AND created_at < ?)';
            $bindings[] = $type;
            $bindings[] = $now->subHours($this->sla->hoursFor($type))->format('Y-m-d H:i:s');
        }
        // A type the registry does not name falls to the default, as it does
        // on the SLA page.
        $clauses[] = '(command NOT IN ('.implode(',', array_fill(0, count($types), '?')).') AND created_at < ?)';
        array_push($bindings, ...$types);
        $bindings[] = $now->subHours(IntakeSlaPolicy::DEFAULT_HOURS)->format('Y-m-d H:i:s');

        return (int) $open->whereRaw('('.implode(' OR ', $clauses).')', $bindings)->count();
    }

    /** @return Builder<IntakeSubmission> */
    private function approvalScope(RequestAnalyticsScope $scope): Builder
    {
        $query = IntakeSubmission::query();
        if ($scope->global) {
            return $query;
        }

        return $scope->supervisedClassificationId === null
            ? $query->whereRaw('0 = 1')
            : $query->where('classification_id', $scope->supervisedClassificationId);
    }
}
