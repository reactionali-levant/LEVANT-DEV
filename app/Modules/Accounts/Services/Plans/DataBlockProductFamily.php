<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use Illuminate\Support\Collection;

/**
 * Whether a recurring block belongs with a Priority base: the same provider
 * region and the same Priority family (Local or Global).
 *
 * A 50 GB block of Global Priority behind a Local plan, or a CY block on a GR
 * line, is a product Starlink would bill under another subscription — and the
 * Extension's check of Starlink's own catalogue is only the second line. The
 * server decides here, for every block of a plan against every base the plan
 * maps: a plan mapped to bases of two regions or two families (an ambiguous
 * plan) can therefore carry no block at all.
 *
 * The region is the product row's (`region_code`; one SKU in two regions is
 * two rows). The family is known only for an id a real read showed
 * (`ProviderDataBlockProducts`); for any other id it is unknown, and an
 * unknown family is refused, never inferred from the id's words.
 */
final class DataBlockProductFamily
{
    public const REGION_MISMATCH = 'block_product_region_mismatch';

    public const FAMILY_MISMATCH = 'block_product_family_mismatch';

    public const FAMILY_UNKNOWN = 'block_product_family_unknown';

    public const BASE_UNMAPPED = 'block_product_base_unmapped';

    /** Why `$block` is not a recurring block of `$base`, or null when it is. */
    public static function blockMismatch(ProviderProduct $block, ProviderProduct $base): ?string
    {
        if ($block->region_code !== $base->region_code) {
            return self::REGION_MISMATCH;
        }
        $blockFamily = ProviderDataBlockProducts::recognized($block->product_id)['family'] ?? null;
        $baseFamily = ProviderDataBlockProducts::recognized($base->product_id)['family'] ?? null;
        if ($blockFamily === null || $baseFamily === null) {
            return self::FAMILY_UNKNOWN;
        }

        return $blockFamily === $baseFamily ? null : self::FAMILY_MISMATCH;
    }

    /**
     * Every base product the plan maps, in any direction or account scope.
     *
     * @return Collection<int,ProviderProduct>
     */
    public static function basesOf(CommercialPlan $plan): Collection
    {
        return ProviderProduct::query()
            ->whereIn('id', $plan->providerMappings()->pluck('provider_product_id'))
            ->get();
    }

    /**
     * Why `$block` may not be attached to `$plan`, or null: it must belong
     * with every base the plan maps, and the plan must map one.
     */
    public static function attachRefusal(CommercialPlan $plan, ProviderProduct $block): ?string
    {
        $bases = self::basesOf($plan);
        if ($bases->isEmpty()) {
            return self::BASE_UNMAPPED;
        }
        foreach ($bases as $base) {
            $refusal = self::blockMismatch($block, $base);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /** Why `$base` may not be mapped to `$plan`, or null: every block the plan already names must belong with it. */
    public static function mappingRefusal(CommercialPlan $plan, ProviderProduct $base): ?string
    {
        foreach (self::blocksOf($plan) as $block) {
            $refusal = self::blockMismatch($block, $base);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The block products the plan's rules name.
     *
     * @return Collection<int,ProviderProduct>
     */
    public static function blocksOf(CommercialPlan $plan): Collection
    {
        return ProviderProduct::query()
            ->whereIn('id', CommercialPlanBlockRule::query()->where('commercial_plan_id', $plan->id)->whereNotNull('provider_product_id')->pluck('provider_product_id'))
            ->get();
    }
}
