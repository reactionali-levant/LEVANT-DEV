<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

final readonly class TelegramSendResult
{
    public function __construct(
        public bool $ok,
        public ?int $messageId = null,
        public ?string $errorCode = null,
        public ?string $errorDescription = null,
        public bool $uncertain = false,
    ) {}

    public static function success(?int $messageId = null): self
    {
        return new self(true, $messageId);
    }

    public static function failure(string $errorCode, ?string $errorDescription = null): self
    {
        return new self(false, null, $errorCode, $errorDescription);
    }

    public static function uncertain(string $errorCode = 'transport_uncertain'): self
    {
        return new self(false, null, $errorCode, null, true);
    }
}
