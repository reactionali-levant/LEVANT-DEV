<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Dashboard\AnalyticsPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Where the request workload sits, by Classification and by Entity.
 *
 * Grouped in SQL on the stable ids the requests carry; names are looked up
 * once for the ids that appear. Every count here is inside the caller's
 * `RequestAnalyticsScope`, so a breakdown can only ever name branches whose
 * requests that person could already open.
 */
final readonly class RequestBreakdownAnalytics
{
    public function __construct(private RequestOperationsAnalytics $operations) {}

    /**
     * @return array<int,array{filed:int,done:int,not_done:int,open_now:int}> keyed by classification id
     */
    public function byClassification(RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        return $this->grouped('classification_id', $scope, $period);
    }

    /**
     * The busiest Entities: filed plus finished in the period, then open now.
     *
     * @return array<int,array{filed:int,done:int,not_done:int,open_now:int}> keyed by entity id, at most `$limit`
     */
    public function byEntity(RequestAnalyticsScope $scope, AnalyticsPeriod $period, int $limit): array
    {
        $rows = $this->grouped('entity_id', $scope, $period);
        uasort($rows, fn (array $a, array $b): int => [$b['filed'] + $b['done'], $b['open_now']] <=> [$a['filed'] + $a['done'], $a['open_now']]);

        return array_slice($rows, 0, $limit, true);
    }

    /** @return array<int,array{filed:int,done:int,not_done:int,open_now:int}> */
    private function grouped(string $column, RequestAnalyticsScope $scope, AnalyticsPeriod $period): array
    {
        $between = [$period->startForQuery(), $period->endForQuery()];
        $count = fn ($query) => $query->toBase()
            ->whereNotNull($column)
            ->select($column, DB::raw('COUNT(*) as n'))
            ->groupBy($column)
            ->pluck('n', $column);

        $filed = $count($scope->apply(IntakeSubmission::query())->whereBetween('created_at', $between));
        $done = $count($this->operations->finished($scope, $period, IntakeSubmission::STATUS_DONE));
        $notDone = $count($this->operations->finished($scope, $period, IntakeSubmission::STATUS_NOT_DONE));
        $open = $count($scope->apply(IntakeSubmission::query())->where('status', IntakeSubmission::STATUS_PENDING));

        $rows = [];
        foreach ([$filed, $done, $notDone, $open] as $series) {
            foreach ($series->keys() as $id) {
                $rows[(int) $id] = ['filed' => 0, 'done' => 0, 'not_done' => 0, 'open_now' => 0];
            }
        }
        foreach ($rows as $id => $row) {
            $rows[$id] = [
                'filed' => (int) ($filed[$id] ?? 0),
                'done' => (int) ($done[$id] ?? 0),
                'not_done' => (int) ($notDone[$id] ?? 0),
                'open_now' => (int) ($open[$id] ?? 0),
            ];
        }

        return $rows;
    }
}
