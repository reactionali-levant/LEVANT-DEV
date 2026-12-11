<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * May a message about one request appear in a requester's support relay?
 *
 * ## The rule (owner, 2026-10-18)
 *
 * A requester's support relay is their own Classification's, and it never
 * carries another Classification's request: not while the request is drafted
 * (`IntakeRelayPolicy`) and not afterwards, when its approval, rejection,
 * status, note and completion notices reach the requester. Those notices name
 * the device and, where the destination opted into names, its branch.
 *
 * So a message about a request is mirrored only when the request's
 * Classification is the one the person's relay belongs to NOW — the relay's
 * own live answer from their active Sender row, compared and delivered in one
 * read by `RelayBotService`'s Classification-bound operations. Otherwise it is delivered to them as before and
 * copied nowhere: not into the home relay, not into the destination's — the
 * request reaches its Classification through intake routing, and the person's
 * support chat is not moved there — and no topic is created anywhere.
 *
 * ## What it asks, and what it does not
 *
 * A Classification boundary, not a question about how the request was filed.
 * `submit-anywhere` into another branch of one's own Classification mirrors as
 * any home request does; a request in another Classification filed by any
 * route does not. Nothing here reads the permission, `submission_scope`, the
 * payload, a client field or a stored relay thread: the request's own column
 * against the relay's current Classification. A person who moved Classification
 * since filing is answered for the Classification they are in now, so an old
 * request never follows the chat into an unrelated group.
 *
 * It authorizes nothing. Who may act on a request is decided where it always
 * was; this only decides where a copy of a message may appear.
 */
final readonly class RequestNoticeRelay
{
    public function __construct(private RelayBotService $relay) {}

    /**
     * A bot message about this request — its confirmation, a status answer —
     * mirrored as the bot's messages always are, a missing topic created, but
     * only into the relay of the request's own Classification.
     *
     * The check and the destinations are one read
     * (`RelayBotService::mirrorBotMessageForClassification()`): never a yes
     * asked here and a second resolution there, which is how a Sender moved
     * between the two would receive one Classification's request in another's
     * group.
     */
    public function mirrorBotMessage(string $telegramUserId, IntakeSubmission $submission, string $text): void
    {
        $classificationId = $this->classificationOf($submission);
        if ($classificationId !== null) {
            $this->relay->mirrorBotMessageForClassification($telegramUserId, $text, $classificationId);
        }
    }

    /**
     * Copy a notice the requester has just been sent into their relay, where the
     * rule allows it — only into topics they already have there, under the same
     * single read (`RelayBotService::mirrorNoticeForClassification()`).
     *
     * Called after the requester's own delivery is decided and recorded, and it
     * never throws: a failed copy must not turn a delivered notice into a failed
     * one, which a retry would then send again.
     */
    public function mirror(IntakeSubmission $submission, string $text): void
    {
        $classificationId = $this->classificationOf($submission);
        if ($classificationId === null) {
            return;
        }

        try {
            $this->relay->mirrorNoticeForClassification((string) $submission->sender_telegram_id, $text, $classificationId);
        } catch (Throwable $e) {
            report($e);
            Log::warning('intake.relay.notice_mirror_failed', [
                'submission_id' => $submission->getKey(),
                'exception_class' => $e::class,
            ]);
        }
    }

    /**
     * The only Classification a message about this request may reach: its own
     * column, never the payload or a client's word. None, for a request that
     * has none — such a message is copied nowhere.
     */
    private function classificationOf(IntakeSubmission $submission): ?int
    {
        return $submission->classification_id === null ? null : (int) $submission->classification_id;
    }
}
