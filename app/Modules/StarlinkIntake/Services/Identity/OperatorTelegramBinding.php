<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes an Operator row so that its chat is its user's — the one
 * `users.telegram_chat_id` holds — and never a value of its own.
 *
 * `intake_operators.telegram_id` is a MIRROR of the user's chat, kept because
 * the bot's routing and the row's unique key read it. It is not a second
 * source. The Operator page used to take any `telegram_id` and never compared
 * it with the user, so a row could answer to a chat its person had never
 * linked, or had since left; the fix after that still let the page type the
 * chat and rebind a row to it, which left two writable values for one person
 * (2026-10-17: removed). Now the mirror is written in exactly three ways:
 *
 *  - creating the row copies the user's chat, read under a lock on the user
 *    row — the same lock `TelegramLinkService` takes, so a relink racing a
 *    create cannot slip between the read and the write;
 *  - linking, relinking or unlinking the user moves it
 *    (`IntakeIdentityLinkGuard::followUserChat()`, inside
 *    `TelegramLinkService`);
 *  - deleting the user releases it to the `pending:` placeholder (`release()`).
 *
 * This page never links the user. `users.telegram_chat_id` is also the
 * person's lookup- and mail-bot identity, a wider authority than the Operator
 * keys confer; the chat is linked on the Users page and the row follows it.
 */
final readonly class OperatorTelegramBinding
{
    public const ERR_CONFLICT = 'telegram_conflict';

    /** The selected user has no Telegram linked, so there is no chat to answer as an Operator. */
    public const ERR_USER_UNLINKED = 'intake_operator_user_unlinked';

    public const ERR_EXISTS = 'intake_operator_exists';

    public const ERR_USER_NOT_FOUND = 'user_not_found';

    public function __construct(private IntakeIdentityLinkGuard $identities) {}

    /**
     * @throws InvalidArgumentException self::ERR_USER_NOT_FOUND | self::ERR_EXISTS | self::ERR_USER_UNLINKED
     *                                  | IntakeIdentityLinkGuard's `intake_chat_in_use`
     */
    public function create(int $userId, int $addedByUserId): IntakeOperator
    {
        return DB::transaction(function () use ($userId, $addedByUserId): IntakeOperator {
            // A disabled or deleted person is nobody to put on duty — decided
            // here, under the lock, so one disabled meanwhile is refused too.
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null || $user->isDisabled()) {
                throw new InvalidArgumentException(self::ERR_USER_NOT_FOUND);
            }
            // Under the user's lock: two creates for one person serialise here,
            // and the second is refused by name rather than by the unique index.
            if (IntakeOperator::query()->where('user_id', $user->getKey())->exists()) {
                throw new InvalidArgumentException(self::ERR_EXISTS);
            }
            $chatId = IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id);
            if ($chatId === null) {
                // Never invented and never linked from here: the chat is linked
                // on the Users page first, and this row then copies it.
                throw new InvalidArgumentException(self::ERR_USER_UNLINKED);
            }
            // A compatibility row, or another person's row that drifted onto
            // this chat before the rows followed their user: one phone, two
            // identities. The same refusal the Users page gives for a link.
            if ($this->identities->chatHeldByAnotherIdentity($user, $chatId) !== null) {
                throw new InvalidArgumentException('intake_chat_in_use');
            }

            return IntakeOperator::create([
                'user_id' => $user->getKey(),
                'telegram_id' => $chatId,
                'is_active' => true,
                'added_by_user_id' => $addedByUserId,
            ]);
        });
    }

    /**
     * Take the row off the rota, or put it back. Putting it back is checked
     * against its user — a row that drifted before the rows followed their
     * user (2026-10-16), or a deleted person, does not go back on duty; the
     * repair is relinking the user's chat on the Users page, which moves the
     * row. An inactive row decides nothing, so taking one off is never refused.
     *
     * @throws InvalidArgumentException self::ERR_CONFLICT
     */
    public function setActive(IntakeOperator $operator, bool $active): IntakeOperator
    {
        return DB::transaction(function () use ($operator, $active): IntakeOperator {
            $user = User::query()->whereKey($operator->user_id)->lockForUpdate()->firstOrFail();
            $row = IntakeOperator::query()->whereKey($operator->getKey())->lockForUpdate()->firstOrFail();
            $row->is_active = $active;

            if ($row->is_active && $row->isDirty('is_active')
                && $this->identities->activationConflict(IntakeIdentityLinkGuard::OPERATOR, (string) $row->telegram_id, $user) !== null) {
                throw new InvalidArgumentException(self::ERR_CONFLICT);
            }
            $row->save();

            return $row;
        });
    }

    /**
     * Release the row's chat to the `pending:` placeholder, so the chat is
     * free for somebody else and this row answers to nothing. Only deleting
     * the person does this; the row stays, because its requests name it.
     *
     * Not covered by the deletion's own unlink of the user: that moves the
     * rows only when the user HAS a chat, and a row that drifted onto one
     * before the rows followed their user, beside a user with none, would
     * keep it in the unique index for good.
     */
    public function release(IntakeOperator $operator): IntakeOperator
    {
        return DB::transaction(function () use ($operator): IntakeOperator {
            $row = IntakeOperator::query()->whereKey($operator->getKey())->lockForUpdate()->firstOrFail();
            $row->forceFill(['telegram_id' => 'pending:'.$row->user_id])->save();

            return $row;
        });
    }
}
