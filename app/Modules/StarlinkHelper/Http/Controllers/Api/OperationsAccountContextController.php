<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkHelper\Http\Requests\OperationsAccountContextRequest;
use App\Modules\StarlinkHelper\Http\Responses\UnresolvedOperationsTarget;
use App\Modules\StarlinkHelper\Services\Operations\BillingTargetResolver;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAccountContext;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * Which LEVANT account a Starlink page is about, for the Extension's panel.
 *
 * A POST because the evidence is a body, and a READ: nothing is reserved,
 * synced, recorded or created. It resolves exactly as a billing reservation
 * does — `BillingTargetResolver`, the company login first and the device as
 * validation across the estate — and refuses exactly as one does, through the
 * same mapping, so the panel can never call an account matched that billing
 * would refuse. It is not a search: one page's evidence in, at most one
 * account out.
 */
final class OperationsAccountContextController extends Controller
{
    public function show(
        OperationsAccountContextRequest $request,
        OperationsAuthorizer $authorizer,
        BillingTargetResolver $targets,
        OperationsAccountContext $context,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return response()->json(['code' => OperationsAuthorizer::ERR_FORBIDDEN, 'message' => __('platform.admin.forbidden')], 403);
        }

        $device = ProviderDeviceIdentity::fromRequest((array) $request->validated());
        $account = $targets->resolve($user, $request->aliasEmails(), $device);
        if (is_string($account)) {
            return UnresolvedOperationsTarget::for($account);
        }

        return response()->json([
            'account' => $context->describe($user, $account, $device, $request->providerSnapshot()),
            // About the PAGE, not about LEVANT's record: which LEVANT plan the
            // live line is on, so the panel can compare. Nothing is written.
            'provider_plan' => $context->providerPlan(
                $request->validated('product_id'),
                $request->validated('product_description'),
                $account,
                $user,
            ),
            // About the page too: the package each offered product is. Only
            // when asked — a Standby reactivation choosing its target.
            ...($request->has('offered_products') ? ['offered_plans' => $context->offeredPlans($request->offeredProducts(), $account, $user)] : []),
        ]);
    }
}
