<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

/**
 * What a wizard render actually put in front of the sender.
 *
 * `messageId` is the EFFECTIVE message — the wizard message on a successful
 * edit, the fresh replacement when the edit fell back to a send, null when
 * nothing was delivered. It exists so the confirmation anchor a submission
 * stores is the message the requester can see, never a superseded one.
 */
final readonly class WizardRenderResult
{
    public function __construct(
        /** whether the sender can now see this state */
        public bool $visible,
        /** the Telegram message id the state is drawn on, when delivered */
        public ?int $messageId,
    ) {}
}
