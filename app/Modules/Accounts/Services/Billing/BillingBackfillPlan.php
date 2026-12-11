<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

/**
 * What the backfill would do, computed before anything is written.
 *
 * The dry run IS this object rendered, and the apply consumes exactly the same
 * one — so what an operator reviewed is what runs, rather than a second
 * evaluation that might see a different world. (The one thing the apply adds is
 * a re-check under the row lock, because "might see a different world" is
 * precisely the case worth failing on.)
 *
 * `errors` is every blocking problem in the file, all of them, so one dry run
 * names everything to fix. A non-empty list means no write happens at all.
 */
final readonly class BillingBackfillPlan
{
    /**
     * @param  list<array{row:int,account_number:string,account_id:int,from:?string,to:string}>  $changes
     * @param  list<array{row:int,account_number:?string,code:string}>  $errors
     */
    public function __construct(
        public string $fileName,
        public string $fileHash,
        public int $rowsRead,
        public array $changes,
        public array $errors,
        public int $unchanged,
        public int $unknown,
        public int $invalid,
        public int $duplicates,
        public int $reservationConflicts,
        public int $skippedBlank,
    ) {}

    /**
     * Rows that actually carried a mapping.
     *
     * The identity the report is built around: with no real errors,
     * `changed + unchanged == rowsWithBilling()`. Every row lands in exactly
     * one bucket, and the blank ones are named rather than buried.
     */
    public function rowsWithBilling(): int
    {
        return $this->rowsRead - $this->skippedBlank;
    }

    /**
     * Any blocking problem at all — an invalid row, an unknown account, a
     * duplicate, an active reservation — refuses the whole apply, with zero
     * writes. A blank billing cell is a counted skip, never a problem.
     */
    public function isBlocked(): bool
    {
        return $this->errors !== [];
    }

    public function changed(): int
    {
        return count($this->changes);
    }

    public function matched(): int
    {
        return $this->changed() + $this->unchanged;
    }

    /**
     * The counts, in the shape both the audit metadata and `--json` use.
     *
     * @return array<string,int|string>
     */
    public function counts(): array
    {
        return [
            'file' => $this->fileName,
            'file_sha256' => $this->fileHash,
            'rows_read' => $this->rowsRead,
            'rows_with_billing' => $this->rowsWithBilling(),
            'skipped_blank' => $this->skippedBlank,
            'valid' => $this->matched(),
            'matched' => $this->matched(),
            'changed' => $this->changed(),
            'unchanged' => $this->unchanged,
            'unknown' => $this->unknown,
            'invalid' => $this->invalid,
            'duplicates' => $this->duplicates,
            'reservation_conflicts' => $this->reservationConflicts,
            'blocked' => count($this->errors),
        ];
    }
}
