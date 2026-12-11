<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * What this paired device is currently allowed to do.
 *
 * The UX this exists for: every extension in the field holds a code-only token,
 * and after the unified update its operations menu has to say something
 * accurate before anybody presses a button. Without this probe the only way to
 * discover a legacy token would be to attempt a billing allocation and be
 * refused — which is the worst possible moment to find out, because by then the
 * operator is mid-task.
 *
 * Gated on the CODE ability on purpose, not the operations one: a legacy token
 * is exactly the caller that needs the answer. Nothing here is sensitive — it
 * reports facts about the caller's own token and their own eligibility, no
 * account data, no counts, and never the token value.
 */
final class OperationsController extends Controller
{
    public function capabilities(
        Request $request,
        OperationsAuthorizer $authorizer,
        BillingAccountAllocator $allocator,
    ): JsonResponse {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        $hasOperationsAbility = $token !== null
            && method_exists($token, 'can')
            && $token->can(PairingService::OPERATIONS_ABILITY);

        $eligible = $authorizer->mayOperate($user);

        return response()->json([
            'code_request' => true,
            'operations' => $hasOperationsAbility && $eligible,

            // Would a fresh pairing grant operations? This is what separates
            // "reconnect and it will work" from "reconnecting changes nothing"
            // — telling an ineligible person to re-pair would be a loop.
            'operations_eligible' => $eligible,
            'reconnect_required' => $eligible && ! $hasOperationsAbility,

            // The ceiling, so the menu can explain a full mailbox without
            // hard-coding the business number a second time.
            'capacity' => $allocator->capacity(),

            // Direct sync. An extension that finds no `provider_sync` here is
            // talking to a server that predates it and keeps to the report;
            // one whose snapshot version differs is told so by the endpoint
            // rather than having its payload read under another contract.
            'provider_sync' => [
                'mode' => ProviderSyncMode::current(),
                'snapshot_version' => ProviderSnapshot::VERSION,
            ],

            // Whether the extension still sends the full legacy report.
            'ops_report' => [
                'full_telegram' => (bool) config('starlink_helper.ops_report.full_telegram', true),
            ],
        ]);
    }
}
