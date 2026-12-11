<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Telegram;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * A bare `/emails` waiting for its device number.
 *
 * The slash menu sends the command alone — a menu entry cannot carry an
 * argument — so `/emails` tapped from the menu was answered «صيغة غير مقبولة»
 * and the whole command had to be typed by hand. Now the bot asks, and the
 * chat's next plain message is the number.
 *
 * It holds a flag and nothing else: no address, no mailbox, no authority. The
 * answer is authorised exactly as `/emails <number>` is — the chat is resolved
 * to its user again and `canAccessAccount()` runs before any mailbox opens. The
 * flag names the user it was asked for, so a chat relinked to somebody else in
 * between inherits nothing, and it is taken once: whatever the next message
 * is, the question is over.
 *
 * In the cache, not in the intake bot's conversation table: the bots share
 * nothing (CLAUDE.md § 3).
 */
final readonly class RecentMessagesPrompt
{
    /** How long the question stays open. */
    public const TTL_SECONDS = 300;

    public function __construct(private Cache $cache) {}

    public function ask(string $chatId, int $userId): void
    {
        $this->cache->put($this->key($chatId), $userId, self::TTL_SECONDS);
    }

    /** Was the question open, and for this user? Closes it either way. */
    public function take(string $chatId, int $userId): bool
    {
        $askedFor = $this->cache->pull($this->key($chatId));

        return $askedFor !== null && (int) $askedFor === $userId;
    }

    private function key(string $chatId): string
    {
        return 'starlink-helper.telegram.emails-prompt.'.$chatId;
    }
}
