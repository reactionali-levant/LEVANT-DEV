<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

/**
 * What the file says about each account number when it says it more than once.
 *
 * ## Why a repeat is not automatically a problem
 *
 * Every duplicate used to be blocked, on the reasoning that two rows for one
 * account are a contradiction. Most of the time they are not: an export
 * assembled from two sheets lists the same account twice with the same values,
 * and refusing it makes the operator hand-edit a file that was never wrong.
 *
 * So the payloads are compared. Identical rows collapse to the first occurrence
 * and the rest are counted; rows that disagree block **that account** — all its
 * occurrences, not one of them — and the report names the lines. Neither
 * "first wins" nor "last wins" is offered, because both are a guess dressed as
 * a rule, and the file is the only thing that knows which was meant.
 *
 * ## Built from the file, twice, on purpose
 *
 * A duplicate cannot be seen from a single forward pass, and the planner walks
 * the file in chunks — two rows for one account can be a thousand rows apart.
 * So this is built from its own pass and then read from memory. It holds one
 * small entry per distinct number, never a row.
 *
 * The preview and the apply build it from the same bytes (the file's hash is
 * verified before an apply runs), so both reach the same verdict.
 */
final class DuplicateRowIndex
{
    public const UNIQUE = 'unique';

    public const IDENTICAL = 'identical';

    public const CONFLICTING = 'conflicting';

    /** @var array<string,array{count:int,hash:string,conflicting:bool,first:int}> */
    private array $numbers = [];

    /**
     * @param  iterable<array{row: ?array<string,mixed>, duplicate: bool}>  $outcomes
     */
    public static function build(iterable $outcomes): self
    {
        $index = new self;

        foreach ($outcomes as $outcome) {
            $row = $outcome['row'] ?? null;
            if ($row === null) {
                continue;
            }
            $number = (string) ($row['account_number'] ?? '');
            if ($number === '') {
                continue;
            }

            $line = (int) ($row['row'] ?? 0);
            $hash = self::hash($row);

            if (! isset($index->numbers[$number])) {
                $index->numbers[$number] = [
                    'count' => 1, 'hash' => $hash, 'conflicting' => false, 'first' => $line,
                ];

                continue;
            }

            $entry = &$index->numbers[$number];
            $entry['count']++;
            if (! hash_equals($entry['hash'], $hash)) {
                $entry['conflicting'] = true;
            }
            unset($entry);
        }

        return $index;
    }

    /**
     * The payload two rows are compared on.
     *
     * The row's own line number is excluded — two rows are the same row's worth
     * of information whether they arrived at line 4 or line 4000 — and the keys
     * are sorted so a reader that emits columns in a different order than
     * another still hashes identically. That matters now that a CSV and a
     * workbook feed the same planner.
     *
     * @param  array<string,mixed>  $row
     */
    private static function hash(array $row): string
    {
        unset($row['row']);
        ksort($row);

        return hash('sha256', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    /** @return self::UNIQUE|self::IDENTICAL|self::CONFLICTING */
    public function statusOf(string $number): string
    {
        $entry = $this->numbers[$number] ?? null;
        if ($entry === null || $entry['count'] < 2) {
            return self::UNIQUE;
        }

        return $entry['conflicting'] ? self::CONFLICTING : self::IDENTICAL;
    }

    /**
     * Is this the occurrence that gets planned?
     *
     * Only meaningful for `IDENTICAL`: the first line wins because it is the
     * only choice that does not depend on how far the reader has got, so the
     * preview and a resumed apply agree.
     */
    public function isPlannedOccurrence(string $number, int $line): bool
    {
        return (int) ($this->numbers[$number]['first'] ?? $line) === $line;
    }

    /** How many distinct accounts the file describes twice with different values. */
    public function conflictingAccounts(): int
    {
        $total = 0;
        foreach ($this->numbers as $entry) {
            if ($entry['conflicting']) {
                $total++;
            }
        }

        return $total;
    }

    /** Distinct account numbers the file names at all. */
    public function distinctAccounts(): int
    {
        return count($this->numbers);
    }
}
