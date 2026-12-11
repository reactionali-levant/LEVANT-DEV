<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;

/**
 * The structured block, arriving over Telegram.
 *
 * Hooked into the intake bot the way the activation buttons are: an early
 * `handleMessage()` that claims the message or declines it. It claims only text
 * that carries the block markers, so an ordinary chat message is never answered
 * with a parse error and the rest of the bot behaves as before.
 *
 * ## The chat id is never the authority
 *
 * The actor and the room are two different things, and this is the file where
 * confusing them would matter most.
 *
 * In a private chat they happen to be equal, and an earlier version of this
 * took the chat id and resolved *that* to a user. Correct for a DM and quietly
 * catastrophic in a group: a group's chat id is shared by everybody in it, so
 * one member holding the permission would have granted it to the whole room —
 * and the room is a place people are added to.
 *
 * So the actor is always `from.id`, resolved to a platform user who must be
 * active and must hold `accounts.activation-data-entry.manage`. The reply chat
 * is separate and carries no authority at all. The service checks the same
 * thing again on a re-read row.
 *
 * An unknown actor, a disabled account and a user without the permission are
 * refused identically, so the reply cannot be used to learn whether a Telegram
 * id belongs to somebody here.
 *
 * ## Threads
 *
 * The reply goes back to the thread the message came from, and to General when
 * it came from General. Nothing creates a topic and nothing stores a thread id:
 * a persisted one would be a second place for a room's layout to be described,
 * and it would be wrong the first time somebody moved the conversation.
 *
 * ## What the reply says
 *
 * On success, the account number and nothing else. Not the classification, not
 * the entity, not the place: those are the company's operational structure and
 * this channel is a third party's servers. That rule is the same one the intake
 * bot follows, and it is why the confirmation names a number a person already
 * has in front of them rather than the hierarchy behind it.
 */
final readonly class ActivationDataEntryTelegramHandler
{
    public function __construct(
        private StructuredBlockParser $parser,
        private ActivationDataEntryService $service,
        private IntakeTelegramClient $telegram,
    ) {}

    /**
     * @param  string  $actorTelegramId  the human who sent it — `from.id`, never `chat.id`
     * @param  string  $replyChatId  where the answer goes; carries no authority
     * @param  ?int  $threadId  the forum topic it arrived in, or null for General
     * @return bool true when this handler owned the message
     */
    public function handleMessage(
        string $actorTelegramId,
        string $replyChatId,
        string $text,
        ?int $threadId = null,
    ): bool {
        if ($text === '' || ! $this->parser->looksLikeBlock($text)) {
            return false;
        }

        $actor = $this->actorFor($actorTelegramId);
        if ($actor === null) {
            // One answer for an unknown actor, a disabled account and a user
            // without the permission. Telling them apart would confirm that a
            // Telegram id belongs to somebody here.
            $this->telegram->sendMessage($replyChatId, 'غير مصرّح لك بتنفيذ هذا الإجراء.', $threadId);

            return true;
        }

        $result = $this->service->apply($actor, $text);

        $this->telegram->sendMessage($replyChatId, $this->replyFor($result), $threadId);

        return true;
    }

    /**
     * The private-chat shape, where the actor and the chat are the same id.
     *
     * Kept so the DM path reads as what it is rather than passing one value
     * twice at the call site.
     */
    public function handlePrivateMessage(string $chatId, string $text): bool
    {
        return $this->handleMessage($chatId, $chatId, $text);
    }

    /**
     * The platform user behind a chat, or null.
     *
     * Null covers every failing case on purpose — the caller has one branch,
     * and there is no path on which an id alone gets further than this.
     */
    private function actorFor(string $actorTelegramId): ?User
    {
        // A person's Telegram id is positive. A leading `-` is a chat — a group
        // or a channel — and no group is a user, so refusing the shape here
        // means a group id can never be looked up as one even if a caller
        // passes the wrong argument.
        if (preg_match('/^\d{1,32}$/', $actorTelegramId) !== 1) {
            return null;
        }

        $user = User::query()->where('telegram_chat_id', $actorTelegramId)->first();
        if ($user === null || ! $this->service->mayEnterData($user)) {
            return null;
        }

        return $user;
    }

    /**
     * @param  array{status:string, account_number:?string, error:?string}  $result
     */
    private function replyFor(array $result): string
    {
        return match ($result['status']) {
            ActivationDataEntryService::RESULT_COMPLETED => sprintf(
                'تم تحديث الحساب %s بنجاح.',
                (string) $result['account_number'],
            ),
            // Deliberately generic and deliberately not a failure. A resend is
            // the normal way people cope with an uncertain network, and being
            // told "already done" is the useful answer.
            ActivationDataEntryService::RESULT_ALREADY_COMPLETED => 'سبق استكمال بيانات هذا الحساب.',
            // Not a failure either, and not "done": a newer Starlink reading
            // made the item stale, so nothing was written.
            ActivationDataEntryService::RESULT_SUPERSEDED => 'تم تجاوز هذا البند بسبب مزامنة أحدث من Starlink، فلم يُكتب شيء.',
            // One refusal for every reason. An unreadable block, an alias that
            // names nothing, two accounts sharing a number and a device-type
            // mismatch are told apart in the audit trail and not in the chat,
            // where the difference would say what exists.
            default => 'تعذّر استكمال البيانات. تحقّق من الرسالة وأعد الإرسال.',
        };
    }
}
