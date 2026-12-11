<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use DateTime;

/**
 * A calendar day as an account file writes it — the one reading of
 * تاريح استحقاق الدفع for the CSV reader, the workbook reader and the Excel row
 * sync, which each carried a copy of these four formats and this loop.
 *
 * The spellings are unchanged, single digits included. What changed is that an
 * impossible day is refused: `createFromFormat()` does not fail on `2026-02-31`
 * — it rolls it over to 3 March, and `0000-00-00` to `-0001-11-30` — and every
 * reader stored the result, while the contract says a non-date refuses its row.
 * The overflow is reported only as a warning, so the warning is what is read.
 */
final class AccountCellDate
{
    /** @var list<string> */
    public const FORMATS = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'];

    /** The `Y-m-d` storage spelling, or null when the text is not a calendar day. */
    public static function parse(string $value): ?string
    {
        foreach (self::FORMATS as $format) {
            $date = DateTime::createFromFormat($format, $value);
            // `getLastErrors()` is false when the parse raised nothing — a
            // rolled-over day raises "The parsed date was invalid".
            if ($date !== false && DateTime::getLastErrors() === false) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
