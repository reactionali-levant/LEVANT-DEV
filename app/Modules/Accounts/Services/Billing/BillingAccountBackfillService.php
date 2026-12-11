<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one-time reconciliation that makes Task 1's allocator trustworthy.
 *
 * Production `billing_account` values predate the current Excel Sync
 * capability, so capacity today counts what we happen to know rather than what
 * exists. This reads a small derived `account_number,billing_account` file and
 * brings the column into line with the owner's canonical mapping.
 *
 * ## What it is allowed to do
 *
 * Set `starlink_accounts.billing_account` on accounts that already exist. That
 * is the entire list. It creates nothing, moves nothing, and touches no other
 * column — not even `updated_at`, which is why the write disables timestamps
 * (§ 11 of the plan): batch provenance lives in the audit event, and a
 * guarantee of "exactly one column" is worth more here than a per-row
 * timestamp.
 *
 * ## Why everything fails closed
 *
 * A blank cell, an unknown number, a duplicate, a malformed mailbox or an
 * allocation in flight refuses the WHOLE batch. This is a one-time
 * authoritative reconciliation, and "3,900 of 4,000 rows applied" is a worse
 * position to analyse capacity from than "nothing applied, fix these 100
 * rows". The dry run reports every problem at once so the fix is one pass.
 *
 * ## A blank billing cell is a row with no mapping
 *
 * The file lists EVERY account number by design, and many accounts have no
 * billing mailbox in the canonical workbook yet. So a blank cell is neither an
 * instruction nor a defect — it is simply a row that says nothing, and it is
 * skipped whole.
 *
 * This started life as a blocking error, which was the safe reading before the
 * file's semantics were known: Smart Import's `blank => clear` was plainly
 * wrong here, and between refusing and erasing there was no evidence to choose
 * on. The first production dry run supplied it — 1,802 of 5,000 rows carried no
 * mapping, and refusing them blocked a file that had nothing wrong with it.
 *
 * What did NOT change is the half that mattered: **this service can never clear
 * the column.** A skipped row is not matched, not written, not timestamped and
 * not audited as a mutation. Blank relaxes nothing else — a cell holding
 * something unreadable is still a defect, and still stops the batch.
 */
final readonly class BillingAccountBackfillService
{
    /** Matches the module's import ceiling; a file past it is one to split. */
    public const MAX_ROWS = 20000;

    // Structural — the file is not the artifact. Re-exported from the reader so
    // callers have one place to catch, and the codes stay identical.
    public const ERR_FILE_UNREADABLE = BillingBackfillRowReader::ERR_FILE_UNREADABLE;

    public const ERR_EMPTY_FILE = BillingBackfillRowReader::ERR_EMPTY_FILE;

    public const ERR_MISSING_ACCOUNT_COLUMN = BillingBackfillRowReader::ERR_MISSING_ACCOUNT_COLUMN;

    public const ERR_MISSING_BILLING_COLUMN = BillingBackfillRowReader::ERR_MISSING_BILLING_COLUMN;

    public const ERR_DUPLICATE_HEADER = BillingBackfillRowReader::ERR_DUPLICATE_HEADER;

    public const ERR_UNEXPECTED_COLUMN = BillingBackfillRowReader::ERR_UNEXPECTED_COLUMN;

    public const ERR_RAGGED_ROW = BillingBackfillRowReader::ERR_RAGGED_ROW;

    public const ERR_ROW_LIMIT_EXCEEDED = BillingBackfillRowReader::ERR_ROW_LIMIT_EXCEEDED;

    // Per-row, all reported together.
    public const ERR_MISSING_ACCOUNT_NUMBER = 'missing_account_number';

    public const ERR_INVALID_ACCOUNT_NUMBER = 'invalid_account_number';

    public const ERR_INVALID_BILLING_ACCOUNT = 'invalid_billing_account';

    public const ERR_ACCOUNT_NOT_FOUND = 'account_not_found';

    public const ERR_DUPLICATE_ACCOUNT_NUMBER = 'duplicate_account_number';

    public const ERR_CONFLICTING_DUPLICATE = 'conflicting_duplicate_account_number';

    public const ERR_RESERVATION_IN_FLIGHT = 'billing_reservation_in_flight';

    // Apply-time.
    public const ERR_PLAN_BLOCKED = 'backfill_plan_blocked';

    public const ERR_CHANGED_DURING_APPLY = 'billing_account_changed_during_apply';

    public function __construct(private BillingBackfillRowReader $reader) {}

    /**
     * Read, validate and diff the whole file. Writes nothing, ever.
     *
     * @throws InvalidArgumentException a structural code — the file is not this
     *                                  artifact, so there is no per-row report
     *                                  to give
     */
    public function plan(string $path): BillingBackfillPlan
    {
        $rows = $this->reader->read($path, self::MAX_ROWS);

        $errors = [];
        $duplicates = $this->duplicateErrors($rows);
        $errors = [...$errors, ...$duplicates['errors']];

        $valid = [];
        $invalid = 0;
        $skippedBlank = 0;
        foreach ($rows as $row) {
            /*
             * Decided on the billing cell alone, and before the account-number
             * grammar is looked at: this row carries no mapping, so it is not
             * matched, not resolved and not written. Validating a row we have
             * already decided to ignore would reintroduce exactly the blocking
             * this rule exists to remove.
             *
             * A blank account number is still an error (checked in `validate()`
             * below) — but a line where BOTH cells are empty never reaches here
             * at all; the reader drops it as a blank line.
             */
            if ($row['billing_account'] === '' && $row['account_number'] !== '') {
                $skippedBlank++;

                continue;
            }

            $problem = $this->validate($row);
            if ($problem !== null) {
                $errors[] = $problem;
                $invalid++;

                continue;
            }
            $valid[] = $row;
        }

        // One bulk lookup, exact string match, as the workbook row-sync
        // boundary does — `000123` stays a different account from `123`.
        $numbers = array_values(array_unique(array_column($valid, 'account_number')));
        $accounts = $numbers === []
            ? collect()
            : StarlinkAccount::query()->whereIn('account_number', $numbers)->get()->keyBy('account_number');

        $changes = [];
        $unchanged = 0;
        $unknown = 0;
        $seenAccountIds = [];

        foreach ($valid as $row) {
            $account = $accounts->get($row['account_number']);
            if ($account === null) {
                // Never created. This command reconciles accounts that exist;
                // an unknown number is a question about the file.
                $errors[] = $this->error($row, self::ERR_ACCOUNT_NOT_FOUND);
                $unknown++;

                continue;
            }

            $seenAccountIds[] = (int) $account->getKey();

            $target = BillingAccountKey::parse($row['billing_account']);
            $stored = trim((string) $account->billing_account);
            $current = BillingAccountKey::tryParse($stored);

            // Compared as mailboxes, not as strings: an account already
            // carrying the historic `bg-2` spelling of `bg.2` is unchanged.
            // Rewriting the spelling would be a normalisation this command is
            // explicitly not, and would inflate the change count of a report
            // whose whole value is being reviewable.
            if ($current !== null && $current->equals($target)) {
                $unchanged++;

                continue;
            }

            $changes[] = [
                'row' => $row['row'],
                'account_number' => $row['account_number'],
                'account_id' => (int) $account->getKey(),
                'from' => $stored === '' ? null : $stored,
                'to' => $target->value,
            ];
        }

        $conflicts = $this->reservationErrors($rows, $seenAccountIds);
        $errors = [...$errors, ...$conflicts];

        usort($errors, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);

        return new BillingBackfillPlan(
            fileName: basename($path),
            fileHash: (string) hash_file('sha256', $path),
            rowsRead: count($rows),
            changes: $changes,
            errors: array_values($errors),
            unchanged: $unchanged,
            unknown: $unknown,
            invalid: $invalid,
            duplicates: $duplicates['count'],
            reservationConflicts: count($conflicts),
            skippedBlank: $skippedBlank,
        );
    }

    /**
     * Write the plan, all of it or none of it.
     *
     * Each row is re-read under `lockForUpdate()` and re-checked against what
     * the plan saw. A row that moved in between — an import, the workbook, an
     * allocation committing — rolls the whole batch back rather than being
     * overwritten or skipped: the operator reviewed a specific set of changes,
     * and silently applying a different set is the one outcome worse than
     * refusing.
     *
     * @return int rows written
     *
     * @throws InvalidArgumentException ERR_PLAN_BLOCKED | ERR_CHANGED_DURING_APPLY
     *                                  | ERR_RESERVATION_IN_FLIGHT
     */
    public function apply(BillingBackfillPlan $plan): int
    {
        if ($plan->isBlocked()) {
            throw new InvalidArgumentException(self::ERR_PLAN_BLOCKED);
        }
        if ($plan->changes === []) {
            // The idempotent case: the same valid file, run twice. Nothing to
            // write, and no transaction to open.
            return 0;
        }

        return DB::transaction(function () use ($plan): int {
            $written = 0;

            foreach ($plan->changes as $change) {
                $account = StarlinkAccount::query()
                    ->whereKey($change['account_id'])
                    ->lockForUpdate()
                    ->first();

                if ($account === null) {
                    throw new InvalidArgumentException(self::ERR_CHANGED_DURING_APPLY);
                }

                $stored = trim((string) $account->billing_account);
                if ($stored !== (string) ($change['from'] ?? '')) {
                    throw new InvalidArgumentException(self::ERR_CHANGED_DURING_APPLY);
                }

                // Re-checked inside the lock, not only at plan time: an
                // allocation may have started in between, and writing under one
                // would invalidate exactly the assumption the allocator's own
                // commit re-checks.
                if ($this->holdsReservation((int) $account->getKey())) {
                    throw new InvalidArgumentException(self::ERR_RESERVATION_IN_FLIGHT);
                }

                /*
                 * Exactly one column. `timestamps = false` so not even
                 * `updated_at` moves — the guarantee that this command cannot
                 * touch anything else is worth more than a per-row timestamp,
                 * and the batch's provenance (file, hash, counts) is in the
                 * audit event.
                 *
                 * `saveQuietly()` for the reason `ProviderDetailsWriter` uses
                 * it: no model event gets to reinterpret this write.
                 */
                $account->timestamps = false;
                $account->forceFill(['billing_account' => $change['to']])->saveQuietly();
                $written++;
            }

            return $written;
        }, 3);
    }

    /**
     * Every duplicated account number in the file, identical or not.
     *
     * Both block. The file is meant to be canonical operational truth, and a
     * canonical source that lists one account twice is a file to fix rather
     * than one to interpret — so there is deliberately no last-row-wins, no
     * first-row-wins and no silent dedupe.
     *
     * This spans EVERY row, blank billing cells included. A blank row carries
     * no mapping, but the file is still claiming to name each account once, and
     * an account appearing twice — once empty, once with a value — is an
     * ambiguity in the export rather than a mapping to apply.
     *
     * @param  list<array{row:int,account_number:string,billing_account:string}>  $rows
     * @return array{errors:list<array{row:int,account_number:?string,code:string}>,count:int}
     */
    private function duplicateErrors(array $rows): array
    {
        $seen = [];
        $errors = [];
        $reported = [];

        foreach ($rows as $row) {
            $number = $row['account_number'];
            if ($number === '') {
                continue;
            }

            // Compared as mailboxes where both parse, so `bg.2` and `bg-2`
            // count as the same instruction rather than a false conflict.
            $key = BillingAccountKey::tryParse($row['billing_account'])?->value
                ?? mb_strtolower($row['billing_account']);

            if (! array_key_exists($number, $seen)) {
                $seen[$number] = $key;

                continue;
            }
            if (array_key_exists($number, $reported)) {
                continue;
            }

            $reported[$number] = true;
            $errors[] = $this->error(
                $row,
                $seen[$number] === $key ? self::ERR_DUPLICATE_ACCOUNT_NUMBER : self::ERR_CONFLICTING_DUPLICATE,
            );
        }

        return ['errors' => $errors, 'count' => count($errors)];
    }

    /**
     * Accounts named in the file that are holding a live allocation.
     *
     * Blocks the batch rather than the row. Rewriting `billing_account`
     * underneath an allocation in flight would invalidate the assumption the
     * allocator's commit re-checks, and the right answer is to wait ten minutes
     * — the reservation TTL — not to guess. Nothing here releases, commits or
     * expires a reservation; it reads them and refuses.
     *
     * @param  list<array{row:int,account_number:string,billing_account:string}>  $rows
     * @param  list<int>  $accountIds
     * @return list<array{row:int,account_number:?string,code:string}>
     */
    private function reservationErrors(array $rows, array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $held = BillingAccountReservation::query()
            ->whereIn('starlink_account_id', array_values(array_unique($accountIds)))
            ->holding()
            ->pluck('starlink_account_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($held === []) {
            return [];
        }

        $numbers = StarlinkAccount::query()
            ->whereIn('id', $held)
            ->pluck('account_number', 'id')
            ->all();
        $blocked = array_flip(array_map(static fn ($n): string => (string) $n, $numbers));

        $errors = [];
        foreach ($rows as $row) {
            if (array_key_exists($row['account_number'], $blocked)) {
                $errors[] = $this->error($row, self::ERR_RESERVATION_IN_FLIGHT);
            }
        }

        return $errors;
    }

    private function holdsReservation(int $accountId): bool
    {
        return BillingAccountReservation::query()
            ->where('starlink_account_id', $accountId)
            ->holding()
            ->exists();
    }

    /**
     * Grammar before lookup, both halves, so a typo can never match a different
     * account and a malformed mailbox never reaches the diff.
     *
     * @param  array{row:int,account_number:string,billing_account:string}  $row
     * @return array{row:int,account_number:?string,code:string}|null
     */
    private function validate(array $row): ?array
    {
        if ($row['account_number'] === '') {
            return $this->error($row, self::ERR_MISSING_ACCOUNT_NUMBER);
        }

        try {
            AccountNumber::from($row['account_number'], $this->deviceTypeFor($row['account_number']));
        } catch (InvalidArgumentException) {
            return $this->error($row, self::ERR_INVALID_ACCOUNT_NUMBER);
        }

        if (BillingAccountKey::tryParse($row['billing_account']) === null) {
            return $this->error($row, self::ERR_INVALID_BILLING_ACCOUNT);
        }

        return null;
    }

    /** The workbook boundary's rule, unchanged: a leading `M` is a Mini. */
    private function deviceTypeFor(string $number): DeviceType
    {
        return str_starts_with(mb_strtoupper($number), 'M') ? DeviceType::Mini : DeviceType::Standard;
    }

    /**
     * @param  array{row:int,account_number:string,billing_account:string}  $row
     * @return array{row:int,account_number:?string,code:string}
     */
    private function error(array $row, string $code): array
    {
        return [
            'row' => $row['row'],
            'account_number' => $row['account_number'] === '' ? null : $row['account_number'],
            'code' => $code,
        ];
    }
}
