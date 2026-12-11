<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\InviteCollisionGuard;
use App\Platform\Auth\Services\UserRoleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * A sender who exists only to use the Telegram bot.
 *
 * ## Why this is not an invitation
 *
 * Onboarding one sender through the invitation flow costs the operator six
 * manual steps and gives the person a web account they will never sign into.
 * Thirty of them is an afternoon. Worse, an invitation is the wrong shape: it
 * exists to hand somebody a credential they choose, and nobody is choosing
 * anything here.
 *
 * ## What the bot actually needs, read from the code rather than assumed
 *
 * `SenderIdentityResolver::fromTelegramChat()` looks up `users.telegram_chat_id`,
 * then requires: the user is not disabled, the role is `sender`, an ACTIVE
 * `intake_senders` row is linked by `user_id`, and the entity grants resolve
 * through `UserAssignmentService`. It reads neither `password_set_at` nor
 * two-factor enrolment, and neither does anything else on the bot path.
 *
 * So a bot-only sender needs no password ceremony and no TOTP enrolment, and
 * this provisions one without either. That is the whole point of the feature.
 *
 * ## What is deliberately NOT faked
 *
 * `password_set_at` stays null. It means "this person has set a web password",
 * the senders page derives a status from it, and `InviteCollisionGuard` reads
 * it as "established". Stamping it to tidy a column would claim a credential
 * that does not exist and would make a bot-only row look like a finished web
 * account to every one of those readers.
 *
 * The password column still gets a value, because the schema and the auth stack
 * expect a hash. It is random, never returned, never logged, and nobody — including
 * this service — ever knows it. Signing in as one of these accounts means an
 * administrator resetting it deliberately, which is exactly the right amount of
 * friction.
 *
 * The address is synthetic and derived from the numeric Telegram id, never the
 * username: a username is renameable by its owner and would silently detach the
 * account from the human. The invite guard refuses to invite anything inside the
 * configured bot domain, so the synthetic address can never be mistaken for one
 * somebody controls.
 */
final readonly class BotSenderProvisioningService
{
    public const STATUS_READY = 'ready';

    public const STATUS_CREATED = 'created';

    public const STATUS_ALREADY_PRESENT = 'already_present';

    public const STATUS_SCOPE_ADDED = 'scope_added';

    public const STATUS_NEEDS_SCOPE = 'needs_scope';

    public const STATUS_CONFLICT = 'conflict';

    public const STATUS_INVALID = 'invalid';

    public function __construct(
        private UserRoleService $roles,
        private SenderIdentityService $senders,
        private AuditLogger $audit,
    ) {}

    /** The synthetic address for a numeric Telegram id. Deterministic, always. */
    public static function emailFor(string $telegramId): string
    {
        $domain = (string) config('starlink_intake.bot_sender_email_domain');

        return InviteCollisionGuard::normalizeEmail('tg-'.trim($telegramId).'@'.$domain);
    }

    /** Is this address one of ours rather than one somebody controls? */
    public static function isSyntheticAddress(string $email): bool
    {
        $domain = mb_strtolower(trim((string) config('starlink_intake.bot_sender_email_domain')));

        return $domain !== '' && str_ends_with(InviteCollisionGuard::normalizeEmail($email), '@'.$domain);
    }

    /**
     * Decide what one row would do, touching nothing.
     *
     * The dry run and the apply ask the same question through the same method,
     * so what an operator reviews is what actually happens rather than a second
     * implementation that agrees with the first until it does not.
     *
     * @return array{status:string,reason:?string,user_id:?int,sender_id:?int}
     */
    public function inspect(Classification $classification, Entity $entity, string $telegramId, bool $extendScopes): array
    {
        if ($entity->classification_id !== $classification->getKey()) {
            return $this->verdict(self::STATUS_INVALID, 'entity_outside_classification');
        }
        if (! $entity->is_active) {
            return $this->verdict(self::STATUS_INVALID, 'entity_inactive');
        }

        $email = self::emailFor($telegramId);
        $byChat = User::query()->where('telegram_chat_id', $telegramId)->first();
        $byEmail = User::query()->where('email', $email)->first();

        // The two lookups must agree. A synthetic address is a pure function of
        // the id, so disagreement means somebody was edited by hand and this
        // refuses rather than picking one.
        if ($byChat !== null && $byEmail !== null && $byChat->getKey() !== $byEmail->getKey()) {
            return $this->verdict(self::STATUS_CONFLICT, 'telegram_and_email_on_different_users');
        }

        $user = $byChat ?? $byEmail;
        if ($user === null) {
            // A row on the allow-list carrying this chat but no account of ours
            // is somebody else's record; adopting it would be inventing a link.
            $orphan = IntakeSender::query()->where('telegram_id', $telegramId)->first();
            if ($orphan !== null) {
                return $this->verdict(self::STATUS_CONFLICT, 'telegram_id_on_another_sender');
            }

            return $this->verdict(self::STATUS_READY, null);
        }

        if ($user->role !== User::ROLE_SENDER) {
            return $this->verdict(self::STATUS_CONFLICT, 'user_role_conflict', $user->getKey());
        }
        if ($user->telegram_chat_id !== null && (string) $user->telegram_chat_id !== $telegramId) {
            return $this->verdict(self::STATUS_CONFLICT, 'user_bound_to_another_telegram_id', $user->getKey());
        }

        $sender = IntakeSender::query()->where('user_id', $user->getKey())->first();
        $foreign = IntakeSender::query()->where('telegram_id', $telegramId)->first();
        if ($foreign !== null && $sender !== null && $foreign->getKey() !== $sender->getKey()) {
            return $this->verdict(self::STATUS_CONFLICT, 'telegram_id_on_another_sender', $user->getKey());
        }

        $holdsEntity = $this->grantedEntityIds($user)->contains((int) $entity->getKey());
        if ($holdsEntity) {
            return $this->verdict(self::STATUS_ALREADY_PRESENT, null, $user->getKey(), $sender?->getKey());
        }

        // They exist and this branch is new. Widening somebody's access is not
        // something an import decides on its own.
        return $extendScopes
            ? $this->verdict(self::STATUS_SCOPE_ADDED, null, $user->getKey(), $sender?->getKey())
            : $this->verdict(self::STATUS_NEEDS_SCOPE, 'entity_not_granted', $user->getKey(), $sender?->getKey());
    }

    /**
     * Apply one row, or none of it.
     *
     * Everything is inside one transaction and the verdict is recomputed inside
     * it, so a row that became a conflict between the review and the apply is
     * refused rather than half-written. There is no state in which a user
     * exists without its allow-list row, or an allow-list row without its
     * grant.
     *
     * @return array{status:string,reason:?string,user_id:?int,sender_id:?int}
     */
    public function apply(
        User $actor,
        Classification $classification,
        Entity $entity,
        string $telegramId,
        string $displayName,
        bool $extendScopes,
    ): array {
        try {
            return DB::transaction(function () use ($actor, $classification, $entity, $telegramId, $displayName, $extendScopes): array {
                $verdict = $this->inspect($classification, $entity, $telegramId, $extendScopes);
                if (! in_array($verdict['status'], [self::STATUS_READY, self::STATUS_SCOPE_ADDED], true)) {
                    return $verdict;
                }

                $user = $verdict['user_id'] === null
                    ? $this->createBotUser($telegramId, $displayName)
                    : User::query()->lockForUpdate()->findOrFail($verdict['user_id']);

                $sender = $this->ensureSenderRow($user, $classification, $entity, $displayName, $actor);

                // The canonical additive grant. It never deletes another
                // branch, which is why the import uses it rather than any
                // replace-shaped call.
                $this->senders->addEntityAssignment($actor, (int) $sender->getKey(), (int) $entity->getKey());

                $this->audit->success('starlink-intake', 'sender.bot_provisioned', $actor, [
                    'target_user_id' => $user->getKey(),
                    'intake_sender_id' => $sender->getKey(),
                    'entity_id' => $entity->getKey(),
                    'classification_id' => $classification->getKey(),
                    'created' => $verdict['status'] === self::STATUS_READY,
                ]);

                return $this->verdict(
                    $verdict['status'] === self::STATUS_READY ? self::STATUS_CREATED : self::STATUS_SCOPE_ADDED,
                    null,
                    (int) $user->getKey(),
                    (int) $sender->getKey(),
                );
            }, 3);
        } catch (InvalidArgumentException $e) {
            return $this->verdict(self::STATUS_CONFLICT, $e->getMessage());
        } catch (Throwable $e) {
            // A race that the pre-check could not see. The row is whole or gone;
            // the message is not echoed anywhere a client can read it.
            report($e);

            return $this->verdict(self::STATUS_CONFLICT, 'provisioning_failed');
        }
    }

    private function createBotUser(string $telegramId, string $displayName): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $displayName,
            'email' => self::emailFor($telegramId),
            // Unknown to everybody, including this process. The column needs a
            // hash; nobody needs the value, and nothing returns or logs it.
            'password' => Str::password(48),
            'telegram_chat_id' => $telegramId,
            'telegram_linked_at' => now(),
            // Deliberately NOT stamped. See the class docblock: it means the
            // person set a web password, and this person has not.
            'password_set_at' => null,
        ])->save();

        return $this->roles->applyInvitedRole($user->refresh(), User::ROLE_SENDER);
    }

    private function ensureSenderRow(
        User $user,
        Classification $classification,
        Entity $entity,
        string $displayName,
        User $actor,
    ): IntakeSender {
        $sender = IntakeSender::query()->lockForUpdate()->where('user_id', $user->getKey())->first()
            ?? IntakeSender::query()->lockForUpdate()->where('telegram_id', $user->telegram_chat_id)->first()
            ?? new IntakeSender;

        $sender->forceFill([
            'user_id' => $user->getKey(),
            'telegram_id' => (string) $user->telegram_chat_id,
            // The row's own name. Set on creation and never rewritten
            // afterwards: it is an alias an administrator may edit, not a copy
            // of the account name.
            'label' => $sender->label ?? $displayName,
            'classification_id' => $sender->classification_id ?? $classification->getKey(),
            'entity_id' => $sender->entity_id ?? $entity->getKey(),
            'is_active' => true,
            'added_by_user_id' => $sender->added_by_user_id ?? $actor->getKey(),
        ])->save();

        return $sender;
    }

    /** @return Collection<int,int> */
    private function grantedEntityIds(User $user)
    {
        return UserScopeGrant::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('entity_id')
            ->pluck('entity_id')
            ->map(fn ($id): int => (int) $id);
    }

    /** @return array{status:string,reason:?string,user_id:?int,sender_id:?int} */
    private function verdict(string $status, ?string $reason, ?int $userId = null, ?int $senderId = null): array
    {
        return ['status' => $status, 'reason' => $reason, 'user_id' => $userId, 'sender_id' => $senderId];
    }
}
