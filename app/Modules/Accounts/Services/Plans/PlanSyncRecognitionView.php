<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How the provider SYNC recognises each plan, for the plans page — read-only.
 *
 * Two different things lived behind one badge until 2026-11-12: «غير مربوطة
 * بمنتج Starlink» read only the LEGACY write mapping
 * (`commercial_plan_provider_map`), which cannot hold a Priority fixed plan
 * at all, while the sync recognises a fixed plan through its reviewed read
 * signatures (`provider_fixed_plan_read_maps`). So a plan the sync binds every
 * day was flagged as unmapped, and a plan the sync could no longer bind (its
 * pinned price closed by a new price version) was not flagged at all.
 *
 * This names the read signatures and whether each one can bind NOW, through
 * the binding's own rules, in the binding's own order: its candidate query
 * and match rule (`candidateMaps`, `matchingMaps`), then `isUsableAt`, then
 * `targetRefusal`. Approving or
 * re-pointing a signature stays the CLI's (`accounts:provision-fixed-plan-read-maps`);
 * nothing here writes a mapping or authorises a provider write.
 */
final class PlanSyncRecognitionView
{
    public const ACTIVE = 'active';

    /**
     * Another row carries the same signature — disabled, or another plan's,
     * counts too — so the sync binds no line on it (`ambiguous`,
     * `duplicate_signature`). Checked before usability, as the resolver does.
     */
    public const DUPLICATE_SIGNATURE = 'duplicate_signature';

    /** Stored blocks form no signature a read could carry, so no line ever matches it. */
    public const SIGNATURE_UNREADABLE = 'signature_unreadable';

    /** Disabled, unreviewed or outside its window: the sync holds it (`mapping_not_active`). */
    public const INACTIVE = 'inactive';

    /** Usable row whose pinned price no longer bills (`approved_price_invalid`): re-provision it. */
    public const PRICE_NEEDS_UPDATE = 'price_needs_update';

    /** The target is not an active fixed plan (`target_not_active_fixed_plan`). */
    public const TARGET_NOT_BINDABLE = 'target_not_bindable';

    /**
     * @param  Collection<int, CommercialPlan>  $plans  with `prices` loaded
     * @return array<int, array<string, mixed>> plan id => recognition
     */
    public function forPlans(Collection $plans): array
    {
        $now = CarbonImmutable::now();
        $maps = ProviderFixedPlanReadMap::query()->whereIn('commercial_plan_id', $plans->pluck('id')->all())
            ->orderBy('id')->get();
        // A duplicate is judged among every row a read on that base could
        // name — another plan's, a disabled one, a plan not on this page — by
        // the resolver's own candidate query, once per base product.
        $candidates = $maps->pluck('base_product_id')->uniqueStrict()
            ->mapWithKeys(fn (string $base): array => [$base => ProviderFixedPlanResolver::candidateMaps($base)]);
        $byPlan = $maps->groupBy('commercial_plan_id');
        $out = [];
        foreach ($plans as $plan) {
            $out[(int) $plan->id] = $this->of($plan, $byPlan->get($plan->id, collect()), $candidates, $now);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function forPlan(CommercialPlan $plan): array
    {
        return $this->forPlans(collect([$plan->loadMissing('prices', 'providerMappings')]))[(int) $plan->id];
    }

    /**
     * @param  Collection<int, ProviderFixedPlanReadMap>  $maps
     * @param  Collection<string, Collection<int, ProviderFixedPlanReadMap>>  $candidates  base product => candidateMaps()
     * @return array<string, mixed>
     */
    private function of(CommercialPlan $plan, Collection $maps, Collection $candidates, CarbonImmutable $now): array
    {
        $prices = $plan->prices->keyBy('id');
        $rows = $maps->map(function (ProviderFixedPlanReadMap $map) use ($plan, $prices, $candidates, $now): array {
            $price = $prices->get($map->commercial_plan_price_id);
            $blocks = ProviderFixedPlanResolver::canonicalBlocks($map->recurring_blocks);
            $duplicates = $blocks === null ? collect() : ProviderFixedPlanResolver::matchingMaps($candidates->get($map->base_product_id),
                ['base_product_id' => $map->base_product_id, 'family' => $map->family, 'recurring_blocks' => $blocks])
                ->reject(fn (ProviderFixedPlanReadMap $other): bool => (int) $other->id === (int) $map->id);
            $state = match (true) {
                $blocks === null => self::SIGNATURE_UNREADABLE,
                $duplicates->isNotEmpty() => self::DUPLICATE_SIGNATURE,
                ! $map->isUsableAt($now, $now) => self::INACTIVE,
                default => match (ProviderFixedPlanResolver::targetRefusal($map, $plan, $price instanceof CommercialPlanPrice ? $price : null, $now, $now)) {
                    null => self::ACTIVE,
                    'approved_price_invalid' => self::PRICE_NEEDS_UPDATE,
                    default => self::TARGET_NOT_BINDABLE,
                },
            };

            return [
                'id' => (int) $map->id,
                'base_product_id' => $map->base_product_id,
                'family' => $map->family,
                // What the sync compares, never the raw JSON: a stored shape
                // it cannot read is shown as no blocks beside its state.
                'blocks' => $blocks ?? [],
                'duplicate_of' => $duplicates->map(fn (ProviderFixedPlanReadMap $other): int => (int) $other->id)->values()->all(),
                'price_id' => (int) $map->commercial_plan_price_id,
                'price_sell_minor' => $price instanceof CommercialPlanPrice ? (int) $price->sell_price_minor : null,
                'approved_currency' => $map->approved_currency,
                'state' => $state,
            ];
        })->values();

        return [
            'read_maps' => $rows->all(),
            'active_count' => $rows->where('state', self::ACTIVE)->count(),
            'needs_update_count' => $rows->where('state', self::PRICE_NEEDS_UPDATE)->count(),
            'duplicate_count' => $rows->where('state', self::DUPLICATE_SIGNATURE)->count(),
            'legacy_write_mapping' => $this->legacyWriteMapping($plan, $maps),
        ];
    }

    /**
     * The legacy write mapping is a different question from recognition. It
     * cannot hold a plan whose read signatures are all data-pool (Priority)
     * families, so its absence there is not a defect; where it could apply,
     * its absence is reported plainly, never guessed from the plan's name.
     *
     * @param  Collection<int, ProviderFixedPlanReadMap>  $maps
     */
    private function legacyWriteMapping(CommercialPlan $plan, Collection $maps): string
    {
        if ($plan->providerMappings->isNotEmpty()) {
            return 'present';
        }
        if ($maps->isNotEmpty() && $maps->every(fn (ProviderFixedPlanReadMap $map): bool => $map->family !== FixedPlanReadSignatureManifest::FAMILY_SUBSCRIPTION)) {
            return 'not_applicable';
        }

        return 'absent';
    }
}
