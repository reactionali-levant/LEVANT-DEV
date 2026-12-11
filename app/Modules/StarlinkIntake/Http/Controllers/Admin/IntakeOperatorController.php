<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Http\Requests\StoreIntakeOperatorRequest;
use App\Modules\StarlinkIntake\Http\Resources\IntakeOperatorResource;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Modules\StarlinkIntake\Services\Identity\OperatorTelegramBinding;
use App\Modules\StarlinkIntake\Services\OperatorClassificationAssignmentService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 *  GET    /api/platform/admin/intake/operators
 *  GET    /api/platform/admin/intake/operators/eligible-users
 *  POST   /api/platform/admin/intake/operators            (fresh 2FA)
 *  PATCH  /api/platform/admin/intake/operators/{id}       (fresh 2FA)
 *  DELETE /api/platform/admin/intake/operators/{id}       (fresh 2FA)
 *  PUT    /api/platform/admin/intake/operators/{id}/classifications  (fresh 2FA)
 *
 * Operators are internal platform users authorised to manage submissions from
 * the bot. Mounted under (auth + 2fa.verified); writes require 2fa.fresh:15.
 * The `/admin` in the path is history, not authority: every action is decided
 * by `IntakeIdentityManagementAuthorizer` on three named permissions — the
 * record (`starlink-intake.operators.manage`), the Classifications it serves
 * (`starlink-intake.operator-classifications.manage`) and putting the user's
 * chat on duty as an Operator (`starlink-intake.operators.telegram.manage`).
 * `admin` holds all three by role. This binds bot identity — trust-sensitive.
 *
 * An Operator says WHO serves which Classifications, and links the Telegram
 * group their Classifications' Senders' private conversations are relayed into
 * (`relay_chat_id`, `relay_enabled`; restored by the owner on 2026-10-22). A
 * Classification's requests go to its Intake Group. The Operator's own chat is
 * its user's, never typed here (`OperatorTelegramBinding`); a phone change is
 * a relink on the Users page.
 */
final class IntakeOperatorController extends Controller
{
    /** How many people the selector answers with — a selector, not a directory. */
    private const ELIGIBLE_LIMIT = 25;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OperatorClassificationAssignmentService $assignments,
        private readonly IntakeIdentityManagementAuthorizer $authorizer,
        private readonly OperatorTelegramBinding $binding,
        private readonly RequestOwnershipReleaseService $releases,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $this->authorizer->mayView($actor, IntakeIdentityManagementAuthorizer::OPERATOR)) {
            return $this->denied();
        }
        [
            'lifecycle' => $lifecycle,
            'assignment' => $classifications,
            'telegram' => $telegram,
        ] = $this->authorizer->capabilities($actor, IntakeIdentityManagementAuthorizer::OPERATOR);

        return response()->json([
            'operators' => IntakeOperatorResource::collection(
                IntakeOperator::with(['user', 'assignedClassifications'])->orderByDesc('id')->get()
            ),
            /*
             * The branches this screen may offer, served with the screen.
             *
             * Deliberately NOT fetched from the master-data list endpoint:
             * that one is gated on `master-data.classifications.manage`, an
             * EXPLICIT_ONLY key most admins do not hold, so a picker sourced
             * from it would silently render empty for exactly the people this
             * page is for. Same admin stack, same request, one answer.
             *
             * Active only — assigning somebody to a retired branch creates an
             * assignment that authorises nothing, and the service refuses it.
             * And only to somebody who may assign them.
             */
            'available_classifications' => $classifications ? Classification::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Classification $c): array => [
                    'id' => (int) $c->getKey(),
                    'name' => (string) $c->name,
                ])->values()->all() : [],
            // Server-computed; the page renders these and every write is
            // decided again regardless.
            'capabilities' => [
                // Creating one puts its user's chat on duty, so it needs both.
                'can_create' => $lifecycle && $telegram,
                'can_toggle_active' => $lifecycle,
                // Switching an Operator's relay on or off is the record's own
                // lifecycle; naming the group is putting a Telegram chat on
                // duty, so it needs the Telegram authority as well.
                'can_toggle_relay' => $lifecycle,
                'can_edit_relay' => $lifecycle && $telegram,
                'can_delete' => $lifecycle,
                'can_edit_classifications' => $classifications,
            ],
        ]);
    }

    /**
     * The people who could be made an Operator, for the selector.
     *
     * Not `/admin/users`: that is the platform's whole user directory, and
     * holding the Operator keys is not a reason to read it. This answers only a
     * term of two characters or more, only users who are active and not already
     * Operators, at most 25 of them, with the match count so the page can say
     * when there are more and the term should be narrowed. It asks what
     * creating an Operator asks, because that is the only act it serves.
     *
     * `telegram_linked` says whether the person has a chat for the row to
     * copy; one without is listed, not hidden, so the page can say why
     * adding them is refused and where to link it.
     */
    public function eligibleUsers(Request $request): JsonResponse
    {
        if (! $this->authorizer->allows(
            $this->actor($request),
            IntakeIdentityManagementAuthorizer::OPERATOR,
            lifecycle: true,
            telegram: true,
        )) {
            return $this->denied();
        }

        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:120']]);
        // `%` and `_` are characters here, not wildcards — `__` must not match
        // every name. `!` escapes on both drivers (see AccountSearchService).
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['search'])).'%';

        $query = User::query()
            ->whereNull('disabled_at')
            // NOT EXISTS rather than NOT IN: one operator row with a null
            // user_id would make NOT IN match nobody at all.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('intake_operators')->whereColumn('intake_operators.user_id', 'users.id'))
            ->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]));

        return response()->json([
            'users' => (clone $query)
                ->orderBy('name')
                ->limit(self::ELIGIBLE_LIMIT)
                ->get(['id', 'name', 'email', 'telegram_chat_id'])
                ->map(static fn (User $u): array => [
                    'id' => (int) $u->getKey(),
                    'name' => (string) $u->name,
                    'email' => (string) $u->email,
                    'telegram_linked' => IntakeIdentityLinkGuard::chatOf($u->telegram_chat_id) !== null,
                ])->values()->all(),
            'total' => $query->count(),
        ]);
    }

    public function store(StoreIntakeOperatorRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $operator = $this->binding->create((int) $data['user_id'], (int) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return match ($e->getMessage()) {
                OperatorTelegramBinding::ERR_EXISTS => response()->json([
                    'message' => __('platform.intake.operator_exists'),
                    'code' => 'intake_operator_exists',
                ], 422),
                OperatorTelegramBinding::ERR_USER_UNLINKED => response()->json([
                    'message' => __('platform.intake.operator_user_unlinked'),
                    'code' => OperatorTelegramBinding::ERR_USER_UNLINKED,
                ], 409),
                'intake_chat_in_use' => response()->json([
                    'message' => __('platform.admin.intake_chat_in_use'),
                    'code' => 'intake_chat_in_use',
                ], 409),
                // Disabled or deleted: the answer validation gives an id that
                // is nobody — the selector never offers either.
                default => throw ValidationException::withMessages(['user_id' => [__('validation.exists', ['attribute' => 'user id'])]]),
            };
        }

        $this->audit->success('starlink-intake', 'intake.operator.added', $request->user(), [
            'operator_id' => $operator->id,
            'user_id' => $operator->user_id,
        ]);

        return response()->json(['operator' => new IntakeOperatorResource($operator->load('user'))], 201);
    }

    /**
     * The record's own switch — on the rota, or off it — and its relay group.
     *
     * There is no chat of the Operator's own to write here. `telegram_id` used
     * to rebind the row to a typed chat — after a relink on the Users page, or
     * to repair a drifted row — and that made the row a second writable copy of
     * the person's chat. The row follows its user now (`followUserChat()`), and
     * a drifted row is repaired by relinking the user, so a `telegram_id` is
     * refused by name.
     *
     * The relay group is different: it is the group the Operator's
     * Classifications' Senders' conversations are relayed into (owner,
     * 2026-10-22), not the person's chat. Naming or clearing it
     * (`relay_chat_id`) puts a Telegram chat on duty, so it needs the Telegram
     * authority as well as the record's — decided on the key's PRESENCE,
     * before anything is read or validated. Its title and its on/off switch
     * (`relay_chat_title`, `relay_enabled`) are the record's own lifecycle —
     * the split this endpoint had before 2026-10-16.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->authorizer->allows(
            $this->actor($request),
            IntakeIdentityManagementAuthorizer::OPERATOR,
            lifecycle: true,
            telegram: $request->exists('relay_chat_id'),
        )) {
            return $this->denied();
        }

        $operator = IntakeOperator::find($id);
        if (! $operator) {
            return $this->notFound();
        }

        $data = $request->validate([
            'is_active' => ['required_without_all:relay_chat_id,relay_chat_title,relay_enabled', 'boolean'],
            'telegram_id' => ['prohibited'],
            'relay_chat_id' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^-?\d+$/'],
            'relay_chat_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'relay_enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('is_active', $data)) {
            try {
                $operator = $this->binding->setActive($operator, (bool) $data['is_active']);
            } catch (InvalidArgumentException) {
                return $this->telegramConflict();
            }
            // Off the rota: their pending requests are claimable again by the
            // Classification's other Operators (2026-10-22).
            if (! $operator->is_active) {
                $this->releases->release($operator, null, RequestOwnershipReleaseService::REASON_OPERATOR_INACTIVE, $request->user());
            }
        }

        $previousRelay = $operator->relay_chat_id;
        $relay = array_intersect_key($data, array_flip(['relay_chat_id', 'relay_chat_title', 'relay_enabled']));
        if ($relay !== []) {
            if (array_key_exists('relay_chat_id', $relay)) {
                $relay['relay_chat_id'] = $relay['relay_chat_id'] === null ? null : trim($relay['relay_chat_id']);
            }
            $operator->forceFill($relay)->save();
        }

        $this->audit->success('starlink-intake', 'intake.operator.updated', $request->user(), [
            'operator_id' => $operator->id,
            'is_active' => $operator->is_active,
            'relay_enabled' => (bool) $operator->relay_enabled,
            'relay_chat_changed' => $operator->relay_chat_id !== $previousRelay,
        ]);

        return response()->json(['operator' => new IntakeOperatorResource($operator->load('user'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->authorizer->allows($this->actor($request), IntakeIdentityManagementAuthorizer::OPERATOR, lifecycle: true)) {
            return $this->denied();
        }

        $operator = IntakeOperator::find($id);
        if (! $operator) {
            return $this->notFound();
        }
        $userId = $operator->user_id;
        // Released first, so the release is audited and offered rather than
        // left to the owner FK's silent null (2026-10-22).
        $this->releases->release($operator, null, RequestOwnershipReleaseService::REASON_OPERATOR_REMOVED, $request->user());
        // Parties that this operator supervised become unassigned (operator_id
        // nulled by the FK) — admins handle them until reassigned.
        $operator->delete();

        $this->audit->success('starlink-intake', 'intake.operator.removed', $request->user(), [
            'operator_id' => $id,
            'user_id' => $userId,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Replace the whole set of Classifications this operator serves.
     *
     * `PUT` because the body is the complete assignment, not a delta: an
     * administrator looking at the screen is stating what the operator covers,
     * and a POST-per-branch would make "assign five branches" five requests
     * with five chances to stop halfway.
     *
     * Its own permission, `starlink-intake.operator-classifications.manage`,
     * decided in `OperatorClassificationAssignmentService` — not the record's
     * lifecycle key: which branches somebody acts for is hierarchy authority,
     * and managing the record does not confer it. A delegate who is an
     * Operator cannot change their own set (`cannot_self`, audited); an
     * administrator still can. Fresh 2FA, like the sibling
     * writes. The classification page's own attach/detach requires
     * `master-data.classifications.manage` because it is reached from
     * master-data administration; this is intake-bot administration, and both
     * write the same rows.
     */
    public function syncClassifications(Request $request, int $id): JsonResponse
    {
        if (! $this->authorizer->mayManageAssignment($this->actor($request), IntakeIdentityManagementAuthorizer::OPERATOR)) {
            return $this->denied();
        }

        $operator = IntakeOperator::find($id);
        if (! $operator) {
            return $this->notFound();
        }

        $data = $request->validate([
            // `present` and not `sometimes`: an omitted key would be read as
            // "change nothing", and this endpoint's whole contract is that the
            // body IS the resulting set. An empty array is a deliberate
            // revocation of everything and is accepted as one.
            'classification_ids' => ['present', 'array', 'max:200'],
            'classification_ids.*' => ['integer', 'min:1'],
        ]);

        try {
            $this->assignments->sync($this->actor($request), $operator, $data['classification_ids']);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'permission_denied') {
                return $this->denied();
            }
            if ($e->getMessage() === 'cannot_self') {
                return response()->json(['code' => 'cannot_self'], 422);
            }

            return response()->json([
                'message' => __('platform.intake.classification_not_found'),
                'code' => $e->getMessage(),
            ], 404);
        }

        return response()->json([
            'operator' => new IntakeOperatorResource(
                $operator->load(['user', 'assignedClassifications'])
            ),
        ]);
    }

    private function denied(): JsonResponse
    {
        return response()->json(['code' => 'permission_denied'], 403);
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.intake.operator_not_found'),
            'code' => 'intake_operator_not_found',
        ], 404);
    }

    /** Putting a drifted row back on the rota: the code the Sender page answers, with the way out in words. */
    private function telegramConflict(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.intake.operator_telegram_conflict'),
            'code' => OperatorTelegramBinding::ERR_CONFLICT,
        ], 409);
    }
}
