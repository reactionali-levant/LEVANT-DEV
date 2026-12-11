<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Carbon;

/** Provider identity never derives a commercial plan from its selling price. */
final readonly class ProviderPlanIdentity
{
    public function __construct(private CommercialCatalogQuery $catalog, private AuditLogger $audit) {}

    public function current(StarlinkAccount $account): ?CommercialPlan
    {
        $reading = AccountProviderPlanReading::query()->find($account->id);
        if ($reading !== null) {
            // A new unknown read invalidates the old identity; never rescue it
            // with a stale activation or legacy financial value.
            return $reading->product_id === null ? null : $this->catalog->planForProduct($reading->product_id, (string) $account->account_number);
        }
        if ($account->commercial_plan_id !== null) {
            return CommercialPlan::query()->find($account->commercial_plan_id);
        }
        $legacy = StoredPlan::of($account)->package;

        return $legacy === null ? null : CommercialPlan::query()->where('key', 'legacy-'.$legacy)->first();
    }

    /** Called only in the clean LIVE sync's account-locked transaction. */
    public function record(StarlinkAccount $account, ProviderSnapshot $snapshot, User $actor): void
    {
        if ((! config('accounts.dynamic_plans_enabled') && ProviderFixedPlanComparison::mode() === 'off') || $snapshot->observedAt === null) {
            return;
        }
        $observed = Carbon::parse($snapshot->observedAt);
        if ($observed->greaterThan(now()->addMinutes(4))) {
            return;
        }
        $reading = AccountProviderPlanReading::query()->find($account->id);
        if ($reading !== null && $reading->observed_at->greaterThan($observed)) {
            return;
        }
        $subscription = $snapshot->subscription ?? [];
        $previous = $reading?->only(['product_id', 'service_line_id', 'subscription_reference_id']);
        $reading ??= new AccountProviderPlanReading;
        $reading->forceFill([
            'starlink_account_id' => $account->id,
            'product_id' => $subscription['product_id'] ?? null,
            'service_line_id' => $snapshot->serviceLineId,
            'subscription_reference_id' => $subscription['subscription_reference_id'] ?? null,
            'observed_at' => $observed,
        ])->save();
        if ($previous !== $reading->only(['product_id', 'service_line_id', 'subscription_reference_id'])) {
            $this->audit->success('accounts', 'account.provider_plan_identity_read', $actor, [
                'account_id' => $account->id, 'sync_operation_id' => $snapshot->clientOperationId,
                'previous_product_id' => $previous['product_id'] ?? null,
                'product_id' => $reading->product_id, 'service_line_id' => $reading->service_line_id,
                'subscription_reference_id' => $reading->subscription_reference_id,
                'observed_at' => $observed->toISOString(),
            ]);
        }
    }
}
