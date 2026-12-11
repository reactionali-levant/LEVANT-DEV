<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who may record supplier cost, and for which mailbox.
 *
 * Two questions, deliberately separate, because they fail for different reasons
 * and a caller needs to be told which:
 *
 *  1. **May this person capture at all?** `provider-billing.capture` on a user
 *     who is not disabled. Checked on every request rather than once at pairing,
 *     so an offboarded supplier stops the moment their account is disabled and
 *     not whenever their 90-day token happens to expire.
 *
 *  2. **May they capture as this mailbox?** The extension sends the Starlink
 *     Billing address it is signed in as. LEVANT has no session on starlink.com
 *     and cannot verify that claim, so the claim GRANTS nothing — it selects
 *     among `provider_billing_capturers` rows an administrator issued. A claim
 *     with no matching row is refused, and so is a person with no rows at all.
 *
 * The distinction is the whole security model of this feature. Trusting the
 * claim would let a modified extension file another mailbox's costs; ignoring it
 * would make a supplier who works two mailboxes unable to say which one they are
 * in. Selecting-among-granted is the shape that answers both.
 */
final readonly class ProviderBillingAuthorizer
{
    /** The person may not capture at all. Also the answer for a disabled account. */
    public const ERR_FORBIDDEN = 'forbidden';

    /**
     * The claimed mailbox is not one this person holds.
     *
     * Safe to state plainly: it tells the holder something about their OWN
     * grants and nothing about anybody else's. Unlike an account lookup, there
     * is no existence to leak — every mailbox key is derivable from a billing
     * day and a two-digit sequence.
     */
    public const ERR_NOT_ASSIGNED = 'billing_account_not_assigned';

    public function __construct(
        private PlatformPermissionService $permissions,
    ) {}

    public function mayCapture(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
    }

    /**
     * How much of the ledger this person may read, or null for none.
     *
     * فواتير المورد serves Finance and the external supplier from one page, and
     * the difference between them is data scope rather than a different screen:
     *
     *  - `provider-billing.view` — the internal Finance permission, EXPLICIT_ONLY
     *    as it always was. Unrestricted.
     *  - `provider-billing.capture` plus at least one ACTIVE
     *    `provider_billing_capturers` row — the supplier. Restricted to exactly
     *    those mailboxes.
     *
     * No new permission key, deliberately. The supplier already holds an
     * EXPLICIT_ONLY capture permission and administrator-issued assignments, and
     * those two facts ARE the financial boundary everywhere else in this
     * feature. A third key would be a third thing to grant and a third thing to
     * forget to revoke without narrowing anything — the assignments already say
     * precisely which money is theirs.
     *
     * Capture is checked as well as the assignments, so a bare
     * `provider_billing_capturers` row left behind by an old workflow opens
     * nothing on its own.
     *
     * A supplier whose last assignment is revoked gets null, not an empty
     * filter: they may no longer read the page at all. Re-derived on every
     * request, so revocation lands on the next one and no session survives it.
     */
    public function viewScopeFor(?User $user): ?ProviderBillingViewScope
    {
        if ($user === null || $user->isDisabled()) {
            return null;
        }

        if ($this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_VIEW)) {
            return ProviderBillingViewScope::unrestricted();
        }

        if (! $this->mayCapture($user)) {
            return null;
        }

        $mailboxes = $this->assignedMailboxes($user)->all();

        /*
         * A direct capturer sees their own direct work even with no mailbox
         * assigned at all — that is the whole point of the direct path, and a
         * supplier who only ever pays standalone accounts would otherwise be
         * shown an empty page for money they recorded themselves.
         */
        $ownDirect = $this->mayCaptureDirectly($user) ? (int) $user->id : null;

        if ($mailboxes === [] && $ownDirect === null) {
            return null;
        }

        return ProviderBillingViewScope::limitedTo($mailboxes, $ownDirect);
    }

    /**
     * May declare that LEVANT has paid the supplier for a day.
     *
     * Its own key, not a reuse of `mayCorrect()`. Finance holds correction —
     * restating what the supplier told us — and must not thereby be able to
     * assert that a transfer to that supplier happened.
     */
    public function maySettleDays(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY);
    }

    public function mayViewLedger(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    /**
     * May add or withdraw the day's invoice images from the finance workspace.
     *
     * A WRITE key of its own rather than a reuse of `mayViewLedger`. Reading a
     * month of supplier cost and putting new files on the private evidence disk
     * are different acts, and folding the second into the first would mean
     * every future holder of "may look at the ledger" could also write to it.
     */
    public function mayManageEvidence(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE);
    }

    /**
     * The billing family a DATE belongs to, with no mailbox in hand.
     *
     * The supplier's upload derives the day from their authorised mailbox key,
     * because their authority is that mailbox. Finance has no mailbox — their
     * authority is a permission over the whole estate — so the day comes from
     * the date itself, through the same clamp the rest of the system uses. Both
     * paths therefore file a `2026-09-18` image under day 18, which is what
     * lets supplier-uploaded and finance-uploaded evidence share one set.
     *
     * The clamp matters and is inherited deliberately: `BillingAccountKey`
     * folds days 28-31 into 28, because February has no 30th and a mailbox
     * family cannot exist for a day that does not occur every month. A
     * September 30th invoice is therefore day-28 evidence on both paths.
     *
     * The `??` can never fire — `format('j')` is always 1-31 — and exists only
     * because `normalizeDay` is typed `?int` for the untrusted input it usually
     * receives.
     */
    public function billingDayForDate(CarbonImmutable $date): int
    {
        return BillingAccountKey::normalizeDay((int) $date->format('j'))
            ?? (int) $date->format('j');
    }

    public function mayCorrect(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
    }

    public function mayDelete(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_DELETE);
    }

    /**
     * May this person correct a row's BUSINESS fields by hand?
     *
     * ## Why this is not just `mayCorrect()`
     *
     * The supplier holds `provider-billing.correct`, and that is right for what
     * it was built for: restating an amount, and applying a cycle the PROVIDER
     * proved, where the server computes the value and the actor asserts
     * nothing. Typing an ACC, a mailbox or a payment day by hand is a different
     * act — it restates which payment a row IS — and it belongs to the people
     * who review the supplier rather than to the supplier.
     *
     * ## No new permission key, deliberately
     *
     * The boundary is already expressible. `viewScopeFor()` returns an
     * unrestricted scope ONLY to holders of `provider-billing.view`, which is
     * seeded to `finance` and `admin` and never to `billing` — so "holds
     * `.correct` AND sees the whole ledger" is exactly Finance-or-Admin. A
     * supplier's scope is `limitedTo(...)` by construction and cannot satisfy
     * it, whatever their role table says.
     *
     * Fresh 2FA is the third condition and lives on the route, beside the
     * existing correction and deletion endpoints.
     */
    /**
     * May generate the classification invoices for a period.
     *
     * The same authority as reading the ledger, and deliberately not a new key.
     * Generating is a REPORTING act over rows the caller can already see: it
     * writes only invoice tables, never the ledger, and produces a document
     * whose every figure is derivable from what `provider-billing.view` already
     * shows them. A separate permission would be ceremony over an act that
     * grants no new sight.
     *
     * The scope must be unrestricted for the same reason full correction
     * requires it — the invoice covers every classification at once, and a
     * supplier generating one would be handed the whole estate's cost in a file.
     */
    public function mayGenerateInvoices(?User $user): bool
    {
        $scope = $this->viewScopeFor($user);

        return $scope !== null && $scope->isUnrestricted;
    }

    /**
     * May change the split day for future months.
     *
     * Its own key, plus an unrestricted scope. The policy governs every
     * classification at once, so somebody who can see one mailbox has no
     * business setting where the company's billing boundary falls — and the key
     * is deliberately not `.view`, which is a read, nor `.correct-full`, which
     * restates one payment rather than redefining a period.
     */
    public function mayConfigureInvoices(?User $user): bool
    {
        // The parameter is nullable, so the null is handled here rather than
        // reaching `allows()`, which is not.
        if ($user === null) {
            return false;
        }

        if (! $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_INVOICE_SETTINGS)) {
            return false;
        }

        $scope = $this->viewScopeFor($user);

        return $scope !== null && $scope->isUnrestricted;
    }

    public function mayCorrectFully(?User $user): bool
    {
        /*
         * Its OWN key, not `.correct` plus an unrestricted view scope.
         *
         * That derivation read as a reasonable shorthand and was not one: it
         * made "may see every mailbox" silently confer "may rewrite which
         * payment this row is". Reading the whole estate and restating a row's
         * identity are different authorities, and a scope is a visibility
         * boundary rather than a licence to write through it.
         *
         * The scope check stays as well. The key says the holder may perform
         * this class of write at all; the scope still decides which rows they
         * may reach, and `entryInScopeFor()` enforces that per entry. A
         * permission is not a bypass.
         */
        if (! $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CORRECT_FULL)) {
            return false;
        }

        $scope = $this->viewScopeFor($user);

        return $scope !== null && $scope->isUnrestricted;
    }

    /**
     * The entry this person may act on, or null.
     *
     * The single most important method added with inline correction and
     * deletion, and it exists because the old correction endpoint did not have
     * one: it resolved a row by bare `public_id` and wrote to it. That was
     * survivable only while `provider-billing.correct` was EXPLICIT_ONLY and
     * held by two named internal people. As a role default for `billing`, an
     * unscoped lookup means any supplier can restate or remove any other
     * supplier's payment by pasting an id.
     *
     * So the lookup runs INSIDE the caller's own view scope — the same
     * `ProviderBillingViewScope` the ledger page is built from, applied by the
     * same `ProviderBillingLedger::scopeQuery()`. One definition of "rows you
     * can see", used for reading and for writing, so the two can never drift
     * into disagreeing about which rows are yours.
     *
     * Null for an id that does not exist, one outside the scope, and one
     * already removed — deliberately the same answer. A caller able to tell
     * "not yours" from "no such row" can walk the id space to discover which
     * payments other suppliers have recorded.
     */
    public function entryInScopeFor(?User $user, string $publicId, ProviderBillingLedger $ledger): ?ProviderBillingEntry
    {
        $scope = $this->viewScopeFor($user);
        if ($scope === null || $scope->isEmpty()) {
            return null;
        }

        return $ledger->scopeQuery($scope)
            ->current()
            ->where('public_id', $publicId)
            ->first();
    }

    /**
     * The canonical mailbox key behind a claimed provider address, or null.
     *
     * Null covers every failure identically — an unparseable address, a mailbox
     * this person was never assigned, an assignment that has been deactivated.
     * They are one refusal to the caller because they are one fact: this capture
     * is not authorised.
     */
    public function resolveMailbox(User $user, ?string $claimedAddress): ?string
    {
        return $this->resolveMailboxKey($user, $claimedAddress)?->value;
    }

    /**
     * The same resolution, keeping the parsed key.
     *
     * Callers that need the billing DAY use this: `bg.18`, `bg.18.01` and
     * `bg.18.02` are one family and the day is what an invoice-evidence upload
     * is authorised against. Deriving the day from the authorised key rather
     * than from anything the client sent is the whole point — a client that
     * could name its own billing day could write into another family's evidence
     * set.
     */
    public function resolveMailboxKey(User $user, ?string $claimedAddress): ?BillingAccountKey
    {
        $key = BillingAccountKey::tryParseMailbox($claimedAddress);
        if ($key === null) {
            return null;
        }

        return $this->assignedMailboxes($user)->contains($key->value) ? $key : null;
    }

    /** The two provider login modes, decided by the server from the login itself. */
    public const MODE_BILLING = 'billing';

    public const MODE_DIRECT = 'direct';

    /**
     * Which workflow this provider login belongs to, and whether it is allowed.
     *
     * The estate has two account models and the login tells them apart:
     *
     * **A `bg-*` mailbox** is the aggregate Billing Account — one login holding
     * many accounts. It is authorised the way it always was: the claimed mailbox
     * must be one `provider_billing_capturers` assigns this person. Untouched.
     *
     * **Anything else** is a standalone Starlink account. There are thousands,
     * each its own login, and the supplier pays them before Data Entry has
     * synchronised them — so there is no mailbox to assign, no
     * `starlink_accounts` row to match and no hierarchy to check. It is
     * authorised by one explicit permission, `provider-billing.direct-capture`,
     * which covers the whole class however large it grows.
     *
     * ## What this replaced, and why
     *
     * The previous design required an exact `user_starlink_accounts` row per
     * login AND the ACC resolving to a LEVANT account AND that account carrying
     * a billing account AND an assignment for it. Every one of those is
     * unsatisfiable for a genuine direct account, which is why the real supplier
     * was answered `billing_account_not_assigned` for legitimate work. The
     * `user_starlink_accounts` dependency is gone from this file entirely; that
     * table remains exactly as it was for the code and reset-link flows.
     *
     * Returns null when neither path authorises the caller. The caller must not
     * infer a mode from the login on its own — the same login is re-evaluated
     * here at submission time, so a stale context response authorises nothing.
     */
    public function resolveCaptureMode(User $user, ?string $claimedLogin): ?string
    {
        if (! $this->mayCapture($user)) {
            return null;
        }

        // A parseable mailbox is the Billing path, and stays the Billing path
        // even when it is refused — otherwise naming an unassigned mailbox
        // would fall through to the direct path and be authorised by a
        // different permission than the one that just said no.
        if (BillingAccountKey::tryParseMailbox($claimedLogin) !== null) {
            return $this->resolveMailbox($user, $claimedLogin) !== null
                ? self::MODE_BILLING
                : null;
        }

        if ($claimedLogin === null || trim($claimedLogin) === '') {
            return null;
        }

        return $this->mayCaptureDirectly($user) ? self::MODE_DIRECT : null;
    }

    /**
     * May this person record payments for standalone Starlink accounts?
     *
     * Both permissions, never one. `provider-billing.capture` is held by every
     * mailbox supplier, so on its own it would silently become authority over
     * every independent account in the estate; `direct-capture` is EXPLICIT_ONLY
     * and names a person.
     */
    public function mayCaptureDirectly(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CAPTURE)
            && $this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
    }

    /**
     * Whether a date belongs to the billing family the caller is signed in as.
     *
     * `bg.18` bills on the 18th, so `2026-09-18` is that family's day and
     * `2026-09-05` is somebody else's. Without this check a day-18 supplier
     * could open an evidence set on day 6's date, and finance would find one
     * family's screenshots filed under another's money.
     *
     * The comparison runs through `BillingAccountKey::normalizeDay()` rather
     * than a raw `=== 18`, because the estate's own rule administers 29, 30 and
     * 31 as the 28th — a `bg.28` family legitimately bills on the 31st of a
     * long month, and re-deriving that rule here would be a second place for it
     * to drift.
     */
    public function dateBelongsToBillingDay(CarbonImmutable $date, int $billingDay): bool
    {
        return BillingAccountKey::normalizeDay((int) $date->format('j')) === $billingDay;
    }

    /**
     * Every mailbox this person may capture for, canonical and active.
     *
     * @return Collection<int,string>
     */
    public function assignedMailboxes(User $user): Collection
    {
        return ProviderBillingCapturer::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->pluck('billing_account')
            // Rows are written through the console command, which parses before
            // it inserts. Parsing again on read costs nothing and means a row
            // edited by hand in the database cannot widen anybody's authority
            // with a spelling the rest of the system does not recognise.
            ->map(static fn (string $raw): ?string => BillingAccountKey::tryParse($raw)?->value)
            ->filter()
            ->values();
    }
}
