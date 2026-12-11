<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;

/**
 * A configuration's blocks as the provider products that carry them: each size
 * of the plan's block rules, named by the rule's approved recurring block, with
 * the configuration's count.
 *
 * One answer for what the panel is told a request asks for and what the
 * execution claim grants, so the two cannot disagree. `$wholeSet` keeps the
 * zero counts — a change of monthly blocks re-states every size, as Starlink's
 * own editor does. A size sold without an approved product to name it is
 * null: nothing is guessed.
 */
final class DataBlockConfigurationBlocks
{
    /**
     * What the Extension's worker accepts (`opsDataBlockRequest`), and
     * Starlink's own client: at most 40 of one size, a handful of sizes, ids
     * in the provider's grammar. The server holds a grant to the same limits,
     * so it never grants a write the worker would refuse to carry.
     */
    public const MAX_UNITS = 40;

    public const MAX_ENTRIES = 8;

    private const PRODUCT_ID = '/^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/';

    /** @param  list<array{product_id:string,count:int}>  $blocks */
    public static function withinProviderLimits(array $blocks): bool
    {
        if (count($blocks) > self::MAX_ENTRIES) {
            return false;
        }
        foreach ($blocks as $block) {
            if ($block['count'] < 0 || $block['count'] > self::MAX_UNITS || preg_match(self::PRODUCT_ID, $block['product_id']) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int|string,int>  $quantities  size (GB) => count, as a quote stores them
     * @return list<array{product_id:string,count:int}>|null
     */
    public static function of(CommercialPlan $plan, array $quantities, bool $wholeSet): ?array
    {
        $counts = [];
        foreach ($quantities as $size => $count) {
            $counts[(int) $size] = (int) $count;
        }
        $blocks = [];
        foreach ($plan->blockRules()->with('product')->orderBy('block_size_gb')->get() as $rule) {
            $count = $counts[(int) $rule->block_size_gb] ?? 0;
            unset($counts[(int) $rule->block_size_gb]);
            $product = $rule->product;
            if ($product === null || ! $product->isApprovedDataBlock()) {
                if ($count > 0) {
                    return null;
                }

                continue;
            }
            if ($count > 0 || $wholeSet) {
                $blocks[] = ['product_id' => (string) $product->product_id, 'count' => $count];
            }
        }
        // A size the configuration sells that the plan has no rule for.
        foreach ($counts as $count) {
            if ($count > 0) {
                return null;
            }
        }

        return $blocks;
    }
}
