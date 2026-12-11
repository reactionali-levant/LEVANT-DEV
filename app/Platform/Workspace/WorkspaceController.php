<?php

declare(strict_types=1);

namespace App\Platform\Workspace;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/platform/workspace` — what this user's platform looks like.
 *
 * Separate from `/me` on purpose. `/me` answers "who is signed in and what is
 * the next auth step", and it is fetched before 2FA is complete; this answers
 * "what may they do", which is only meaningful once they are fully verified.
 * Keeping them apart also keeps the `/me` contract stable for the auth flow
 * that depends on it.
 *
 * Behind `auth` + `2fa.verified`, so a half-authenticated session cannot see
 * the shape of somebody's workspace.
 */
final class WorkspaceController extends Controller
{
    public function __construct(private readonly WorkspaceService $workspaces) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['workspace' => $this->workspaces->for($user)]);
    }
}
