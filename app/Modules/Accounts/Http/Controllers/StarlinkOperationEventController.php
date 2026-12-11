<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «سجل عمليات Starlink» — `GET /api/accounts/starlink-operations/events` and
 * the employee list for its filter.
 *
 * Both answer 403 `permission_denied` without
 * `starlink-operations.audit.view`; which rows a reader gets is their website
 * account scope (`StarlinkOperationEventLog`). Read-only: nothing here writes,
 * and opening the page is not itself recorded.
 */
final class StarlinkOperationEventController extends Controller
{
    public function __construct(private readonly StarlinkOperationEventLog $log) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->log->mayRead($user)) {
            return response()->json(['code' => 'permission_denied', 'message' => __('platform.permission_denied')], 403);
        }

        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'account_number' => ['sometimes', 'string', 'max:32'],
            'serial' => ['sometimes', 'string', 'max:64'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'operation' => ['sometimes', Rule::in(StarlinkOperationEvent::OPERATIONS)],
            'result' => ['sometimes', Rule::in(StarlinkOperationEvent::RESULTS)],
            'source' => ['sometimes', Rule::in(StarlinkOperationEvent::SOURCES)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.StarlinkOperationEventLog::MAX_PER_PAGE],
        ]);

        $page = $this->log->page($user, $data, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25));

        return response()->json($page + [
            'operations' => StarlinkOperationEvent::OPERATIONS,
            'sources' => StarlinkOperationEvent::SOURCES,
            'results' => StarlinkOperationEvent::RESULTS,
        ]);
    }

    public function actors(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->log->mayRead($user)) {
            return response()->json(['code' => 'permission_denied', 'message' => __('platform.permission_denied')], 403);
        }

        return response()->json(['actors' => $this->log->actors($user)]);
    }
}
