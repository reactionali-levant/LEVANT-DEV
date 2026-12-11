<?php

declare(strict_types=1);

namespace App\Platform\Auth\Middleware;

use App\Platform\Auth\Services\PlatformPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate: the resolved user must hold a named permission.
 *
 * Sits AFTER `auth + 2fa.verified`, like `EnsureAdmin`, so the session is
 * already authenticated and 2FA-passed by the time this runs.
 *
 * ## Why a middleware and not another controller check
 *
 * Authorization in this codebase lives almost entirely inside controllers and
 * services, and it mostly works — but it is invisible from the route table, so
 * nothing can tell a route that decided not to authorize from one that forgot.
 * `/pairing` forgot, and it read as correct for exactly that reason: it was
 * authenticated, it was fresh-2FA gated, and the route definition looked like
 * every other guarded route.
 *
 * A route carrying `permission:<key>` states its decision where the route table
 * can see it. That is what lets a test assert a route has an authorization
 * decision at all, rather than asserting somebody logged in.
 *
 * ## Unknown keys fail closed
 *
 * `PlatformPermissionService::allows()` returns false for any key outside its
 * KNOWN list, so a typo in a route definition denies everybody rather than
 * admitting them. That is the right direction for a typo in a guard to fail.
 *
 * The 403 body carries `permission_denied` and never the key. Naming the
 * permission would tell an unauthorized caller what to go looking for.
 */
final class EnsurePermission
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null || ! $this->permissions->allows($user, $permission)) {
            return response()->json([
                'message' => __('platform.permission_denied'),
                'code' => 'permission_denied',
            ], 403);
        }

        return $next($request);
    }
}
