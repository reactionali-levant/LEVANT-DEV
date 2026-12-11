<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;

/**
 * The reviewed provider read signatures LEVANT provisions into
 * `provider_fixed_plan_read_maps`, and the plan each one IS — evidence, never
 * a price.
 *
 * ## Where every line here comes from
 *
 * The Hermes read-only inventory (lines 1085–3582 and the 2026-11 reruns),
 * summarised in the owner's «باقات-ستارلينك-ومعرّفات-المنتجات.xlsx»
 * (2026-11-05): 3365 service lines with a product id, 46 distinct ids, and
 * the recurring data-block configuration of every Priority line whose pool
 * was read (extension 0.18+). The counts are the lines that inventory saw on
 * each signature; they explain a row, they authorise nothing.
 *
 * ## The two shapes (owner, 2026-11-10)
 *
 * - **Roam is one product id per data tier.** The id carries the tier and a
 *   country prefix that varies (`cy-`, `nl-`, `ar-` …); the line has no data
 *   pool. Each id Starlink describes as «Roam - Unlimited» is LEVANT's
 *   Unlimited plan, each «Roam - 100GB» its 100 GB plan.
 * - **Priority is ONE base product and its recurring blocks.** The base
 *   (`…-terminal-access-fee`) never changes; the plan is the block
 *   configuration. A signature is the base, the pool's data-product type and
 *   every recurring block's exact id, count and byte size — the bytes read
 *   back from Starlink's `reservedDataBlocks[].dataPerTopUp` (50 GB =
 *   50 000 000 000, 500 GB = 500 000 000 000, captured 2026-11-01).
 *
 * A Priority configuration is listed when SEEN, mathematically forced by
 * its block sizes, or explicitly approved by the owner. On 2026-11-11 the
 * owner approved Local AND Global catalogue tiers >=500 GB as n × 500 GB.
 * This is owner_approved_configuration, NOT a provider-enforced limit: the editor
 * allows entering ten 50 GB blocks with a cost warning. Screenshots did not
 * prove submission. Other combinations remain unconfirmed, not impossible.
 * The existing enumeration ceiling of 40 is unchanged; it is not a new
 * snapshot-validation rule. Unknown/mixed shapes never bind by total alone.
 *
 * ## Plans by key, prices never
 *
 * A row names its target by `commercial_plans.key` and the shape that key
 * must have (fixed, unlimited or its allowance). The price version is the
 * plan's ONE current USD version, read when the provisioning runs and shown
 * in its review — it is not restated here, so a manifest edit can never set
 * a price. Products with no LEVANT plan, and Standby, are listed in
 * `unmapped()` so the review shows what is deliberately left out.
 */
final class FixedPlanReadSignatureManifest
{
    /** Ordinary fixed SKUs: explicit absent current/delayed pools; consumption flag is not membership. */
    public const FAMILY_SUBSCRIPTION = 'subscription';

    /** A signature lines were read on. */
    public const SEEN = 'seen';

    /** A signature no line showed yet, but the only one Starlink's blocks allow for its plan's allowance. */
    public const FORCED = 'forced_by_block_sizes';

    /** Owner's explicit Local/Global operating policy, not a provider limit or an observed line. */
    public const OPERATIONAL_POLICY = 'owner_approved_configuration';

    private const UNLIMITED = ['key' => 'legacy-unlimited', 'is_unlimited' => true, 'data_allowance_gb' => null];

    private const ONE_HUNDRED_GB = ['key' => 'legacy-100gb', 'is_unlimited' => false, 'data_allowance_gb' => 100];

    /** Starlink's «Roam - Unlimited» ids => lines the inventory saw. */
    private const ROAM_UNLIMITED = [
        'cy-consumer-subscription-mini-mobile-regional-increased-0526' => 2529,
        'cy-consumer-subscription-mini-mobile-regional-increased' => 140,
        'ar-consumer-subscription-rv' => 58,
        'nl-consumer-subscription-mini-mobile-regional-increased-0526' => 19,
        'gr-consumer-subscription-mini-mobile-regional-increased' => 17,
        'nl-consumer-subscription-mini-mobile-regional-increased' => 17,
        'ye-consumer-subscription-rv-0526' => 13,
        'de-consumer-subscription-mini-mobile-regional-increased' => 11,
        'bg-consumer-subscription-mini-mobile-regional-increased' => 8,
        'ua-consumer-subscription-rv-0526' => 7,
        'ye-consumer-subscription-rv' => 6,
        'hn-consumer-subscription-rv' => 4,
        'no-consumer-subscription-rv-increased-0526' => 4,
        'do-consumer-subscription-rv' => 3,
        'gr-consumer-subscription-mini-mobile-regional-increased-0526' => 3,
        'ua-consumer-subscription-rv' => 3,
        'be-consumer-subscription-mini-mobile-regional-increased' => 2,
        'de-consumer-subscription-mini-mobile-regional-increased-0526' => 2,
        'es-consumer-subscription-mini-mobile-regional-increased-0526' => 2,
        'ie-consumer-subscription-mini-mobile-regional-increased-0526' => 2,
        'it-consumer-subscription-mini-mobile-regional-increased' => 2,
        'it-consumer-subscription-mini-mobile-regional-increased-0526' => 2,
        'ph-consumer-subscription-rv-increased' => 2,
        'ws-consumer-subscription-rv' => 2,
        'al-consumer-subscription-rv-increased-0526' => 1,
        'hr-consumer-subscription-mini-mobile-regional-increased' => 1,
        'ph-consumer-subscription-mini-mobile-regional-increased' => 1,
        'ph-consumer-subscription-mini-mobile-regional-increased-0526' => 1,
        'uy-consumer-subscription-rv' => 1,
        'uy-consumer-subscription-rv-0526' => 1,
    ];

    /** Starlink's «Roam - 100GB» ids => lines the inventory saw. */
    private const ROAM_100GB = [
        'cy-consumer-subscription-roam-100-0526' => 405,
        'cy-consumer-subscription-roam-100' => 6,
        'ar-consumer-subscription-roam-100' => 3,
        'de-consumer-subscription-roam-100-0526' => 2,
        'gr-consumer-subscription-roam-100-0526' => 1,
        'us-consumer-subscription-mini-roam-100-0526' => 1,
    ];

    private const LOCAL_BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const GLOBAL_BASE = 'cy-consumer-global-priority-terminal-access-fee';

    private const GB_50 = 50_000_000_000;

    private const GB_500 = 500_000_000_000;

    /**
     * Priority configurations the inventory read, with the plan each is.
     * 50 GB × 1 counts the one line that also reserved 500 GB × 0: a zero
     * reservation is no block (`ProviderFixedPlanResolver::canonicalBlocks`).
     */
    private const PRIORITY = [
        [self::LOCAL_BASE, 'Land', [['cy-consumer-local-priority-50gb-data-block', 1, self::GB_50]],
            ['key' => 'localpriority50', 'is_unlimited' => false, 'data_allowance_gb' => 50], 21],
        [self::LOCAL_BASE, 'Land', [['cy-consumer-local-priority-50gb-data-block', 2, self::GB_50]],
            ['key' => 'localpriority100', 'is_unlimited' => false, 'data_allowance_gb' => 100], 8],
        [self::LOCAL_BASE, 'Land', [['cy-consumer-local-priority-500gb-data-block', 1, self::GB_500]],
            ['key' => 'localpriority500', 'is_unlimited' => false, 'data_allowance_gb' => 500], 20],
        [self::GLOBAL_BASE, 'Ocean', [['cy-consumer-global-priority-50gb-data-block', 1, self::GB_50]],
            ['key' => 'globalpriority50', 'is_unlimited' => false, 'data_allowance_gb' => 50], 1],
    ];

    /**
     * The fixed Priority plans LEVANT's catalogue sells (the owner's 36-plan
     * catalogue, 2026-11), by key: the allowance each is, and its family's
     * base and pool type. A key that is not in the database, or not this
     * shape, is reported by the provisioning and never written.
     */
    private const CATALOGUE = [
        [self::LOCAL_BASE, 'Land', [50 => 'localpriority50', 100 => 'localpriority100', 150 => 'localpriority150', 200 => 'localpriority200',
            250 => 'localpriority250', 300 => 'localpriority300', 350 => 'localpriority350', 400 => 'localpriority400', 450 => 'localpriority450',
            500 => 'localpriority500', 1000 => 'localpriority1tb', 1500 => 'localpriority1500', 2000 => 'localpriority2tb',
            2500 => 'localpriority2500', 3000 => 'localpriority3000', 3500 => 'localpriority3500', 4000 => 'localpriority4000', 4500 => 'localpriority4500']],
        [self::GLOBAL_BASE, 'Ocean', [50 => 'globalpriority50', 100 => 'globalpriority100', 150 => 'globalpriority150', 200 => 'globalpriority200',
            250 => 'globalpriority250', 300 => 'globalpriority300', 350 => 'globalpriority350', 400 => 'globalpriority400', 450 => 'globalpriority450',
            500 => 'globalpriority500', 1000 => 'globalpriority1000', 1500 => 'globalpriority1500', 2000 => 'globalpriority2000',
            2500 => 'globalpriority2500', 3000 => 'globalpriority3000', 3500 => 'globalpriority3500', 4000 => 'globalpriority4000', 4500 => 'globalpriority4500']],
    ];

    /** Existing review-enumeration ceiling; not evidence of a provider hard limit. */
    private const MAX_UNITS = 40;

    /** Seen, and deliberately not provisioned: product id => [description, lines, reason]. */
    private const UNMAPPED = [
        // No LEVANT plan sells these tiers; binding one would need a plan and
        // a price only the owner can set.
        'us-consumer-subscription-mini-roam-300' => ['Roam - 300GB', 1, 'no_levant_plan'],
        'lk-consumer-subscription-mini-roam' => ['Roam - 50GB', 1, 'no_levant_plan'],
        // Described «Roam - Unlimited», but named in Starlink's capped «Roam
        // Mini» family (beside `mini-roam` 50/100/300 GB ids). Words alone do
        // not decide 65 or 130: the owner confirms the tier first.
        'sv-consumer-subscription-roam-mini-0526' => ['Roam - Unlimited', 1, 'tier_unconfirmed'],
        'us-consumer-subscription-roam-mini-increased-0526' => ['Roam - Unlimited', 1, 'tier_unconfirmed'],
        // Standby is a bridge a line crosses, not a plan anybody is billed for.
        'cy-consumer-subscription-standby-mode-0526' => ['Standby Mode', 5, 'standby_not_a_plan'],
        'cy-consumer-subscription-standby-mode' => ['Standby Mode', 1, 'standby_not_a_plan'],
        'tl-consumer-subscription-standby-mode' => ['Standby Mode', 1, 'standby_not_a_plan'],
        'ye-standby-mode' => ['Standby Mode', 1, 'standby_not_a_plan'],
    ];

    /**
     * Every signature to provision, in a stable order.
     *
     * @return list<array{signature: array{base_product_id: string, family: string, recurring_blocks: list<array{product_id: string, units: int, unit_bytes: int}>},
     *                    plan: array{key: string, is_unlimited: bool, data_allowance_gb: ?int}, lines_seen: int, evidence: string}>
     */
    public static function entries(): array
    {
        $entries = [];
        foreach ([[self::ROAM_UNLIMITED, self::UNLIMITED], [self::ROAM_100GB, self::ONE_HUNDRED_GB]] as [$products, $plan]) {
            foreach ($products as $productId => $lines) {
                $entries[] = [
                    'signature' => ['base_product_id' => $productId, 'family' => self::FAMILY_SUBSCRIPTION, 'recurring_blocks' => []],
                    'plan' => $plan,
                    'lines_seen' => $lines,
                    'evidence' => self::SEEN,
                ];
            }
        }
        foreach (self::PRIORITY as [$base, $family, $blocks, $plan, $lines]) {
            $entries[] = [
                'signature' => [
                    'base_product_id' => $base,
                    'family' => $family,
                    'recurring_blocks' => array_map(
                        static fn (array $block): array => ['product_id' => $block[0], 'units' => $block[1], 'unit_bytes' => $block[2]],
                        $blocks,
                    ),
                ],
                'plan' => $plan,
                'lines_seen' => $lines,
                'evidence' => self::SEEN,
            ];
        }
        $seen = array_column(array_column($entries, 'plan'), 'key');
        foreach (self::catalogue() as $plan) {
            if (count($plan['configurations']) === 1 && ! in_array($plan['key'], $seen, true)) {
                $entries[] = [
                    'signature' => ['base_product_id' => $plan['base'], 'family' => $plan['family'], 'recurring_blocks' => $plan['configurations'][0]],
                    'plan' => ['key' => $plan['key'], 'is_unlimited' => false, 'data_allowance_gb' => $plan['gb']],
                    'lines_seen' => 0,
                    'evidence' => self::FORCED,
                ];
            }
        }

        // The owner chose these exact shapes for both families. Do not map
        // all ways to reach a total, invent tiers, or relabel seen evidence.
        $mapped = array_column(array_column($entries, 'plan'), 'key');
        foreach (self::catalogue() as $plan) {
            if ($plan['gb'] < 500 || $plan['gb'] % 500 !== 0 || in_array($plan['key'], $mapped, true)) {
                continue;
            }
            foreach ($plan['configurations'] as $blocks) {
                if (count($blocks) === 1 && $blocks[0]['unit_bytes'] === self::GB_500) {
                    $entries[] = [
                        'signature' => ['base_product_id' => $plan['base'], 'family' => $plan['family'], 'recurring_blocks' => $blocks],
                        'plan' => ['key' => $plan['key'], 'is_unlimited' => false, 'data_allowance_gb' => $plan['gb']],
                        'lines_seen' => 0,
                        'evidence' => self::OPERATIONAL_POLICY,
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * Catalogue plans with a configuration nobody saw and Starlink's blocks do
     * not force — what a person decides before it binds: each plan, the
     * combinations that reach its allowance and are not provisioned, and why.
     *
     * @return list<array{plan_key: string, family: string, data_allowance_gb: int, configurations: list<string>, reason: string}>
     */
    public static function unconfirmed(): array
    {
        $mapped = [];
        foreach (self::entries() as $entry) {
            $mapped[$entry['plan']['key']][] = self::describe($entry['signature']['recurring_blocks']);
        }
        $out = [];
        foreach (self::catalogue() as $plan) {
            $open = array_values(array_diff(array_map(self::describe(...), $plan['configurations']), $mapped[$plan['key']] ?? []));
            if ($open !== []) {
                $out[] = ['plan_key' => $plan['key'], 'family' => $plan['family'], 'data_allowance_gb' => $plan['gb'], 'configurations' => $open,
                    'reason' => isset($mapped[$plan['key']]) ? 'other_configuration_unseen' : 'configuration_not_forced'];
            }
        }

        return $out;
    }

    /**
     * Every catalogue plan with every combination of its family's blocks that
     * reaches its allowance, at most MAX_UNITS of each.
     *
     * @return list<array{key: string, base: string, family: string, gb: int, configurations: list<list<array{product_id: string, units: int, unit_bytes: int}>>}>
     */
    private static function catalogue(): array
    {
        $plans = [];
        foreach (self::CATALOGUE as [$base, $family, $sizes]) {
            $blocks = ProviderDataBlockProducts::blocksOf(ProviderDataBlockProducts::recognized($base)['family']);
            ksort($blocks);
            foreach ($sizes as $gb => $key) {
                $plans[] = ['key' => $key, 'base' => $base, 'family' => $family, 'gb' => $gb, 'configurations' => self::combinations($blocks, $gb)];
            }
        }

        return $plans;
    }

    /**
     * @param  array<int,string>  $blocks  size in GB => product id, ascending
     * @return list<list<array{product_id: string, units: int, unit_bytes: int}>>
     */
    private static function combinations(array $blocks, int $gb): array
    {
        $sizes = array_keys($blocks);
        $out = [];
        $walk = static function (int $i, int $left, array $taken) use (&$walk, &$out, $sizes, $blocks): void {
            if ($i === count($sizes)) {
                if ($left === 0 && $taken !== []) {
                    $out[] = $taken;
                }

                return;
            }
            $size = $sizes[$i];
            for ($units = 0; $units <= self::MAX_UNITS && $units * $size <= $left; $units++) {
                $walk($i + 1, $left - $units * $size, $units === 0 ? $taken
                    : [...$taken, ['product_id' => $blocks[$size], 'units' => $units, 'unit_bytes' => $size * 1_000_000_000]]);
            }
        };
        $walk(0, $gb, []);

        return $out;
    }

    /** @param  list<array{product_id: string, units: int}>  $blocks */
    private static function describe(array $blocks): string
    {
        return implode(' + ', array_map(static fn (array $b): string => $b['units'].' × '.$b['product_id'], $blocks));
    }

    /** @return list<array{product_id: string, description: string, lines_seen: int, reason: string}> */
    public static function unmapped(): array
    {
        $out = [];
        foreach (self::UNMAPPED as $productId => [$description, $lines, $reason]) {
            $out[] = ['product_id' => $productId, 'description' => $description, 'lines_seen' => $lines, 'reason' => $reason];
        }

        return $out;
    }
}
