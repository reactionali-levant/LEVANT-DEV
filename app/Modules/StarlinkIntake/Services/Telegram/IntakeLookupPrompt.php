<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * A lookup waiting for what it looks up: «استعلام عن جهاز» (and `/device`)
 * waiting for a device number, «الاستعلام عن طلب» waiting for a reference.
 *
 * These used to be conversations. A chat has one conversation row, so asking
 * one of them threw away the request the sender was halfway through, and
 * checking a device in the middle of a fault report lost the report. The owner
 * ruled that reading never destroys a request draft (2026-10-16), so the
 * question lives here instead and the draft keeps its row.
 *
 * It holds which lookup was asked and nothing else: no identifier, no scope,
 * no authority. The answer is authorised when it arrives, from the chat's
 * current identity, exactly as a lookup typed in one message is.
 */
final readonly class IntakeLookupPrompt
{
    public const DEVICE = 'device';

    public const REFERENCE = 'reference';

    public function __construct(
        private Cache $cache,
        private Config $config,
    ) {}

    /** Ask for this lookup, replacing one already asked. */
    public function ask(string $chatId, string $kind): void
    {
        // As long as a conversation would have waited for it.
        $minutes = (int) $this->config->get('starlink_intake.conversation_ttl_minutes', 15);
        $this->cache->put($this->key($chatId), $kind, $minutes * 60);
    }

    public function isOpen(string $chatId): bool
    {
        return $this->cache->has($this->key($chatId));
    }

    /** The lookup this message answers, if one was asked. Closes it. */
    public function take(string $chatId): ?string
    {
        $kind = $this->cache->pull($this->key($chatId));

        return in_array($kind, [self::DEVICE, self::REFERENCE], true) ? $kind : null;
    }

    public function forget(string $chatId): void
    {
        $this->cache->forget($this->key($chatId));
    }

    private function key(string $chatId): string
    {
        return 'starlink-intake.telegram.lookup-prompt.'.$chatId;
    }
}
