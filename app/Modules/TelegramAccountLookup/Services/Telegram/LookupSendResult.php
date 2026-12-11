<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services\Telegram;

/**
 * Outcome of one outbound Telegram call.
 *
 * `uncertain` is its own state, distinct from failure: the request timed out or
 * the connection dropped, so the message may or may not have been delivered.
 * Callers must not treat that as "safe to resend blindly".
 */
final readonly class LookupSendResult
{
    private function __construct(
        public bool $ok,
        public ?int $messageId = null,
        public ?string $errorCode = null,
        public ?string $errorDescription = null,
        public bool $uncertain = false,
        public int $attempts = 1,
    ) {}

    public static function success(?int $messageId = null, int $attempts = 1): self
    {
        return new self(true, $messageId, attempts: $attempts);
    }

    public static function failure(string $errorCode, ?string $errorDescription = null, int $attempts = 1): self
    {
        return new self(false, null, $errorCode, $errorDescription, attempts: $attempts);
    }

    public static function uncertain(string $errorCode = 'transport_uncertain', int $attempts = 1): self
    {
        return new self(false, null, $errorCode, null, true, $attempts);
    }
}
