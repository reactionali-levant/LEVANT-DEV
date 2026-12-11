<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Carbon;

/**
 * What a clean LIVE sync read of an account's data pool: which blocks renew
 * each cycle, and which this cycle holds. Evidence beside the plan reading,
 * never a decision: it changes no plan, no price and no financial value, and
 * a difference from LEVANT is shown for a person to reconcile
 * (`DataBlockConfigurationComparison`), never corrected here.
 *
 * Recorded only when the extension reported the pool question at all — an
 * extension before 0.16.0 sends no `data_pool_id` key and leaves the last
 * reading where it was. A pool the extension could not read is not "no
 * blocks": the previous reading stays.
 */
final readonly class ProviderDataPoolIdentity
{
    public function __construct(private AuditLogger $audit) {}

    /** Called only in the clean LIVE sync's account-locked transaction. */
    public function record(StarlinkAccount $account, ProviderSnapshot $snapshot, User $actor): void
    {
        $subscription = $snapshot->subscription;
        if ((! config('accounts.dynamic_plans_enabled') && ProviderFixedPlanComparison::mode() === 'off') || $snapshot->observedAt === null
            || ! is_array($subscription) || ! array_key_exists('data_pool_id', $subscription)) {
            return;
        }
        $observed = Carbon::parse($snapshot->observedAt);
        if ($observed->greaterThan(now()->addMinutes(4))) {
            return;
        }
        $reading = AccountProviderDataPoolReading::query()->find($account->id);
        if ($reading !== null && $reading->observed_at->greaterThan($observed)) {
            return;
        }

        $poolId = $subscription['data_pool_id'] ?? null;
        $pool = $snapshot->dataPool;
        if ($poolId !== null) {
            // The pool document must be THIS line's pool, read whole.
            if (! $snapshot->dataPoolReadable() || $pool['data_pool_id'] !== $poolId) {
                return;
            }
        }

        $previous = $reading === null ? null : [$reading->data_pool_id, $reading->recurringUnits()];
        $reading ??= new AccountProviderDataPoolReading;
        $reading->forceFill([
            'starlink_account_id' => $account->id,
            'service_line_id' => $snapshot->serviceLineId,
            'subscription_reference_id' => $subscription['subscription_reference_id'] ?? null,
            'data_pool_id' => $poolId,
            'base_product_id' => $poolId === null ? null : $pool['base_product_id'],
            'data_product_type' => $poolId === null ? null : $pool['data_product_type'],
            'recurring_blocks' => $poolId === null ? null : $pool['recurring'],
            'current_blocks' => $poolId === null ? null : $pool['current_cycle'],
            'usage_limit_bytes' => $poolId === null ? null : $pool['usage_limit_bytes'],
            'automatic_top_up' => $poolId === null ? null : $pool['automatic_top_up'],
            'observed_at' => $observed,
        ])->save();

        if ($previous !== [$reading->data_pool_id, $reading->recurringUnits()]) {
            $this->audit->success('accounts', 'account.provider_data_pool_read', $actor, [
                'account_id' => $account->id,
                'sync_operation_id' => $snapshot->clientOperationId,
                'previous_data_pool_id' => $previous[0] ?? null,
                'previous_recurring_units' => $previous[1] ?? null,
                'data_pool_id' => $reading->data_pool_id,
                'recurring_units' => $reading->recurringUnits(),
                'observed_at' => $observed->toISOString(),
            ]);
        }
    }
}
