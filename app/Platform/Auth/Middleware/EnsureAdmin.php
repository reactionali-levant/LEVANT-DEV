<?php

declare(strict_types=1);

namespace App\Platform\Auth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate: the resolved user must be an admin.
 *
 * Sits AFTER `auth + 2fa.verified`, so by the time we run we already know
 * the session is fully authenticated and 2FA-passed. Returns 403 with the
 * dedicated `not_admin` code so the SPA can hide admin-only UI without
 * exposing role labels in the response shape.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json([
                'message' => __('platform.admin.forbidden'),
                'code'    => 'not_admin',
            ], 403);
        }
        return $next($request);
    }
}
