<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\InviteCollisionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The sender workspace — `المرسلون`.
 *
 * Deliberately not the global users API. A classification supervisor manages
 * the senders in its own branch and nothing else; handing it
 * `/admin/users` to do that would give it every user on the platform, which is
 * a far larger grant than the job needs. So this is a narrow surface: senders
 * only, scoped server-side, with no password hash, TOTP secret, recovery code
 * or invitation token anywhere in a response.
 *
 * **The scope is never a request parameter.** An admin or employee may filter by
 * classification; a supervisor's classification comes from its own assignment
 * and a `classification_id` in the query string is ignored rather than
 * honoured. Everything else — a forged entity, a sender in somebody else's
 * branch — is refused by the service, which re-reads both records. A record
 * outside the actor's scope answers exactly as a record that does not exist,
 * so the API cannot be used to count what is out there.
 *
 * The frontend is not the authority for any of this. It renders the
 * capabilities computed here; the same rules are enforced again on every write.
 */
final class SenderManagementController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'assignment_invalid' => 409,
        'sender_not_found' => 404,
        'invite_not_found' => 404,
        'user_not_found' => 404,
        'entity_not_found' => 404,
        'classification_not_found' => 404,
        'sender_already_linked' => 409,
        'user_already_linked' => 409,
        'role_conflict' => 409,
        'user_role_conflict' => 409,
        'telegram_conflict' => 409,
        // 422 as on the Users page and in the api-contract: one code, one
        // status, whichever page links the chat (FE-10).
        'telegram_id_taken' => 422,
        // The linked user holds another active Intake identity this change
        // would leave disagreeing with it.
        'intake_identity_linked' => 409,
        // Another person's Intake identity answers to the chat.
        'intake_chat_in_use' => 409,
        'sender_not_linked' => 409,
        // Removing a branch the sender does not hold. Not found rather than a
        // conflict: there is nothing there to be in conflict with.
        'assignment_not_found' => 404,
        'active_sender_requires_entity' => 409,
        'entities_must_share_classification' => 422,
        'sender_delete_blocked' => 409,
        // One address is one person. The caller is told which of the two it
        // hit so the page can offer the right next step: extend an existing
        // person's access, or replace a pending invitation on purpose.
        'email_belongs_to_existing_account' => 409,
        'pending_invite_exists' => 409,
        // The selector refuses to answer an unbounded term.
        'search_too_short' => 422,
        // Changing where your own Sender identity acts, or linking yourself.
        'cannot_self' => 422,
    ];

    public function __construct(
        private readonly SenderIdentityService $senders,
        private readonly IntakeIdentityManagementAuthorizer $authorizer,
    ) {}

    // ---- reads --------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        try {
            $bound = $this->senders->viewingClassificationId($this->actor($request));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'entity_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $query = IntakeSender::query()->with(['user', 'entity', 'classification'])->orderBy('id');

        // A supervisor's classification wins over anything in the query string.
        // This is the line that makes cross-scope filtering impossible rather
        // than merely discouraged.
        if ($bound !== null) {
            $query->where('classification_id', $bound);
        } elseif (isset($filters['classification_id'])) {
            $query->where('classification_id', $filters['classification_id']);
        }

        if (isset($filters['entity_id'])) {
            $query->where('entity_id', $filters['entity_id']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null) {
            $query->where('is_active', (bool) $filters['is_active']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term): void {
                $q->where('label', 'like', $term)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('email', 'like', $term));
            });
        }

        $senders = $query->get();
        $pending = $this->pendingInvitations($bound);
        // One query for the whole page rather than one per sender. Every row
        // now carries a list, so the naive version would be N+1 on a screen
        // that used to be a single read.
        $granted = $this->entityGrantsFor($senders->pluck('user_id')->filter()->map(fn ($v): int => (int) $v)->all());
        $invited = $this->pendingInviteEmails(
            $senders->pluck('user.email')->filter()->map(fn ($v): string => (string) $v)->all(),
        );

        return response()->json([
            'senders' => $senders->map(fn (IntakeSender $s): array => $this->shape(
                $s,
                $granted[(int) $s->user_id] ?? [],
                $invited,
            ))->all(),
            'pending_invitations' => $pending,
            'capabilities' => $this->capabilities($request, $bound),
            'scope' => [
                'classification_id' => $bound,
                'is_fixed' => $bound !== null,
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $bound = $this->senders->viewingClassificationId($this->actor($request));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $sender = IntakeSender::query()->with(['user', 'entity', 'classification'])->find($id);
        // Out of scope answers as missing. A supervisor cannot probe ids to
        // learn how many senders another classification has.
        if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
            return $this->fail('sender_not_found');
        }

        return response()->json(['sender' => $this->shape($sender)]);
    }

    public function deletionImpact(Request $request, int $id): JsonResponse
    {
        return $this->attempt(fn (): JsonResponse => response()->json([
            'impact' => $this->senders->deletionImpact($this->actor($request), $id),
        ]));
    }

    /**
     * The classifications and entities this actor may actually invite into.
     *
     * A supervisor gets exactly one classification — its own — so the form has
     * nothing to choose there and the entity list is already narrowed. Sending
     * the whole tree and letting the page filter it would leak the shape of the
     * organisation to somebody who administers one branch of it.
     */
    public function hierarchy(Request $request): JsonResponse
    {
        try {
            $bound = $this->senders->viewingClassificationId($this->actor($request));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $classifications = Classification::query()
            ->where('is_active', true)
            ->when($bound !== null, fn ($q) => $q->whereKey($bound))
            ->orderBy('name')->get(['id', 'name']);

        $entities = Entity::query()
            ->where('is_active', true)
            ->whereIn('classification_id', $classifications->pluck('id'))
            ->orderBy('name')->get(['id', 'name', 'classification_id']);

        return response()->json([
            'classifications' => $classifications->map(fn (Classification $c): array => [
                'id' => $c->id, 'name' => $c->name,
            ])->all(),
            'entities' => $entities->map(fn (Entity $e): array => [
                'id' => $e->id, 'name' => $e->name, 'classification_id' => (int) $e->classification_id,
            ])->all(),
            'is_fixed' => $bound !== null,
        ]);
    }

    // ---- writes --------------------------------------------------------------------

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:120'],
            'entity_ids' => ['required_without:entity_id', 'array', 'min:1', 'max:100'],
            'entity_ids.*' => ['required', 'integer', 'min:1'],
            'entity_id' => ['required_without:entity_ids', 'integer', 'min:1'],
            // Accepted from an admin or employee and checked against the
            // entity; ignored entirely for a supervisor, whose classification
            // comes from its own assignment. A `role` key is not in this list
            // and could not do anything if it were — the service forces it.
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'telegram_chat_id' => ['nullable', 'string', 'max:32'],
            // Explicit, because replacing a pending invitation discards the
            // intent somebody else was going to arrive on.
            'replace_pending' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(function () use ($request, $data): JsonResponse {
            $data['entity_ids'] = $data['entity_ids'] ?? [(int) $data['entity_id']];
            $result = $this->senders->invite($this->actor($request), $data);

            // The raw token goes back to the inviter, once, so they can pass it
            // on. It is never persisted in plaintext, logged or audited.
            return response()->json([
                'invite' => [
                    'id' => $result['invite']->id,
                    'email' => $result['invite']->email,
                    'expires_at' => $result['invite']->expires_at?->toIso8601String(),
                ],
                'accept_url' => url('/invite?t='.$result['token']),
            ], 201);
        });
    }

    /**
     * Add somebody who already has an account, instead of inviting them again.
     *
     * The second door onto the same provisioning: one service call, the same
     * validator, the same additive grant. No invitation is minted and no role is
     * written — a user whose role would have to change is refused by name.
     */
    public function addFromUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'entity_ids' => ['required', 'array', 'min:1', 'max:100'],
            'entity_ids.*' => ['required', 'integer', 'min:1'],
            // As on : honoured for an admin or employee, ignored for
            // a supervisor whose branch comes from its own assignment.
            'classification_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->attempt(function () use ($request, $data): JsonResponse {
            $result = $this->senders->addExistingUser(
                $this->actor($request),
                (int) $data['user_id'],
                array_map('intval', $data['entity_ids']),
                isset($data['classification_id']) ? (int) $data['classification_id'] : null,
            );

            return response()->json([
                'sender' => $this->shape($result['sender']),
                'added_entity_ids' => $result['added_entity_ids'],
                'already_present' => $result['already_present'],
            ]);
        });
    }

    /** The searchable list behind the existing-user selector. */
    public function eligibleUsers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'users' => $this->senders->eligibleUsers($this->actor($request), (string) $data['search']),
        ]));
    }

    public function resendInvite(Request $request, int $inviteId): JsonResponse
    {
        return $this->attempt(function () use ($request, $inviteId): JsonResponse {
            $result = $this->senders->resendInvite($this->actor($request), $inviteId);

            return response()->json([
                'invite' => [
                    'id' => $result['invite']->id,
                    'expires_at' => $result['invite']->expires_at?->toIso8601String(),
                ],
                'accept_url' => url('/invite?t='.$result['token']),
            ]);
        });
    }

    /**
     * Set the sender's branches to exactly this one.
     *
     * Destructive by design and kept for the case that wants it — moving
     * somebody who covers one branch to a different one. It deletes every other
     * grant, so it is the wrong endpoint for adding a second branch; `addEntity`
     * below is that one.
     */
    public function assignEntity(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['entity_id' => ['required', 'integer', 'min:1']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape($this->senders->assignEntity($this->actor($request), $id, (int) $data['entity_id'])),
        ]));
    }

    /**
     * Add one more branch, leaving the ones they already hold.
     *
     * Separate verb rather than a flag on `assignEntity`, because the two
     * differ in what they destroy and a boolean in a payload is the wrong place
     * for that distinction — a client that forgets it silently revokes access
     * instead of granting it.
     */
    public function addEntity(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['entity_id' => ['required', 'integer', 'min:1']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape(
                $this->senders->addEntityAssignment($this->actor($request), $id, (int) $data['entity_id']),
            ),
        ]));
    }

    /**
     * Take one branch away, leaving the rest.
     *
     * Effective on the next Telegram message, not the next deploy: the routing
     * service reads the grants on every one.
     */
    public function removeEntity(Request $request, int $id, int $entityId): JsonResponse
    {
        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape(
                $this->senders->removeEntityAssignment($this->actor($request), $id, $entityId),
            ),
        ]));
    }

    public function syncEntities(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'entity_ids' => ['present', 'array', 'max:100'],
            'entity_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape(
                $this->senders->syncEntityAssignments($this->actor($request), $id, $data['entity_ids']),
            ),
        ]));
    }

    public function linkUser(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape($this->senders->linkExistingUser($this->actor($request), $id, (int) $data['user_id'])),
        ]));
    }

    public function linkTelegram(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['telegram_chat_id' => ['required', 'string', 'max:32']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape($this->senders->linkTelegram($this->actor($request), $id, $data['telegram_chat_id'])),
        ]));
    }

    public function unlinkTelegram(Request $request, int $id): JsonResponse
    {
        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape($this->senders->unlinkTelegram($this->actor($request), $id)),
        ]));
    }

    /**
     * Disable or reactivate without removing historical attribution.
     */
    public function setActive(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'sender' => $this->shape($this->senders->setActive($this->actor($request), $id, (bool) $data['is_active'])),
        ]));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id): JsonResponse {
            $this->senders->hardDelete($this->actor($request), $id);

            return response()->json(['deleted' => true]);
        });
    }

    // ---- shaping ------------------------------------------------------------------------

    /**
     * What a sender looks like to the page.
     *
     * No password hash, no TOTP secret, no recovery code, no invitation token,
     * and none of the global user fields this workspace has no business
     * showing. `has_two_factor` is a boolean about enrolment, not anything
     * derived from the secret.
     *
     * @return array<string,mixed>
     */
    private function shape(IntakeSender $sender, ?array $entities = null, ?array $pendingInvites = null): array
    {
        // Null means "not preloaded", which is the single-record case. An empty
        // array is a real answer — a sender who holds nothing — and the two
        // must not collapse into each other, or a list page would silently
        // re-query for every row it deliberately batched.
        $entities ??= $this->entityGrantsFor(
            $sender->user_id === null ? [] : [(int) $sender->user_id]
        )[(int) $sender->user_id] ?? [];

        $user = $sender->user;
        // Same rule for the invitation lookup: null is "not preloaded", and an
        // empty array is "nobody on this page has one".
        $pendingInvites ??= $this->pendingInviteEmails($user === null ? [] : [(string) $user->email]);
        $hasPendingInvite = $user !== null
            && isset($pendingInvites[InviteCollisionGuard::normalizeEmail((string) $user->email)]);
        $telegramId = (string) $sender->telegram_id;
        // The reserved placeholder is an implementation detail of "no chat
        // yet", not an identifier anybody should see.
        $isPlaceholder = str_starts_with($telegramId, 'pending:');

        return [
            'id' => $sender->id,
            'label' => $sender->label,
            'is_active' => (bool) $sender->is_active,
            'telegram_linked' => ! $isPlaceholder && $telegramId !== '',
            'telegram_id' => $isPlaceholder ? null : $telegramId,
            'classification' => $sender->classification === null ? null : [
                'id' => $sender->classification->id,
                'name' => $sender->classification->name,
            ],
            // The single Entity the row itself names. Kept because the
            // readiness verifier and the older screens still read it, but it is
            // one of the branches below, not the whole answer.
            'entity' => $sender->entity === null ? null : [
                'id' => $sender->entity->id,
                'name' => $sender->entity->name,
            ],
            /*
             * Every branch this sender may file for.
             *
             * The page has to show all of them or an administrator who has just
             * added a second one sees nothing change and adds it again — and
             * cannot tell that a removal took effect either. Read from the
             * grants, which is what the routing service reads, so the screen and
             * the bot cannot disagree about who covers what.
             */
            'entities' => $entities,
            'user' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'is_disabled' => $user->disabled_at !== null,
                'has_password' => $user->password_set_at !== null,
                'has_two_factor' => $user->hasTwoFactorEnrolled(),
                // Stated rather than inferred. `has_password === false` used to
                // be the page's evidence of a pending invitation, which is what
                // made a bot-only sender look invited; the page must never have
                // to derive this again.
                'has_pending_invite' => $hasPendingInvite,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
            ],
            // What still has to happen before this sender can do anything.
            'status' => $this->status($sender, $user, $hasPendingInvite, $entities),
        ];
    }

    /**
     * The Entities each of these users holds a scope grant on.
     *
     * Two queries for any number of senders. Names are joined in rather than
     * looked up per row, and inactive Entities are listed too — a grant on a
     * deactivated branch is a state an administrator has to be able to see and
     * undo, not one to hide until somebody wonders why the bot offers nothing.
     *
     * @param  list<int>  $userIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function entityGrantsFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $grants = UserScopeGrant::query()
            ->whereIn('user_id', $userIds)
            ->whereNotNull('entity_id')
            ->get(['user_id', 'entity_id']);

        $entities = Entity::query()
            ->with('classification:id,name')
            ->whereIn('id', $grants->pluck('entity_id')->unique())
            ->get(['id', 'name', 'is_active', 'classification_id'])
            ->keyBy('id');

        $out = [];
        foreach ($grants as $grant) {
            $entity = $entities->get($grant->entity_id);
            if ($entity === null) {
                continue;
            }
            $out[(int) $grant->user_id][] = [
                'id' => (int) $entity->id,
                'name' => (string) $entity->name,
                'is_active' => (bool) $entity->is_active,
                'classification' => $entity->classification === null ? null : [
                    'id' => (int) $entity->classification->id,
                    'name' => (string) $entity->classification->name,
                ],
            ];
        }

        foreach ($out as $userId => $rows) {
            usort($rows, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            $out[$userId] = $rows;
        }

        return $out;
    }

    /**
     * What still has to happen before this sender can do anything.
     *
     * The rung that used to read `password_set_at === null => 'invited'` is the
     * defect this ladder exists to prevent repeating. A null there means one
     * thing only: nobody has set a web password. It does NOT mean an invitation
     * is outstanding, and for a sender provisioned for the bot it never will —
     * `BotSenderProvisioningService` sends no invitation, by design, because
     * `SenderIdentityResolver` reads neither a password nor a TOTP enrolment.
     * Thirty operational senders were therefore labelled «دعوة مُرسَلة», which
     * described a link that had never been sent and was never coming.
     *
     * So an invitation is now read from the thing that records one — an
     * unaccepted `user_invites` row — and the absence of web access is a state
     * in its own right:
     *
     *  - `bot_only`  operational in Telegram, no web access configured. This
     *    is a finished account, not a stalled one.
     *  - `no_access` no web credential, no invitation coming and no chat bound.
     *    Nothing works, and neither «نشط» nor «دعوة مُرسَلة» would be true.
     *
     * `bot_only` claims the sender can actually file something, so it carries
     * the two conditions the bot itself requires and the earlier rungs have not
     * already established: a bound chat id, and at least one entity grant.
     * Without them this falls to `no_access` rather than promising a green
     * badge for somebody the resolver would refuse.
     *
     * Any unaccepted invitation counts, expired ones included: the pending
     * panel lists those too and offers a resend, so a row that appears there
     * must not read as anything else here.
     *
     * @param  list<array<string,mixed>>  $entities
     */
    private function status(IntakeSender $sender, ?User $user, bool $hasPendingInvite, array $entities): string
    {
        return match (true) {
            $user === null => 'unlinked',
            $user->disabled_at !== null || ! $sender->is_active => 'disabled',
            $sender->entity_id === null => 'awaiting_entity',
            $hasPendingInvite => 'invited',
            $user->password_set_at === null => $user->telegram_chat_id !== null && $entities !== []
                ? 'bot_only'
                : 'no_access',
            ! $user->hasTwoFactorEnrolled() => 'awaiting_two_factor',
            default => 'active',
        };
    }

    /**
     * The addresses among these that have an invitation nobody has accepted.
     *
     * One query for the page. Matched on the normalised address because that is
     * what the invite guard stores, and a case difference between the account
     * and its invitation would otherwise read as "no invitation".
     *
     * @param  list<string>  $emails
     * @return array<string,true>
     */
    private function pendingInviteEmails(array $emails): array
    {
        $normalised = array_values(array_unique(array_map(
            static fn (string $email): string => InviteCollisionGuard::normalizeEmail($email),
            $emails,
        )));
        if ($normalised === []) {
            return [];
        }

        return UserInvite::query()
            ->whereIn('email', $normalised)
            ->whereNull('accepted_at')
            ->pluck('email')
            ->mapWithKeys(fn ($email): array => [InviteCollisionGuard::normalizeEmail((string) $email) => true])
            ->all();
    }

    /**
     * Invitations that have been sent and not yet finished.
     *
     * Scoped the same way the list is, and carrying no token — only who was
     * invited and where they will land.
     *
     * @return list<array<string,mixed>>
     */
    private function pendingInvitations(?int $boundClassificationId): array
    {
        $provisionings = IntakeIdentityProvisioning::query()
            ->with(['invite', 'classification', 'entity'])
            ->where('role', User::ROLE_SENDER)
            ->whereNull('completed_at')
            ->when($boundClassificationId !== null, fn ($q) => $q->where('classification_id', $boundClassificationId))
            ->orderBy('id')
            ->get()
            ->filter(fn (IntakeIdentityProvisioning $p): bool => $p->invite !== null && $p->invite->accepted_at === null);
        $entityIds = $provisionings->flatMap(fn (IntakeIdentityProvisioning $p): array => $p->entity_ids ?: array_filter([$p->entity_id]))
            ->map(fn ($id): int => (int) $id)->unique()->values();
        $entities = Entity::query()->whereIn('id', $entityIds)->get(['id', 'name'])->keyBy('id');

        return $provisionings->map(fn (IntakeIdentityProvisioning $p): array => [
            'invite_id' => $p->user_invite_id,
            'email' => $p->invite->email,
            'name' => $p->invite->name,
            'expires_at' => $p->invite->expires_at?->toIso8601String(),
            'is_expired' => $p->invite->expires_at !== null && $p->invite->expires_at->isPast(),
            'classification' => $p->classification === null ? null : [
                'id' => $p->classification->id, 'name' => $p->classification->name,
            ],
            'entity' => $p->entity === null ? null : [
                'id' => $p->entity->id, 'name' => $p->entity->name,
            ],
            'entities' => collect($p->entity_ids ?: array_filter([$p->entity_id]))
                ->map(fn ($id): ?array => ($entity = $entities->get((int) $id)) === null
                    ? null
                    : ['id' => $entity->id, 'name' => $entity->name])
                ->filter()->values()->all(),
        ])
            ->values()->all();
    }

    /**
     * Server-computed booleans, not permission names.
     *
     * The page renders buttons from these. It never learns which permission
     * key or role produced them, so a changed rule changes the UI without the
     * frontend knowing the rule existed.
     *
     * @return array<string,bool>
     */
    private function capabilities(Request $request, ?int $boundClassificationId): array
    {
        [
            'lifecycle' => $lifecycle,
            'assignment' => $entities,
            'telegram' => $telegram,
        ] = $this->authorizer->capabilities($this->actor($request), IntakeIdentityManagementAuthorizer::SENDER);

        return [
            // An invitation chooses the branches it lands in, so it needs both
            // the lifecycle and the branch authority — `can_link_telegram`
            // below additionally decides whether its chat field is offered.
            'can_invite' => $lifecycle && $entities,
            'can_assign_entity' => $entities,
            // Adding and removing a branch is the same authority as replacing
            // one, not a stronger one: gating the additive, safe operation
            // harder than the destructive one it replaces would be backwards.
            'can_add_entity' => $entities,
            'can_remove_entity' => $entities,
            'can_sync_entities' => $entities,
            // The page was opened, so the person holds one of the two.
            'can_view_details' => $lifecycle || $entities,
            'can_delete' => $lifecycle,
            'can_link_user' => $lifecycle,
            'can_link_telegram' => $telegram,
            'can_unlink_telegram' => $telegram,
            'can_disable' => $lifecycle,
            'can_reactivate' => $lifecycle,
            'can_resend_invite' => $lifecycle,
            // An admin or employee chooses a classification; a supervisor's is
            // decided for it and the form shows it read-only.
            'can_choose_classification' => $lifecycle && $entities && $boundClassificationId === null,
        ];
    }

    // ---- plumbing -------------------------------------------------------------------------

    /** @param  callable():JsonResponse  $work */
    private function attempt(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 422);
    }
}
