<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * The stored shape of a secondary account identifier: KIT, UT and ACC.
 *
 * One helper rather than four nearly-identical ones. Every writer that can put
 * a value in these columns — the manual account form, Smart Import, the Excel
 * workbook and the provider writer — passes through here, because a unique
 * index only means what the writers agree it means: two spellings of one
 * identifier are two rows to the database and one device to everybody else.
 *
 * ## Whitespace only. The case is left exactly as it arrived.
 *
 * `SerialNumber::normalize()` also uppercases, and that is right for a serial:
 * it has a fixed grammar (`4PBA…`, `M1HT…`) that is uppercase by definition.
 * These three do not. A UT identifier is written by the provider — and by the
 * ops-report extension — with a lowercase `ut` prefix, so uppercasing it would
 * rewrite the value an operator reads off the provider's own screen and compares
 * by eye. Rewriting stored data to make an index convenient is the wrong way
 * round.
 *
 * Case-insensitive collision is still caught, and by the layer that can do it
 * without rewriting anything: MySQL's default collation is case-insensitive, so
 * the UNIQUE index treats `KIT1` and `kit1` as the same identifier while the
 * column keeps whatever was typed. SQLite — the test driver — compares TEXT
 * case-sensitively, so a test that asserts case-insensitive rejection would
 * pass in production and fail locally for a reason that has nothing to do with
 * the rule. The tests therefore assert the portable half: an exact duplicate is
 * impossible everywhere.
 *
 * ## An emptied cell is NULL, never ''
 *
 * `''` is a value to a unique index and two of them collide, so an account with
 * no KIT and another account with no KIT would be a duplicate. NULLs stay
 * distinct on every engine. This is the same rule the serial column already
 * follows.
 */
final readonly class AccountIdentifier
{
    /** The columns this shape governs. */
    public const COLUMNS = ['kit_number', 'ut_number', 'acc_number'];

    /**
     * Surrounding whitespace, including the invisible characters that arrive
     * from a spreadsheet: NBSP, the bidi marks, and a stray BOM. Identical to
     * `SerialNumber`'s, deliberately — an identifier pasted from the same cell
     * must not trim differently depending on which column it landed in.
     */
    private const SURROUNDING = '/^[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+$/u';

    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = (string) preg_replace(self::SURROUNDING, '', $raw);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Normalise every identifier column present in a field set.
     *
     * Takes the array a writer is about to persist and hands it back with the
     * three columns canonical. Absent keys stay absent: this says nothing about
     * a column the caller did not mention.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    public static function normalizeFields(array $fields): array
    {
        foreach (self::COLUMNS as $column) {
            if (! array_key_exists($column, $fields)) {
                continue;
            }
            $value = $fields[$column];
            if ($value === null || is_string($value)) {
                $fields[$column] = self::normalize($value);
            }
        }

        return $fields;
    }
}
