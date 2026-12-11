<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;

/**
 * LEVANT's data-block configuration for an account beside the blocks Starlink
 * says renew each cycle — for a person to reconcile, never to correct.
 *
 *     matches         every block LEVANT sells is what renews, and nothing else does
 *     differs         they disagree, `reason` says how
 *     not_comparable  one side cannot be read or named, `reason` says which
 *
 * LEVANT's side is the account's frozen quote (the configuration it was sold),
 * each size named by the plan's block rule's provider product. Starlink's side
 * is the pool's recurring blocks (`reservedDataBlocks`): what the line will be
 * billed and given from the next cycle — this cycle's blocks are shown, not
 * compared, because a scheduled change makes them differ on purpose.
 *
 * A line with no pool and an account with no quote is not a data-block line
 * at all: nothing to compare (null). The owner reconciles the estate by hand
 * (2026-10-31); nothing here moves a plan, a price or a financial value.
 */
final readonly class DataBlockConfigurationComparison
{
    public const MATCHES = 'matches';

    public const DIFFERS = 'differs';

    public const NOT_COMPARABLE = 'not_comparable';

    /**
     * @param  array{data_pool_id:?string,base_product_id:?string,recurring:list<array{product_id:string,units:int,unit_bytes:?int}>,current_cycle:list<array<string,mixed>>,observed_at:?string}|null  $provider
     *                                                                                                                                                                                                             null: Starlink's pool was not read
     * @return array<string,mixed>|null
     */
    public function compare(StarlinkAccount $account, ?array $provider): ?array
    {
        $quote = $account->commercial_price_quote_id === null ? null : CommercialPriceQuote::query()->find($account->commercial_price_quote_id);
        $levant = $quote === null ? null : $this->levantSide($quote);
        $providerSide = $provider === null ? null : $this->providerSide($provider);

        if ($provider !== null && $provider['data_pool_id'] === null && $levant === null) {
            return null;
        }
        if ($provider === null && $levant === null) {
            return null;
        }

        $answer = fn (string $state, ?string $reason): array => [
            'state' => $state, 'reason' => $reason, 'levant' => $levant, 'provider' => $providerSide,
        ];

        if ($provider === null) {
            return $answer(self::NOT_COMPARABLE, 'provider_unread');
        }
        if ($provider['data_pool_id'] === null) {
            return $answer(self::DIFFERS, 'provider_has_no_pool');
        }
        if ($levant === null) {
            return $answer(self::DIFFERS, 'levant_has_no_configuration');
        }
        $expected = [];
        foreach ($levant['blocks'] as $block) {
            if ($block['quantity'] === 0) {
                continue;
            }
            if ($block['product_id'] === null) {
                return $answer(self::NOT_COMPARABLE, 'block_product_unmapped');
            }
            $expected[$block['product_id']] = ($expected[$block['product_id']] ?? 0) + $block['quantity'];
        }
        ksort($expected);
        $actual = [];
        foreach ($provider['recurring'] as $block) {
            if ($block['units'] > 0) {
                $actual[$block['product_id']] = ($actual[$block['product_id']] ?? 0) + $block['units'];
            }
        }
        ksort($actual);

        return $expected === $actual ? $answer(self::MATCHES, null) : $answer(self::DIFFERS, 'recurring_blocks_differ');
    }

    /** The comparison from the latest stored reading, for an account read without a live page. */
    public function fromReading(StarlinkAccount $account): ?array
    {
        $reading = AccountProviderDataPoolReading::query()->find($account->id);

        return $this->compare($account, $reading === null ? null : [
            'data_pool_id' => $reading->data_pool_id,
            'base_product_id' => $reading->base_product_id,
            'recurring' => (array) $reading->recurring_blocks,
            'current_cycle' => (array) $reading->current_blocks,
            'observed_at' => $reading->observed_at->toISOString(),
        ]);
    }

    /** @return array{blocks:list<array{size_gb:int,quantity:int,product_id:?string}>} */
    private function levantSide(CommercialPriceQuote $quote): array
    {
        $rules = CommercialPlanBlockRule::query()->where('commercial_plan_id', $quote->commercial_plan_id)->get()->keyBy('block_size_gb');
        $products = ProviderProduct::query()->whereIn('id', $rules->pluck('provider_product_id')->filter())->get()->keyBy('id');
        $blocks = [];
        foreach ((array) $quote->block_quantities as $size => $quantity) {
            $rule = $rules->get((int) $size);
            $product = $rule?->provider_product_id === null ? null : $products->get($rule->provider_product_id);
            $blocks[] = ['size_gb' => (int) $size, 'quantity' => (int) $quantity, 'product_id' => $product?->product_id];
        }
        usort($blocks, static fn (array $a, array $b): int => $a['size_gb'] <=> $b['size_gb']);

        // The blocks alone: what the comparison and the panel need, never an
        // internal id or a stored name beside them.
        return ['blocks' => $blocks];
    }

    /** @param array<string,mixed> $provider @return array<string,mixed> */
    private function providerSide(array $provider): array
    {
        $size = static function (string $productId): ?int {
            $recognized = ProviderDataBlockProducts::recognized($productId);
            if ($recognized !== null) {
                return $recognized['size_gb'];
            }
            $products = ProviderProduct::query()->where('product_id', $productId)->get();

            return $products->count() === 1 ? $products->first()->blockSizeGb() : null;
        };

        return [
            'data_pool_id' => $provider['data_pool_id'],
            'base_product_id' => $provider['base_product_id'] ?? null,
            'family' => ProviderDataBlockProducts::recognized($provider['base_product_id'] ?? null)['family'] ?? null,
            'recurring' => array_map(static fn (array $block): array => [
                'product_id' => $block['product_id'], 'size_gb' => $size($block['product_id']), 'units' => $block['units'],
            ], $provider['recurring'] ?? []),
            'current_cycle' => array_map(static fn (array $block): array => [
                'product_id' => $block['product_id'], 'size_gb' => $size((string) $block['product_id']),
                'count' => $block['count'] ?? null, 'bytes' => $block['bytes'] ?? null,
                'starts_at' => $block['starts_at'] ?? null, 'expires_at' => $block['expires_at'] ?? null,
            ], $provider['current_cycle'] ?? []),
            'observed_at' => $provider['observed_at'] ?? null,
        ];
    }
}
