<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Random\RandomException;
use RuntimeException;

/**
 * The public code format, and the only place it is defined.
 *
 * Six characters from a thirty-two letter alphabet that deliberately omits
 * `I`, `O`, `0` and `1`. Those four are the pairs people confuse when a code is
 * read down a phone line, written on a form and typed back — which is the whole
 * job this identifier has to do.
 *
 * Two rules are worth stating explicitly because they are easy to get wrong in
 * opposite directions:
 *
 * - Normalisation trims the *outside* of the string and uppercases it, and does
 *   nothing else. It never strips an internal space, a hyphen or a stray
 *   character. `7KM 4QX` is not `7KM4QX` with a typo removed; it is an input
 *   somebody got wrong, and silently repairing it would let two different
 *   inputs resolve to the same place.
 * - `O` is not folded to `0`, and `I` is not folded to `1`. The alphabet
 *   excludes the ambiguous characters so the substitution can never be needed;
 *   accepting it anyway would reintroduce exactly the ambiguity the alphabet
 *   was chosen to remove.
 *
 * Pure and dependency-free: no database, no models, no facades. The service
 * layer owns uniqueness; this owns the shape.
 */
final readonly class PublicCode
{
    /**
     * Uppercase alphanumerics minus `I`, `O`, `0`, `1`.
     *
     * Thirty-two characters, so six of them carry 30 bits — about 1.07 billion
     * possibilities.
     */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const LENGTH = 6;

    /** Anchored, and the anchors matter: a code with anything around it is not a code. */
    public const PATTERN = '/^[A-HJ-NP-Z2-9]{6}$/';

    private function __construct(public string $value) {}

    /**
     * The canonical form of raw input, or null when it is not a code.
     *
     * Null covers every rejection — wrong length, lowercase that still contains
     * a forbidden character, internal whitespace, punctuation, an ambiguous
     * character, an empty string. The caller gets one answer to one question:
     * is this a code, and if so which one.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        // Trim first, then uppercase. Both directions are safe here because the
        // alphabet is ASCII, but doing it in this order keeps a value made only
        // of whitespace from becoming an empty string that looks deliberate.
        $candidate = strtoupper(trim($raw));

        return preg_match(self::PATTERN, $candidate) === 1 ? $candidate : null;
    }

    public static function isValid(?string $raw): bool
    {
        // Deliberately not `normalize($raw) !== null`: this asks whether the
        // value is *already* canonical, which is what a stored value must be.
        return $raw !== null && preg_match(self::PATTERN, $raw) === 1;
    }

    /** Wraps a value that is already canonical; throws if it is not. */
    public static function from(string $raw): self
    {
        $normalized = self::normalize($raw);
        if ($normalized === null) {
            throw new RuntimeException('invalid_public_code');
        }

        return new self($normalized);
    }

    /**
     * One candidate code.
     *
     * `random_int` is the CSPRNG, not `rand` or `mt_rand`. Predictability here
     * would not grant access — resolution is not authorisation — but a
     * guessable identifier still lets somebody enumerate which places exist,
     * and there is no reason to accept that when the secure call costs nothing.
     *
     * The alphabet is exactly 32 characters, so drawing an index in [0, 31]
     * is uniform with no modulo bias to correct for.
     *
     * @throws RandomException when the platform has no usable entropy source
     */
    public static function generate(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }
}
