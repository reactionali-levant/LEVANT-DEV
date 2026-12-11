<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\ProviderCycleDate;

/**
 * Reads the billing cycle from what Starlink publishes for the account.
 *
 * ## Why the attempt history stopped being the source
 *
 * The previous rule walked the account's payment attempts — previous success,
 * then the block of failures after it, then the oldest of them. It was a
 * reasonable reading of the evidence available, and direct read-only inspection
 * of real accounts then established that it was reconstructing something the
 * provider states outright:
 *
 * - A reactivation on 13 September RESUMED the cycle anchored 28 August. The
 *   provider's own invoice PDF proved the service period 13 -> 28 September and
 *   the preview proved the next full period 28 September -> 28 October. No walk
 *   over failed payments could have known the September operation belonged to an
 *   August cycle.
 * - A terminated account kept publishing a `previousDueDate` that rolled a year
 *   past the end of real billing.
 *
 * So the cycle and the payment history are different concepts, and this reads
 * the first one.
 *
 * ## Evidence in, decision here
 *
 * The extension can reach Starlink and this server cannot, so the extension
 * discovers and forwards the provider's own field names. It sends no month, no
 * due date and no state — which field means what is a financial rule, and it
 * belongs somewhere tested and correctable without fifty people reinstalling
 * anything.
 *
 * ## The conditions, and the ones deliberately absent
 *
 *     the echoed ACC matches the ACC being captured
 *     previousDueDate is a readable calendar date
 *     nextDueDate exists
 *     nextDueDate is a readable calendar date
 *     nextDueDate > previousDueDate
 *
 * `status` is not read at all: its enum has not been proven, and a rule built on
 * an unproven number is a guess that looks like a check. `billingDayOfMonth` and
 * `subscriptionNumber` are diagnostic and can never make an otherwise valid
 * cycle unresolved — `subscriptionNumber` has always equalled the ACC, so
 * refusing on a disagreement would add an unapproved sixth condition while
 * claiming a second identity guard that does not exist.
 *
 * There is no fallback of any kind. Unresolved is ordinary, and the money is
 * recorded regardless.
 */
final readonly class CurrentBillingCycleResolver
{
    /**
     * @param  mixed  $evidence  the provider's own `/subscriptions/query` content, as the extension read it
     * @param  string  $expectedAcc  the ACC this capture is being recorded against
     */
    public function resolve(mixed $evidence, string $expectedAcc): BillingCycle
    {
        if (! is_array($evidence) || $evidence === []) {
            return BillingCycle::unresolved(BillingCycle::REASON_EVIDENCE_ABSENT);
        }

        /*
         * Identity first, before any date is read.
         *
         * ## What this check actually is
         *
         * A CONSISTENCY guard between the ACC being captured and the response
         * the evidence came from — not proof of provider authenticity. It
         * cannot be: `$expectedAcc` reaches this service from the validated
         * request body, so a client that wanted to lie controls both sides of
         * the comparison and would simply send a matching pair.
         *
         * What it does catch is the failure that was actually observed.
         * `/subscriptions/query` carries no ACC in its URL — Starlink scopes it
         * through session context — so a response can arrive describing a
         * different account than the one being recorded: a stale read that
         * landed after the operator switched accounts, or a request that raced
         * another. Every account in a billing group was seen sharing identical
         * cycle dates, which means such a response looks entirely plausible on
         * its dates and can only be caught on identity.
         *
         * Normalised through `AccountIdentifier` on BOTH sides so the two are
         * compared in one vocabulary — it trims and nothing else, so the match
         * stays exact and case-sensitive, which is what an ACC is.
         */
        $echoed = AccountIdentifier::normalize(
            is_string($evidence['customerAccountId'] ?? null) ? $evidence['customerAccountId'] : null,
        );
        if ($echoed === null || $echoed !== AccountIdentifier::normalize($expectedAcc)) {
            return BillingCycle::unresolved(BillingCycle::REASON_ACCOUNT_MISMATCH);
        }

        $startsOn = ProviderCycleDate::read($evidence['previousDueDate'] ?? null);
        if ($startsOn === null) {
            return BillingCycle::unresolved(BillingCycle::REASON_DATES_UNREADABLE);
        }

        /*
         * An ABSENT boundary is a different answer from an unreadable one.
         *
         * `nextDueDate: null` is the provider saying there is no current cycle —
         * the state a terminated account sits in while its `previousDueDate`
         * keeps rolling. A malformed boundary is a response we could not read.
         * Both refuse, and collapsing them would lose the one diagnostic that
         * says whether the provider answered or the parsing did.
         */
        $rawBoundary = $evidence['nextDueDate'] ?? null;
        if ($rawBoundary === null || $rawBoundary === '') {
            return BillingCycle::unresolved(BillingCycle::REASON_NOT_CURRENT);
        }

        $nextBoundaryOn = ProviderCycleDate::read($rawBoundary);
        if ($nextBoundaryOn === null) {
            return BillingCycle::unresolved(BillingCycle::REASON_DATES_UNREADABLE);
        }

        // Not `>=`: a cycle that ends where it starts has no duration, and the
        // provider contradicting itself is not evidence to file money against.
        if (! $nextBoundaryOn->greaterThan($startsOn)) {
            return BillingCycle::unresolved(BillingCycle::REASON_DATES_INVALID);
        }

        return BillingCycle::resolved($startsOn, $nextBoundaryOn);
    }
}
