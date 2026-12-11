<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Matching existing Telegram identity records to platform users — safely.
 *
 * Every compatibility record predates the identity model and knows only a chat
 * id, a label and a classification. The only key that can match one to a person
 * without guessing is `users.telegram_chat_id`: it is unique, an administrator
 * set it deliberately, and it is already the sole identity the lookup bot
 * accepts. Nothing here looks at a label, a display name, an email resemblance,
 * a Telegram username or any transliteration of any of them — a name is chosen
 * by its owner and is not evidence of who somebody is.
 *
 * A match is applied only when every one of these holds:
 *
 *   - the record carries a usable chat id;
 *   - exactly one active user has that chat id;
 *   - that user holds the role the record implies;
 *   - neither side is already linked to something else;
 *   - for a supervisor, the user's classification assignment matches the
 *     record's classification.
 *
 * Anything else is reported as a conflict and left alone. In particular a
 * sender's **entity is never inferred**. A sender row knows its classification;
 * which of that classification's entities was meant is not recorded anywhere,
 * and picking one would invent an authorisation boundary that nobody decided.
 * So a linked sender stays incomplete until somebody assigns the entity
 * explicitly, and the verifier keeps saying so.
 *
 * Read-only unless `apply()` is called.
 */
final readonly class IdentityBackfillService
{
    private const MODULE = 'starlink-intake';

    /** Why a record cannot be matched automatically. Stable strings. */
    public const NO_TELEGRAM_ID = 'no_telegram_id';

    public const NO_MATCHING_USER = 'no_matching_user';

    public const MULTIPLE_MATCHING_USERS = 'multiple_matching_users';

    public const USER_DISABLED = 'user_disabled';

    public const ROLE_MISMATCH = 'role_mismatch';

    public const USER_ALREADY_LINKED = 'user_already_linked';

    public const CLASSIFICATION_MISMATCH = 'classification_mismatch';

    public const ENTITY_UNASSIGNED = 'entity_unassigned';

    public function __construct(
        private AccountScopeResolver $scopes,
        private AuditLogger $audit,
        private SenderEntityAssignmentValidator $entityAssignments,
    ) {}

    /**
     * What the estate looks like right now. Writes nothing.
     *
     * @return array{
     *   senders:array{total:int,linked:int,matchable:list<array<string,mixed>>,conflicts:list<array<string,mixed>>,incomplete:list<array<string,mixed>>},
     *   supervisors:array{total:int,linked:int,matchable:list<array<string,mixed>>,conflicts:list<array<string,mixed>>},
     * }
     */
    public function report(): array
    {
        return [
            'senders' => $this->reportSenders(),
            'supervisors' => $this->reportSupervisors(),
        ];
    }

    /**
     * Link every record the report calls safely matchable.
     *
     * One transaction per record, so a conflict discovered mid-run leaves the
     * records before it linked and the rest untouched. Re-running is a no-op:
     * an already-linked record is not matchable.
     *
     * @return array{senders:int,supervisors:int,skipped:int}
     */
    public function apply(?User $actor = null): array
    {
        $report = $this->report();
        $applied = ['senders' => 0, 'supervisors' => 0, 'skipped' => 0];

        foreach ($report['senders']['matchable'] as $match) {
            $applied[$this->linkSender((int) $match['record_id'], (int) $match['user_id'], $actor) ? 'senders' : 'skipped']++;
        }
        foreach ($report['supervisors']['matchable'] as $match) {
            $applied[$this->linkSupervisor((int) $match['record_id'], (int) $match['user_id'], $actor) ? 'supervisors' : 'skipped']++;
        }

        $this->audit->success(self::MODULE, 'identity.backfill.applied', $actor, [
            'senders_linked' => $applied['senders'],
            'supervisors_linked' => $applied['supervisors'],
            'skipped' => $applied['skipped'],
        ]);

        return $applied;
    }

    // ---- senders ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function reportSenders(): array
    {
        $matchable = [];
        $conflicts = [];
        $incomplete = [];
        $total = 0;
        $linked = 0;

        foreach (IntakeSender::query()->orderBy('id')->cursor() as $sender) {
            $total++;
            if ($sender->user_id !== null) {
                $linked++;
                // Linked but still without the entity nobody can infer.
                if ($sender->entity_id === null) {
                    $incomplete[] = $this->row($sender->id, $sender->is_active, self::ENTITY_UNASSIGNED, [
                        'classification_id' => $sender->classification_id,
                        'user_id' => $sender->user_id,
                    ]);
                }

                continue;
            }

            $outcome = $this->matchUser((string) $sender->telegram_id, User::ROLE_SENDER, fn (User $user): ?string => IntakeSender::query()->where('user_id', $user->id)->exists()
                    ? self::USER_ALREADY_LINKED
                    : null);

            if ($outcome['reason'] !== null) {
                $bucket = $outcome['reason'] === self::NO_MATCHING_USER || $outcome['reason'] === self::NO_TELEGRAM_ID
                    ? 'unmatched' : 'conflict';
                $entry = $this->row($sender->id, $sender->is_active, $outcome['reason'], [
                    'classification_id' => $sender->classification_id,
                ]);
                $bucket === 'conflict' ? $conflicts[] = $entry : $incomplete[] = $entry;

                continue;
            }

            $matchable[] = $this->row($sender->id, $sender->is_active, null, [
                'classification_id' => $sender->classification_id,
                'user_id' => $outcome['user_id'],
                // Stated on every match so nobody reads "matchable" as "done".
                'still_needs' => self::ENTITY_UNASSIGNED,
            ]);
        }

        return compact('total', 'linked', 'matchable', 'conflicts', 'incomplete');
    }

    private function linkSender(int $senderId, int $userId, ?User $actor): bool
    {
        return DB::transaction(function () use ($senderId, $userId, $actor): bool {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            $user = User::query()->lockForUpdate()->find($userId);

            // Re-checked under the lock: the report is a snapshot, and this is
            // the point where a concurrent link would otherwise be overwritten.
            if ($sender === null || $sender->user_id !== null || $user === null
                || $user->isDisabled() || $user->role !== User::ROLE_SENDER
                || $sender->telegram_id !== $user->telegram_chat_id
                || IntakeSender::query()->where('user_id', $user->id)->exists()) {
                return false;
            }

            $sender->forceFill(['user_id' => $user->id])->save();
            if ($sender->entity_id !== null) {
                $set = $this->entityAssignments->validate(
                    [(int) $sender->entity_id],
                    null,
                    $sender->classification_id,
                    true,
                );
                $this->replaceEntityAssignment($user, $set);
            }

            $this->audit->success(self::MODULE, 'sender.user.linked', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $user->id,
                'classification_id' => $sender->classification_id,
                'source' => 'backfill',
            ]);

            return true;
        }, 3);
    }

    // ---- supervisors -----------------------------------------------------------

    /** @return array<string,mixed> */
    private function reportSupervisors(): array
    {
        $matchable = [];
        $conflicts = [];
        $total = 0;
        $linked = 0;

        foreach (IntakePartySupervisor::query()->orderBy('id')->cursor() as $supervisor) {
            $total++;
            if ($supervisor->user_id !== null) {
                $linked++;

                continue;
            }

            $classificationId = $supervisor->classification_id === null ? null : (int) $supervisor->classification_id;
            $outcome = $this->matchUser((string) $supervisor->telegram_id, User::ROLE_CLASSIFICATION_SUPERVISOR, function (User $user) use ($classificationId): ?string {
                if (IntakePartySupervisor::query()->where('user_id', $user->id)->exists()) {
                    return self::USER_ALREADY_LINKED;
                }
                // A supervisor's authority is per classification, so a user
                // assigned elsewhere is not this record's person.
                $grant = UserScopeGrant::query()->where('user_id', $user->id)->first();
                if ($classificationId === null || $grant === null
                    || (int) $grant->classification_id !== $classificationId) {
                    return self::CLASSIFICATION_MISMATCH;
                }

                return null;
            });

            if ($outcome['reason'] !== null) {
                $conflicts[] = $this->row($supervisor->id, $supervisor->is_active, $outcome['reason'], [
                    'classification_id' => $classificationId,
                ]);

                continue;
            }

            $matchable[] = $this->row($supervisor->id, $supervisor->is_active, null, [
                'classification_id' => $classificationId,
                'user_id' => $outcome['user_id'],
            ]);
        }

        return compact('total', 'linked', 'matchable', 'conflicts');
    }

    private function linkSupervisor(int $supervisorId, int $userId, ?User $actor): bool
    {
        return DB::transaction(function () use ($supervisorId, $userId, $actor): bool {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            $user = User::query()->lockForUpdate()->find($userId);

            if ($supervisor === null || $supervisor->user_id !== null || $user === null
                || $user->isDisabled() || $user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR
                || $supervisor->telegram_id !== $user->telegram_chat_id
                || IntakePartySupervisor::query()->where('user_id', $user->id)->exists()) {
                return false;
            }

            $supervisor->forceFill(['user_id' => $user->id])->save();

            $this->audit->success(self::MODULE, 'supervisor.user.linked', $actor, [
                'intake_party_supervisor_id' => $supervisor->id,
                'target_user_id' => $user->id,
                'classification_id' => $supervisor->classification_id,
                'source' => 'backfill',
            ]);

            return true;
        }, 3);
    }

    // ---- shared ------------------------------------------------------------------

    /**
     * The one matching rule: exact chat id, exactly one user, right role.
     *
     * @param  callable(User):?string  $extraChecks
     * @return array{user_id:?int,reason:?string}
     */
    private function matchUser(string $telegramId, string $expectedRole, callable $extraChecks): array
    {
        // The same shape `TelegramLinkService` accepts, so anything that could
        // not be on a user is rejected before the query. In particular the
        // `pending:` placeholder written for an invitee who has no chat yet is
        // not a Telegram id and must never match anybody.
        if ($telegramId === '' || ! preg_match('/^\d{1,32}$/', $telegramId)) {
            return ['user_id' => null, 'reason' => self::NO_TELEGRAM_ID];
        }

        $users = User::query()->where('telegram_chat_id', $telegramId)->get();
        if ($users->isEmpty()) {
            return ['user_id' => null, 'reason' => self::NO_MATCHING_USER];
        }
        // `users.telegram_chat_id` is unique, so this is defence in depth
        // rather than an expected state — and if it ever happens, guessing
        // between them is the one thing that must not occur.
        if ($users->count() > 1) {
            return ['user_id' => null, 'reason' => self::MULTIPLE_MATCHING_USERS];
        }

        $user = $users->first();
        if ($user->isDisabled()) {
            return ['user_id' => null, 'reason' => self::USER_DISABLED];
        }
        if ($user->role !== $expectedRole) {
            return ['user_id' => null, 'reason' => self::ROLE_MISMATCH];
        }

        $extra = $extraChecks($user);

        return ['user_id' => $extra === null ? $user->id : null, 'reason' => $extra];
    }

    /** @param array{entity_ids:list<int>} $set */
    private function replaceEntityAssignment(User $user, array $set): void
    {
        UserScopeGrant::query()->where('user_id', $user->id)->delete();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'entity_id' => $set['entity_ids'][0],
            'granted_at' => now(),
        ])->save();

        $this->scopes->forget($user);
    }

    /**
     * One report line.
     *
     * Ids and a reason, never a name, an email address or a chat id — the
     * report is read by whoever is repairing the estate, and it should not
     * become a directory of people.
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function row(int $recordId, bool $isActive, ?string $reason, array $extra = []): array
    {
        return ['record_id' => $recordId, 'active' => $isActive, 'reason' => $reason] + $extra;
    }
}
