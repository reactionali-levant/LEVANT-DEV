<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use Carbon\CarbonImmutable;

/**
 * Median and tail of a set of durations, in hours.
 *
 * Computed in PHP because neither engine this application runs on offers the
 * same percentile function (SQLite has none), and the set is one period's
 * completions — bounded by the period, not by the table.
 *
 * Median is the middle value, or the mean of the two middle values. P90 and
 * P95 are nearest-rank: the smallest value at or above that share of the set,
 * so each is a duration that actually happened.
 */
final class DurationStatistics
{
    /**
     * @param  iterable<array{0:?string,1:?string}>  $pairs  [from, to] timestamps as stored
     * @return array{count:int,median_hours:?float,p90_hours:?float,p95_hours:?float}
     */
    public static function fromTimestampPairs(iterable $pairs, string $timezone): array
    {
        $hours = [];
        foreach ($pairs as [$from, $to]) {
            if ($from === null || $to === null) {
                continue;
            }
            $seconds = CarbonImmutable::parse($to, $timezone)->getTimestamp()
                - CarbonImmutable::parse($from, $timezone)->getTimestamp();
            // A negative span is a clock or data defect, not a fast request.
            if ($seconds >= 0) {
                $hours[] = $seconds / 3600;
            }
        }

        return self::summarize($hours);
    }

    /**
     * @param  list<float>  $hours
     * @return array{count:int,median_hours:?float,p90_hours:?float,p95_hours:?float}
     */
    public static function summarize(array $hours): array
    {
        sort($hours);
        $count = count($hours);
        if ($count === 0) {
            return ['count' => 0, 'median_hours' => null, 'p90_hours' => null, 'p95_hours' => null];
        }

        $middle = intdiv($count, 2);
        $median = $count % 2 === 1 ? $hours[$middle] : ($hours[$middle - 1] + $hours[$middle]) / 2;

        return [
            'count' => $count,
            'median_hours' => round($median, 1),
            'p90_hours' => round(self::nearestRank($hours, 0.90), 1),
            'p95_hours' => round(self::nearestRank($hours, 0.95), 1),
        ];
    }

    /** @param list<float> $sorted */
    private static function nearestRank(array $sorted, float $share): float
    {
        $rank = (int) ceil($share * count($sorted));

        return $sorted[max(0, $rank - 1)];
    }

    public static function hoursSince(?string $timestamp, CarbonImmutable $now): ?float
    {
        if ($timestamp === null) {
            return null;
        }

        $seconds = $now->getTimestamp() - CarbonImmutable::parse($timestamp, $now->getTimezone())->getTimestamp();

        return round(max(0, $seconds) / 3600, 1);
    }
}
