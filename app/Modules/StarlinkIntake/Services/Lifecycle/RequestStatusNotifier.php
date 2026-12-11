<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;

/**
 * Telling the person who filed the request what happened to it.
 *
 * Lifted out of `OperatorBotService` when the Requests page started completing
 * work, because the web had never told anybody anything: an operator marked a
 * request done on the page and the requester's chat stayed silent, while the
 * same action from the bot sent them a message. One definition, reached from
 * both surfaces, is the only way those two can stay the same message.
 *
 * The wording and the reply anchor are exactly what the bot already sent —
 * this moved them, it did not redesign them. The relay copy follows
 * `RequestNoticeRelay`: only into the requester's relay, and only for a
 * request of the Classification that relay belongs to (owner, 2026-10-18).
 */
final readonly class RequestStatusNotifier
{
    public function __construct(
        private IntakeTelegramClient $telegram,
        private IntakeMessageCatalog $messages,
        private RequestNoticeRelay $noticeRelay,
    ) {}

    /** The status changed. Silent for a request with no usable requester chat. */
    public function statusChanged(IntakeSubmission $submission): void
    {
        if (! $this->reachable($submission)) {
            return;
        }

        $this->send($submission, $this->messages->customerStatusUpdated($submission));
    }

    /** A note was written for the requester. Nothing is sent for an empty one. */
    public function noteAdded(IntakeSubmission $submission): void
    {
        if (! $this->reachable($submission) || $submission->note === null || $submission->note === '') {
            return;
        }

        $this->send($submission, $this->messages->customerNoteAdded($submission));
    }

    private function send(IntakeSubmission $submission, string $text): void
    {
        if ($this->telegram->sendMessage((string) $submission->sender_telegram_id, $text, replyToMessageId: $this->anchor($submission))) {
            $this->noticeRelay->mirror($submission, $text);
        }
    }

    private function reachable(IntakeSubmission $submission): bool
    {
        return preg_match('/^\d{1,32}$/', (string) $submission->sender_telegram_id) === 1;
    }

    /**
     * The requester's own confirmation message, when one was recorded — the
     * update threads onto it as a visual reply. Null (historic rows, web
     * filings, lost captures) means a plain send, exactly as before.
     */
    private function anchor(IntakeSubmission $submission): ?int
    {
        $anchor = $submission->confirmation_telegram_message_id;

        return $anchor === null ? null : (int) $anchor;
    }
}
