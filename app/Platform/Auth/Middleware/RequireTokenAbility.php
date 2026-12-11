<?php

declare(strict_types=1);

namespace App\Platform\Auth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces a Sanctum token ability with extension-friendly responses.
 *
 *   401 token_missing   → no bearer token + no resolved user.
 *   401 token_expired   → bearer token row exists but `expires_at` is past.
 *   403 token_legacy    → token authenticated but lacks the required ability
 *                          (e.g. tokens from the deleted
 *                          `starlink:issue-extension-token` command, or a
 *                          code-only pairing). The extension surfaces this as a
 *                          "reconnect required" prompt and discards the
 *                          token locally.
 *
 * Designed for the bearer-token surface only (Starlink module). The
 * platform's cookie-session routes use `auth` + `2fa.verified` instead.
 *
 * Recognises three callers in priority order:
 *
 *   1. A real `Authorization: Bearer <token>` header — we look it up via
 *      Sanctum's `findToken()` so we can give precise error codes
 *      (missing/expired/legacy).
 *
 *   2. A request already authenticated by Sanctum::actingAs() in tests —
 *      we check `tokenCan()` on the resolved user.
 *
 *   3. No auth at all → token_missing.
 */
class RequireTokenAbility
{
    /**
     * `token.ability:<ability>,strict` — a real bearer token, or nothing.
     *
     * Without it, branch 2 below accepts any user the request already carries
     * and asks `tokenCan()`. That was written for `Sanctum::actingAs()`, and it
     * is fine on the Starlink module, whose routes only ever see bearer tokens.
     *
     * It is NOT fine on a route that writes account data. A cookie-session
     * request authenticated through Sanctum's stateful guard is also an
     * "already-resolved user", and the `TransientToken` it carries answers
     * `can()` TRUE for every ability — so a signed-in employee would pass a
     * check meant for a workbook, on a route that deliberately has no
     * fresh-2FA gate because a workbook cannot satisfy one.
     *
     * Strict closes that: no bearer token, no entry, whoever you are.
     */
    private const STRICT = 'strict';

    public function handle(Request $request, Closure $next, string $ability, ?string $mode = null): Response
    {
        $strict = $mode === self::STRICT;

        // 1. Real bearer-header path.
        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            $token = PersonalAccessToken::findToken($bearer);
            if (! $token) {
                return $this->json('token_missing', 401);
            }
            if ($token->expires_at !== null && $token->expires_at->isPast()) {
                return $this->json('token_expired', 401);
            }
            $abilities = (array) $token->abilities;
            if (! in_array('*', $abilities, true) && ! in_array($ability, $abilities, true)) {
                return $this->json('token_legacy', 403);
            }

            // Wire up the request so downstream controllers / middleware see
            // the authenticated user without going through auth:sanctum a
            // second time. Attach the access-token model as Sanctum normally
            // does, so downstream code can attribute a named credential without
            // parsing the bearer secret again. We also bump last_used_at.
            /*
             * A token speaks for a live person or for nobody.
             *
             * Disabling a user through the admin page deletes their tokens,
             * but deactivating a Sender or Supervisor identity disables the
             * user without doing so, and nothing here asked. A disabled
             * person's token kept fetching codes and reset links. A token
             * whose owner no longer exists was worse: it continued with no
             * user at all, and the code and reset-link paths skipped their
             * access check when the user was null.
             */
            $tokenable = $token->tokenable;
            if ($tokenable === null) {
                return $this->json('token_missing', 401);
            }
            if (method_exists($tokenable, 'isDisabled') && $tokenable->isDisabled()) {
                return $this->json('account_disabled', 401);
            }
            if (method_exists($tokenable, 'withAccessToken')) {
                $tokenable->withAccessToken($token);
            }
            $request->setUserResolver(fn () => $tokenable);
            $token->forceFill(['last_used_at' => now()])->save();

            return $next($request);
        }

        // 2. Test / acting-as path: Sanctum has already resolved a user
        //    onto the request via a TransientToken. We can ask the user
        //    whether the current token grants the ability.
        //
        //    Skipped entirely in strict mode — see the constant above. A
        //    TransientToken says yes to everything, so on a route that writes,
        //    this branch would admit any signed-in session.
        $user = $request->user();
        if (! $strict && $user !== null && method_exists($user, 'isDisabled') && $user->isDisabled()) {
            return $this->json('account_disabled', 401);
        }
        if (! $strict && $user !== null && method_exists($user, 'tokenCan')) {
            if (! $user->tokenCan($ability) && ! $user->tokenCan('*')) {
                return $this->json('token_legacy', 403);
            }

            return $next($request);
        }

        // 3. Nothing.
        return $this->json('token_missing', 401);
    }

    private function json(string $code, int $status): Response
    {
        $message = match ($code) {
            'token_missing' => __('platform.tokens.token_missing'),
            'token_expired' => __('platform.tokens.token_expired'),
            'token_legacy' => __('platform.tokens.token_legacy'),
            'account_disabled' => __('auth.account_disabled'),
            default => 'Unauthorized.',
        };

        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
