<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\DueDates;

/**
 * What one pass of `CurrentMonthDueDateRefresher` found, and — unless it was a
 * dry run — did.
 *
 * Counts are of rows as the pass read them at its start. A row whose billing
 * day Provider Sync changed in between is counted under the day it was read
 * with; the write itself never acts on that stale reading (see the refresher).
 */
final readonly class CurrentMonthDueDateRefresh
{
    /**
     * @param  string  $month  `Y-m`, in the application timezone
     * @param  int  $changed  rows written; in a dry run, rows that WOULD be
     * @param  int  $current  rows with a valid day already holding this month's date
     * @param  int  $missing  no billing day at all (null or blank): nothing to project
     * @param  int  $invalid  a billing day that is not 1–31: left untouched
     * @param  list<array{id:int,account_number:string,payment_date:string}>  $invalidSample
     */
    public function __construct(
        public string $month,
        public bool $dryRun,
        public int $examined,
        public int $valid,
        public int $changed,
        public int $current,
        public int $missing,
        public int $invalid,
        public array $invalidSample,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'month' => $this->month,
            'dry_run' => $this->dryRun,
            'examined' => $this->examined,
            'valid' => $this->valid,
            'changed' => $this->changed,
            'current' => $this->current,
            'skipped_missing' => $this->missing,
            'skipped_invalid' => $this->invalid,
            'invalid_sample' => $this->invalidSample,
        ];
    }
}
