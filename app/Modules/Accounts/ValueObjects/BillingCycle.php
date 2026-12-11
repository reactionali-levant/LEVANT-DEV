<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * The billing cycle a supplier payment is FOR, and the evidence for it.
 *
 * The cycle is what Starlink publishes for the account, not something inferred
 * from what the account has paid. `startsOn` is the provider's own
 * `previousDueDate` and `month` is its `Y-m` — one fact in two fields, never two
 * answers that can disagree.
 *
 * `unresolved` is a first-class outcome with no fallback: not the current month,
 * not an invoice date, not the operation date, not the amount. A cycle nobody
 * can read from the evidence is one a person looks at. The money is recorded
 * either way — a supplier's payment is never lost because the provider's
 * response was unusable.
 */
final readonly class BillingCycle
{
    public const RESOLVED = 'resolved';

    public const UNRESOLVED = 'unresolved';

    /** No cycle evidence reached the server at all. */
    public const REASON_EVIDENCE_ABSENT = 'cycle_evidence_absent';

    /**
     * The response was about a different account.
     *
     * `/subscriptions/query` carries no ACC in its URL — Starlink scopes it
     * through session context — so the echoed `customerAccountId` is the only
     * thing tying an answer to a question. Every account in a billing group was
     * observed sharing the same cycle dates, which means a wrong-account
     * response looks entirely plausible by date and must be refused on identity.
     */
    public const REASON_ACCOUNT_MISMATCH = 'cycle_account_mismatch';

    /** A date this code will not guess at — including one that cannot exist. */
    public const REASON_DATES_UNREADABLE = 'cycle_dates_unreadable';

    /**
     * A start date with no boundary after it, which is not a current cycle.
     *
     * A terminated account was observed publishing a `previousDueDate` that kept
     * rolling a year past the end of real billing, with `nextDueDate` null. The
     * boundary is what separates a live cycle from that rolling ghost, so its
     * absence is a distinct answer rather than an unreadable date.
     */
    public const REASON_NOT_CURRENT = 'cycle_not_current';

    /** A boundary at or before the start. The provider contradicted itself. */
    public const REASON_DATES_INVALID = 'cycle_dates_invalid';

    /** @var list<string> */
    public const REASONS = [
        self::REASON_EVIDENCE_ABSENT,
        self::REASON_ACCOUNT_MISMATCH,
        self::REASON_DATES_UNREADABLE,
        self::REASON_NOT_CURRENT,
        self::REASON_DATES_INVALID,
    ];

    /** The provider decided this cycle, from evidence this server verified. */
    public const SOURCE_PROVIDER_CYCLE = 'provider_cycle';

    /**
     * An internal human corrected this cycle by hand.
     *
     * Never written by the resolver. It exists here because this is the one
     * place the vocabulary is defined, and because it is what makes a confirmed
     * manual correction outrank a later automatic suggestion instead of being
     * silently overwritten by one.
     */
    public const SOURCE_MANUAL = 'manual';

    /**
     * The SUPPLIER stated the cycle start, because the provider published none.
     *
     * A third provenance rather than a reuse of either neighbour, and the
     * distinction is the point of recording it at all:
     *
     *   `provider_cycle`     Starlink published it and this server verified it.
     *   `manual`             an internal Finance/Admin correction.
     *   `supplier_fallback`  an external party chose it, under a narrow rule,
     *                        because there was nothing to verify.
     *
     * Calling it `manual` would have hidden an external assertion inside the
     * vocabulary for an internal one — and `manual` is what makes a correction
     * outrank a later automatic suggestion, an authority the supplier does not
     * have. A future feature that revisits these rows finds them by this value;
     * nothing in THIS one revisits them.
     */
    public const SOURCE_SUPPLIER_FALLBACK = 'supplier_fallback';

    private function __construct(
        public string $state,
        /** `YYYY-MM` of the cycle start, or null. */
        public ?string $month,
        /** The cycle START — تاريخ الاستحقاق, exactly as the provider stated it. */
        public ?CarbonImmutable $startsOn,
        /** The exclusive end. Technical evidence only: not exported, not shown, not a filter. */
        public ?CarbonImmutable $nextBoundaryOn,
        /** Why nothing was resolved. Null when something was. */
        public ?string $reason,
        /** How the answer was decided. Null when there is no answer. */
        public ?string $source,
    ) {}

    public static function resolved(CarbonImmutable $startsOn, CarbonImmutable $nextBoundaryOn): self
    {
        return new self(
            self::RESOLVED,
            $startsOn->format('Y-m'),
            $startsOn,
            $nextBoundaryOn,
            null,
            self::SOURCE_PROVIDER_CYCLE,
        );
    }

    /**
     * The cycle the supplier stated, for an account the provider answers about
     * with no cycle at all.
     *
     * The start is the whole answer. There is deliberately NO boundary: the
     * provider never published one, and manufacturing one would put evidence on
     * the row that nobody has — the same reason a hand-typed internal
     * correction clears it. The month follows the start, as it does on every
     * other path, so the two halves of one fact cannot disagree.
     */
    public static function supplierFallback(CarbonImmutable $startsOn): self
    {
        return new self(
            self::RESOLVED,
            $startsOn->format('Y-m'),
            $startsOn,
            null,
            null,
            self::SOURCE_SUPPLIER_FALLBACK,
        );
    }

    /**
     * Nothing was resolved, and the row says which kind of nothing.
     *
     * `source` stays null rather than naming a provenance: an unresolved row has
     * no cycle, so it cannot claim one was decided by anybody.
     */
    public static function unresolved(string $reason): self
    {
        return new self(self::UNRESOLVED, null, null, null, $reason, null);
    }

    public function isResolved(): bool
    {
        return $this->state === self::RESOLVED;
    }
}
