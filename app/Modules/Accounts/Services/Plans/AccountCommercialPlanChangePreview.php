<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatchItem;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLeventAccountResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBindingReport;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use Carbon\CarbonImmutable;

/**
 * What a plan change from the edit form would actually do — the facts its
 * warning is written from. Read-only.
 *
 * Billing: the invoice export issues only the CURRENT business month, so the
 * change reaches this month's payments for the account that no invoice has
 * issued yet — including ones paid before today, priced on the plan in force
 * when the month is issued (the change month's rule is not decided; this is
 * today's). Payments an issued revision holds keep their amounts. A month that
 * already closed keeps the plan it was on (`AccountCommercialPlanHistory`).
 * The counts and payment days come from the supplier ledger, so they are given
 * only to a person who may read it (`ProviderBillingAuthorizer::mayViewLedger()`);
 * anyone else is told the rule without the ledger's facts.
 *
 * Sync: what Starlink's last recorded reading of the line maps to in the
 * reviewed catalogue (`ProviderFixedPlanBindingReport::forAccount()`). With the
 * fixed-plan sync live, a reading that names another plan is what the next
 * sync of the line binds back, unless Starlink is changed to match first.
 */
final readonly class AccountCommercialPlanChangePreview
{
    /** How many unissued payment days the warning lists. */
    private const LISTED_DAYS = 12;

    public function __construct(
        private AccountCommercialPlanChange $change,
        private ProviderFixedPlanBindingReport $bindings,
        private ProviderBillingLeventAccountResolver $accounts,
        private ProviderBillingAuthorizer $ledger,
    ) {}

    /** @return array<string,mixed> */
    public function for(User $actor, StarlinkAccount $account, int $planId): array
    {
        ['plan' => $plan, 'price' => $price] = $this->change->target($account, $planId);
        $now = CarbonImmutable::now();
        $currentPrice = $account->commercial_plan_price_id === null ? null : CommercialPlanPrice::query()->find($account->commercial_plan_price_id);
        $currentPlan = $account->commercial_plan_id === null ? null : CommercialPlan::query()->find($account->commercial_plan_id);

        return [
            'account' => [
                'id' => (int) $account->id,
                'account_number' => (string) $account->account_number,
                'acc_number' => $account->acc_number,
                'account_name' => $account->account_name,
            ],
            'current' => $currentPlan === null ? null : [
                'plan_id' => (int) $currentPlan->id,
                'plan_name' => (string) $currentPlan->name_ar,
                'price_id' => $currentPrice?->id,
                'sell_price' => $currentPrice?->sellPriceDecimal(),
                'currency' => $currentPrice?->currency,
            ],
            'target' => AccountCommercialPlanChange::describe($plan, $price),
            'expected' => AccountCommercialPlanHistory::stateOf($account),
            'effective_from' => ProviderBillingBusinessTime::iso($now),
            'billing' => $this->ledger->mayViewLedger($actor)
                ? $this->billing($account, $now)
                : ['business_month' => ProviderBillingBusinessTime::currentMonth($now), 'ledger_visible' => false],
            'sync' => $this->sync($account, (int) $plan->id),
        ];
    }

    /** Whether the supplier ledger's facts may be shown to this person. */
    public function ledgerVisibleTo(User $actor): bool
    {
        return $this->ledger->mayViewLedger($actor);
    }

    /**
     * This month's payments for the account, issued and not — the ledger's
     * facts, so only for a person `ledgerVisibleTo()`. Also read by a bulk
     * plan change, row by row.
     *
     * @return array<string,mixed>
     */
    public function billing(StarlinkAccount $account, CarbonImmutable $now): array
    {
        $month = ProviderBillingBusinessTime::currentMonth($now);
        $period = InvoicePeriod::month($month);
        $candidates = ProviderBillingEntry::query()->current()
            ->whereDate('paid_on', '>=', $period->start->toDateString())
            ->whereDate('paid_on', '<=', $period->end->toDateString())
            // The resolver's own precedence: the stored link, else an exact ACC.
            ->where(fn ($q) => $q->where('starlink_account_id', $account->id)
                ->when($account->acc_number !== null, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('starlink_account_id')->where('acc_snapshot', $account->acc_number))))
            ->orderBy('paid_on')->orderBy('id')
            ->get();
        $resolved = $this->accounts->resolveMany($candidates);
        $entries = $candidates->filter(fn (ProviderBillingEntry $entry): bool => (int) ($resolved[(int) $entry->id]?->id ?? 0) === (int) $account->id)->values();

        $anchor = ProviderBillingInvoiceMonth::query()->where('billing_month', $month)->first();
        $latest = $anchor === null ? null : ProviderBillingInvoiceBatch::query()->where('invoice_month_id', $anchor->id)
            ->where('period_index', InvoicePeriod::INDEX_MONTH)->orderByDesc('revision')->first();
        $issued = $latest === null ? [] : array_flip(ProviderBillingInvoiceBatchItem::query()->where('batch_id', $latest->id)
            ->whereIn('provider_billing_entry_id', $entries->pluck('id'))->pluck('provider_billing_entry_id')->map(fn ($id): int => (int) $id)->all());
        $unissued = $entries->reject(fn (ProviderBillingEntry $entry): bool => isset($issued[(int) $entry->id]));

        return [
            'business_month' => $month,
            'ledger_visible' => true,
            'month_revision' => $latest?->revision,
            'issued_payments' => count($issued),
            'unissued_payments' => $unissued->count(),
            'unissued_paid_on' => $unissued->take(self::LISTED_DAYS)->map(fn (ProviderBillingEntry $entry): ?string => $entry->paid_on?->toDateString())->values()->all(),
        ];
    }

    /**
     * What Starlink's last reading of the line says against the target plan.
     * Also read by a bulk plan change, row by row.
     *
     * @return array{mode:string,outcome:string,observed_at:?string,read_plan_name:?string}
     */
    public function sync(StarlinkAccount $account, int $targetPlanId): array
    {
        $mode = ProviderFixedPlanComparison::mode();
        $row = $this->bindings->forAccount($account);
        if ($row === null) {
            return ['mode' => $mode, 'outcome' => 'no_reading', 'observed_at' => null, 'read_plan_name' => null];
        }
        $observed = ProviderBillingBusinessTime::iso(CarbonImmutable::parse($row['observed_at']));
        $mapped = $row['mapped_plan_id'];
        $outcome = match (true) {
            in_array($row['verdict'], [ProviderFixedPlanBindingReport::PENDING_NEXT_CYCLE, ProviderFixedPlanBindingReport::CHANGE_NEEDS_REVIEW], true) => 'provider_change_pending',
            $mapped === null => 'reading_unmatched',
            (int) $mapped === $targetPlanId => 'matches_target',
            default => 'differs_from_target',
        };

        return [
            'mode' => $mode,
            'outcome' => $outcome,
            'observed_at' => $observed,
            'read_plan_name' => $mapped === null ? null : CommercialPlan::query()->whereKey($mapped)->value('name_ar'),
        ];
    }
}
