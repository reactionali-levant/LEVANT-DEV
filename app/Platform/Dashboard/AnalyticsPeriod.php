<?php

declare(strict_types=1);

namespace App\Platform\Dashboard;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The window an event metric is counted in, decided by the server.
 *
 * Boundaries are computed in the APPLICATION timezone, the one every timestamp
 * is written in, and returned to the client so it never works them out itself:
 * a browser in another timezone that computed "this month" locally would file a
 * completion at 23:30 on the 31st under a different month from the database.
 *
 * Both ends are inclusive, at second precision — the precision the columns
 * have. `previous_month` ends at 23:59:59 on its last day and `this_month`
 * starts at 00:00:00 on the 1st, so no instant belongs to both.
 */
final readonly class AnalyticsPeriod
{
    public const TODAY = 'today';

    public const LAST_7_DAYS = 'last_7_days';

    public const LAST_30_DAYS = 'last_30_days';

    public const THIS_MONTH = 'this_month';

    public const PREVIOUS_MONTH = 'previous_month';

    public const LAST_90_DAYS = 'last_90_days';

    public const DEFAULT = self::THIS_MONTH;

    /** @var list<string> */
    public const KEYS = [
        self::TODAY,
        self::LAST_7_DAYS,
        self::LAST_30_DAYS,
        self::THIS_MONTH,
        self::PREVIOUS_MONTH,
        self::LAST_90_DAYS,
    ];

    private function __construct(
        public string $key,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    /**
     * The named preset, resolved in the application's timezone — or in
     * `$timezone`, for a domain that keeps its own calendar: the dashboard's
     * finance days are the SAME preset on the provider-billing business
     * calendar, because that is the calendar `paid_on` is filed in.
     */
    public static function fromKey(string $key, CarbonImmutable $now, ?string $timezone = null): self
    {
        $now = $now->setTimezone($timezone ?? (string) config('app.timezone'))->startOfSecond();

        return match ($key) {
            self::TODAY => new self($key, $now->startOfDay(), $now),
            self::LAST_7_DAYS => new self($key, $now->subDays(6)->startOfDay(), $now),
            self::LAST_30_DAYS => new self($key, $now->subDays(29)->startOfDay(), $now),
            self::LAST_90_DAYS => new self($key, $now->subDays(89)->startOfDay(), $now),
            self::THIS_MONTH => new self($key, $now->startOfMonth(), $now),
            self::PREVIOUS_MONTH => new self(
                $key,
                $now->startOfMonth()->subMonthNoOverflow()->startOfMonth(),
                $now->startOfMonth()->subSecond(),
            ),
            default => throw new InvalidArgumentException("unknown analytics period [{$key}]"),
        };
    }

    /** The lower bound as the database stores timestamps. */
    public function startForQuery(): string
    {
        return $this->start->format('Y-m-d H:i:s');
    }

    public function endForQuery(): string
    {
        return $this->end->format('Y-m-d H:i:s');
    }

    /**
     * Every calendar day the period touches, oldest first — the x-axis of a
     * daily series, so a day with nothing on it is a real zero rather than a
     * missing point.
     *
     * @return list<string>
     */
    public function days(): array
    {
        $days = [];
        for ($day = $this->start->startOfDay(); $day->lessThanOrEqualTo($this->end); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    /** @return array{key:string,start:string,end:string,timezone:string,days:int} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'start' => $this->start->toIso8601String(),
            'end' => $this->end->toIso8601String(),
            'timezone' => $this->start->getTimezone()->getName(),
            'days' => count($this->days()),
        ];
    }
}
