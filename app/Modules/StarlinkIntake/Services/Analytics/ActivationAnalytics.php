<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Platform\Dashboard\AnalyticsPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The activation workflow as Billing works it: what is waiting now, and what
 * Billing decided in the period.
 *
 * Read from `intake_activation_jobs`, the workflow's own record. A decision is
 * filed under `processed_at`, written once by `ActivationWorkflowService` when
 * Billing activates or fails the job — never under the request's filing date.
 *
 * Counts only, and deliberately no hierarchy: Billing processes every job but
 * holds no account or branch visibility, so a breakdown by Classification
 * would hand it data its own pages refuse.
 */
final readonly class ActivationAnalytics
{
    /** @return array<string,mixed> */
    public function summarize(AnalyticsPeriod $period, CarbonImmutable $now): array
    {
        $activeStatuses = array_values(array_map(
            fn (ActivationStatus $status): string => $status->value,
            array_filter(ActivationStatus::cases(), fn (ActivationStatus $status): bool => $status->isActive()),
        ));
        $between = [$period->startForQuery(), $period->endForQuery()];

        $waiting = IntakeActivationJob::query()->toBase()
            ->whereIn('status', $activeStatuses)
            ->select('status', DB::raw('COUNT(*) as n'), DB::raw('MIN(created_at) as oldest'))
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $decided = fn () => IntakeActivationJob::query()->toBase()
            ->whereIn('status', [ActivationStatus::Activated->value, ActivationStatus::Failed->value])
            ->whereBetween('processed_at', $between);

        $outcomes = $decided()->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');
        $activated = (int) ($outcomes[ActivationStatus::Activated->value] ?? 0);
        $failed = (int) ($outcomes[ActivationStatus::Failed->value] ?? 0);

        $oldest = $waiting->pluck('oldest')->filter()->min();

        return [
            'waiting_now' => array_combine(
                $activeStatuses,
                array_map(fn (string $status): int => (int) ($waiting[$status]->n ?? 0), $activeStatuses),
            ),
            'waiting_total' => (int) $waiting->sum('n'),
            'oldest_waiting_hours' => DurationStatistics::hoursSince($oldest, $now),
            'activated' => $activated,
            'failed' => $failed,
            // Null, not zero, when nothing was decided: 0% would claim every
            // decision failed.
            'success_rate' => $activated + $failed === 0 ? null : round($activated / ($activated + $failed) * 100, 1),
            'by_package' => $this->split(
                $decided()->where('status', ActivationStatus::Activated->value),
                'package',
                array_map(fn (ActivationPackage $p): string => $p->value, ActivationPackage::cases()),
            ),
            'by_device_type' => $this->split(
                $decided()->where('status', ActivationStatus::Activated->value),
                'device_type',
                array_map(fn (DeviceType $t): string => $t->value, DeviceType::cases()),
            ),
            'processing_time' => DurationStatistics::fromTimestampPairs(
                $decided()->get(['created_at', 'processed_at'])->map(fn ($row): array => [$row->created_at, $row->processed_at]),
                $now->getTimezone()->getName(),
            ),
            'trend' => $this->trend($decided(), $period),
        ];
    }

    /**
     * @param  list<string>  $known
     * @return array<string,int> every known value, plus `other` for anything else
     */
    private function split(Builder $query, string $column, array $known): array
    {
        $counts = $query->select($column, DB::raw('COUNT(*) as n'))->groupBy($column)->pluck('n', $column);

        $split = array_fill_keys($known, 0) + ['other' => 0];
        foreach ($counts as $value => $n) {
            $key = in_array((string) $value, $known, true) ? (string) $value : 'other';
            $split[$key] += (int) $n;
        }

        return $split;
    }

    /** @return list<array{date:string,activated:int,failed:int}> */
    private function trend(Builder $decided, AnalyticsPeriod $period): array
    {
        $rows = $decided
            ->selectRaw('DATE(processed_at) as day, status, COUNT(*) as n')
            ->groupBy('day', 'status')
            ->get();

        $series = [];
        foreach ($period->days() as $day) {
            $series[$day] = ['date' => $day, 'activated' => 0, 'failed' => 0];
        }
        foreach ($rows as $row) {
            $day = (string) $row->day;
            if (isset($series[$day])) {
                $series[$day][$row->status === ActivationStatus::Activated->value ? 'activated' : 'failed'] += (int) $row->n;
            }
        }

        return array_values($series);
    }
}
