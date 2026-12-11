<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChangePreview;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Modules\Accounts\ValueObjects\CurrentMonthDueDate;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;

/**
 * What a due-date, billing-account or plan change would do beyond the rows it
 * writes — said in the preview, before anything is confirmed. Reads only.
 *
 * None of these refuses anything: the owner decided each is the employee's to
 * judge (2026-11-15). They are the facts that judgment needs.
 */
final readonly class AccountBulkEffects
{
    public function __construct(
        private BillingAccountAllocator $allocator,
        private AccountScopeModeResolver $scopeMode,
        private AccountCommercialPlanChangePreview $planPreview,
        private PlatformPermissionService $permissions,
    ) {}

    /**
     * A due date set in bulk, and the billing day set to its day.
     *
     * - `this_month`: what the daily refresh (00:10, application time —
     *   `CurrentMonthDueDateRefresher`) will make it: the billing day in the
     *   CURRENT month, clamped to the month's last day. A date in another
     *   month therefore holds only until that refresh; the day holds.
     * - `short_months`: a day past 28 reads as a shorter month's last day.
     * - Provider Sync writes both fields again from Starlink's billing day the
     *   next time the line is synced, whatever was set here.
     * - `billing_review`: the billing account is not touched (owner); rows
     *   whose mailbox belongs to another billing day, or that have none, are
     *   counted so somebody reviews them — for a person who may read the
     *   billing account (`starlink-accounts.sensitive-fields.view`) only, and
     *   OMITTED for anybody else. The due date asks only the edit key, and an
     *   ordinary employee holds no sensitive key: counted for them, a
     *   one-row selection previewed once per day answered whether that
     *   account has a mailbox and which billing day it belongs to — a
     *   sensitive column read through an unaudited preview.
     *
     * @param  list<StarlinkAccount>  $changes
     * @return array<string,mixed>
     */
    public function dueDate(User $actor, array $changes, AccountBulkOperation $operation, CarbonImmutable $now): array
    {
        $day = $operation->paymentDay();
        $family = BillingAccountKey::normalizeDay($day);
        $thisMonth = CurrentMonthDueDate::for($day, $now);
        $mailboxesVisible = $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
        $dayChanges = $otherMailbox = $noMailbox = 0;
        foreach ($changes as $row) {
            // The day itself, not its mailbox family: 30 to 31 is a change.
            if (trim((string) $row->payment_date) !== (string) $day) {
                $dayChanges++;
            }
            if (! $mailboxesVisible) {
                continue;
            }
            $mailbox = BillingAccountKey::tryParse($row->billing_account);
            if ($mailbox === null) {
                $noMailbox++;
            } elseif (BillingAccountKey::normalizeDay($mailbox->day) !== $family) {
                $otherMailbox++;
            }
        }

        return [
            'date' => $operation->value,
            'payment_day' => $day,
            'this_month' => $thisMonth,
            'moves_at_refresh' => $thisMonth !== $operation->value,
            'short_months' => $day > 28,
            'billing_day_changes' => $dayChanges,
            ...($mailboxesVisible ? ['billing_review' => ['other_day_mailbox' => $otherMailbox, 'no_mailbox' => $noMailbox]] : []),
            'timezone' => (string) config('app.timezone'),
        ];
    }

    /**
     * A mailbox set in bulk, past its 75 if that is where it goes (owner).
     *
     * The count is the allocator's own — accounts on the mailbox plus
     * reservations still holding, across the whole estate — so it is told
     * only to somebody whose scope is the whole estate: for anybody else it
     * would count accounts they cannot open. They are told the limit may be
     * passed, without the number.
     *
     * `other_day`: rows whose billing day belongs to another mailbox family —
     * said, not refused.
     *
     * @param  list<StarlinkAccount>  $changes
     * @return array<string,mixed>
     */
    public function billingAccount(User $actor, array $changes, AccountBulkOperation $operation): array
    {
        $mailbox = BillingAccountKey::parse((string) $operation->value);
        $otherDay = 0;
        foreach ($changes as $row) {
            if (BillingAccountKey::normalizeDay($row->payment_date) !== BillingAccountKey::normalizeDay($mailbox->day)) {
                $otherDay++;
            }
        }
        $effect = [
            'mailbox' => $mailbox->value,
            'mailbox_day' => $mailbox->day,
            'joining' => count($changes),
            'capacity' => $this->allocator->capacity(),
            'other_day' => $otherDay,
        ];
        if (! $this->scopeMode->isUnrestricted($actor)) {
            return $effect + ['count_visible' => false];
        }
        $held = $this->allocator->occupancyForDay($mailbox->day)[$mailbox->value] ?? ['accounts' => 0, 'reservations' => 0];
        $current = $held['accounts'] + $held['reservations'];
        $resulting = $current + count($changes);

        return $effect + [
            'count_visible' => true,
            'current' => $current,
            'resulting' => $resulting,
            'over_capacity' => $resulting > $this->allocator->capacity(),
        ];
    }

    /**
     * A plan set in bulk: the target and its price, and for every row it
     * changes what Starlink last read against that target — never a reason to
     * refuse (owner): employees check Starlink themselves. A reading that
     * names another plan is what the next sync of the line binds back, unless
     * Starlink is changed to match. This month's payments not yet on an
     * issued invoice are priced on the new plan; issued ones keep theirs.
     *
     * @param  list<StarlinkAccount>  $changes
     * @param  array{plan:CommercialPlan,price:CommercialPlanPrice}  $target
     * @return array<string,mixed>
     */
    public function plan(User $actor, array $changes, array $target, CarbonImmutable $now): array
    {
        $outcomes = ['matches_target' => 0, 'differs_from_target' => 0, 'reading_unmatched' => 0, 'no_reading' => 0, 'provider_change_pending' => 0];
        $rows = [];
        $mode = null;
        $names = CommercialPlan::query()->whereIn('id', array_filter(array_map(static fn (StarlinkAccount $row) => $row->commercial_plan_id, $changes)))->pluck('name_ar', 'id');
        foreach ($changes as $row) {
            $sync = $this->planPreview->sync($row, (int) $target['plan']->id);
            $mode = $sync['mode'];
            $outcomes[$sync['outcome']] = ($outcomes[$sync['outcome']] ?? 0) + 1;
            $rows[] = [
                'account_id' => (int) $row->id,
                'account_number' => (string) $row->account_number,
                'current_plan' => $row->commercial_plan_id === null ? null : ($names[$row->commercial_plan_id] ?? null),
                'outcome' => $sync['outcome'],
                'read_plan_name' => $sync['read_plan_name'],
                'observed_at' => $sync['observed_at'],
            ];
        }

        return [
            'target' => AccountCommercialPlanChange::describe($target['plan'], $target['price']),
            'sync_mode' => $mode,
            'outcomes' => $outcomes,
            'rows' => $rows,
            'billing' => $this->monthBilling($actor, $changes, $now),
        ];
    }

    /**
     * This month's payments across the rows, issued and not — the supplier
     * ledger's facts, so only for somebody who may read it.
     *
     * @param  list<StarlinkAccount>  $changes
     * @return array<string,mixed>
     */
    private function monthBilling(User $actor, array $changes, CarbonImmutable $now): array
    {
        if (! $this->planPreview->ledgerVisibleTo($actor)) {
            return ['ledger_visible' => false];
        }
        $issued = $unissued = 0;
        $month = null;
        foreach ($changes as $row) {
            $billing = $this->planPreview->billing($row, $now);
            $month = $billing['business_month'];
            $issued += (int) $billing['issued_payments'];
            $unissued += (int) $billing['unissued_payments'];
        }

        return ['ledger_visible' => true, 'business_month' => $month, 'issued_payments' => $issued, 'unissued_payments' => $unissued];
    }
}
