<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

use App\Modules\Accounts\Models\BillingAccountReservation;
use Illuminate\Support\Carbon;

/**
 * What the allocator answered.
 *
 * Two outcomes, and the difference matters to the caller: `reserved` means a
 * slot is being held and must be committed or released, `already_assigned`
 * means nothing was taken and there is nothing to give back.
 *
 * `canonical` is false when the account carries billing text the grammar cannot
 * read — a real state, because `billing_account` is free text that four
 * different writers reach. The server reports it and leaves it alone; there is
 * no email for a mailbox nobody can name.
 */
final readonly class BillingAllocation
{
    private function __construct(
        public string $outcome,
        public string $billingAccount,
        public ?string $billingEmail,
        public ?BillingAccountReservation $reservation,
        public ?Carbon $expiresAt,
        public int $capacity,
        public bool $canonical,
    ) {}

    public static function reserved(
        BillingAccountReservation $reservation,
        string $email,
        int $capacity,
    ): self {
        return new self(
            BillingAccountAllocator::OUTCOME_RESERVED,
            $reservation->billing_account,
            $email,
            $reservation,
            $reservation->expires_at,
            $capacity,
            true,
        );
    }

    public static function alreadyAssigned(string $stored, ?string $email, int $capacity): self
    {
        return new self(
            BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED,
            $stored,
            $email,
            null,
            null,
            $capacity,
            $email !== null,
        );
    }
}
