<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * Which billing cycle a supplier payment is FOR, and the evidence for it.
 *
 * A snapshot, not a derivation. The answer is computed once at registration and
 * stored with the two timestamps it was read from, because the SAME history
 * answers differently once the supplier's payment lands: the new success
 * becomes the boundary and a fresh read anchors the next block. Both readings
 * are correct about their own history, so the row has to keep the first one.
 *
 * `unresolved` is a first-class outcome. There is no fallback to the current
 * month, the newest failure, an invoice date or an amount — a cycle nobody can
 * read from the evidence is one a person looks at.
 */
final readonly class BillingPeriod
{
    public const RESOLVED = 'resolved';

    public const UNRESOLVED = 'unresolved';

    public const REASON_NO_HISTORY = 'no_payment_history';

    public const REASON_NO_PREVIOUS_SUCCESS = 'no_previous_success';

    public const REASON_NO_FAILURE_AFTER_SUCCESS = 'no_failure_after_success';

    public const REASON_UNREADABLE_HISTORY = 'unreadable_payment_history';

    /**
     * The statuses an unreadable row may be reported as. FIXED, deliberately.
     *
     * `status` is a provider string a client controls, and echoing it would put
     * up to 32 characters of third-party text into a financial row and past a
     * 48-character column. Anything outside this list is `unknown`.
     */
    /*
     * `success`, not `captured`: the live ACC-scoped endpoint spells a settled
     * payment `Settled` and the sibling spells it `Captured`, so naming the
     * category after one of them would be wrong half the time.
     */
    public const UNREADABLE_SUCCESS = 'success';

    public const UNREADABLE_FAILED = 'failed';

    /*
     * No `pending`. It existed for one release and was wrong: a pending row is
     * skipped by the walk wherever it sits, so it is now normalised away before
     * its date is read and can never be the row that refused a history.
     */
    public const UNREADABLE_UNKNOWN = 'unknown';

    /** More than one kind of unreadable row, rather than picking one of them. */
    public const UNREADABLE_MIXED = 'mixed';

    public const REASON_UNKNOWN_STATUS = 'unknown_payment_status';

    /**
     * A new activation whose account has no successful payment at all.
     *
     * The name predates the discovery that the provider spells success two
     * ways; it means canonical success (`ProviderPaymentStatus::Success`), not
     * the literal word `Captured`. Kept as it is because it is persisted
     * vocabulary on live rows.
     */
    public const REASON_NO_CAPTURED_PAYMENT = 'no_captured_payment';

    /**
     * A success and a non-pending attempt reported at the SAME instant.
     *
     * The provider states a status and a timestamp; there is no sequence number
     * and no second clock, so two attempts sharing an instant cannot be put in
     * order from evidence. The walk reads them two ways and the two ways give
     * different MONTHS, so neither is taken.
     */
    public const REASON_AMBIGUOUS_ORDER = 'ambiguous_payment_order';

    /**
     * HOW a resolved cycle was read, not why it failed.
     *
     * The column carries a reason for an unresolved row and a SOURCE for a
     * resolved activation, and the two never collide because a row is one or
     * the other. It is here rather than in a new column because the evidence
     * model already distinguishes them: a resolved row with this value was read
     * from a payment, and a resolved row with `null` was read from a failure —
     * which the two timestamp fields then state exactly.
     */
    public const SOURCE_NEW_ACTIVATION = 'new_activation_latest_captured';

    /**
     * WHY the client had no history to send, when it says so.
     *
     * `no_payment_history` described three different situations at once — the
     * account genuinely has none, the request failed, or the extension's own
     * code threw — and that ambiguity is exactly what let a `ReferenceError`
     * survive three releases with nothing to show for it but an empty column.
     *
     * Allow-listed, and by PREFIX because a failure carries a short category
     * after the colon. Anything outside it is dropped: this is a string a
     * browser extension supplies, and a note that could name a resolver reason
     * would let a client write the conclusion instead of reporting what it saw.
     */
    private const CLIENT_NOTES = ['history_empty', 'history_failed:'];

    /**
     * The client's note, if it is one this server recognises.
     *
     * Only ever consulted when the resolver itself found no history — real
     * evidence always wins, and a note beside a resolved cycle says nothing.
     */
    public static function acceptClientNote(mixed $note): ?string
    {
        if (! is_string($note) || $note === '') {
            return null;
        }

        foreach (self::CLIENT_NOTES as $allowed) {
            $exact = ! str_ends_with($allowed, ':');

            if ($exact ? $note === $allowed : str_starts_with($note, $allowed)) {
                return mb_substr($note, 0, 48);
            }
        }

        return null;
    }

    private function __construct(
        public string $state,
        /** `YYYY-MM` of the anchor failure, or null. */
        public ?string $month,
        /** The OLDEST failed attempt after the previous success. */
        public ?CarbonImmutable $anchorFailedAt,
        /** The success that closed the previous cycle — kept for reconciliation. */
        public ?CarbonImmutable $previousPaidAt,
        /** Why nothing was resolved. Null when it was. */
        public ?string $reason,
    ) {}

    public static function resolved(CarbonImmutable $anchor, CarbonImmutable $previous): self
    {
        return new self(self::RESOLVED, $anchor->format('Y-m'), $anchor, $previous, null);
    }

    /**
     * A NEW ACTIVATION, read from the payment that activated the device.
     *
     * `anchorFailedAt` is deliberately NULL. Its name says what it holds, and an
     * activation has no failure anchor — writing the payment there would make
     * the audit trail assert a failed attempt that never happened, on the one
     * row whose whole point is that the payment succeeded first.
     *
     * The payment is kept in `previousPaidAt`, which is the existing evidence
     * field for a `Captured` timestamp. The name reads "previous" because in
     * the general rule the success precedes the cycle; here it IS the cycle.
     * `reason` carries `SOURCE_NEW_ACTIVATION`, so which role the timestamp
     * plays is never ambiguous to anybody reading the row.
     */
    public static function forNewActivation(CarbonImmutable $paidAt): self
    {
        return new self(
            self::RESOLVED,
            $paidAt->format('Y-m'),
            null,
            $paidAt,
            self::SOURCE_NEW_ACTIVATION,
        );
    }

    public static function unresolved(string $reason): self
    {
        return new self(self::UNRESOLVED, null, null, null, $reason);
    }

    /**
     * Unresolved because a date could not be read — and WHICH kind of row it was.
     *
     * Four live captures from extension 0.8.3 arrived as
     * `unreadable_payment_history`, which proved the history now reaches the
     * server and told us nothing more. The status is the one fact that decides
     * what a correction may do: a `Pending` row is skipped by the walk wherever
     * it sits, so its position cannot change the month, while a `Failed` row is
     * the anchor and dropping one could hide the oldest failure in the block.
     *
     * The name is a PREFIX of what it was, so the four rows already filed under
     * the bare string are still found by anybody searching for it.
     */
    public static function unreadableHistory(string $category): self
    {
        return self::unresolved(self::REASON_UNREADABLE_HISTORY.':'.$category);
    }

    public function isResolved(): bool
    {
        return $this->state === self::RESOLVED;
    }
}
