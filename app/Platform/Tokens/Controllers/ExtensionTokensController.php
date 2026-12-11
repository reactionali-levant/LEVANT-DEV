<?php

declare(strict_types=1);

namespace App\Platform\Tokens\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Token management.
 *
 *  Self-service (any authenticated, 2FA-verified user):
 *    GET    /api/platform/extension-tokens
 *    DELETE /api/platform/extension-tokens/{id}     (fresh-2FA)
 *
 *  Admin scope (admin middleware required):
 *    GET    /api/platform/admin/users/{user}/extension-tokens
 *    DELETE /api/platform/admin/extension-tokens/{id}      (fresh-2FA)
 *
 * The admin variants don't filter by tokenable_id, so an admin can see
 * and revoke any user's tokens. Self-service stays narrow as a defence
 * against a broken admin guard ever leaking private state.
 */
class ExtensionTokensController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    // -- Self-service ---------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $tokens = PersonalAccessToken::where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->orderByDesc('id')
            ->get();

        return $this->shapeList($tokens);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        /** @var PersonalAccessToken|null $token */
        $token = PersonalAccessToken::where('id', $id)
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->first();

        if (!$token) {
            return response()->json([
                'message' => __('platform.tokens.not_found'),
                'code'    => 'token_not_found',
            ], 404);
        }

        $name = $token->name;
        $token->delete();

        $this->audit->success('platform', 'extension.token.revoked', $user, [
            'token_id'   => $id,
            'token_name' => $name,
        ]);

        return response()->json(['ok' => true]);
    }

    // -- Admin scope ----------------------------------------------------------

    public function adminIndexForUser(Request $request, int $userId): JsonResponse
    {
        $target = User::query()->notDeleted()->find($userId);
        if (!$target) {
            return response()->json([
                'message' => __('platform.admin.user_not_found'),
                'code'    => 'user_not_found',
            ], 404);
        }

        $tokens = PersonalAccessToken::where('tokenable_type', $target->getMorphClass())
            ->where('tokenable_id', $target->getKey())
            ->orderByDesc('id')
            ->get();

        return $this->shapeList($tokens);
    }

    public function adminDestroy(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();

        /** @var PersonalAccessToken|null $token */
        $token = PersonalAccessToken::find($id);
        if (!$token) {
            return response()->json([
                'message' => __('platform.tokens.not_found'),
                'code'    => 'token_not_found',
            ], 404);
        }

        $name      = $token->name;
        $ownerId   = $token->tokenable_id;
        $ownerEmail = optional($token->tokenable)->email;
        $token->delete();

        $this->audit->success('platform', 'extension.token.revoked.admin', $actor, [
            'token_id'        => $id,
            'token_name'      => $name,
            'owner_user_id'   => $ownerId,
            'owner_email'     => $ownerEmail,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * @param  iterable<PersonalAccessToken>  $tokens
     */
    private function shapeList(iterable $tokens): JsonResponse
    {
        $rows = [];
        foreach ($tokens as $t) {
            $abilities = (array) $t->abilities;
            $isLegacy  = !in_array(PairingService::TOKEN_ABILITY, $abilities, true)
                && !in_array('*', $abilities, true);
            $isExpired = $t->expires_at !== null && $t->expires_at->isPast();
            $rows[] = [
                'id'           => $t->id,
                'name'         => $t->name,
                'abilities'    => $abilities,
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'expires_at'   => $t->expires_at?->toIso8601String(),
                'created_at'   => $t->created_at?->toIso8601String(),
                'is_legacy'    => $isLegacy,
                'is_expired'   => $isExpired,
            ];
        }
        return response()->json([
            'tokens' => $rows,
            'limit'  => PairingService::MAX_TOKENS_PER_USER,
        ]);
    }
}
