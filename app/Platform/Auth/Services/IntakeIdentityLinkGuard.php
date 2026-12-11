<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A dedicated Intake identity and its Platform User describe one person.
 *
 * An Intake Sender, Classification Supervisor or Operator is a platform user
 * AND a row the bot recognises (`intake_senders`, `intake_party_supervisors`,
 * `intake_operators`). The row's meaning depends on the user holding the
 * matching role, and the row carries a copy of the user's Telegram chat — the
 * address the bot answers it on.
 *
 * ## The chat is the user's, and the rows follow it (2026-10-16)
 *
 * `users.telegram_chat_id` is the person's one personal chat. Changing it on
 * any surface moves every row linked to the user with it, in the same
 * transaction and under the same lock (`followUserChat()`, called only by
 * `TelegramLinkService`). It used to be refused while an active row
 * disagreed, sending the administrator to the identity's own page; the
 * Operator page could only bind its row to the chat the user already held.
 * In production that ended with a relinked user whose Operator row still
 * answered to the old phone, deleted and re-added by hand. There is no
 * second writable copy now: the row's chat is the user's, kept, not decided.
 * A chat another identity already answers to is refused by name
 * (`chatHeldByAnotherIdentity()`), never taken over.
 *
 * The bot reads it the same way: a linked row answers only while its user
 * holds the chat and is not disabled (`answeringTo()` on the models). A row
 * with no user is a compatibility identity from before accounts and answers
 * by its own chat.
 *
 * ## The role is still refused, not followed
 *
 * A role change that would leave an ACTIVE row describing somebody who no
 * longer holds the role it needs is refused, by name (`roleChangeConflict()`):
 * which identity the administrator meant to retire is not something to guess.
 * An inactive row constrains nothing; putting it back on the rota re-checks
 * it (`activationConflict()`, which every reactivation path asks).
 *
 * Read and written by table name: this guard does not depend on a module's
 * models, so the Users page and the link service can call it from Platform.
 */
final class IntakeIdentityLinkGuard
{
    public const ERR_LINKED = 'intake_identity_linked';

    public const SENDER = 'sender';

    public const SUPERVISOR = 'supervisor';

    public const OPERATOR = 'operator';

    /** Each dedicated identity: its table, and the role its user must keep while it is active (null: any). */
    private const IDENTITIES = [
        self::SENDER => ['table' => 'intake_senders', 'role' => User::ROLE_SENDER],
        self::SUPERVISOR => ['table' => 'intake_party_supervisors', 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR],
        self::OPERATOR => ['table' => 'intake_operators', 'role' => null],
    ];

    /** Which active identity giving this user `$role` would break, or null. */
    public function roleChangeConflict(User $user, string $role): ?string
    {
        if ((string) $user->role === $role) {
            return null;
        }

        foreach (self::IDENTITIES as $kind => $identity) {
            if ($identity['role'] !== null && $identity['role'] !== $role && $this->activeRows($identity['table'], $user)->isNotEmpty()) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Which identity kind already answers to `$chatId` for somebody other than
     * this user — another person's row, or a compatibility row with no user —
     * or null. Active or not: a retired row still holds the chat in a unique
     * index, and a compatibility row on it would be a second identity for one
     * phone.
     */
    public function chatHeldByAnotherIdentity(User $user, string $chatId): ?string
    {
        foreach (self::IDENTITIES as $kind => $identity) {
            $held = DB::table($identity['table'])
                ->where('telegram_id', $chatId)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $user->getKey()))
                ->exists();
            if ($held) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Move every row linked to this user onto `$chatId` — or, unlinking, onto
     * the `pending:{user}` placeholder the NOT NULL column holds for "no
     * chat" — and say how many of each kind moved. Active or not: a retired
     * row put back on the rota later must already agree. Runs inside the
     * caller's transaction, under its lock on the user row.
     *
     * @return array<string,int>
     */
    public function followUserChat(User $user, ?string $chatId): array
    {
        $value = $chatId ?? 'pending:'.$user->getKey();

        $moved = [];
        foreach (self::IDENTITIES as $kind => $identity) {
            $moved[$kind] = DB::table($identity['table'])
                ->where('user_id', $user->getKey())
                ->where('telegram_id', '!=', $value)
                ->update(['telegram_id' => $value, 'updated_at' => now()]);
        }

        return $moved;
    }

    /**
     * Why a linked row may not go back on the rota beside this user, or null.
     *
     * An inactive row constrains nothing, which is what lets an administrator
     * change the person generically once the identity is off the rota. Putting
     * it back is therefore where the two sides must agree again — otherwise
     * deactivate, change, reactivate would be the long way round the guard.
     * Every path that reactivates a linked Sender or Supervisor row asks this,
     * and every path that creates, rebinds or reactivates an Operator row.
     *
     * A deleted user is nobody to put on duty: their retired rows keep the
     * `pending:` placeholder, which would otherwise "agree" with a tombstone's
     * empty chat and let a Sender or Supervisor page revive the identity.
     *
     * @param  self::SENDER|self::SUPERVISOR|self::OPERATOR  $kind
     * @return 'user_not_found'|'role_conflict'|'telegram_conflict'|null
     */
    public function activationConflict(string $kind, ?string $rowTelegramId, User $user): ?string
    {
        if ($user->isDeleted()) {
            return 'user_not_found';
        }
        $role = self::IDENTITIES[$kind]['role'];
        if ($role !== null && (string) $user->role !== $role) {
            return 'role_conflict';
        }
        if (self::chatOf($user->telegram_chat_id) !== self::chatOf($rowTelegramId)) {
            return 'telegram_conflict';
        }

        return null;
    }

    /**
     * A chat value as the approval model reads it. The `pending:{user}`
     * placeholder a row carries until it is linked is no chat at all — it is
     * what the NOT NULL column holds instead of null — so it agrees with a
     * user who has none.
     */
    public static function chatOf(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || str_starts_with($value, 'pending:') ? null : $value;
    }

    /** @return Collection<int,object{telegram_id:string}> */
    private function activeRows(string $table, User $user): Collection
    {
        return DB::table($table)
            ->where('user_id', $user->getKey())
            ->where('is_active', true)
            ->get(['telegram_id']);
    }
}
