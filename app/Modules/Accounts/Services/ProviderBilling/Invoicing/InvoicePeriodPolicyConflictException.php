<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use RuntimeException;

/**
 * A month was asked to be invoiced under two different period policies.
 *
 * A billing month is billed EITHER as one whole-month export (`m`) OR as the two
 * legacy halves (`a`/`b`) — never both. The whole-month population is every
 * `paid_on` in the month, so generating `m` for a month that already has an
 * issued half-month batch would bill those payments a SECOND time, under the new
 * pricing, with no revision link to the originals (and vice-versa for a half
 * generated after a whole-month batch).
 *
 * The owner's rule is that already-issued invoices stay downloadable unchanged
 * and are never re-billed, so a conflicting generate is refused whole. Thrown
 * inside the generator's transaction before anything is written; the controller
 * maps it to `invoice_period_policy_conflict` (422).
 */
final class InvoicePeriodPolicyConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $billingMonth,
        public readonly string $requestedIndex,
        public readonly string $existingIndex,
    ) {
        parent::__construct('invoice_period_policy_conflict');
    }
}
