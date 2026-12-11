<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkHelper\Http\Requests\LatestCodeRequest;
use App\Modules\StarlinkHelper\Services\CodeRequestService;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * POST /api/latest-code
 *
 * Used by the Chrome extension and any future browser/dashboard client.
 * Authentication is enforced by the auth:sanctum middleware on the route;
 * authorization (which accounts a user may query) is enforced inside
 * CodeRequestService.
 */
class CodeController extends Controller
{
    public function __construct(private readonly CodeRequestService $service) {}

    public function latest(LatestCodeRequest $request): JsonResponse
    {
        $user  = $request->user();
        $alias = (string) $request->validated('alias');

        $freshWithin = $request->validated('fresh_within_seconds');
        $freshWithin = $freshWithin === null ? null : (int) $freshWithin;

        try {
            $result = $this->service->handle(
                user: $user,
                aliasOrEmail: $alias,
                source: $this->detectSource($request),
                sourceIdentifier: (string) $request->ip(),
                notBefore: $freshWithin === null ? null : now()->getTimestamp() - $freshWithin,
            );
        } catch (InvalidArgumentException) {
            return response()->json([
                'status'  => 'invalid_input',
                'message' => __('platform.starlink.invalid_alias'),
            ], 422);
        } catch (AuthorizationException) {
            // Distinct status name so the extension can show a precise
            // Arabic message rather than a generic "Auth error" (which the
            // user would otherwise read as an IMAP password problem).
            return response()->json([
                'status'  => 'forbidden_account',
                'success' => false,
                'message' => __('platform.starlink.forbidden_account'),
            ], 403);
        } catch (Throwable $e) {
            Log::error('api.code.controller_error', [
                'user_id' => $user?->id,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => 'service_error',
                'message' => __('platform.errors.generic'),
            ], 500);
        }

        $payload            = $result->toPublicArray();
        $payload['success'] = $result->isSuccess();
        $payload['message'] = $this->publicMessage($result->status);
        // Echoed so a client can tell a window that was applied from one an
        // older server never read: the assist fills a code only on this echo.
        $payload['fresh_within_seconds'] = $freshWithin;

        return response()->json($payload, 200);
    }

    /**
     * Map a result status to a safe, user-facing message. Internal error
     * details never go into this string.
     */
    private function publicMessage(string $status): string
    {
        return match ($status) {
            CodeResult::STATUS_FOUND      => __('platform.starlink.code.found'),
            CodeResult::STATUS_NOT_FOUND  => __('platform.starlink.code.not_found'),
            CodeResult::STATUS_EMPTY      => __('platform.starlink.code.empty'),
            CodeResult::STATUS_AUTH_ERROR => __('platform.starlink.code.auth_error'),
            default                       => __('platform.starlink.code.unavailable'),
        };
    }

    /**
     * Source resolution priority:
     *   1. body `source` (sent by the Chrome extension)
     *   2. `X-Client-Source` header (alternative)
     *   3. fallback: 'api'
     */
    private function detectSource(\Illuminate\Http\Request $request): string
    {
        $hint = strtolower((string) ($request->input('source') ?? $request->header('X-Client-Source', '')));

        return match ($hint) {
            'extension'         => CodeRequestService::SOURCE_EXTENSION,
            'web', 'dashboard'  => CodeRequestService::SOURCE_WEB,
            'telegram'          => CodeRequestService::SOURCE_TELEGRAM,
            default             => CodeRequestService::SOURCE_API,
        };
    }
}
