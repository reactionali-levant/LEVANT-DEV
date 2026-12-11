<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkHelper\Http\Requests\VerifyBillingAllocationRequest;
use App\Modules\StarlinkHelper\Http\Responses\UnresolvedOperationsTarget;
use App\Modules\StarlinkHelper\Services\Operations\BillingAllocationVerifier;
use App\Modules\StarlinkHelper\Services\Operations\BillingTargetResolver;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

final class BillingAllocationVerificationController extends Controller
{
    public function __invoke(VerifyBillingAllocationRequest $request, OperationsAuthorizer $authorizer,
        BillingTargetResolver $targets, BillingAllocationVerifier $verifier): JsonResponse
    {
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return response()->json(['code' => 'forbidden', 'message' => __('platform.admin.forbidden')], 403);
        }
        $account = $targets->resolve($user, $request->aliasEmails(), ProviderDeviceIdentity::fromRequest($request->validated()));
        if (is_string($account)) {
            return UnresolvedOperationsTarget::for($account);
        }
        try {
            return response()->json($verifier->verify($user, $account, $request->validated()));
        } catch (InvalidArgumentException $e) {
            $status = match ($e->getMessage()) {
                'forbidden' => 403,
                'reservation_not_found' => 404,
                'allocation_verification_failed' => 409,
                default => 500,
            };

            return response()->json([
                'code' => $status === 500 ? 'internal_error' : $e->getMessage(),
                'message' => __('platform.tokens.token_legacy'),
            ], $status);
        }
    }
}
