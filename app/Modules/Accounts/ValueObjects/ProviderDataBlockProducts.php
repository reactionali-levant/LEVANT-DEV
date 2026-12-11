<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * Starlink's data-block products LEVANT has SEEN, by exact id: the base a
 * Priority line subscribes to, its recurring 50 GB / 500 GB blocks, and the
 * one-time 50 GB top-up.
 *
 * Read-only capture of M2049 (2026-10-31): the line's own subscription was
 * `cy-consumer-local-priority-terminal-access-fee`, its data pool held one
 * `…-500gb-data-block`, and change-options named every Local and Global id
 * below in `dataBlockProducts` (Global only as an offer — no active Global
 * line has been read). A Priority line's subscription IS its access fee:
 * `dataBlockProducts.subscriptionProductId` equals the line's `productId`.
 *
 * Recognition, not trust for a write. These ids are deliberately NOT in
 * `ProviderPlanValue::KNOWN_PRODUCT_IDS`: they name no 65 / 130 package, so a
 * sync derives no financial value from them, and no fixed-plan write may be
 * aimed at them. A data-block write has its own gate (and is off).
 *
 * Starlink renames both plans on 2026-12-01 («الأعمال التجارية» and «الأعمال
 * التجارية العالمية», help-centre article 1124df77). A new id that follows is
 * NOT inferred from these: it stays unknown until a read shows it.
 */
final readonly class ProviderDataBlockProducts
{
    public const ROLE_BASE = 'base';

    public const ROLE_BLOCK = 'recurring_block';

    public const ROLE_TOP_UP = 'top_up';

    public const FAMILY_LOCAL = 'local_priority';

    public const FAMILY_GLOBAL = 'global_priority';

    /**
     * @var array<string,array{role:string,family:string,size_gb:?int,data_type:string}>
     */
    private const PRODUCTS = [
        'cy-consumer-local-priority-terminal-access-fee' => ['role' => self::ROLE_BASE, 'family' => self::FAMILY_LOCAL, 'size_gb' => null, 'data_type' => 'Land'],
        'cy-consumer-local-priority-50gb-data-block' => ['role' => self::ROLE_BLOCK, 'family' => self::FAMILY_LOCAL, 'size_gb' => 50, 'data_type' => 'Land'],
        'cy-consumer-local-priority-500gb-data-block' => ['role' => self::ROLE_BLOCK, 'family' => self::FAMILY_LOCAL, 'size_gb' => 500, 'data_type' => 'Land'],
        'cy-consumer-local-priority-50gb-data-topup' => ['role' => self::ROLE_TOP_UP, 'family' => self::FAMILY_LOCAL, 'size_gb' => 50, 'data_type' => 'Land'],
        'cy-consumer-global-priority-terminal-access-fee' => ['role' => self::ROLE_BASE, 'family' => self::FAMILY_GLOBAL, 'size_gb' => null, 'data_type' => 'Ocean'],
        'cy-consumer-global-priority-50gb-data-block' => ['role' => self::ROLE_BLOCK, 'family' => self::FAMILY_GLOBAL, 'size_gb' => 50, 'data_type' => 'Ocean'],
        'cy-consumer-global-priority-500gb-data-block' => ['role' => self::ROLE_BLOCK, 'family' => self::FAMILY_GLOBAL, 'size_gb' => 500, 'data_type' => 'Ocean'],
        'cy-consumer-global-priority-50gb-data-topup' => ['role' => self::ROLE_TOP_UP, 'family' => self::FAMILY_GLOBAL, 'size_gb' => 50, 'data_type' => 'Ocean'],
    ];

    /**
     * The recognised facts for an id exactly as captured, or null. No
     * normalisation: an id that only resembles one of these is not one.
     *
     * @return array{role:string,family:string,size_gb:?int,data_type:string}|null
     */
    public static function recognized(?string $productId): ?array
    {
        return $productId === null ? null : (self::PRODUCTS[$productId] ?? null);
    }

    public static function isRecognized(?string $productId): bool
    {
        return self::recognized($productId) !== null;
    }

    /** The recurring blocks of one family, size => product id. @return array<int,string> */
    public static function blocksOf(string $family): array
    {
        $blocks = [];
        foreach (self::PRODUCTS as $id => $facts) {
            if ($facts['family'] === $family && $facts['role'] === self::ROLE_BLOCK) {
                $blocks[(int) $facts['size_gb']] = $id;
            }
        }
        ksort($blocks);

        return $blocks;
    }

    /** @return array<string,array{role:string,family:string,size_gb:?int,data_type:string}> */
    public static function all(): array
    {
        return self::PRODUCTS;
    }
}
