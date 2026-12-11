<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\PlatformRoleRegistry;
use App\Platform\Auth\Services\PlatformRoleService;
use App\Platform\Auth\Services\UserPermissionOverrideService;
use App\Platform\Auth\Support\AccessChangeRefused;
use App\Platform\Auth\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * «إدارة الأدوار والصلاحيات» — roles, the catalog, and one person's effective
 * permissions.
 *
 * Behind `auth + 2fa.verified + admin`; every write adds `2fa.fresh:15` at the
 * route. The routes are the coarse gate and not the decision: role writes and
 * overrides are authorised again inside `PlatformRoleService` and
 * `UserPermissionOverrideService` (named `platform.permissions.manage`), so an
 * administrator without that key can read this page and change nothing on it.
 *
 * Thin by design: validation here, decisions in the services, and the
 * effective-permission view comes from `PlatformPermissionService::explainAll()`
 * — the same decision `allows()` makes — so the page cannot show a source the
 * evaluator does not use. The rest of one person's picture — their dedicated
 * Intake assignment, the generic scope's result, and what each channel
 * reaches — is `UserAccessSummary`, read from the same authorities.
 */
final class AccessController extends Controller
{
    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly PlatformRoleRegistry $roles,
        private readonly PlatformRoleService $roleService,
        private readonly UserPermissionOverrideService $overrides,
        private readonly PermissionCatalog $catalog,
        private readonly UserAccessSummary $summary,
    ) {}

    public function catalog(): JsonResponse
    {
        return response()->json(['groups' => $this->catalog->grouped()]);
    }

    public function roles(Request $request): JsonResponse
    {
        $counts = User::query()
            ->notDeleted()
            ->selectRaw('role, COUNT(*) as total, SUM(CASE WHEN disabled_at IS NULL THEN 1 ELSE 0 END) as active')
            ->groupBy('role')
            ->get()
            ->keyBy('role');

        $roles = array_map(fn (PlatformRole $role): array => $this->shapeRole(
            $role,
            (int) ($counts[$role->key]->total ?? 0),
            (int) ($counts[$role->key]->active ?? 0),
        ), $this->roles->all());

        return response()->json([
            'roles' => $roles,
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'account_scope_default' => ['required', Rule::in([PlatformRoleService::SCOPE_ALL, PlatformRoleService::SCOPE_RESTRICTED])],
        ]);

        return $this->attempt(function () use ($request, $data): JsonResponse {
            $role = $this->roleService->create(
                $this->actor($request),
                $data['key'],
                $data['name'],
                $data['description'] ?? null,
                $data['account_scope_default'],
            );

            return response()->json(['role' => $this->shapeRole($role, 0, 0)], 201);
        });
    }

    public function updateRole(Request $request, string $role): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'account_scope_default' => ['sometimes', Rule::in([PlatformRoleService::SCOPE_ALL, PlatformRoleService::SCOPE_RESTRICTED])],
        ]);
        $changes = array_intersect_key($data, array_flip(['name', 'description', 'is_active', 'account_scope_default']));

        return $this->attempt(function () use ($request, $role, $data, $changes): JsonResponse {
            $updated = $this->roleService->update($this->actor($request), $role, (int) $data['version'], $changes);

            return response()->json(['role' => $this->shapeRoleWithCounts($updated)]);
        });
    }

    public function syncRolePermissions(Request $request, string $role): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            // `present`: an omitted list is a malformed request, not "remove
            // everything". An explicit [] is the deliberate empty role.
            'permissions' => ['present', 'array', 'max:200'],
            'permissions.*' => ['string', 'max:120'],
        ]);

        return $this->attempt(function () use ($request, $role, $data): JsonResponse {
            $updated = $this->roleService->syncPermissions(
                $this->actor($request),
                $role,
                (int) $data['version'],
                array_values($data['permissions']),
            );

            return response()->json(['role' => $this->shapeRoleWithCounts($updated)]);
        });
    }

    public function destroyRole(Request $request, string $role): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return $this->attempt(function () use ($request, $role, $data): JsonResponse {
            $this->roleService->delete($this->actor($request), $role, (int) $data['version']);

            return response()->json(['ok' => true]);
        });
    }

    /**
     * One person's EFFECTIVE permissions, each with where it came from.
     *
     * The administrator reads the result, not the inputs: "allowed, by the
     * role", "denied for this person", "held by name". Nobody has to combine a
     * role list and an override list in their head.
     */
    public function user(Request $request, int $id): JsonResponse
    {
        $target = User::query()->notDeleted()->find($id);
        if ($target === null) {
            return response()->json(['code' => 'user_not_found', 'message' => __('platform.admin.user_not_found')], 404);
        }

        $decisions = $this->permissions->explainAll($target);
        $overrides = $this->permissions->overrideEffects($target);
        $roleKeys = array_flip($this->permissions->roleKeys((string) $target->role));
        $role = $this->roles->find((string) $target->role);
        $actor = $this->actor($request);

        $permissions = [];
        foreach (array_keys(PermissionCatalog::ENTRIES) as $key) {
            $decision = $decisions[$key];
            $permissions[] = [
                'key' => $key,
                'allowed' => $decision->allowed,
                'source' => $decision->source,
                'override' => $overrides[$key] ?? UserPermissionOverrideService::STATE_INHERIT,
                'role_grants' => isset($roleKeys[$key]) && ! $this->permissions->isExplicitOnly($key),
            ];
        }

        return response()->json([
            'user' => [
                'id' => $target->id,
                'name' => $target->name,
                'email' => $target->email,
                'role' => $target->role,
                'role_name' => $role?->name ?? $target->role,
                'role_is_active' => $role?->is_active ?? false,
                'is_disabled' => $target->isDisabled(),
                'is_assignment_role' => $this->roles->isAssignmentRole((string) $target->role),
            ],
            'permissions' => $permissions,
            // The rest of the page: dedicated assignment, scope result, and
            // every channel with the account list it follows — the Extension
            // included, stated separately from the generic scope.
            'summary' => $actor === null ? null : $this->summary->for($actor, $target),
            'can_manage_permissions' => $this->canManage($request) && $actor?->id !== $target->id,
            'can_change_role' => $actor !== null && $actor->isAdmin() && $actor->id !== $target->id,
        ]);
    }

    public function setOverride(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'permission' => ['required', 'string', 'max:120'],
            'state' => ['required', Rule::in(UserPermissionOverrideService::STATES)],
        ]);
        $target = User::query()->notDeleted()->find($id);
        if ($target === null) {
            return response()->json(['code' => 'user_not_found', 'message' => __('platform.admin.user_not_found')], 404);
        }

        return $this->attempt(function () use ($request, $target, $data): JsonResponse {
            $state = $this->overrides->set($this->actor($request), $target, $data['permission'], $data['state']);
            $decision = $this->permissions->explain($target->fresh() ?? $target, $data['permission']);

            return response()->json([
                'permission' => $data['permission'],
                'override' => $state,
                'allowed' => $decision->allowed,
                'source' => $decision->source,
            ]);
        });
    }

    /** @param callable():JsonResponse $work */
    private function attempt(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (AccessChangeRefused $refused) {
            return response()->json([
                'code' => $refused->errorCode,
                'message' => __('platform.access.'.$refused->errorCode),
            ] + $refused->context, $refused->status);
        }
    }

    private function actor(Request $request): ?User
    {
        return User::query()->find($request->user()?->id);
    }

    /** Whether the page should offer edits. The services decide regardless. */
    private function canManage(Request $request): bool
    {
        $actor = $this->actor($request);

        return $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::PERMISSIONS_MANAGE);
    }

    /** @return array<string,mixed> */
    private function shapeRoleWithCounts(PlatformRole $role): array
    {
        // A deleted user is not a member of anything any more.
        $total = User::query()->notDeleted()->where('role', $role->key)->count();
        $active = User::query()->notDeleted()->where('role', $role->key)->whereNull('disabled_at')->count();

        return $this->shapeRole($role, $total, $active);
    }

    /** @return array<string,mixed> */
    private function shapeRole(PlatformRole $role, int $users, int $activeUsers): array
    {
        $keys = array_values(array_filter(
            $this->permissions->roleKeys($role->key),
            fn (string $key): bool => $this->permissions->isRoleAssignable($key),
        ));
        sort($keys);

        return [
            'key' => $role->key,
            'name' => $role->name,
            'description' => $role->description,
            'is_system' => $role->is_system,
            'is_active' => $role->is_active,
            'is_assignment_role' => $this->roles->isAssignmentRole($role->key),
            'version' => $role->lock_version,
            'account_scope_default' => $this->roleService->scopeDefault($role->key),
            'permissions' => $keys,
            'permissions_count' => count($keys),
            'users_count' => $users,
            'active_users_count' => $activeUsers,
            'pending_invites_count' => (int) DB::table('user_invites')
                ->where('role', $role->key)
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->count(),
        ];
    }
}
