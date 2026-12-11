<?php

declare(strict_types=1);

namespace App\Platform\Tokens\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tokens\Services\PairingService;
use App\Platform\Tokens\Services\TooManyTokensException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 *  POST /api/platform/pairing            (auth + 2fa.fresh:15)  → start
 *  POST /api/platform/pairing/exchange   (public, throttled)    → mint token
 *
 * `start` always succeeds for an authenticated user; `exchange` never
 * leaks whether a code matched or simply wasn't found.
 *
 * Audit metadata always includes `ip` and a truncated `ua` (User-Agent) for
 * forensic value. Both fields are sanitised by AuditLogger's deny-list.
 */
class PairingController extends Controller
{
    private const EXCHANGE_ATTEMPTS  = 10;
    private const EXCHANGE_DECAY_SEC = 60 * 5;

    public function __construct(
        private readonly PairingService $pairing,
        private readonly AuditLogger $audit,
    ) {}

    public function start(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $this->pairing->start($user, $data['label'] ?? null);

        $this->audit->success('platform', 'pairing.started', $user, [
            'label'      => $data['label'] ?? null,
            'expires_at' => $result['expires_at']->toIso8601String(),
            'ip'         => $request->ip(),
            'ua'         => $this->shortUserAgent($request),
        ]);

        return response()->json([
            'code'             => $result['code'],
            'expires_at'       => $result['expires_at']->toIso8601String(),
            'expires_in_secs'  => PairingService::TTL_SECONDS,
        ]);
    }

    public function exchange(Request $request): JsonResponse
    {
        // Generic IP-based throttle — we explicitly DON'T key on the
        // submitted code (an attacker could rotate codes to dodge a
        // per-code key). Per-IP keeps the cost of guessing prohibitive.
        $key = 'pairing-exchange|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, self::EXCHANGE_ATTEMPTS)) {
            return response()->json([
                'message' => __('auth.2fa.throttled', ['seconds' => RateLimiter::availableIn($key)]),
                'code'    => 'throttled',
            ], 429);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'min:8', 'max:32'],
            'name' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $token = $this->pairing->exchange(
                plain: $data['code'],
                tokenName: $data['name'] ?? null,
                ip: $request->ip(),
            );
        } catch (TooManyTokensException) {
            $this->audit->denied('platform', 'pairing.failed', actor: null, metadata: [
                'reason' => 'too_many_tokens',
                'ip'     => $request->ip(),
                'ua'     => $this->shortUserAgent($request),
            ]);
            return response()->json([
                'message' => __('platform.tokens.too_many'),
                'code'    => 'too_many_tokens',
                'limit'   => PairingService::MAX_TOKENS_PER_USER,
            ], 422);
        }

        if ($token === null) {
            RateLimiter::hit($key, self::EXCHANGE_DECAY_SEC);
            $this->audit->denied('platform', 'pairing.failed', actor: null, metadata: [
                // Never log the submitted code itself.
                'reason' => 'invalid_or_expired',
                'ip'     => $request->ip(),
                'ua'     => $this->shortUserAgent($request),
            ]);
            return response()->json([
                'message' => __('platform.pairing.invalid'),
                'code'    => 'invalid_pairing_code',
            ], 422);
        }

        // Successful exchange — clear the IP throttle so a legitimate user
        // doing a quick re-pair on a new device isn't penalised.
        RateLimiter::clear($key);

        $this->audit->success('platform', 'pairing.completed', $token->accessToken->tokenable, [
            'token_id'   => $token->accessToken->getKey(),
            'token_name' => $token->accessToken->name,
            'ip'         => $request->ip(),
            'ua'         => $this->shortUserAgent($request),
        ]);

        return response()->json([
            'token'      => $token->plainTextToken,
            'token_id'   => $token->accessToken->getKey(),
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'abilities'  => $token->accessToken->abilities,
            'user'       => [
                'id'    => $token->accessToken->tokenable->id,
                'email' => $token->accessToken->tokenable->email,
                'name'  => $token->accessToken->tokenable->name,
            ],
        ]);
    }

    /**
     * UA truncated to 200 chars and stripped of CR/LF so it never breaks
     * audit JSON or sneaks into a log line as a forged log entry.
     */
    private function shortUserAgent(Request $request): string
    {
        $ua = (string) $request->header('User-Agent', '');
        $ua = preg_replace('/[\r\n\t]+/', ' ', $ua) ?? '';
        return mb_substr(trim($ua), 0, 200);
    }
}
