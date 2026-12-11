<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/platform/intake/my-identity` — what a supervisor's own setup looks
 * like, and what is missing from it.
 *
 * A supervisor whose assignment is broken or whose compatibility record is
 * unlinked can sign in, see empty pages and have no way to tell whether that
 * means "no data" or "your account is not finished". This is the difference,
 * stated to the person who can go and ask for it to be fixed.
 *
 * Safe facts only: whether things are configured, never the things themselves.
 * No TOTP secret, no recovery code, no invitation token, no permission rows.
 * The Telegram chat id is shown to its own owner because they already know it —
 * it is the id they message the bot from — and seeing it is how they confirm
 * the right one is linked.
 */
final class SupervisorIdentityStatusController extends Controller
{
    public function __construct(private readonly UserAssignmentService $assignments) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            return response()->json(['code' => 'permission_denied'], 403);
        }

        $classificationId = $this->assignments->classificationIdFor($user);
        $classification = $classificationId === null
            ? null
            : Classification::query()->find($classificationId);

        $supervisor = IntakePartySupervisor::query()->where('user_id', $user->id)->first();
        $grantCount = UserScopeGrant::query()->where('user_id', $user->id)->count();

        // Each is a reason the workspace will not work, named so it can be
        // fixed rather than guessed at.
        $problems = array_values(array_filter([
            $user->isDisabled() ? 'account_disabled' : null,
            $classificationId === null
                ? ($grantCount === 0 ? 'assignment_missing' : ($grantCount > 1 ? 'assignment_duplicate' : 'assignment_invalid'))
                : null,
            $classification !== null && ! $classification->is_active ? 'classification_inactive' : null,
            $supervisor === null ? 'supervisor_record_unlinked' : null,
            $supervisor !== null && ! $supervisor->is_active ? 'supervisor_record_inactive' : null,
        ]));

        return response()->json([
            'identity' => [
                'account_active' => ! $user->isDisabled(),
                'two_factor_configured' => $user->hasTwoFactorEnrolled(),
                'telegram_linked' => $user->telegram_chat_id !== null,
                // Its owner's own id, which they already know.
                'telegram_chat_id' => $user->telegram_chat_id,
                'classification' => $classification === null ? null : [
                    'id' => $classification->id,
                    'name' => $classification->name,
                    'is_active' => (bool) $classification->is_active,
                ],
                'assignment_valid' => $classificationId !== null,
                'supervisor_record' => $supervisor === null ? null : [
                    'id' => $supervisor->id,
                    'name' => $supervisor->name,
                    'is_active' => (bool) $supervisor->is_active,
                ],
                'supervisor_record_linked' => $supervisor !== null,
                // The one that decides whether approval buttons do anything.
                'can_decide_requests' => $problems === [],
                'problems' => $problems,
            ],
        ]);
    }
}
