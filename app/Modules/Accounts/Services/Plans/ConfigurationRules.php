<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\ValueObjects\BlockQuantities;

/**
 * May this combination of blocks be sold on this plan, under the rules an
 * administrator set for it today? Asked when a configuration is created AND
 * every time it is offered or priced — a rule tightened after a configuration
 * was published withdraws it instead of selling what the rules now forbid.
 *
 * A plan whose rules are not set (no minimum total, or a size without a rule)
 * sells nothing: an unset limit is not "no limit".
 *
 * And never a configuration without a block, whatever the plan says: Starlink
 * requires at least one recurring block on a Priority line (help centre, read
 * 2026-10-31). A size may be zero; the whole configuration may not. A plan
 * saved with a minimum of 0 before that rule is held to it here too.
 */
final class ConfigurationRules
{
    /** The refusal code, or null when the combination is allowed. */
    public static function violation(CommercialPlan $plan, BlockQuantities $quantities): ?string
    {
        if (! $plan->hasDataBlocks()) {
            return 'configuration_plan_not_configurable';
        }
        if ($plan->min_total_blocks === null) {
            return 'configuration_rules_incomplete';
        }

        /** @var array<int,CommercialPlanBlockRule> $rules */
        $rules = $plan->blockRules()->get()->keyBy('block_size_gb')->all();

        foreach ($quantities->sizes() as $size) {
            if (! isset($rules[$size])) {
                return 'configuration_block_size_unknown';
            }
        }
        foreach ($rules as $size => $rule) {
            $count = $quantities->quantityOf((int) $size);
            if ($count < $rule->min_quantity) {
                return 'configuration_quantity_below_minimum';
            }
            if ($count > $rule->max_quantity) {
                return 'configuration_quantity_above_maximum';
            }
        }
        if ($quantities->totalBlocks() < max(1, $plan->min_total_blocks)) {
            return 'configuration_total_below_minimum';
        }

        return null;
    }
}
