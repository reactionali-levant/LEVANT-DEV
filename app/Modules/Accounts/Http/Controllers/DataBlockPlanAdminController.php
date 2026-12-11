<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Services\Plans\ConfigurationPriceService;
use App\Modules\Accounts\Services\Plans\DataBlockPlanAdminView;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Admin writes for data-block plans: block rules, configurations and their
 * publication, block prices and fixed configuration prices. Every route is
 * behind fresh two-factor authentication; every service call checks
 * `starlink-plans.manage` and audits success and denial. Nothing here reaches
 * the provider or reads its prices.
 */
final class DataBlockPlanAdminController extends Controller
{
    public function __construct(
        private readonly PlanConfigurationService $configurations,
        private readonly ConfigurationPriceService $prices,
        private readonly DataBlockPlanAdminView $view,
    ) {}

    public function setBlockRule(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'block_size_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'min_quantity' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'max_quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'provider_product_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'block_rule' => $this->view->rule($this->configurations->setBlockRule($this->actor($request), $plan, [
                'block_size_gb' => (int) $data['block_size_gb'],
                'min_quantity' => (int) ($data['min_quantity'] ?? 0),
                'max_quantity' => (int) $data['max_quantity'],
                'provider_product_id' => isset($data['provider_product_id']) ? (int) $data['provider_product_id'] : null,
            ])),
        ]));
    }

    public function removeBlockRule(Request $request, CommercialPlanBlockRule $rule): JsonResponse
    {
        return $this->attempt(function () use ($request, $rule): JsonResponse {
            $this->configurations->removeBlockRule($this->actor($request), $rule);

            return response()->json(['ok' => true]);
        });
    }

    public function createConfiguration(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'blocks' => ['present', 'array', 'max:16'],
            'blocks.*.block_size_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'blocks.*.quantity' => ['required', 'integer', 'min:0', 'max:10000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
        $quantities = [];
        foreach ($data['blocks'] as $block) {
            $size = (int) $block['block_size_gb'];
            // A size named twice is ambiguous, not a sum.
            if (array_key_exists($size, $quantities)) {
                return response()->json(['code' => 'block_quantities_invalid'], 422);
            }
            $quantities[$size] = (int) $block['quantity'];
        }

        return $this->attempt(fn (): JsonResponse => response()->json([
            'configuration' => $this->view->configuration(
                $this->configurations->createConfiguration($this->actor($request), $plan, $quantities, (int) ($data['sort_order'] ?? 0)),
            ),
        ], 201));
    }

    public function updateConfiguration(Request $request, CommercialPlanConfiguration $configuration): JsonResponse
    {
        $data = $request->validate([
            'published_new_activation' => ['sometimes', 'boolean'],
            'published_plan_change' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
        $changes = array_map(static fn ($value) => is_bool($value) ? $value : (int) $value, $data);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'configuration' => $this->view->configuration(
                $this->configurations->updateConfiguration($this->actor($request), $configuration, $changes),
            ),
        ]));
    }

    public function addBlockPrice(Request $request, CommercialPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'block_size_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'currency' => ['required', 'string', 'size:3'],
            'unit_sell_price' => ['required', 'string', 'max:32'],
            'effective_from' => ['sometimes', 'date'],
        ]);

        return $this->attempt(function () use ($request, $plan, $data): JsonResponse {
            $price = $this->prices->addBlockPriceVersion($this->actor($request), $plan, [
                'block_size_gb' => (int) $data['block_size_gb'],
                'currency' => $data['currency'],
                'unit_sell_price' => $data['unit_sell_price'],
                ...(isset($data['effective_from']) ? ['effective_from' => Carbon::parse($data['effective_from'])] : []),
            ]);

            return response()->json(['block_price' => [
                'id' => $price->id, 'block_size_gb' => $price->block_size_gb, 'currency' => $price->currency,
                'minor_unit_exponent' => $price->minor_unit_exponent, 'unit_sell_price_minor' => $price->unit_sell_price_minor,
                'effective_from' => $price->effective_from?->toISOString(),
            ]], 201);
        });
    }

    public function addConfigurationPrice(Request $request, CommercialPlanConfiguration $configuration): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'sell_price' => ['required', 'string', 'max:32'],
            'effective_from' => ['sometimes', 'date'],
        ]);

        return $this->attempt(function () use ($request, $configuration, $data): JsonResponse {
            $this->prices->addConfigurationPriceVersion($this->actor($request), $configuration, [
                'currency' => $data['currency'],
                'sell_price' => $data['sell_price'],
                ...(isset($data['effective_from']) ? ['effective_from' => Carbon::parse($data['effective_from'])] : []),
            ]);

            return response()->json(['configuration' => $this->view->configuration($configuration->fresh())], 201);
        });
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
            $code = $exception->getMessage();
            $status = match ($code) {
                'plan_forbidden' => 403,
                'configuration_duplicate', 'price_open_conflict', 'price_overlap', 'plan_archived', 'block_rule_in_use' => 409,
                default => 422,
            };

            return response()->json(['code' => $code], $status);
        }
    }
}
