<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

use InvalidArgumentException;

/**
 * Reads the two-column billing reconciliation file, and nothing else.
 *
 * ## Why this is not `AccountCsvReader`
 *
 * That reader is the right one for its own job and the wrong one for this file,
 * in a way that fails silently. It carries a headerless positional fallback —
 * `FIXED_ORDER`, beginning `account_number, type, account_name, …` — so a
 * two-column file whose header line it does not recognise is read by position,
 * which maps a billing mailbox onto **`type`**, the device column. It also
 * carries Smart Import's row semantics: blank-cell-clears, duplicate flags,
 * pending-hierarchy tokens. None of those belong in a reconciliation that is
 * only ever allowed to set one column.
 *
 * `WorkbookRowReader` cannot read this file at all: it enforces the nineteen
 * account-workbook headers in order.
 *
 * So: `fgetcsv`, two columns, and strict. There is no spreadsheet container to
 * parse, no formula cell, and no Excel serial date to misread — every failure
 * mode a spreadsheet reader has, this file does not have.
 *
 * ## Strict on purpose
 *
 * Everything here fails closed. A third column is refused rather than ignored,
 * because a third column means the file is not the artifact that was agreed —
 * and "ignored" is how a stray column becomes a silent instruction.
 */
final class BillingBackfillRowReader
{
    public const COL_ACCOUNT = 'account_number';

    public const COL_BILLING = 'billing_account';

    public const ERR_FILE_UNREADABLE = 'backfill_file_unreadable';

    public const ERR_EMPTY_FILE = 'empty_file';

    public const ERR_MISSING_ACCOUNT_COLUMN = 'missing_account_number_column';

    public const ERR_MISSING_BILLING_COLUMN = 'missing_billing_account_column';

    public const ERR_DUPLICATE_HEADER = 'duplicate_header';

    public const ERR_UNEXPECTED_COLUMN = 'unexpected_column';

    public const ERR_RAGGED_ROW = 'ragged_row';

    public const ERR_ROW_LIMIT_EXCEEDED = 'row_limit_exceeded';

    /**
     * Every row of the file, in order.
     *
     * Values are trimmed but otherwise untouched — the grammar lives in
     * `AccountNumber` and `BillingAccountKey`, and a reader that "helped" by
     * normalising would be a second place the grammar could drift.
     *
     * @return list<array{row:int,account_number:string,billing_account:string}>
     *
     * @throws InvalidArgumentException one of the structural codes above
     */
    public function read(string $path, int $maxRows): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(self::ERR_FILE_UNREADABLE);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException(self::ERR_FILE_UNREADABLE);
        }

        try {
            $columns = null;
            $rows = [];
            $line = 0;

            while (($fields = fgetcsv($handle)) !== false) {
                $line++;

                if ($this->isBlank($fields)) {
                    // A blank line is not a row and is not an error. Files
                    // exported from a spreadsheet routinely end in several.
                    continue;
                }

                if ($columns === null) {
                    $columns = $this->readHeader($fields);

                    continue;
                }

                if (count($fields) !== count($columns)) {
                    // A row that does not match its own header is a broken
                    // file, not a row to interpret. Padding or truncating it
                    // would silently shift a value into the wrong column.
                    throw new InvalidArgumentException(self::ERR_RAGGED_ROW);
                }

                if (count($rows) >= $maxRows) {
                    throw new InvalidArgumentException(self::ERR_ROW_LIMIT_EXCEEDED);
                }

                $rows[] = [
                    'row' => $line,
                    'account_number' => trim((string) $fields[$columns[self::COL_ACCOUNT]]),
                    'billing_account' => trim((string) $fields[$columns[self::COL_BILLING]]),
                ];
            }

            if ($columns === null) {
                throw new InvalidArgumentException(self::ERR_EMPTY_FILE);
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The header line, mapped to field positions.
     *
     * @param  list<string|null>  $fields
     * @return array<string,int>
     *
     * @throws InvalidArgumentException
     */
    private function readHeader(array $fields): array
    {
        $columns = [];

        foreach ($fields as $index => $raw) {
            // The BOM only ever appears on the first field, and Excel always
            // writes one. Left in place it corrupts the first header name and
            // the file reads as though it had no header at all.
            $name = mb_strtolower(trim($this->stripBom((string) $raw)));

            if ($name !== self::COL_ACCOUNT && $name !== self::COL_BILLING) {
                throw new InvalidArgumentException(self::ERR_UNEXPECTED_COLUMN);
            }
            if (array_key_exists($name, $columns)) {
                // Which of the two is authoritative is not a question a
                // canonical reconciliation file gets to leave open.
                throw new InvalidArgumentException(self::ERR_DUPLICATE_HEADER);
            }

            $columns[$name] = $index;
        }

        if (! array_key_exists(self::COL_ACCOUNT, $columns)) {
            throw new InvalidArgumentException(self::ERR_MISSING_ACCOUNT_COLUMN);
        }
        if (! array_key_exists(self::COL_BILLING, $columns)) {
            throw new InvalidArgumentException(self::ERR_MISSING_BILLING_COLUMN);
        }

        return $columns;
    }

    /** @param list<string|null> $fields */
    private function isBlank(array $fields): bool
    {
        foreach ($fields as $field) {
            if (trim((string) $field) !== '') {
                return false;
            }
        }

        return true;
    }

    private function stripBom(string $value): string
    {
        return str_starts_with($value, "\u{FEFF}") ? substr($value, 3) : $value;
    }
}
