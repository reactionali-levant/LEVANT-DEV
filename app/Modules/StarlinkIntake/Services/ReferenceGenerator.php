<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use RuntimeException;

/**
 * Mints the public request reference returned to senders. The reference must be
 * opaque and non-sequential — it is the only handle an external sender has on
 * their request (via /استعلام), so leaking the sequential row id would let
 * anyone enumerate other people's submissions.
 */
final class ReferenceGenerator
{
    /** No ambiguous glyphs (0/O, 1/I/L) — references get typed/pasted in chat. */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const LENGTH = 8;

    private const MAX_ATTEMPTS = 10;

    /**
     * Could this text be a reference this generator minted?
     *
     * Derived from ALPHABET and LENGTH — length plus character membership —
     * never a second regex, so changing either constant changes recognition
     * with it. The old free-standing detector demanded three leading letters
     * while the first minted character may be a digit, which made ≈59% of all
     * references unrecognisable when pasted bare; one definition in one place
     * is the fix, not a better copy.
     *
     * Trim + uppercase mirror what the inquiry lookup itself does with the
     * text, so recognition and resolution cannot disagree about a paste.
     */
    public static function matchesShape(string $text): bool
    {
        $candidate = strtoupper(trim($text));

        return strlen($candidate) === self::LENGTH
            && strspn($candidate, self::ALPHABET) === self::LENGTH;
    }

    public function generate(): string
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $reference = $this->random();
            if (! IntakeSubmission::where('reference', $reference)->exists()) {
                return $reference;
            }
        }

        throw new RuntimeException('Could not mint a unique intake reference after '.self::MAX_ATTEMPTS.' attempts.');
    }

    private function random(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
