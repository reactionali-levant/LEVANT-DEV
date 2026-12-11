<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * When a SUPPLIER may state the billing cycle, and when they may not.
 *
 * ## The problem this solves, and its size
 *
 * Some accounts genuinely have no current cycle for Starlink to publish, and
 * the supplier still pays for them. Every one of those payments landed
 * `unresolved`, which is correct and leaves the month with gaps nobody can
 * close from inside the product. This lets the supplier state the cycle START
 * for exactly those accounts.
 *
 * It is temporary and deliberately inert: nothing here revisits a row later,
 * nothing polls, and no queue is added. The provenance on the row is what a
 * future feature will use to find these deliberately.
 *
 * ## The rule is about what the evidence PROVES
 *
 * Two provider situations qualify, and both mean the same thing — "Starlink is
 * not publishing a current cycle for this account":
 *
 *   - the client got no cycle at all AND said so with `cycle_absent`;
 *   - the response identified the right ACC with a readable start and NO
 *     boundary, which is the resolver's own `cycle_not_current`.
 *
 * Everything else is refused, and the reason is worth more than the list. A
 * request that FAILED, a script that THREW, a response about another account,
 * a date that could not be read, a provider contradicting itself — none of
 * those are evidence that the provider published nothing. They are evidence
 * that we do not know, and a supplier may not turn "we do not know" into a
 * billing period. A network error is not permission to invent a month.
 *
 * ## Silence is not eligibility either
 *
 * Absent evidence with NO note is refused, and that case is live rather than
 * hypothetical: the extension actually installed at the supplier is `0.8.5`,
 * which reads no cycle at all and sends no note. If silence qualified, the
 * oldest client in the field would be the one with the widest permission.
 *
 * ## The server decides
 *
 * The extension runs the same rule to decide what to SHOW. That is a
 * convenience, not the boundary: this class is consulted on the write path,
 * where a crafted or stale client cannot route around it.
 */
final readonly class SupplierCycleFallback
{
    /**
     * May the supplier state a cycle start for this provider evidence?
     *
     * Takes the RESOLVER's verdict rather than the raw response, so there is
     * one reading of the provider's answer on the server and this cannot come
     * to a different conclusion about the same bytes.
     *
     * @param  BillingCycle  $cycle  what the provider evidence resolved to
     * @param  string|null  $note  the client's own diagnostic, allow-listed
     */
    public static function isEligible(BillingCycle $cycle, ?string $note): bool
    {
        // A published cycle is the authority. There is nothing to fall back to.
        if ($cycle->isResolved()) {
            return false;
        }

        /*
         * The provider answered about the right account, stated a start, and
         * published no boundary. That IS the provider saying there is no
         * current cycle — it needs no corroboration from the client.
         */
        if ($cycle->reason === BillingCycle::REASON_NOT_CURRENT) {
            return true;
        }

        /*
         * No evidence reached the server, and the client explained why.
         *
         * Compared against the allow-listed vocabulary rather than the raw
         * string, so `cycle_read_failed:` and `cycle_script_error:` — which
         * arrive with this same resolver reason — cannot pass by looking
         * similar. Exact match, because `cycle_absent` has no prefix form.
         */
        if ($cycle->reason === BillingCycle::REASON_EVIDENCE_ABSENT) {
            return ProviderCycleNote::accept($note) === ProviderCycleNote::NO_CYCLE;
        }

        return false;
    }

    /**
     * The cycle the supplier stated, or null when they stated nothing usable.
     *
     * Null is an ordinary outcome and NOT a refusal: the field is optional at
     * the API so an older client, or an operator who has not chosen yet, still
     * records the money and keeps the existing fail-closed `unresolved` row.
     * Losing a payment because a date box was empty would be a far worse defect
     * than the gap this feature exists to close.
     *
     * The date itself is validated at the request boundary as an exact
     * `Y-m-d` calendar day, which refuses `2026-02-31` rather than rolling it
     * into March. This re-reads that value and does not re-interpret it.
     */
    public static function chosenStart(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, 'UTC');

        // Belt and braces with the Form Request rule: a value that reached here
        // unvalidated is refused rather than rolled over into another day.
        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $raw ? $date : null;
    }
}
