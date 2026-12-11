<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * WHY the client had no cycle evidence to send, when it says so.
 *
 * ## The defect this exists to prevent
 *
 * `no_payment_history` once described three different situations at once — the
 * account genuinely had none, the provider request failed, or the extension's
 * own code threw — and that ambiguity is exactly what let a `ReferenceError`
 * survive three releases with nothing to show for it but an empty column. A
 * permanent defect wore the costume of an ordinary absence.
 *
 * So a programming failure and "the provider says there is no cycle" stay
 * distinguishable in diagnostics, even though both fail closed to the same
 * Needs Review outcome.
 *
 * ## Allow-listed, and by prefix
 *
 * This is a string a browser extension supplies. It is only ever consulted when
 * the server itself found no evidence, and a note that could name a resolver
 * reason would let a client write the conclusion instead of reporting what it
 * saw. Anything outside the list is dropped rather than stored.
 *
 * The prefix forms carry a short category after the colon; the value is bounded
 * to 48 characters because it shares `billing_period_reason`, which is
 * `varchar(48)`.
 */
final readonly class ProviderCycleNote
{
    /**
     * The notes this server recognises.
     *
     * `cycle_absent` — the provider answered and published no current cycle.
     * `cycle_read_failed:` — the provider request itself failed.
     * `cycle_script_error:` — the extension's own code threw. A DEFECT, and it
     * must never again be indistinguishable from the first one.
     */
    /**
     * The provider ANSWERED and published no current cycle.
     *
     * Named because a second reader now depends on the exact string:
     * `SupplierCycleFallback` treats this note — and only this note — as proof
     * that Starlink publishes nothing for the account, which is what makes a
     * supplier's manual cycle start permissible. A drifted literal there would
     * either refuse every legitimate fallback or, far worse, accept one for a
     * request that had actually FAILED.
     */
    public const NO_CYCLE = 'cycle_absent';

    private const ALLOWED = [self::NO_CYCLE, 'cycle_read_failed:', 'cycle_script_error:'];

    public const MAX_LENGTH = 48;

    public static function accept(mixed $note): ?string
    {
        if (! is_string($note) || $note === '') {
            return null;
        }

        foreach (self::ALLOWED as $allowed) {
            $isPrefix = str_ends_with($allowed, ':');

            if ($isPrefix ? str_starts_with($note, $allowed) : $note === $allowed) {
                return mb_substr($note, 0, self::MAX_LENGTH);
            }
        }

        return null;
    }
}
