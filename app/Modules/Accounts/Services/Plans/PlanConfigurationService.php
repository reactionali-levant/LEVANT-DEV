<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\ValueObjects\BlockQuantities;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The block rules and the published configurations of a `data_blocks` plan.
 * Every write checks `starlink-plans.manage` (the one plan permission — owner,
 * 2026-10-28), runs on the plan row locked, and is audited.
 *
 * Nothing here prices anything or reaches the provider: a rule's provider
 * product is a recorded link to a captured `data_block` SKU, not a grant.
 */
final readonly class PlanConfigurationService
{
    private const MODULE = 'accounts';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /**
     * Create or change the rule for one block size.
     *
     * @param  array{block_size_gb:int,min_quantity?:int,max_quantity:int,provider_product_id?:?int}  $input
     */
    public function setBlockRule(User $actor, CommercialPlan $plan, array $input): CommercialPlanBlockRule
    {
        $size = $input['block_size_gb'] ?? null;
        $this->authorize($actor, 'block_rule_set', ['plan_id' => $plan->id, 'block_size_gb' => is_int($size) ? $size : null]);

        $min = $input['min_quantity'] ?? 0;
        $max = $input['max_quantity'] ?? null;
        if (! is_int($size) || $size < 1 || $size > 1_000_000) {
            throw PlanCatalogException::code('block_size_invalid');
        }
        if (! is_int($min) || ! is_int($max) || $min < 0 || $max < 1 || $max > 10_000 || $min > $max) {
            throw PlanCatalogException::code('block_quantity_limits_invalid');
        }
        $productId = $input['provider_product_id'] ?? null;

        $rule = DB::transaction(function () use ($plan, $size, $min, $max, $productId): CommercialPlanBlockRule {
            $locked = $this->lockedConfigurablePlan($plan);
            if ($productId !== null) {
                $product = ProviderProduct::query()->find($productId);
                // A block size is a data block: the SKU must be one an
                // administrator classified as such, or one the server
                // recognises from a real read — never a subscription, a
                // one-time top-up or an unclassified capture.
                if ($product === null || ! $product->isApprovedDataBlock()) {
                    throw PlanCatalogException::code('block_product_not_data_block');
                }
                // Where a read showed the block's size, it is this rule's size:
                // a 500 GB product behind the 50 GB rule would reserve ten
                // times what the configuration sells.
                $productSize = $product->blockSizeGb();
                if ($productSize !== null && $productSize !== $size) {
                    throw PlanCatalogException::code('block_product_size_mismatch');
                }
                // And it is this plan's family in this plan's region, against
                // every base the plan maps: a Global block behind a Local plan,
                // or a CY block on a GR base, bills another subscription.
                $refusal = DataBlockProductFamily::attachRefusal($locked, $product);
                if ($refusal !== null) {
                    throw PlanCatalogException::code($refusal);
                }
            }

            $rule = CommercialPlanBlockRule::query()
                ->where('commercial_plan_id', $locked->id)
                ->where('block_size_gb', $size)
                ->first() ?? new CommercialPlanBlockRule(['commercial_plan_id' => $locked->id, 'block_size_gb' => $size]);
            $rule->fill(['min_quantity' => $min, 'max_quantity' => $max, 'provider_product_id' => $productId]);
            $rule->save();

            return $rule;
        });

        $this->audit->success(self::MODULE, 'plan.block_rule_set', $actor, [
            'plan_id' => $plan->id, 'rule_id' => $rule->id, 'block_size_gb' => $size,
            'min_quantity' => $min, 'max_quantity' => $max, 'provider_product_id' => $productId,
        ]);

        return $rule;
    }

    /** Remove a size no configuration uses. A used size is narrowed, never removed. */
    public function removeBlockRule(User $actor, CommercialPlanBlockRule $rule): void
    {
        $this->authorize($actor, 'block_rule_removed', ['plan_id' => $rule->commercial_plan_id, 'rule_id' => $rule->id]);

        DB::transaction(function () use ($rule): void {
            $locked = $this->lockedConfigurablePlan(CommercialPlan::query()->findOrFail($rule->commercial_plan_id));
            $used = CommercialPlanConfiguration::query()
                ->where('commercial_plan_id', $locked->id)
                ->get()
                ->contains(fn (CommercialPlanConfiguration $c): bool => $c->quantities()->quantityOf($rule->block_size_gb) > 0);
            if ($used) {
                throw PlanCatalogException::code('block_rule_in_use');
            }
            CommercialPlanBlockRule::query()->whereKey($rule->id)->delete();
        });

        $this->audit->success(self::MODULE, 'plan.block_rule_removed', $actor, [
            'plan_id' => $rule->commercial_plan_id, 'rule_id' => $rule->id, 'block_size_gb' => $rule->block_size_gb,
        ]);
    }

    /**
     * A new combination, unpublished. Refused unless today's rules allow it.
     *
     * @param  array<mixed,mixed>  $quantities  size (GB) => count
     */
    public function createConfiguration(User $actor, CommercialPlan $plan, array $quantities, int $sortOrder = 0): CommercialPlanConfiguration
    {
        $this->authorize($actor, 'configuration_created', ['plan_id' => $plan->id]);

        // The dynamic catalog is hidden by default (owner 2026-11-07): no NEW
        // configuration may be created while it is off. Existing configurations,
        // their data and their display are untouched, and flipping the flag
        // restores creation. Checked AFTER authorize so a forbidden actor gets
        // the forbidden answer rather than learning the feature state.
        if (! DynamicPlans::enabled()) {
            throw PlanCatalogException::code('configuration_catalog_disabled');
        }

        try {
            $blocks = BlockQuantities::fromInput($quantities);
        } catch (InvalidArgumentException) {
            throw PlanCatalogException::code('block_quantities_invalid');
        }
        if ($sortOrder < 0 || $sortOrder > 100000) {
            throw PlanCatalogException::code('configuration_sort_order_invalid');
        }
        // The total is stored as an unsigned 32-bit count of GB; a combination
        // beyond it is refused by name rather than failing the insert.
        if ($blocks->totalDataGb() > 4_294_967_295) {
            throw PlanCatalogException::code('block_quantities_invalid');
        }

        try {
            $configuration = DB::transaction(function () use ($plan, $blocks, $sortOrder): CommercialPlanConfiguration {
                $locked = $this->lockedConfigurablePlan($plan);
                $violation = ConfigurationRules::violation($locked, $blocks);
                if ($violation !== null) {
                    throw PlanCatalogException::code($violation);
                }

                $configuration = new CommercialPlanConfiguration;
                $configuration->fill([
                    'commercial_plan_id' => $locked->id,
                    'blocks_key' => $blocks->key(),
                    'block_quantities' => $blocks->toArray(),
                    'total_data_gb' => $blocks->totalDataGb(),
                    'published_new_activation' => false,
                    'published_plan_change' => false,
                    'sort_order' => $sortOrder,
                ]);
                $configuration->save();

                return $configuration;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw PlanCatalogException::code('configuration_duplicate');
        }

        $this->audit->success(self::MODULE, 'plan.configuration_created', $actor, [
            'plan_id' => $plan->id, 'configuration_id' => $configuration->id, 'blocks' => $configuration->blocks_key,
        ]);

        return $configuration;
    }

    /**
     * Publish or withdraw a configuration per direction, or move it in the list.
     * Publishing is refused while today's rules forbid the combination — a
     * withdrawal never is.
     *
     * @param  array{published_new_activation?:bool,published_plan_change?:bool,sort_order?:int}  $changes
     */
    public function updateConfiguration(User $actor, CommercialPlanConfiguration $configuration, array $changes): CommercialPlanConfiguration
    {
        $this->authorize($actor, 'configuration_updated', ['plan_id' => $configuration->commercial_plan_id, 'configuration_id' => $configuration->id]);

        [$changed, $values] = DB::transaction(function () use ($configuration, $changes): array {
            $locked = $this->lockedConfigurablePlan(CommercialPlan::query()->findOrFail($configuration->commercial_plan_id));
            $row = CommercialPlanConfiguration::query()->whereKey($configuration->id)->lockForUpdate()->firstOrFail();

            foreach (['published_new_activation', 'published_plan_change'] as $flag) {
                if (array_key_exists($flag, $changes)) {
                    if (! is_bool($changes[$flag])) {
                        throw PlanCatalogException::code('configuration_publication_invalid');
                    }
                    $row->{$flag} = $changes[$flag];
                }
            }
            if (array_key_exists('sort_order', $changes)) {
                if (! is_int($changes['sort_order']) || $changes['sort_order'] < 0 || $changes['sort_order'] > 100000) {
                    throw PlanCatalogException::code('configuration_sort_order_invalid');
                }
                $row->sort_order = $changes['sort_order'];
            }

            $publishing = ($row->isDirty('published_new_activation') && $row->published_new_activation)
                || ($row->isDirty('published_plan_change') && $row->published_plan_change);
            if ($publishing) {
                $violation = ConfigurationRules::violation($locked, $row->quantities());
                if ($violation !== null) {
                    throw PlanCatalogException::code($violation);
                }
            }

            $changed = array_keys($row->getDirty());
            $row->save();

            return [$changed, $row->only(['published_new_activation', 'published_plan_change', 'sort_order'])];
        });

        // Publication has no version history of its own: the audit row is it,
        // so it records what the flags became, not only which ones moved.
        $this->audit->success(self::MODULE, 'plan.configuration_updated', $actor, [
            'plan_id' => $configuration->commercial_plan_id, 'configuration_id' => $configuration->id,
            'fields' => $changed, ...$values,
        ]);

        return $configuration->refresh();
    }

    /** The plan row, locked, refused unless it sells by configuration and is not archived. */
    private function lockedConfigurablePlan(CommercialPlan $plan): CommercialPlan
    {
        $locked = CommercialPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
        if ($locked->isArchived()) {
            throw PlanCatalogException::code('plan_archived');
        }
        if (! $locked->hasDataBlocks()) {
            throw PlanCatalogException::code('configuration_plan_not_configurable');
        }

        return $locked;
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
