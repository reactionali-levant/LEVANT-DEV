<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\StarlinkHelper\Http\Requests\ReportOperationEventRequest;
use App\Modules\StarlinkHelper\Services\Operations\ExtensionOperationEventService;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * `POST /api/starlink/operations/events` — one Starlink operation for
 * «سجل عمليات Starlink».
 *
 * `201` recorded, `200` the same event again (a retry), `409` an event id
 * already used by somebody else or for another operation. The reply carries
 * the id and nothing about which account it matched.
 */
final class OperationEventController extends Controller
{
    public function store(ReportOperationEventRequest $request, ExtensionOperationEventService $events): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $event = $events->report($user, (array) $request->validated());

        if ($event === OperationsAuthorizer::ERR_FORBIDDEN) {
            return response()->json(['code' => 'forbidden', 'message' => __('platform.admin.forbidden')], 403);
        }
        if (is_string($event)) {
            return response()->json([
                'code' => $event,
                'message' => 'This event id was already used for a different operation.',
            ], 409);
        }

        return response()->json(
            ['event_id' => $event->event_uuid, 'recorded' => $event->wasRecentlyCreated],
            $event->wasRecentlyCreated ? 201 : 200,
        );
    }
}
