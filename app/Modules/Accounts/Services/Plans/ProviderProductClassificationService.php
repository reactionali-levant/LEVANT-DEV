<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;

/** Explicit review of a captured provider SKU; capture itself never approves it. */
final readonly class ProviderProductClassificationService
{
    private const TYPES = [
        ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
        ProviderProduct::TYPE_ACCESS_FEE,
        ProviderProduct::TYPE_STANDBY,
        ProviderProduct::TYPE_DATA_BLOCK,
        ProviderProduct::TYPE_DATA_BLOCK_BASE,
        ProviderProduct::TYPE_DATA_TOP_UP,
    ];

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    public function classify(User $actor, ProviderProduct $product, string $type, ?int $allowanceGb, bool $unlimited): ProviderProduct
    {
        if (! $this->permissions->allows($actor, PlatformPermissionService::PLANS_MANAGE)) {
            $this->audit->denied('accounts', 'provider.product_classification_denied', $actor, ['product_id' => $product->id]);
            throw PlanCatalogException::forbidden();
        }
        if (! in_array($type, self::TYPES, true)
            || ($type === ProviderProduct::TYPE_SUBSCRIPTION_PLAN && (($unlimited && $allowanceGb !== null) || (! $unlimited && ($allowanceGb === null || $allowanceGb < 1))))
            || ($type !== ProviderProduct::TYPE_SUBSCRIPTION_PLAN && ($allowanceGb !== null || $unlimited))) {
            throw PlanCatalogException::code('provider_product_classification_invalid');
        }
        // An id the server already knows from a real read keeps that identity:
        // a person cannot turn Roam 100 into a block, or a Priority access fee
        // into a fixed plan's SKU.
        if (array_key_exists($product->product_id, ProviderPlanValue::knownProductIds())
            || ProviderDataBlockProducts::isRecognized($product->product_id)) {
            throw PlanCatalogException::code('provider_product_classification_protected');
        }

        $classified = DB::transaction(function () use ($actor, $product, $type, $allowanceGb, $unlimited): ProviderProduct {
            $locked = ProviderProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'product_type' => $type,
                'is_standby' => $type === ProviderProduct::TYPE_STANDBY,
                'data_allowance_gb' => $type === ProviderProduct::TYPE_SUBSCRIPTION_PLAN && ! $unlimited ? $allowanceGb : null,
                'is_unlimited' => $type === ProviderProduct::TYPE_SUBSCRIPTION_PLAN && $unlimited,
                'classified_by_user_id' => $actor->getKey(),
                'classified_at' => now(),
            ])->save();

            return $locked;
        });

        $this->audit->success('accounts', 'provider.product_classified', $actor, [
            'provider_product_id' => $classified->id,
            'product_id' => $classified->product_id,
            'region_code' => $classified->region_code,
            'product_type' => $type,
            'data_allowance_gb' => $classified->data_allowance_gb,
            'is_unlimited' => (bool) $classified->is_unlimited,
        ]);

        return $classified;
    }
}
