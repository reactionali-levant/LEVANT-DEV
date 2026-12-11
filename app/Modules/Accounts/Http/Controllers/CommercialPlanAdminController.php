<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Services\Plans\DataBlockPlanAdminView;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Modules\Accounts\Services\Plans\PlanSyncRecognitionView;
use App\Modules\Accounts\Services\Plans\ProviderProductClassificationService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin surface for LEVANT's commercial catalog. Provider products are read-only here. */
final class CommercialPlanAdminController extends Controller
{
    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly PlanCatalogService $catalog,
        private readonly PlanPricingService $pricing,
        private readonly PlanProviderMappingService $mappings,
        private readonly ProviderProductClassificationService $productClassification,
        private readonly DataBlockPlanAdminView $dataBlocks,
        private readonly PlanSyncRecognitionView $recognition,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->allowed($request)) {
            return $this->forbidden();
        }

        $plans = CommercialPlan::query()->with([
            'prices' => fn ($query) => $query->orderByDesc('effective_from'),
            'providerMappings.product',
        ])->orderBy('sort_order')->orderBy('id')->get();
        // Read maps load once for the whole page, plus one candidate query per
        // base product for the duplicate rule — never one query per plan.
        $recognition = $this->recognition->forPlans($plans);

        return response()->json([
            'plans' => $plans->map(fn (CommercialPlan $plan): array => $this->plan($plan, $recognition[(int) $plan->id]))->values(),
            'provider_products' => ProviderProduct::query()->orderBy('region_code')->orderBy('product_id')->get()->map(fn (ProviderProduct $product): array => $this->product($product))->values(),
            // Lets the admin UI HIDE new data-block/configuration creation and
            // selection while the feature is off (its default). The backend
            // enforces the same boundary regardless; this only keeps controls
            // off a screen where pressing them would be refused. Existing plans
            // and their history stay visible either way.
            'dynamic_plans_enabled' => DynamicPlans::enabled(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'name_ar' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'data_allowance_gb' => ['nullable', 'integer', 'min:1'],
            'is_unlimited' => ['sometimes', 'boolean'],
            'visible_in_new_activation' => ['sometimes', 'boolean'],
            'visible_in_plan_change' => ['sometimes', 'boolean'],
            'plan_change_immediate_enabled' => ['sometimes', 'boolean'],
            'plan_change_next_cycle_enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'service_type' => ['nullable', 'string', 'max:80'],
            'eligibility' => ['nullable', 'array'],
            'configuration_kind' => ['sometimes', Rule::in([CommercialPlan::KIND_FIXED, CommercialPlan::KIND_DATA_BLOCKS])],
            'pricing_method' => ['nullable', Rule::in([CommercialPlan::PRICING_FIXED, CommercialPlan::PRICING_COMPONENT])],
            'min_total_blocks' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        return $this->attempt(function () use ($request, $data): JsonResponse {
            $plan = $this->catalog->createPlan($this->actor($request), $data);

            return response()->json(['plan' => $this->plan($plan)], 201);
        });
    }

    public function update(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'name_ar' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'data_allowance_gb' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_unlimited' => ['sometimes', 'boolean'],
            'visible_in_new_activation' => ['sometimes', 'boolean'],
            'visible_in_plan_change' => ['sometimes', 'boolean'],
            'plan_change_immediate_enabled' => ['sometimes', 'boolean'],
            'plan_change_next_cycle_enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'service_type' => ['sometimes', 'nullable', 'string', 'max:80'],
            'eligibility' => ['sometimes', 'nullable', 'array'],
            // Sent only to be refused by name: a plan's kind never changes.
            'configuration_kind' => ['sometimes', 'string'],
            'pricing_method' => ['sometimes', 'nullable', Rule::in([CommercialPlan::PRICING_FIXED, CommercialPlan::PRICING_COMPONENT])],
            'min_total_blocks' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'plan' => $this->plan($this->catalog->updatePlan($this->actor($request), $plan, $data)),
        ]));
    }

    public function price(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'sell_price' => ['required', 'string', 'max:32'],
            // «سعر المورد الأساسي» B — the supplier's regular price for this plan,
            // used by the month-end invoice. Optional and owner-entered; distinct
            // from `cost` (internal cost).
            'supplier_price' => ['nullable', 'string', 'max:32'],
            'cost' => ['nullable', 'string', 'max:32'],
            'billing_cycle' => ['sometimes', 'string', 'max:16'],
            'fees' => ['nullable', 'array'],
            'tax_rate_bp' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'tax' => ['nullable', 'string', 'max:32'],
            'effective_from' => ['sometimes', 'date'],
        ]);

        return $this->attempt(function () use ($request, $plan, $data): JsonResponse {
            $price = $this->pricing->addPriceVersion($this->actor($request), $plan, $data);

            return response()->json(['price' => $this->priceShape($price)], 201);
        });
    }

    public function transition(Request $request, CommercialPlan $plan, string $action): JsonResponse
    {
        if (! in_array($action, ['activate', 'disable', 'archive'], true)) {
            return response()->json(['code' => 'plan_action_invalid'], 404);
        }

        return $this->attempt(function () use ($request, $plan, $action): JsonResponse {
            $updated = match ($action) {
                'activate' => $this->catalog->activate($this->actor($request), $plan),
                'disable' => $this->catalog->disable($this->actor($request), $plan),
                'archive' => $this->catalog->archive($this->actor($request), $plan),
            };

            return response()->json(['plan' => $this->plan($updated)]);
        });
    }

    public function addMapping(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'provider_product_id' => ['required', 'integer', 'exists:provider_products,id'],
            'direction' => ['required', Rule::in([
                CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
                CommercialPlanProductMap::DIRECTION_NEW_ACTIVATION,
                CommercialPlanProductMap::DIRECTION_BOTH,
            ])],
            'account_constraint' => ['nullable', 'string', 'max:128'],
            'service_type' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->attempt(function () use ($request, $plan, $data): JsonResponse {
            $product = ProviderProduct::query()->findOrFail($data['provider_product_id']);
            $mapping = $this->mappings->addMapping($this->actor($request), $plan, $product, $data);

            return response()->json(['mapping' => $this->mappingShape($mapping->load('product'))], 201);
        });
    }

    /** Approve a captured SKU's class; discovery alone never makes it mappable. */
    public function classifyProviderProduct(Request $request, ProviderProduct $product): JsonResponse
    {
        $data = $request->validate([
            'product_type' => ['required', Rule::in([
                ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
                ProviderProduct::TYPE_ACCESS_FEE,
                ProviderProduct::TYPE_STANDBY,
                ProviderProduct::TYPE_DATA_BLOCK,
                ProviderProduct::TYPE_DATA_BLOCK_BASE,
                ProviderProduct::TYPE_DATA_TOP_UP,
            ])],
            'data_allowance_gb' => ['nullable', 'integer', 'min:1'],
            'is_unlimited' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(function () use ($request, $product, $data): JsonResponse {
            $classified = $this->productClassification->classify(
                $this->actor($request),
                $product,
                $data['product_type'],
                isset($data['data_allowance_gb']) ? (int) $data['data_allowance_gb'] : null,
                (bool) ($data['is_unlimited'] ?? false),
            );

            return response()->json(['provider_product' => $this->product($classified)]);
        });
    }

    public function removeMapping(Request $request, CommercialPlanProductMap $mapping): JsonResponse
    {
        return $this->attempt(function () use ($request, $mapping): JsonResponse {
            $this->mappings->removeMapping($this->actor($request), $mapping);

            return response()->json(['ok' => true]);
        });
    }

    private function allowed(Request $request): bool
    {
        return $request->user() instanceof User
            && $this->permissions->allows($request->user(), PlatformPermissionService::PLANS_MANAGE);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['code' => 'plan_forbidden'], 403);
    }

    private function actor(Request $request): User
    {
        return $request->user();
    }

    private function attempt(\Closure $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (PlanCatalogException $exception) {
            $status = $exception->getMessage() === 'plan_forbidden' ? 403 : match ($exception->getMessage()) {
                'plan_key_taken', 'mapping_duplicate', 'mapping_ambiguous', 'price_open_conflict', 'plan_configuration_kind_immutable' => 409,
                'plan_archived', 'price_overlap' => 409,
                default => 422,
            };

            return response()->json(['code' => $exception->getMessage()], $status);
        }
    }

    /** @param  array<string,mixed>|null  $recognition  the page's batch; a write's answer computes its own */
    private function plan(CommercialPlan $plan, ?array $recognition = null): array
    {
        return [
            'id' => $plan->id,
            'key' => $plan->key,
            'name_ar' => $plan->name_ar,
            'description' => $plan->description,
            'data_allowance_gb' => $plan->data_allowance_gb,
            'is_unlimited' => $plan->is_unlimited,
            'status' => $plan->status,
            'visible_in_new_activation' => $plan->visible_in_new_activation,
            'visible_in_plan_change' => $plan->visible_in_plan_change,
            'plan_change_timing_options' => array_values(array_filter([
                $plan->plan_change_immediate_enabled ? 'immediate' : null,
                $plan->plan_change_next_cycle_enabled ? 'next_cycle' : null,
            ])),
            'plan_change_immediate_enabled' => $plan->plan_change_immediate_enabled,
            'plan_change_next_cycle_enabled' => $plan->plan_change_next_cycle_enabled,
            'sort_order' => $plan->sort_order,
            'configuration_kind' => $plan->configuration_kind ?? CommercialPlan::KIND_FIXED,
            // For a data-block plan, `prices` are its BASE prices; the rest of
            // what it sells lives here.
            'data_blocks' => $plan->hasDataBlocks() ? $this->dataBlocks->of($plan) : null,
            'prices' => $plan->prices->map(fn (CommercialPlanPrice $price): array => $this->priceShape($price))->values(),
            'mappings' => $plan->providerMappings->map(fn (CommercialPlanProductMap $mapping): array => $this->mappingShape($mapping))->values(),
            // The sync's recognition (reviewed read signatures) and the legacy
            // write mapping are separate facts; the page shows them apart.
            'sync_recognition' => $recognition ?? $this->recognition->forPlan($plan),
        ];
    }

    /**
     * One shape for a price version, in the plan and as a write's answer —
     * never the raw model (a write returned it whole until the 2026-10-31
     * review).
     *
     * @return array<string,mixed>
     */
    private function priceShape(CommercialPlanPrice $price): array
    {
        return [
            'id' => $price->id, 'currency' => $price->currency,
            'minor_unit_exponent' => $price->minor_unit_exponent,
            'sell_price_minor' => $price->sell_price_minor,
            'supplier_price_minor' => $price->supplier_price_minor,
            'cost_minor' => $price->cost_minor,
            'tax_rate_bp' => $price->tax_rate_bp, 'tax_minor' => $price->tax_minor,
            'fees' => $price->fees, 'billing_cycle' => $price->billing_cycle,
            'effective_from' => $price->effective_from?->toISOString(),
            'effective_to' => $price->effective_to?->toISOString(),
        ];
    }

    /** @return array<string,mixed> */
    private function mappingShape(CommercialPlanProductMap $mapping): array
    {
        return [
            'id' => $mapping->id, 'direction' => $mapping->direction,
            'region_code' => $mapping->region_code, 'service_type' => $mapping->service_type,
            'account_constraint' => $mapping->account_constraint,
            'product' => $mapping->product ? $this->product($mapping->product) : null,
        ];
    }

    private function product(ProviderProduct $product): array
    {
        return [
            'id' => $product->id, 'product_id' => $product->product_id,
            'region_code' => $product->region_code, 'currency' => $product->currency,
            'product_type' => $product->product_type, 'is_standby' => $product->is_standby,
            'data_allowance_gb' => $product->data_allowance_gb, 'is_unlimited' => $product->is_unlimited,
            'reference_price_minor' => $product->reference_price_minor,
            'reference_price_tax_excl_minor' => $product->reference_price_tax_excl_minor,
            'minor_unit_exponent' => $product->minor_unit_exponent,
            'display_name' => $product->display_name, 'last_seen_at' => $product->last_seen_at?->toISOString(),
            'classified_by_user_id' => $product->classified_by_user_id,
            'classified_at' => $product->classified_at?->toISOString(),
            'approved_subscription' => $product->isSubscriptionPlan(),
            // Approved as a data-block plan's base, or as a recurring block, and
            // whether that approval came from the server's own recognition
            // (a read of a real line) rather than a person.
            'approved_data_block_base' => $product->isDataBlockBase(),
            'approved_data_block' => $product->isApprovedDataBlock(),
            'recognized' => ProviderProduct::recognizedType($product->product_id) !== null,
            'block_size_gb' => $product->blockSizeGb(),
        ];
    }
}
