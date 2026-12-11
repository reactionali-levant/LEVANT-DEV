<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * The estate's account number, read back out of the Starlink login it was
 * provisioned under.
 *
 * ## Why a number is derived from an email address at all
 *
 * A direct capture — a new activation, a transfer or a renewal — happens
 * BEFORE Data Entry has created the account in LEVANT. That is the normal
 * order of work, not a defect: money is paid to Starlink first and the record
 * is written afterwards. So the ledger legitimately holds rows whose ACC
 * matches nothing, and for those rows the login the supplier was signed in as
 * is the only thing anywhere that names the device.
 *
 * The estate provisions those logins by convention — `ahmadsham<n>` for the
 * mini fleet, `ahmadsyria<n>` for the standard one — so the number is
 * recoverable. This class is the ONE place that recovers it, so Finance, the
 * supplier's view and the export cannot end up with three different rules.
 *
 * ## Why it is this strict
 *
 * This infers a DEVICE from an EMAIL ADDRESS. Every loosening invents a number
 * for a row that has none, and that number is then compared against a real
 * invoice by somebody who has no way to tell it was guessed.
 *
 * So: fully anchored, both ends, with the dot escaped. No substring test, no
 * "contains the domain", no "first run of digits in an unknown address". An
 * address that merely starts with the real domain
 * (`…@shamstar.site.example.com`) or merely ends with it
 * (`…@evil.shamstar.site`) derives nothing at all.
 *
 * The digit bound is the estate's own: `AccountNumber` refuses anything past 32
 * characters, so 24 digits cannot produce a value the grammar would reject —
 * and no genuine account number is remotely near it.
 *
 * The inverse mapping lives in `tools/starlink-batch-suspension/src/batch.js`,
 * which turns a number into the login to sign in as. Deliberately not shared:
 * that is a local operator script in another language and another process, and
 * coupling a financial read path to it would be worse than restating eleven
 * characters of pattern.
 */
final readonly class ProviderLoginAccountNumber
{
    /** Mini fleet. The M is the estate's marker for it and is added here. */
    private const MINI = '/^ahmadsham(\d{1,24})@shamstar\.site$/';

    /** Standard fleet. Digits only — an M here would name a different device. */
    private const STANDARD = '/^ahmadsyria(\d{1,24})@shamstar\.site$/';

    /**
     * The business number this login names, or null when the address is not one
     * of the two the estate provisions.
     *
     * Null is a completely ordinary answer: a billing mailbox, a personal
     * login, an address from before the convention, or an empty snapshot all
     * land here, and the caller renders "لم يتم العثور" rather than a guess.
     */
    public static function derive(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }

        // A login is case-insensitive and a value copied out of a spreadsheet
        // carries whitespace; neither changes which mailbox is meant.
        $normalized = mb_strtolower(trim($email));

        if (preg_match(self::MINI, $normalized, $matches) === 1) {
            return 'M'.$matches[1];
        }

        if (preg_match(self::STANDARD, $normalized, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * The login that WOULD derive this number, or null when none would.
     *
     * ## Why the inverse lives here too
     *
     * The operator search claims to find الرقم, and الرقم has two approved
     * sources: the LEVANT account link, and — for a direct capture, where no
     * account exists yet — this derivation. A search that covered only the
     * first would answer "no rows" for a number that is printed on the screen,
     * which is worse than not offering the search.
     *
     * SQL cannot run `derive()`, so the search has to go the other way: turn
     * the typed number into the login it names and match that column exactly.
     * Doing that arithmetic at the call site would put the estate's two
     * prefixes in a second file, which is the thing the class comment above
     * refuses. Both directions of one grammar belong together.
     *
     * ## Exact, never a guess
     *
     * `M204` names `ahmadsham204` and nothing else; `204` names `ahmadsyria204`
     * and nothing else. The two are DIFFERENT devices, so no term is allowed to
     * match both, and a term that is not a whole number in the estate's own
     * grammar derives nothing — it simply does not contribute this half of the
     * search rather than matching loosely.
     */
    public static function loginFor(mixed $number): ?string
    {
        if (! is_string($number)) {
            return null;
        }

        $normalized = mb_strtoupper(trim($number));

        if (preg_match('/^M(\d{1,24})$/', $normalized, $matches) === 1) {
            return 'ahmadsham'.$matches[1].'@shamstar.site';
        }

        if (preg_match('/^(\d{1,24})$/', $normalized, $matches) === 1) {
            return 'ahmadsyria'.$matches[1].'@shamstar.site';
        }

        return null;
    }
}
