<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * A Starlink user-terminal id, and the one rule for when two spellings are the
 * same terminal.
 *
 * The provider's service-line response says `2130880c-80616403-d992e656`. The
 * ops report and the workbook write `ut2130880c-80616403-d992e656`, and the
 * intake bot has always accepted either. They are one terminal.
 *
 * Before this class the two lookups disagreed. `AccountIdentifierResolver`
 * asked for the prefixed form as a second candidate, and `DeviceIdentityResolver`
 * compared the raw value alone — so a terminal id taken straight from Starlink
 * never found an account whose row carried the prefix, and the operations routes
 * quietly fell back to the serial and the KIT. One definition now serves every
 * reader and the provider writer.
 *
 * ## Equivalence, not rewriting
 *
 * `lookupForms()` is what a READ compares against: both spellings, lowercased,
 * so a row stored either way is found and nothing stored is edited to make an
 * index convenient. `canonical()` is what a provider WRITE stores: the
 * provider's own lowercase `ut` prefix in front of lowercase hex.
 *
 * ## Exact, never partial
 *
 * The grammar is three dash-joined eight-digit hex groups, anchored at both
 * ends. A value outside it is compared exactly as typed — a historic row that
 * predates the grammar is still findable by its own spelling — and is never
 * trimmed down, padded or searched for as a substring.
 */
final readonly class UserTerminalId
{
    /** The intake bot's `validation.ut_regex`, written once. */
    private const PATTERN = '/^(ut)?([0-9a-f]{8}-[0-9a-f]{8}-[0-9a-f]{8})$/i';

    /**
     * The spelling a provider write stores, or null when the input is not a
     * terminal id at all (blank, or outside the grammar).
     */
    public static function canonical(?string $raw): ?string
    {
        $hex = self::hex($raw);

        return $hex === null ? null : 'ut'.$hex;
    }

    /**
     * Every lowercase spelling a stored value of this terminal may carry, for
     * `LOWER(ut_number) = ?`. Empty for blank input.
     *
     * @return list<string>
     */
    public static function lookupForms(?string $raw): array
    {
        $hex = self::hex($raw);
        if ($hex !== null) {
            return ['ut'.$hex, $hex];
        }

        $trimmed = AccountIdentifier::normalize($raw);

        return $trimmed === null ? [] : [mb_strtolower($trimmed)];
    }

    /** Do these two values name the same terminal? */
    public static function same(?string $a, ?string $b): bool
    {
        $forms = self::lookupForms($a);
        $other = self::lookupForms($b);

        return $forms !== [] && $other !== [] && in_array($other[0], $forms, true);
    }

    /** The lowercase hex body, or null when the input is outside the grammar. */
    private static function hex(?string $raw): ?string
    {
        $trimmed = AccountIdentifier::normalize($raw);
        if ($trimmed === null || preg_match(self::PATTERN, $trimmed, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[2]);
    }
}
