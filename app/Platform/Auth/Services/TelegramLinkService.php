<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\TelegramUser;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Owns the binding between a real platform user and a Telegram chat ID.
 *
 * The canonical store is `users.telegram_chat_id` (unique). The legacy
 * `telegram_users` table is kept around so existing forensics still
 * resolves, but every link/unlink mutation here keeps the legacy row in
 * sync until the cleanup migration removes the table.
 *
 * Validation rules:
 *   - chat ID is a non-empty digits-only string up to 32 chars (Telegram
 *     IDs comfortably fit in 18 digits today, 32 is future-proof and
 *     matches the `users.telegram_chat_id` column width).
 *   - chat ID must be globally unique across users (DB unique index is
 *     the ultimate guard — we surface the duplicate as a clean
 *     InvalidArgumentException so controllers don't have to sniff
 *     QueryException codes).
 *   - every Intake Sender, Supervisor and Operator row linked to the user
 *     moves with the chat, in the same transaction under the same lock on
 *     the user row (`IntakeIdentityLinkGuard::followUserChat()`), so no row
 *     is ever left answering to the person's old phone. A chat another
 *     Intake identity already answers to is refused with ERR_CHAT_HELD.
 */
class TelegramLinkService
{
    public const ERR_INVALID    = 'invalid_telegram_id';
    public const ERR_DUPLICATE  = 'telegram_id_taken';

    /** Another person's Intake identity, or a compatibility one, answers to this chat. */
    public const ERR_CHAT_HELD  = 'intake_chat_in_use';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly IntakeIdentityLinkGuard $intakeIdentities,
    ) {}

    public function normalize(string $raw): string
    {
        $id = trim($raw);
        if ($id === '' || !preg_match('/^\d{1,32}$/', $id)) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }
        return $id;
    }

    /**
     * Set (or change) the user's Telegram chat ID. Returns the refreshed user.
     *
     * @throws InvalidArgumentException self::ERR_INVALID | self::ERR_DUPLICATE | self::ERR_CHAT_HELD
     */
    public function link(User $actor, User $target, string $rawChatId): User
    {
        $chatId = $this->normalize($rawChatId);

        // Pre-check duplicate against another user. We still rely on the
        // DB unique index for the actual race-safe guard.
        $owner = User::where('telegram_chat_id', $chatId)->first();
        if ($owner && $owner->id !== $target->id) {
            throw new InvalidArgumentException(self::ERR_DUPLICATE);
        }

        $refusedFor = null;
        $followed = [];
        try {
            DB::transaction(function () use ($target, $chatId, $actor, &$refusedFor, &$followed): void {
                $locked = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
                $refusedFor = $this->intakeIdentities->chatHeldByAnotherIdentity($locked, $chatId);
                if ($refusedFor !== null) {
                    return;
                }

                $followed = $this->intakeIdentities->followUserChat($locked, $chatId);
                $locked->forceFill([
                    'telegram_chat_id'           => $chatId,
                    'telegram_linked_at'         => now(),
                    'telegram_linked_by_user_id' => $actor->id,
                ])->save();

                // Keep the legacy table in sync for now. Active rows for
                // any OTHER user that previously held this chat ID are
                // deactivated to mirror the new uniqueness invariant.
                TelegramUser::where('telegram_id', $chatId)
                    ->where('user_id', '!=', $target->id)
                    ->update(['is_active' => false]);

                TelegramUser::updateOrCreate(
                    ['telegram_id' => $chatId],
                    [
                        'user_id'      => $target->id,
                        'display_name' => $target->name,
                        'is_active'    => true,
                    ],
                );
            });
        } catch (QueryException $e) {
            // 23000 = SQLSTATE integrity constraint violation
            if (str_contains((string) $e->getCode(), '23')) {
                throw new InvalidArgumentException(self::ERR_DUPLICATE);
            }
            throw $e;
        }

        if ($refusedFor !== null) {
            $this->refuse($actor, $target, 'link', $refusedFor);
        }

        $this->audit->success('platform', 'user.telegram.linked', $actor, [
            'target_user_id'   => $target->id,
            'target_email'     => $target->email,
            'telegram_chat_id' => $chatId,
            // How many of the person's Intake rows moved with the chat.
            'intake_identities_followed' => $followed,
        ]);

        return $target->refresh();
    }

    /**
     * Clear the user's Telegram chat ID. No-op if not linked. Every Intake row
     * linked to the user moves to the `pending:` placeholder with it, so none
     * keeps answering to the chat; see link().
     */
    public function unlink(User $actor, User $target): User
    {
        $previous = $target->telegram_chat_id;
        if ($previous === null) {
            return $target;
        }

        $followed = [];
        DB::transaction(function () use ($target, $previous, &$followed): void {
            $locked = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $followed = $this->intakeIdentities->followUserChat($locked, null);

            $locked->forceFill([
                'telegram_chat_id'           => null,
                'telegram_linked_at'         => null,
                'telegram_linked_by_user_id' => null,
            ])->save();

            // Mirror in the legacy table.
            TelegramUser::where('telegram_id', $previous)
                ->where('user_id', $target->id)
                ->delete();
        });

        $this->audit->success('platform', 'user.telegram.unlinked', $actor, [
            'target_user_id'   => $target->id,
            'target_email'     => $target->email,
            'telegram_chat_id' => $previous,
            'intake_identities_followed' => $followed,
        ]);

        return $target->refresh();
    }

    /**
     * Written after the transaction, so a refusal is on record even though
     * nothing else is. Names the identity kind, never the chat.
     */
    private function refuse(User $actor, User $target, string $operation, string $identity): never
    {
        $this->audit->denied('platform', 'user.telegram.change_denied', $actor, [
            'target_user_id' => $target->id,
            'operation'      => $operation,
            'reason'         => self::ERR_CHAT_HELD,
            'identity'       => $identity,
        ]);

        throw new InvalidArgumentException(self::ERR_CHAT_HELD);
    }
}
