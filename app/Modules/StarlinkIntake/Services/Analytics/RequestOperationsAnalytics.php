<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Platform\Dashboard\AnalyticsPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What work happened in a period, and what is open now.
 *
 * ## Two different truths, never merged
 *
 * An OPERATION is an event: a request of that type that finished successfully
 * (`status = done`) inside the period, filed under the moment it finished —
 * `status_updated_at`, the time the request reached the status it holds — and
 * never the moment it was filed. A device stopped on the 5th and reactivated on
 * the 10th is one stop and one reactivation for the month, whatever the device
 * is doing today; what it is doing today is the inventory section's business
 * (`service_status`), not this one's.
 *
 * The type is the request's CURRENT command. A fault an Operator converted to a
 * reactivation and then finished is one reactivation and no fault; the
 * conversion itself is counted by `RequestWorkflowAnalytics`.
 *
 * `not_done` is an outcome and never an operation. A request a Supervisor
 * REFUSED is `not_done` too, but it never reached anybody's hands — it carries
 * `rejected_at` and no `status_updated_at` — so it is counted as a rejection
 * and excluded from `not_done` explicitly rather than by accident.
 *
 * Soft-deleted requests are excluded, as they are from every request list.
 */
final readonly class RequestOperationsAnalytics
{
    /** A converted request whose history is missing: its filed type is not known. */
    public const UNKNOWN_FILED_TYPE = 'unknown';

    public function __construct(private CommandRegistry $registry) {}

    /**
     * @return array{types:list<string>,operations:array<string,array{count:int,devices:int}>,total:int}
     */
    public function operations(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $counts = $this->operationsQuery($scope, $period)
            ->toBase()
            ->select('command', DB::raw('COUNT(*) as n'))
            ->groupBy('command')
            ->pluck('n', 'command');

        // Distinct device identifiers per type: twelve stops on ten devices is
        // twelve operations and ten devices, and both are true.
        $devices = DB::query()
            ->fromSub(
                $this->operationsQuery($scope, $period)
                    ->toBase()
                    ->select(['command', 'identifier_type', 'identifier_value'])
                    ->distinct(),
                'finished_devices',
            )
            ->select('command', DB::raw('COUNT(*) as n'))
            ->groupBy('command')
            ->pluck('n', 'command');

        $operations = [];
        foreach ($this->types() as $type) {
            $operations[$type] = [
                'count' => (int) ($counts[$type] ?? 0),
                'devices' => (int) ($devices[$type] ?? 0),
            ];
        }

        return [
            'types' => $this->types(),
            'operations' => $operations,
            'total' => array_sum(array_column($operations, 'count')),
        ];
    }

    /**
     * Every operation of the period, of every type: the ONE definition.
     *
     * The dashboard's counts group this; the drill-down page and both Excel
     * files list `operationRows()`, which is this narrowed to one type and
     * nothing else. So «5 عمليات» on a card and the five rows behind it are
     * the same query by construction — a second copy of the filter is how a
     * card and its list come to disagree.
     *
     * @return Builder<IntakeSubmission>
     */
    public function operationsQuery(RequestAnalyticsScope $scope, AnalyticsPeriod $period): Builder
    {
        return $this->finished($scope, $period, IntakeSubmission::STATUS_DONE);
    }

    /**
     * The operations of one type — the rows behind one card.
     *
     * `$type` must be one of `types()`; the controller refuses anything else
     * before this is reached, so a crafted value never becomes a filter.
     *
     * @return Builder<IntakeSubmission>
     */
    public function operationRows(RequestAnalyticsScope $scope, AnalyticsPeriod $period, string $type): Builder
    {
        return $this->operationsQuery($scope, $period)->where('command', $type);
    }

    /**
     * @return array{filed:int,done:int,not_done:int,rejected:int,open_now:int,awaiting_approval_now:int,actionable_now:int}
     */
    public function outcomes(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $open = $scope->apply(IntakeSubmission::query())
            ->toBase()
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->select('approval_status', DB::raw('COUNT(*) as n'))
            ->groupBy('approval_status')
            ->pluck('n', 'approval_status');

        return [
            'filed' => $scope->apply(IntakeSubmission::query())
                ->whereBetween('created_at', [$period->startForQuery(), $period->endForQuery()])
                ->count(),
            'done' => $this->operationsQuery($scope, $period)->count(),
            'not_done' => $this->finished($scope, $period, IntakeSubmission::STATUS_NOT_DONE)->count(),
            'rejected' => $scope->apply(IntakeSubmission::query())
                ->where('approval_status', IntakeSubmission::APPROVAL_REJECTED)
                ->whereBetween('rejected_at', [$period->startForQuery(), $period->endForQuery()])
                ->count(),
            'open_now' => (int) $open->sum(),
            'awaiting_approval_now' => (int) ($open[IntakeSubmission::APPROVAL_PENDING] ?? 0),
            // Named positively, exactly as `isOperatorActionable()` names them.
            'actionable_now' => (int) ($open[IntakeSubmission::APPROVAL_NOT_REQUIRED] ?? 0)
                + (int) ($open[IntakeSubmission::APPROVAL_APPROVED] ?? 0),
        ];
    }

    /**
     * Requests FILED in the period, by the type they were FILED as.
     *
     * Not the current `command`: an Operator's conversion rewrites that, and a
     * fault converted to a reactivation was still asked for as a fault. This
     * section answers what requesters submitted; `operations()` answers what
     * was done, and `conversions()` how often the two differ.
     *
     * The filed type is read from the immutable history, never stored twice:
     * an unconverted request (`command_revision = 0`) is still its own
     * `command`, and a converted one was filed as the `from_command` of its
     * FIRST conversion. `RequestConversionService` writes the history row, the
     * new command and the revision in one transaction, and the revision column
     * arrived with the history table, so a revision above 0 always has one.
     * Should a row ever break that, it is counted as `unknown` rather than
     * given a type its history does not show.
     *
     * One statement: the history is read by a correlated subquery on the
     * `(submission_id, revision)` unique index, and only for converted rows.
     *
     * @return array<string,int> every request type, plus `unknown`
     */
    public function filedByType(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $firstConversion = DB::table('intake_submission_conversions', 'first_conversion')
            ->select('first_conversion.from_command')
            ->whereColumn('first_conversion.submission_id', 'intake_submissions.id')
            ->orderBy('first_conversion.revision')
            ->limit(1);

        $counts = $scope->apply(IntakeSubmission::query())
            ->toBase()
            ->whereBetween('intake_submissions.created_at', [$period->startForQuery(), $period->endForQuery()])
            ->selectRaw(
                'CASE WHEN intake_submissions.command_revision = 0 THEN intake_submissions.command'
                .' ELSE ('.$firstConversion->toSql().') END as filed_type, COUNT(*) as n',
                $firstConversion->getBindings(),
            )
            ->groupBy('filed_type')
            ->get();

        $mix = array_fill_keys($this->types(), 0) + [self::UNKNOWN_FILED_TYPE => 0];
        foreach ($counts as $row) {
            $type = $row->filed_type === null ? self::UNKNOWN_FILED_TYPE : (string) $row->filed_type;
            if (array_key_exists($type, $mix)) {
                $mix[$type] += (int) $row->n;
            }
        }

        return $mix;
    }

    /**
     * One point per calendar day: each operation type finished that day, and
     * the requests that finished not done.
     *
     * @return list<array<string,int|string>>
     */
    public function dailyTrend(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $rows = $scope->apply(IntakeSubmission::query())
            ->toBase()
            ->whereIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->where('approval_status', '<>', IntakeSubmission::APPROVAL_REJECTED)
            ->whereBetween('status_updated_at', [$period->startForQuery(), $period->endForQuery()])
            ->selectRaw('DATE(status_updated_at) as day, status, command, COUNT(*) as n')
            ->groupBy('day', 'status', 'command')
            ->get();

        $empty = array_fill_keys($this->types(), 0) + ['not_done' => 0];
        $series = [];
        foreach ($period->days() as $day) {
            $series[$day] = ['date' => $day] + $empty;
        }
        foreach ($rows as $row) {
            $day = (string) $row->day;
            if (! isset($series[$day])) {
                continue;
            }
            if ($row->status === IntakeSubmission::STATUS_NOT_DONE) {
                $series[$day]['not_done'] += (int) $row->n;
            } elseif (array_key_exists((string) $row->command, $empty)) {
                $series[$day][(string) $row->command] += (int) $row->n;
            }
        }

        return array_values($series);
    }

    /** @return list<string> the request types, in the registry's order */
    public function types(): array
    {
        return $this->registry->keys();
    }

    /**
     * Requests that reached `$status` inside the period.
     *
     * @return Builder<IntakeSubmission>
     */
    public function finished(RequestAnalyticsScope $scope, AnalyticsPeriod $period, string $status): Builder
    {
        return $scope->apply(IntakeSubmission::query())
            ->where('status', $status)
            ->where('approval_status', '<>', IntakeSubmission::APPROVAL_REJECTED)
            ->whereBetween('status_updated_at', [$period->startForQuery(), $period->endForQuery()]);
    }
}
