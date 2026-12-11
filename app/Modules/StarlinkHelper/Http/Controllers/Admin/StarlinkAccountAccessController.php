<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkHelper\Services\StarlinkAccountAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 *  GET    /api/platform/admin/starlink/users/{user}/accounts
 *  POST   /api/platform/admin/starlink/users/{user}/accounts
 *  DELETE /api/platform/admin/starlink/users/{user}/accounts/{access}
 *
 * Routes are mounted under (auth + 2fa.verified + admin); the write paths
 * additionally require fresh 2FA via the existing 2fa.fresh:15 middleware.
 */
class StarlinkAccountAccessController extends Controller
{
    public function __construct(private readonly StarlinkAccountAccessService $svc) {}

    public function index(Request $request, int $userId): JsonResponse
    {
        $target = User::query()->notDeleted()->find($userId);
        if (!$target) {
            return $this->notFoundUser();
        }

        return response()->json([
            'user' => [
                'id'       => $target->id,
                'name'     => $target->name,
                'email'    => $target->email,
                'is_admin' => $target->isAdmin(),
            ],
            'accounts' => $this->svc->listForUser($target),
        ]);
    }

    public function store(Request $request, int $userId): JsonResponse
    {
        $data = $request->validate([
            'pattern' => ['required', 'string', 'max:200'],
        ]);

        $target = User::query()->notDeleted()->find($userId);
        if (!$target) {
            return $this->notFoundUser();
        }

        try {
            $row = $this->svc->grant($request->user(), $target, $data['pattern'], $request->ip());
        } catch (InvalidArgumentException) {
            return response()->json([
                'message' => __('platform.starlink.invalid_pattern'),
                'code'    => 'invalid_pattern',
            ], 422);
        }

        return response()->json([
            'access' => [
                'id'          => $row->id,
                'pattern'     => $row->pattern,
                'type'        => StarlinkAccountAccessService::classify($row->pattern_lc),
                'is_wildcard' => $row->is_wildcard,
                'created_at'  => $row->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function destroy(Request $request, int $userId, int $accessId): JsonResponse
    {
        $target = User::query()->notDeleted()->find($userId);
        if (!$target) {
            return $this->notFoundUser();
        }

        if (!$this->svc->revoke($request->user(), $target, $accessId)) {
            return response()->json([
                'message' => __('platform.starlink.access_not_found'),
                'code'    => 'access_not_found',
            ], 404);
        }

        return response()->json(['ok' => true]);
    }

    private function notFoundUser(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.admin.user_not_found'),
            'code'    => 'user_not_found',
        ], 404);
    }
}
