<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The minimum an administrator needs to give a classification supervisor a
 * platform identity: invite one, link an existing record to the user it
 * belongs to, and see which records are still unresolved.
 *
 * Deliberately small. The supervisor's own workspace is a later phase; what
 * this covers is the part that blocks everything else — a supervisor who
 * approves activation requests over Telegram but has no platform user cannot
 * be given anything on the web until those two are the same person.
 *
 * Not behind the `admin` middleware any more: the record, its one
 * Classification and its Telegram chat are three named permissions, decided in
 * `SupervisorIdentityService` through `IntakeIdentityManagementAuthorizer`, and
 * `admin` holds all three by role. `senders.manage` — held by employees and
 * supervisors for the sender workflow — reaches none of it, so neither can mint
 * approval authority for a whole classification by holding it.
 *
 * Existing records are linked, never replaced.
 * `intake_submissions.approved_by_supervisor_id` names their primary key.
 */
final class SupervisorIdentityController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'supervisor_not_found' => 404,
        'user_not_found' => 404,
        'classification_not_found' => 404,
        'classification_inactive' => 422,
        'supervisor_already_linked' => 409,
        'user_already_linked' => 409,
        'supervisor_outside_classification' => 409,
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
        'supervisor_classification_missing' => 422,
        'supervisor_not_linked' => 409,
        'invite_not_found' => 404,
        'supervisor_delete_blocked' => 409,
        // Changing where your own Supervisor identity acts, or linking yourself.
        'cannot_self' => 422,
    ];

    public function __construct(
        private readonly SupervisorIdentityService $supervisors,
        private readonly IntakeIdentityManagementAuthorizer $authorizer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'resolved' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->attempt(function () use ($request, $filters): JsonResponse {
            $actor = $this->actor($request);
            $this->supervisors->assertMayView($actor);
            [
                'lifecycle' => $lifecycle,
                'assignment' => $classification,
                'telegram' => $telegram,
            ] = $this->authorizer->capabilities($actor, IntakeIdentityManagementAuthorizer::SUPERVISOR);

            $records = IntakePartySupervisor::query()
                ->with(['user', 'classification'])
                ->when(isset($filters['classification_id']), fn ($q) => $q->where('classification_id', $filters['classification_id']))
                // "Resolved" is the question this page exists to answer: has
                // this Telegram identity been matched to a platform user yet.
                ->when(array_key_exists('resolved', $filters) && $filters['resolved'] !== null,
                    fn ($q) => $filters['resolved'] ? $q->whereNotNull('user_id') : $q->whereNull('user_id'))
                ->when(array_key_exists('is_active', $filters) && $filters['is_active'] !== null,
                    fn ($q) => $q->where('is_active', (bool) $filters['is_active']))
                ->when(! empty($filters['search']), function ($q) use ($filters): void {
                    $term = '%'.$filters['search'].'%';
                    $q->where(fn ($inner) => $inner
                        ->where('name', 'like', $term)
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('email', 'like', $term)));
                })
                ->orderBy('id')->get();

            return response()->json([
                'supervisors' => $records->map(fn (IntakePartySupervisor $s): array => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'is_active' => (bool) $s->is_active,
                    'telegram_id' => str_starts_with((string) $s->telegram_id, 'pending:') ? null : $s->telegram_id,
                    'telegram_linked' => ! str_starts_with((string) $s->telegram_id, 'pending:') && $s->telegram_id !== '',
                    'classification' => $s->classification === null ? null : [
                        'id' => $s->classification->id, 'name' => $s->classification->name,
                    ],
                    'user' => $s->user === null ? null : [
                        'id' => $s->user->id,
                        'name' => $s->user->name,
                        'email' => $s->user->email,
                        'role' => $s->user->role,
                        'is_disabled' => $s->user->disabled_at !== null,
                        'has_two_factor' => $s->user->hasTwoFactorEnrolled(),
                        'last_login_at' => $s->user->last_login_at?->toIso8601String(),
                    ],
                    // The one thing this page exists to show.
                    'is_resolved' => $s->user_id !== null,
                ])->all(),
                'pending_invitations' => $this->pendingInvitations(),
                /*
                 * The branches this screen may offer, served with it — the same
                 * reason as the operators page: the master-data option list is
                 * bounded by the reader's ACCOUNT scope, which says nothing about
                 * who may choose a Supervisor's Classification. Active only, and
                 * only to somebody who may choose one.
                 */
                'available_classifications' => $classification ? $this->activeClassifications() : [],
                // Server-computed from the three authorities; the page renders
                // these and the service decides every write again regardless.
                'capabilities' => [
                    // An invitation chooses the Classification, so it needs both.
                    'can_invite' => $lifecycle && $classification,
                    'can_link_user' => $lifecycle,
                    'can_resend_invite' => $lifecycle,
                    'can_link_telegram' => $telegram,
                    'can_unlink_telegram' => $telegram,
                    'can_disable' => $lifecycle,
                    'can_reactivate' => $lifecycle,
                    'can_edit_classification' => $classification,
                    'can_view_details' => true,
                    'can_delete' => $lifecycle,
                ],
            ]);
        });
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:120'],
            'classification_id' => ['required', 'integer', 'min:1'],
            'telegram_chat_id' => ['nullable', 'string', 'max:32'],
            // An existing compatibility record to adopt rather than duplicate.
            'intake_party_supervisor_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->attempt(function () use ($request, $data): JsonResponse {
            $result = $this->supervisors->invite($this->actor($request), $data);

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

    public function linkUser(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);

        return $this->attempt(function () use ($request, $id, $data): JsonResponse {
            $record = $this->supervisors->linkExistingUser($this->actor($request), $id, (int) $data['user_id']);

            return response()->json([
                'supervisor' => [
                    'id' => $record->id,
                    'user_id' => $record->user_id,
                    'classification_id' => $record->classification_id,
                    'is_resolved' => true,
                ],
            ]);
        });
    }

    public function resendInvite(Request $request, int $inviteId): JsonResponse
    {
        return $this->attempt(function () use ($request, $inviteId): JsonResponse {
            $result = $this->supervisors->resendInvite($this->actor($request), $inviteId);

            return response()->json([
                'invite' => [
                    'id' => $result['invite']->id,
                    'expires_at' => $result['invite']->expires_at?->toIso8601String(),
                ],
                // Shown once, to the inviter. Never listed, logged or audited.
                'accept_url' => url('/invite?t='.$result['token']),
            ]);
        });
    }

    public function linkTelegram(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['telegram_chat_id' => ['required', 'string', 'max:32']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'supervisor' => $this->shapeMutation(
                $this->supervisors->linkTelegram($this->actor($request), $id, $data['telegram_chat_id'])
            ),
        ]));
    }

    public function unlinkTelegram(Request $request, int $id): JsonResponse
    {
        return $this->attempt(fn (): JsonResponse => response()->json([
            'supervisor' => $this->shapeMutation(
                $this->supervisors->unlinkTelegram($this->actor($request), $id)
            ),
        ]));
    }

    public function assignClassification(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['classification_id' => ['required', 'integer', 'min:1']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'supervisor' => $this->shapeMutation(
                $this->supervisors->assignClassification($this->actor($request), $id, (int) $data['classification_id'])
            ),
        ]));
    }

    public function deletionImpact(Request $request, int $id): JsonResponse
    {
        return $this->attempt(fn (): JsonResponse => response()->json([
            'impact' => $this->supervisors->deletionImpact($this->actor($request), $id),
        ]));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id): JsonResponse {
            $this->supervisors->hardDelete($this->actor($request), $id);

            return response()->json(['deleted' => true]);
        });
    }

    /** Deactivate or reactivate. There is deliberately no delete. */
    public function setActive(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'supervisor' => $this->shapeMutation(
                $this->supervisors->setActive($this->actor($request), $id, (bool) $data['is_active'])
            ),
        ]));
    }

    /** @return array<string,mixed> */
    private function shapeMutation(IntakePartySupervisor $supervisor): array
    {
        $telegramId = (string) $supervisor->telegram_id;

        return [
            'id' => $supervisor->id,
            'user_id' => $supervisor->user_id,
            'classification_id' => $supervisor->classification_id,
            'is_active' => (bool) $supervisor->is_active,
            // The reserved placeholder is an implementation detail of "no chat
            // yet", not an identifier anybody should be shown.
            'telegram_id' => str_starts_with($telegramId, 'pending:') ? null : $telegramId,
            'is_resolved' => $supervisor->user_id !== null,
        ];
    }

    /** @return list<array{id:int,name:string}> */
    private function activeClassifications(): array
    {
        return Classification::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Classification $c): array => ['id' => (int) $c->getKey(), 'name' => (string) $c->name])
            ->values()->all();
    }

    /** @return list<array<string,mixed>> */
    private function pendingInvitations(): array
    {
        return IntakeIdentityProvisioning::query()
            ->with(['invite', 'classification'])
            ->where('role', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->whereNull('completed_at')
            ->orderBy('id')->get()
            ->filter(fn (IntakeIdentityProvisioning $p): bool => $p->invite !== null && $p->invite->accepted_at === null)
            ->map(fn (IntakeIdentityProvisioning $p): array => [
                'invite_id' => $p->user_invite_id,
                'email' => $p->invite->email,
                'name' => $p->invite->name,
                'expires_at' => $p->invite->expires_at?->toIso8601String(),
                'classification' => $p->classification === null ? null : [
                    'id' => $p->classification->id, 'name' => $p->classification->name,
                ],
            ])->values()->all();
    }

    /** @param  callable():JsonResponse  $work */
    private function attempt(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (InvalidArgumentException $e) {
            return response()->json(
                ['code' => $e->getMessage()],
                self::ERROR_STATUS[$e->getMessage()] ?? 422,
            );
        }
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
