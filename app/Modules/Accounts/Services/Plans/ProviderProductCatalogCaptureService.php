<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Stores only bounded product facts supplied from a provider read response. */
final readonly class ProviderProductCatalogCaptureService
{
    public const DATA_ROLES = ['base', 'recurring_block', 'top_up'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * A data-block product also carries what the read said of it: its size in
     * bytes and the role Starlink's offer read gave it (`base`, `recurring_block`,
     * `top_up`). Both are kept as EVIDENCE in `metadata` for whoever
     * classifies the product; neither assigns a type. Only an id the server
     * recognises (`ProviderDataBlockProducts`) is typed by the capture.
     *
     * @param  list<array{product_id:string,name:?string,description:?string,currency:?string,data_amount_bytes?:?int,data_role?:?string}>  $products
     * @return int Number of distinct products captured.
     */
    public function capture(User $actor, array $products): int
    {
        $rows = [];
        foreach ($products as $item) {
            $productId = trim($item['product_id']);
            if (preg_match('/^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/', $productId) !== 1) {
                continue;
            }
            // The product catalogue encodes its region in the captured SKU.
            // Keep one SKU/region pair per row; never copy a region supplied by
            // the page or assume the same SKU works in another region.
            $region = strtoupper(substr($productId, 0, 2));
            $currency = ($item['currency'] ?? null) === null ? null : strtoupper(trim($item['currency']));
            if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $currency = null;
            }
            $rows[$region.'|'.$productId] = [
                'product_id' => $productId,
                'region_code' => $region,
                'currency' => $currency,
                'display_name' => ($item['name'] ?? null) === null ? null : mb_substr(trim($item['name']), 0, 255),
                'description' => ($item['description'] ?? null) === null ? null : mb_substr(trim($item['description']), 0, 300),
                'data_amount_bytes' => is_int($item['data_amount_bytes'] ?? null) && $item['data_amount_bytes'] > 0 ? $item['data_amount_bytes'] : null,
                'data_role' => in_array($item['data_role'] ?? null, self::DATA_ROLES, true) ? $item['data_role'] : null,
            ];
        }

        $repairs = [];
        $conflicts = [];
        DB::transaction(function () use ($rows, &$repairs, &$conflicts): void {
            foreach ($rows as $row) {
                $product = ProviderProduct::query()->firstOrNew([
                    'product_id' => $row['product_id'], 'region_code' => $row['region_code'],
                ]);
                $recognized = ProviderProduct::recognizedType($row['product_id']);
                if (! $product->exists) {
                    // A read creates an unknown product. The historical server
                    // allow-list remains a separate, reviewed trust source.
                    $product->product_type = array_key_exists($row['product_id'], ProviderPlanValue::knownProductIds())
                        ? ProviderProduct::TYPE_SUBSCRIPTION_PLAN
                        : ($recognized ?? ProviderProduct::TYPE_UNKNOWN);
                    $product->is_standby = false;
                } elseif ($recognized !== null && $product->product_type !== $recognized) {
                    // A recognised id holds the type a real read showed, even
                    // over an earlier capture or classification: no person may
                    // classify it any more (`…_protected`), so this is the one
                    // repair there is. Audited with what it was.
                    $repairs[] = ['product_id' => $row['product_id'], 'region_code' => $row['region_code'], 'from' => $product->product_type, 'to' => $recognized];
                    $product->product_type = $recognized;
                }
                $facts = ['last_seen_at' => now()];
                if ($row['currency'] !== null) {
                    $facts['currency'] = $row['currency'];
                }
                if ($row['display_name'] !== null && $row['display_name'] !== '') {
                    $facts['display_name'] = $row['display_name'];
                }
                $metadata = (array) $product->metadata;
                if ($row['description'] !== null && $row['description'] !== '') {
                    $metadata['provider_description'] = $row['description'];
                }
                // A block's read size feeds the block rule's size check, so the
                // first one stands: a later read saying otherwise is kept as a
                // conflict for the audit, never silently written over it.
                foreach (['data_amount_bytes', 'data_role'] as $key) {
                    if ($row[$key] === null) {
                        continue;
                    }
                    if (! array_key_exists($key, $metadata)) {
                        $metadata[$key] = $row[$key];
                    } elseif ($metadata[$key] !== $row[$key]) {
                        $conflicts[] = ['product_id' => $row['product_id'], 'key' => $key, 'kept' => $metadata[$key], 'read' => $row[$key]];
                    }
                }
                if ($metadata !== (array) $product->metadata) {
                    $facts['metadata'] = $metadata;
                }
                $product->forceFill($facts)->save();
            }
        });

        if ($rows !== []) {
            $this->audit->success('accounts', 'provider.products.catalog_captured', $actor, [
                'count' => count($rows),
                'products' => array_values(array_map(fn (array $row): array => [
                    'product_id' => $row['product_id'],
                    'region_code' => $row['region_code'],
                ], $rows)),
                ...($repairs === [] ? [] : ['recognized_type_set' => $repairs]),
                ...($conflicts === [] ? [] : ['evidence_conflicts' => $conflicts]),
            ]);
        }

        return count($rows);
    }
}
