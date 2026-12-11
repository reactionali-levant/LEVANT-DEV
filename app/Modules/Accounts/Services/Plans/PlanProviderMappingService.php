<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Identifier-based mappings between a commercial plan and a provider product.
 * Never name-based. Keeps the selection-critical direction unambiguous: a
 * provider product, in a region, for a direction and account scope, resolves to
 * at most one commercial plan. One plan mapping to several SKUs is allowed.
 */
final readonly class PlanProviderMappingService
{
    private const MODULE = 'accounts';

    private const DIRECTIONS = [
        CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        CommercialPlanProductMap::DIRECTION_NEW_ACTIVATION,
        CommercialPlanProductMap::DIRECTION_BOTH,
    ];

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /** @param array{region_code?:?string,service_type?:?string,direction?:string,account_constraint?:?string} $options */
    public function addMapping(User $actor, CommercialPlan $plan, ProviderProduct $product, array $options = []): CommercialPlanProductMap
    {
        $this->authorize($actor, 'mapping_added', ['plan_id' => $plan->id, 'provider_product_id' => $product->id]);

        // A commercial plan is a subscription; the provider product it maps to is
        // the SKU a plan write targets. An access fee, Standby or a data block is
        // an add-on, never the plan itself — mapping one here would let a later
        // phase write a non-plan product as if it were the subscription. The one
        // exception is Starlink's own: a Priority line's subscription IS its
        // terminal access fee (M2049, 2026-10-31), so a data-block plan maps to
        // a `data_block_base` — and only a data-block plan may.
        if (! $product->servesPlan($plan)) {
            throw PlanCatalogException::code($plan->hasDataBlocks() ? 'mapping_product_not_data_block_base' : 'mapping_product_not_subscription');
        }

        $region = trim((string) ($options['region_code'] ?? $product->region_code));
        if ($region === '') {
            throw PlanCatalogException::code('mapping_region_required');
        }
        // The same SKU in two regions is two product rows; a mapping for this
        // product row serves this product's region. Serving another region means
        // mapping that region's product row, not relabelling this one — otherwise
        // a CY SKU could be written for a GR operation.
        if ($region !== $product->region_code) {
            throw PlanCatalogException::code('mapping_region_mismatch');
        }
        $direction = $options['direction'] ?? CommercialPlanProductMap::DIRECTION_BOTH;
        if (! in_array($direction, self::DIRECTIONS, true)) {
            throw PlanCatalogException::code('mapping_direction_invalid');
        }
        $accountConstraint = CommercialPlanProductMap::normalizeAccountConstraint(
            isset($options['account_constraint']) ? (string) $options['account_constraint'] : null,
        );

        try {
            $mapping = DB::transaction(function () use ($plan, $product, $region, $direction, $accountConstraint, $options): CommercialPlanProductMap {
                // A data-block plan's base must suit every block its rules
                // already name (DataBlockProductFamily): another region or
                // family would leave a block the plan can no longer sell.
                // The plan row first, as a block rule takes it, so the two
                // cannot pass each other.
                if ($plan->hasDataBlocks()) {
                    $locked = CommercialPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
                    $refusal = DataBlockProductFamily::mappingRefusal($locked, $product);
                    if ($refusal !== null) {
                        throw PlanCatalogException::code($refusal);
                    }
                }
                // The existing rows for this product, region and account scope,
                // under lock. The table's unique key treats a NULL account scope
                // as distinct on both engines, so duplicate and conflict detection
                // is done here in code, not left to the index.
                $existing = CommercialPlanProductMap::query()
                    ->where('provider_product_id', $product->id)
                    ->where('region_code', $region)
                    ->when($accountConstraint === null, fn ($q) => $q->whereNull('account_constraint'))
                    ->when($accountConstraint !== null, fn ($q) => $q->where('account_constraint', $accountConstraint))
                    ->lockForUpdate()
                    ->get();

                // Ambiguity guard: this product must not already resolve to a
                // DIFFERENT plan for an overlapping direction ('both' overlaps
                // either specific one).
                if ($existing->first(fn (CommercialPlanProductMap $m) => $this->directionsOverlap($m->direction, $direction)
                    && $m->commercial_plan_id !== $plan->id) !== null) {
                    throw PlanCatalogException::code('mapping_ambiguous');
                }

                // Exact-duplicate guard: the same plan + same direction here again
                // (a double-click). Refused by name rather than inserted as a
                // redundant row the NULL-distinct index would accept.
                if ($existing->first(fn (CommercialPlanProductMap $m) => $m->commercial_plan_id === $plan->id
                    && $m->direction === $direction) !== null) {
                    throw PlanCatalogException::code('mapping_duplicate');
                }

                $mapping = new CommercialPlanProductMap;
                $mapping->fill([
                    'commercial_plan_id' => $plan->id,
                    'provider_product_id' => $product->id,
                    'region_code' => $region,
                    'service_type' => $options['service_type'] ?? null,
                    'direction' => $direction,
                    'account_constraint' => $accountConstraint,
                ]);
                $mapping->save();

                return $mapping;
            });
        } catch (UniqueConstraintViolationException) {
            // The same provider product + region + direction + account scope
            // already has a row (the table's unique key). A repeated add — a
            // double-click once an admin UI exists — is refused by name, not left
            // to surface as a raw 500 or a false ambiguity on resolve.
            throw PlanCatalogException::code('mapping_duplicate');
        }

        $this->audit->success(self::MODULE, 'plan.mapping_added', $actor, [
            'plan_id' => $plan->id,
            'provider_product_id' => $product->id,
            'direction' => $direction,
        ]);

        return $mapping;
    }

    public function removeMapping(User $actor, CommercialPlanProductMap $mapping): void
    {
        $this->authorize($actor, 'mapping_removed', ['mapping_id' => $mapping->id, 'plan_id' => $mapping->commercial_plan_id]);
        $id = $mapping->id;
        $planId = $mapping->commercial_plan_id;
        $mapping->delete();
        $this->audit->success(self::MODULE, 'plan.mapping_removed', $actor, ['mapping_id' => $id, 'plan_id' => $planId]);
    }

    /** Two mapping directions overlap when they are equal or either is 'both'. */
    private function directionsOverlap(string $a, string $b): bool
    {
        return $a === $b
            || $a === CommercialPlanProductMap::DIRECTION_BOTH
            || $b === CommercialPlanProductMap::DIRECTION_BOTH;
    }

    /** @param array<string,mixed> $meta */
    private function authorize(User $actor, string $action, array $meta = []): void
    {
        if (! $this->permissions->allows($actor, PlatformPermissionService::PLANS_MANAGE)) {
            $this->audit->denied(self::MODULE, 'plan.'.$action, $actor, $meta);
            throw PlanCatalogException::forbidden();
        }
    }
}
