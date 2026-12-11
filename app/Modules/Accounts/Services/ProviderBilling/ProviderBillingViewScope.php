<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\ValueObjects\BillingAccountKey;

/**
 * How much of the ledger the person asking is allowed to see.
 *
 * فواتير المورد has two audiences and one page. Finance reconciles the estate's
 * whole supplier cost; the external supplier reconciles their own invoices on
 * the same screen. They are not two products and must not become two pages —
 * but they are emphatically two scopes, and the scope is decided here rather
 * than by a filter the client sends.
 *
 * `unrestricted()` is Finance: `provider-billing.view`, the existing internal
 * permission, unchanged.
 *
 * `limitedTo()` is the supplier: exactly the mailboxes their ACTIVE
 * `provider_billing_capturers` rows name. That is already the financial
 * boundary for capture, so reusing it for reading means one revocation closes
 * both — there is no second list to remember.
 *
 * An EMPTY restricted scope is not "everything". It is nothing, and callers
 * must treat it as a refusal: a capturer whose last assignment was revoked has
 * no ledger to look at, and defaulting to the whole table in that moment is
 * exactly the bug this class exists to make impossible to write.
 */
final readonly class ProviderBillingViewScope
{
    /**
     * @param  list<string>  $mailboxes  canonical keys; empty when unrestricted
     */
    private function __construct(
        public bool $isUnrestricted,
        public array $mailboxes,
        /**
         * The supplier whose own DIRECT captures are also in scope.
         *
         * A direct payment has no mailbox, so `provider_billing_capturers`
         * cannot describe it and the mailbox list alone would hide a supplier's
         * own work from them. Ownership is the recorded actor — durable, and not
         * inferable from the provider login, which is an external identity
         * anybody could be signed into.
         */
        public ?int $ownDirectEntriesForUserId = null,
    ) {}

    public static function unrestricted(): self
    {
        return new self(true, []);
    }

    /**
     * @param  list<string>  $mailboxes
     */
    public static function limitedTo(array $mailboxes, ?int $ownDirectEntriesForUserId = null): self
    {
        return new self(false, array_values(array_unique($mailboxes)), $ownDirectEntriesForUserId);
    }

    /** A restricted scope naming nothing at all — no mailboxes and no own work. */
    public function isEmpty(): bool
    {
        return ! $this->isUnrestricted
            && $this->mailboxes === []
            && $this->ownDirectEntriesForUserId === null;
    }

    /**
     * Whether one mailbox is inside this scope.
     */
    public function allows(string $mailbox): bool
    {
        return $this->isUnrestricted || in_array($mailbox, $this->mailboxes, true);
    }

    /**
     * The billing DAYS this scope covers, for the evidence surfaces.
     *
     * Invoice images belong to a billing date rather than to an account, and
     * the family that owns a date is its day — `bg.13` owns the 13th, and
     * `bg.13.01` is the same family. So a supplier's evidence scope is the set
     * of days their mailboxes bill on, derived from the assignments rather than
     * from anything the client sends.
     *
     * Empty for an unrestricted scope, which callers must read as "no day
     * filter" and never as "no days".
     *
     * @return list<int>
     */
    public function billingDays(): array
    {
        if ($this->isUnrestricted) {
            return [];
        }

        $days = [];
        foreach ($this->mailboxes as $mailbox) {
            $key = BillingAccountKey::tryParse($mailbox);
            if ($key !== null) {
                $days[$key->day] = true;
            }
        }

        return array_map(intval(...), array_keys($days));
    }

    public function coversBillingDay(int $day): bool
    {
        return $this->isUnrestricted || in_array($day, $this->billingDays(), true);
    }
}
