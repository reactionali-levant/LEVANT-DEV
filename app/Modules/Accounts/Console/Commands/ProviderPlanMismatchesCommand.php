<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\DataBlockConfigurationComparison;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use Illuminate\Console\Command;

/**
 * Read-only: which accounts does Starlink hold on another plan than LEVANT?
 *
 * The owner reconciles these by hand once the plans and configurations exist
 * in LEVANT (2026-10-31) — so this lists, and never corrects: no plan, price,
 * financial value or commercial identity is written, and no Starlink price is
 * read. Built from the last clean sync's readings only
 * (`account_provider_plan_readings`, `account_provider_data_pool_readings`);
 * an account no sync has read is not listed, and `observed_at` says how old
 * each answer is.
 *
 *     plan         LEVANT's plan beside the plan Starlink's product maps to
 *                  (or, for a legacy account, the 100 GB / Unlimited package)
 *     data_blocks  the account's sold configuration beside the line's
 *                  recurring blocks (DataBlockConfigurationComparison)
 */
final class ProviderPlanMismatchesCommand extends Command
{
    protected $signature = 'accounts:provider-plan-mismatches
                            {--all : list accounts that match as well}
                            {--json : machine-readable output}';

    protected $description = 'Read-only list of accounts whose Starlink plan or data blocks differ from LEVANT.';

    public function handle(CommercialCatalogQuery $catalog, DataBlockConfigurationComparison $blocks): int
    {
        $ids = AccountProviderPlanReading::query()->pluck('starlink_account_id')
            ->merge(AccountProviderDataPoolReading::query()->pluck('starlink_account_id'))
            ->unique()->sort()->values();

        $rows = [];
        foreach ($ids->chunk(500) as $chunk) {
            $accounts = StarlinkAccount::query()->whereIn('id', $chunk)->get()->keyBy('id');
            $readings = AccountProviderPlanReading::query()->whereIn('starlink_account_id', $chunk)->get()->keyBy('starlink_account_id');
            foreach ($chunk as $id) {
                $account = $accounts->get($id);
                if ($account === null) {
                    continue;
                }
                $row = $this->row($account, $readings->get($id), $catalog, $blocks);
                if ($this->option('all') || $row['plan_state'] !== 'matches' || ! in_array($row['data_blocks_state'], [null, DataBlockConfigurationComparison::MATCHES], true)) {
                    $rows[] = $row;
                }
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['accounts' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if ($rows === []) {
            $this->info('No account read by a sync differs from LEVANT.');

            return self::SUCCESS;
        }
        $this->table(
            ['account', 'levant_plan', 'provider_product', 'provider_plan', 'plan', 'data_blocks', 'observed_at'],
            array_map(fn (array $r): array => [
                $r['account_number'], $r['levant_plan'] ?? '—', $r['provider_product_id'] ?? '—', $r['provider_plan'] ?? '—',
                $r['plan_state'], $r['data_blocks_state'] === null ? '—' : $r['data_blocks_state'].($r['data_blocks_reason'] ? ' ('.$r['data_blocks_reason'].')' : ''),
                $r['observed_at'] ?? '—',
            ], $rows),
        );

        return self::SUCCESS;
    }

    /** @return array<string,mixed> */
    private function row(StarlinkAccount $account, ?AccountProviderPlanReading $reading, CommercialCatalogQuery $catalog, DataBlockConfigurationComparison $blocks): array
    {
        $number = (string) $account->account_number;
        $levantPlan = $account->commercial_plan_id === null ? null : CommercialPlan::query()->find($account->commercial_plan_id);
        $legacy = StoredPlan::manualStateOf($account)->package;
        $productId = $reading?->product_id;
        $providerPlan = $productId === null ? null : $catalog->planForProduct($productId, $number);
        $providerPackage = ProviderPlanValue::packageForSubscription($productId, null);

        $planState = match (true) {
            $reading === null => 'not_read',
            $productId === null => 'not_comparable',
            $levantPlan !== null && $providerPlan !== null => $levantPlan->id === $providerPlan->id ? 'matches' : 'differs',
            $levantPlan === null && $legacy !== null && $providerPackage !== null => $legacy === $providerPackage ? 'matches' : 'differs',
            // LEVANT names a plan and Starlink's product is one LEVANT knows
            // under no plan of the other kind (a Priority base on a 100 GB
            // account): a disagreement, not an unknown.
            ($levantPlan !== null || $legacy !== null) && ($providerPlan !== null || $providerPackage !== null || ProviderDataBlockProducts::isRecognized($productId)) => 'differs',
            default => 'not_comparable',
        };
        $comparison = $blocks->fromReading($account);

        return [
            'account_number' => $number,
            'levant_plan' => $levantPlan?->key ?? ($legacy === null ? null : 'legacy:'.$legacy),
            'provider_product_id' => $productId,
            'provider_plan' => $providerPlan?->key ?? ($providerPackage === null ? null : 'legacy:'.$providerPackage),
            'provider_family' => ProviderDataBlockProducts::recognized($productId)['family'] ?? null,
            'plan_state' => $planState,
            'data_blocks_state' => $comparison['state'] ?? null,
            'data_blocks_reason' => $comparison['reason'] ?? null,
            'observed_at' => $reading?->observed_at?->toISOString(),
        ];
    }
}
