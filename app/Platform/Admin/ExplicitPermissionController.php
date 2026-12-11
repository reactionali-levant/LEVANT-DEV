<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ExplicitPermissionController extends Controller
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $actor = User::query()->find($request->user()?->id);
        $target = User::query()->notDeleted()->find($id);
        if ($actor === null || ! $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::PERMISSIONS_MANAGE)) {
            return response()->json(['code' => 'forbidden'], 403);
        }
        if ($target === null) {
            return response()->json(['code' => 'user_not_found'], 404);
        }
        // Grants only. A deny row is not a grant, and listing it here would
        // show an administrator a permission as held by the one person it was
        // withheld from.
        $grants = PlatformUserPermission::query()->with(['permission:id,key', 'grantedBy:id,name'])
            ->where('user_id', $target->id)
            ->where('effect', PlatformPermissionService::EFFECT_ALLOW)->get()->map(fn ($grant) => [
                'key' => $grant->permission->key,
                'granted_by' => $grant->grantedBy?->name,
                'granted_at' => $grant->granted_at?->toIso8601String(),
            ]);

        return response()->json(['grants' => $grants, 'available' => $this->permissions->explicitPermissionKeys()]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['permission' => ['required', 'string', 'max:120']]);

        return $this->mutate($request, $id, $data['permission'], true);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['permission' => ['required', 'string', 'max:120']]);

        return $this->mutate($request, $id, $data['permission'], false);
    }

    private function mutate(Request $request, int $id, string $permission, bool $grant): JsonResponse
    {
        $target = User::query()->notDeleted()->find($id);
        if ($target === null) {
            return response()->json(['code' => 'user_not_found'], 404);
        }
        try {
            if ($grant) {
                $this->permissions->grantExplicitPermission($request->user(), $target, $permission);
            } else {
                $this->permissions->revokeExplicitPermission($request->user(), $target, $permission);
            }
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }
}
