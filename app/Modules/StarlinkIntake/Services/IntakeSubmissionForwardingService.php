<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Enums\ForwardingOutcome;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Support\Facades\Log;

final class IntakeSubmissionForwardingService
{
    public function __construct(
        private readonly IntakeRoutingService $routing,
        private readonly IntakeTelegramClient $telegram,
        private readonly IntakeMessageCatalog $messages,
    ) {}

    /**
     * Post the request to its Classification's group, once.
     *
     * A Classification with no usable group is sent nowhere, and the request is
     * not touched: it stays filed, approved or pending exactly as it was, the
     * Operators are still told directly by their own notifier, and
     * `forwarded_at` stays null because nothing was delivered. Nothing replays
     * it later — a group configured afterwards receives new requests only.
     */
    public function forward(IntakeSubmission $submission): ForwardingOutcome
    {
        $submission->refresh();
        if ($submission->forwarded_at !== null) {
            return ForwardingOutcome::AlreadyForwarded;
        }

        $destination = $this->routing->destinationForSubmission($submission);
        if ($destination === null) {
            // A configuration gap an administrator can close, so it is logged
            // with what they need to find it. The dashboard's health section
            // counts the Classifications in this state.
            Log::warning('intake.forwarding.classification_group_missing', [
                'submission_id' => $submission->id,
                'classification_id' => $submission->classification_id,
                'command' => $submission->command,
            ]);

            return ForwardingOutcome::NoGroup;
        }

        $this->telegram->sendMessage(
            $destination->chatId,
            $this->messages->topicFor($submission, $submission->sender_label, $submission->sender_telegram_id, $submission->sender_username),
            $destination->threadId,
            $this->messages->copyKeyboardFor($submission) ?: null,
        );

        $submission->forwarded_at = now();
        $submission->save();

        return ForwardingOutcome::Forwarded;
    }
}
