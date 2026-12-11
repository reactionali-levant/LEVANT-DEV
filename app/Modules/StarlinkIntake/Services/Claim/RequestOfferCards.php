<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Claim;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRequestOffer;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The «📌 حجز الطلب» cards on Operators' phones: sending them, and retiring
 * them once somebody has claimed the request (owner, 2026-10-22).
 *
 * Every claim card is recorded (`IntakeRequestOffer`) with the chat and the
 * message it was drawn on, so a claim — from Telegram or the web, before or
 * after a restart — can find every other card and take it off the other
 * phones: deleted where Telegram deletes it, otherwise edited into a one-line
 * tombstone with no request details and no buttons. The claimant's own cards
 * become their working card.
 *
 * Presentation only. Nothing here authorises anything: a card that could not
 * be retired is refused when pressed (`RequestClaimService`), and the work
 * buttons ask `operatorMayWork()`.
 */
final readonly class RequestOfferCards
{
    /** What a claim button carries, followed by the submission id. */
    public const CALLBACK_PREFIX = 'cl:';

    public function __construct(
        private IntakeTelegramClient $telegram,
        private IntakeMessageCatalog $messages,
        private OperatorCardKeyboard $keyboards,
        private IntakeRoutingService $routing,
    ) {}

    /** The submission id a claim button carries, or null. */
    public static function submissionIdFrom(string $data): ?int
    {
        return preg_match('/^cl:([1-9][0-9]{0,18})$/', $data, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Offer this unowned request to every Operator who could claim it: active,
     * with a usable user and a chat, serving its Classification.
     *
     * @param  list<int>  $except  Operators already shown it another way
     */
    public function offerToEligible(IntakeSubmission $submission, ?string $lead = null, array $except = []): void
    {
        foreach ($this->eligibleFor($submission) as $operator) {
            if (! in_array((int) $operator->id, $except, true)) {
                $this->offer($operator, $submission, $lead);
            }
        }
    }

    /** Send one Operator the claim card for this request, and record it. */
    public function offer(IntakeOperator $operator, IntakeSubmission $submission, ?string $lead = null): bool
    {
        // Self-gate on a numeric chat, not only in eligibleFor(): a chat-less
        // operator (a `pending:` placeholder — the Hermes service identity, or a
        // human mid-unlink) has no Telegram destination. Every caller filters
        // today, but a future one that offers a specific operator directly must
        // not post a card to a non-chat.
        if (preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) !== 1) {
            return false;
        }

        $text = ($lead === null ? '' : $lead."\n\n").$this->messages->operatorCard($submission);
        $sent = $this->telegram->sendMessageDetailed(
            $operator->telegram_id,
            $text,
            null,
            $this->keyboards->for($submission, $operator),
        );

        if (! $sent->ok) {
            Log::warning('intake.operator_notification.failed', [
                'submission_id' => $submission->id,
                'reference' => $submission->reference,
                'operator_id' => $operator->id,
                'event' => 'claim_offer',
            ]);

            return false;
        }

        $this->record((int) $submission->id, (int) $operator->id, (string) $operator->telegram_id, $sent->messageId);

        return true;
    }

    /**
     * A claim card another sender drew — the near-due warning on an unowned
     * stop carries the same button — recorded so a claim retires it too.
     */
    public function record(int $submissionId, int $operatorId, string $chatId, ?int $messageId): void
    {
        IntakeRequestOffer::create([
            'submission_id' => $submissionId,
            'operator_id' => $operatorId,
            'telegram_chat_id' => $chatId,
            'telegram_message_id' => $messageId,
            'state' => IntakeRequestOffer::STATE_OPEN,
        ]);
    }

    /**
     * After a claim: the claimant's cards become their working card, and every
     * other open card of the request leaves the other phones.
     */
    public function settleAfterClaim(IntakeSubmission $submission, IntakeOperator $claimant): void
    {
        $open = IntakeRequestOffer::query()
            ->where('submission_id', $submission->id)
            ->where('state', IntakeRequestOffer::STATE_OPEN)
            ->get();

        foreach ($open as $offer) {
            if ((int) $offer->operator_id === (int) $claimant->id) {
                if ($offer->telegram_message_id !== null) {
                    $this->telegram->editMessageText(
                        $offer->telegram_chat_id,
                        (int) $offer->telegram_message_id,
                        $this->messages->operatorCard($submission),
                        $this->keyboards->for($submission, $claimant),
                    );
                }
                $offer->forceFill(['state' => IntakeRequestOffer::STATE_CLAIMED])->save();

                continue;
            }

            $this->retire($offer);
        }
    }

    /**
     * The card a losing press came from, or one whose request is no longer
     * claimable: no details, no buttons.
     */
    public function tombstone(string $chatId, ?int $messageId, string $text): void
    {
        if ($messageId === null) {
            return;
        }

        $this->telegram->editMessageText($chatId, $messageId, $text, null);
        IntakeRequestOffer::query()
            ->where('telegram_chat_id', $chatId)
            ->where('telegram_message_id', $messageId)
            ->where('state', IntakeRequestOffer::STATE_OPEN)
            ->update(['state' => IntakeRequestOffer::STATE_RETIRED, 'retired_at' => now()]);
    }

    /** Delete it; failing that, a tombstone; failing that, recorded as such. */
    private function retire(IntakeRequestOffer $offer): void
    {
        $retired = $offer->telegram_message_id === null
            || $this->telegram->deleteMessageDetailed($offer->telegram_chat_id, (int) $offer->telegram_message_id)->ok
            || $this->telegram->editMessageText(
                $offer->telegram_chat_id,
                (int) $offer->telegram_message_id,
                $this->messages->claimTakenByAnother(),
                null,
            )->ok;

        if (! $retired) {
            Log::warning('intake.request_offer.retire_failed', [
                'submission_id' => $offer->submission_id,
                'operator_id' => $offer->operator_id,
            ]);
        }

        $offer->forceFill([
            'state' => $retired ? IntakeRequestOffer::STATE_RETIRED : IntakeRequestOffer::STATE_RETIRE_FAILED,
            'retired_at' => now(),
        ])->save();
    }

    /** @return Collection<int,IntakeOperator> */
    private function eligibleFor(IntakeSubmission $submission): Collection
    {
        $submission->loadMissing('classification');

        return $this->routing->operatorsFor($submission->classification)
            ->filter(fn (IntakeOperator $operator): bool => $operator->user !== null
                && ! $operator->user->isDisabled()
                && preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) === 1)
            ->unique('id')
            ->values();
    }
}
