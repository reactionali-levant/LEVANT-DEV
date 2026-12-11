<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;

/**
 * Does Starlink's billing contact agree with the mailbox LEVANT allocated?
 *
 * One definition for the two places that ask: Provider Sync, which keeps a
 * disagreement as a warning and a review case, and the Extension's
 * «متزامن» (`ProviderConvergence`), which may not call an account synchronized
 * while one stands — so the manual sync's answer and the panel's verdict
 * cannot disagree. Never a write either way: the billing mailbox belongs to
 * `BillingAccountAllocator`, and a contact the browser can see is not an
 * allocation.
 *
 * ## Absent is evidence; unreadable is not
 *
 * A billing-contact read that SUCCEEDED and listed no company mailbox proves
 * Starlink has none — it once read as "nothing to compare", so LEVANT's
 * `bg.13` beside no mailbox at Starlink was never a difference. After a
 * successful read:
 *
 *   LEVANT none,  Starlink none                  agrees
 *   LEVANT none,  Starlink a mailbox             not_in_levent
 *   LEVANT one,   Starlink none                  not_in_starlink
 *   LEVANT one,   among Starlink's mailboxes     agrees
 *   LEVANT one,   not among them (or not a key)  mismatch
 *
 * A read that FAILED is `unreadable`, never "absent"; a snapshot that never
 * read the contacts (an older Extension) is `not_read`. Starlink mailboxes that
 * are not company billing mailboxes are not LEVANT's to compare.
 *
 * ## The billing day (owner, 2026-11-16)
 *
 * A mailbox names a billing day: `bg-10` is the 10th's. When Starlink lists
 * company mailboxes and NOT ONE of them belongs to the day Starlink bills the
 * line on (`BillingAccountKey::servesBillingDay`, so day 30 is served by
 * `bg-28`), the contact is wrong whatever LEVANT holds — even when both sides
 * name the same `bg-10` — and that is the difference reported, ahead of the
 * name comparison: it is the one the employee can fix, by replacing the
 * contact with the mailbox the allocator reserves for the right day.
 *
 * A day the read did not give — the billing read failed, Starlink reported
 * none, or the billing document is another account's
 * (`ProviderSnapshot::billingDayForLine`) — is `day_unknown`: never taken for a
 * match, and no day difference is claimed on it; the name comparison above
 * stands alone, as before.
 */
final readonly class BillingMailboxComparison
{
    public const NOT_READ = 'not_read';

    public const UNREADABLE = 'unreadable';

    public const AGREES = 'agrees';

    public const DISAGREES = 'disagrees';

    public const DAY_MATCHES = 'day_matches';

    public const DAY_DIFFERS = 'day_differs';

    /** No day to judge by: the billing read failed or gave none, or Starlink lists no company mailbox. */
    public const DAY_UNKNOWN = 'day_unknown';

    /**
     * @param  list<string>  $starlink  the company mailboxes Starlink lists, as keys, sorted
     */
    private function __construct(
        public string $state,
        /** One of ProviderSyncService::WARN_BILLING_MAILBOX_* when they disagree; else null. */
        public ?string $warning,
        /** LEVANT's mailbox as its key, or as stored when it is not one; null when LEVANT holds none. */
        public ?string $levent,
        public array $starlink,
        /** The provider's billing day as the mailbox family names it (30 → 28); null when unread. */
        public ?int $billingDay = null,
        public string $day = self::DAY_UNKNOWN,
    ) {}

    public static function of(ProviderSnapshot $snapshot, StarlinkAccount $account): self
    {
        $stored = trim((string) $account->billing_account);
        $key = BillingAccountKey::tryParse($account->billing_account);
        $levent = $stored === '' ? null : ($key?->value ?? $stored);

        if ($snapshot->readFailed('billing_contacts')) {
            return new self(self::UNREADABLE, null, $levent, []);
        }
        if ($snapshot->billingMailboxes === null) {
            return new self(self::NOT_READ, null, $levent, []);
        }

        $observed = [];
        $servesDay = false;
        $providerDay = $snapshot->billingDayForLine();
        $billingDay = BillingAccountKey::normalizeDay($providerDay);
        foreach ($snapshot->billingMailboxes as $mailbox) {
            $parsed = BillingAccountKey::tryParseMailbox($mailbox);
            if ($parsed !== null) {
                $observed[] = $parsed->value;
                $servesDay = $servesDay || $parsed->servesBillingDay($providerDay);
            }
        }
        $observed = array_values(array_unique($observed));
        sort($observed);

        $day = match (true) {
            $billingDay === null || $observed === [] => self::DAY_UNKNOWN,
            $servesDay => self::DAY_MATCHES,
            default => self::DAY_DIFFERS,
        };

        $warning = match (true) {
            $day === self::DAY_DIFFERS => ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY,
            $levent === null && $observed === [] => null,
            $levent === null => ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_LEVENT,
            $observed === [] => ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_STARLINK,
            $key !== null && in_array($key->value, $observed, true) => null,
            default => ProviderSyncService::WARN_BILLING_MAILBOX_MISMATCH,
        };

        return new self($warning === null ? self::AGREES : self::DISAGREES, $warning, $levent, $observed, $billingDay, $day);
    }

    public function disagrees(): bool
    {
        return $this->state === self::DISAGREES;
    }
}
