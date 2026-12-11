<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * Starlink's payment statuses, canonicalised once.
 *
 * ## Three words for one fact
 *
 * A settled payment has been seen under three names, and only two of them are
 * API values:
 *
 * | Word       | Where it comes from                                  |
 * |------------|------------------------------------------------------|
 * | `Settled`  | `payments/account/{ACC}` — the ACC-scoped history     |
 * | `Captured` | `payment/with-invoices` — the login-wide sibling      |
 * | `Complete` | the Starlink WEB UI. Not an API value at all.         |
 *
 * The codebase learned `Captured` from the sibling endpoint, where invoice
 * attribution reads it, and the billing-period rule was written in that
 * vocabulary. Nothing had ever compared a status on the ACC-scoped endpoint —
 * every other reader there takes an amount or filters before looking — so the
 * rule met `Settled` for the first time in production and refused every real
 * success as an unknown status.
 *
 * Both API words mean the same thing and both map here. `Complete` does not:
 * it is what a screen renders, and screen vocabulary has no business deciding
 * which month money is filed under.
 *
 * ## Explicit, and exact
 *
 * Matched by name, case-sensitively, against a closed list. Nothing that merely
 * looks successful is treated as success — no prefix, no case folding, no
 * "contains". An unrecognised word becomes `Unknown`, which the resolver
 * refuses rather than guesses at, because a status this code does not
 * understand might be a success (ignoring it anchors a cycle that closed months
 * ago) or another kind of failure, and both readings are confident while one is
 * wrong.
 *
 * This is the ONE place a provider status becomes an internal one. Downstream
 * code compares cases of this enum and never a string, so adding a fourth
 * provider word is a single edit here.
 */
enum ProviderPaymentStatus
{
    /** The payment settled. `Settled` on the ACC history, `Captured` on the sibling. */
    case Success;

    /** The attempt was declined. */
    case Failure;

    /**
     * Taken, not yet settled.
     *
     * Decides nothing: it is neither a boundary (which would end a block at a
     * payment that has not settled) nor an anchor (which would anchor on the
     * payment being made right now).
     */
    case Pending;

    /** Anything this code has not been taught. Refused, never interpreted. */
    case Unknown;

    public static function fromProvider(mixed $raw): self
    {
        return match (is_string($raw) ? $raw : '') {
            'Settled', 'Captured' => self::Success,
            'Failed' => self::Failure,
            'Pending' => self::Pending,
            default => self::Unknown,
        };
    }
}
