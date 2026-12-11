<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncRejected;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use App\Modules\StarlinkHelper\Http\Requests\SyncProviderSnapshotRequest;
use App\Modules\StarlinkHelper\Services\Operations\ProviderSyncAlerts;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * `POST /api/starlink/operations/provider-sync` — the extension's structured
 * Starlink snapshot, reconciled and (in live mode) written.
 *
 * Thin on purpose: the Form Request refuses what a client may not assert,
 * `ProviderSyncService` decides and writes, and this maps the answer. The
 * response is always structured — the extension decides what to SAY from
 * `outcome`, `task` and `next_action`, never by parsing a sentence.
 *
 * A reconciliation refusal (a conflict, a missing account) is a 200 with
 * `success: false`: the request was understood and answered, and the answer is
 * that nothing may be written. A 4xx means the sync did not run at all.
 */
final class ProviderSyncController extends Controller
{
    public function sync(
        SyncProviderSnapshotRequest $request,
        ProviderSyncService $sync,
        ProviderSyncAlerts $alerts,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $sync->sync(
                $user,
                ProviderSnapshot::fromValidated((array) $request->validated()),
                ProviderSyncMode::current(),
            );
        } catch (ProviderSyncRejected $rejected) {
            return $this->rejected($rejected);
        }

        // After the sync committed, and unable to change its answer.
        $alerts->notify($result);

        return response()->json($result->toArray());
    }

    private function rejected(ProviderSyncRejected $rejected): JsonResponse
    {
        [$status, $message] = match ($rejected->code()) {
            ProviderSyncRejected::FORBIDDEN => [403, __('platform.admin.forbidden')],
            ProviderSyncRejected::DISABLED => [409, 'Direct sync is not enabled on this server.'],
            ProviderSyncRejected::IN_PROGRESS => [409, 'This sync is still being processed. Retry shortly with the same operation id.'],
            default => [409, 'This operation id was already used for a different sync.'],
        };

        return response()->json(['code' => $rejected->code(), 'message' => $message], $status);
    }
}
