<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;

/**
 * Audit vocabulary for the lookup bot.
 *
 * Its own module string and its own action prefix, so lookup activity can be
 * read, filtered and retained separately from the intake bot's — the two share
 * the `audit_events` table but never an action name.
 *
 * Metadata is minimal by design: enough to investigate "who looked up what,
 * when, and what did the system decide", and nothing more. No Telegram payload,
 * no account field values, no permission names, never a token or secret.
 */
final readonly class LookupAudit
{
    public const MODULE = 'telegram-lookup';

    public const ATTEMPT = 'lookup.attempt';

    public const SUCCEEDED = 'lookup.succeeded';

    public const MULTIPLE = 'lookup.multiple_matches';

    public const NOT_FOUND = 'lookup.not_found';

    public const DENIED = 'lookup.denied';

    public const RATE_LIMITED = 'lookup.rate_limited';

    public const SEND_FAILED = 'lookup.send_failed';

    public const DUPLICATE_UPDATE = 'lookup.duplicate_update';

    public const LINK_SET = 'lookup.chat_link.set';

    public const LINK_REMOVED = 'lookup.chat_link.removed';

    public function __construct(private AuditLogger $audit) {}

    /** @param array<string,mixed> $metadata */
    public function success(string $action, ?User $actor, array $metadata = []): void
    {
        $this->audit->success(self::MODULE, $action, $actor, $metadata);
    }

    /** @param array<string,mixed> $metadata */
    public function denied(string $action, ?User $actor, array $metadata = []): void
    {
        $this->audit->denied(self::MODULE, $action, $actor, $metadata);
    }

    /** @param array<string,mixed> $metadata */
    public function error(string $action, ?User $actor, array $metadata = []): void
    {
        $this->audit->error(self::MODULE, $action, $actor, $metadata);
    }

    /**
     * A chat id is a Telegram-side identifier, not a secret, but it is also not
     * something to scatter through logs read by people who have no business
     * correlating employees to chats. Audit rows keep it whole because that is
     * the point of an audit row; log lines get this.
     */
    public static function safeChatId(string $chatId): string
    {
        $length = mb_strlen($chatId);

        return $length <= 4 ? str_repeat('•', $length) : mb_substr($chatId, 0, 2).'…'.mb_substr($chatId, -2);
    }
}
