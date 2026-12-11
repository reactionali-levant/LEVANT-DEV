<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Support\Collection;

/**
 * Who is warned about a near-due stop: whoever is responsible for it NOW.
 *
 * 1. The request's own Operator (`owner_operator_id`), alone, when they may
 *    still be reached and may still act on it.
 * 2. Otherwise the Classification's current active Operators, through
 *    `IntakeRoutingService` — never a relay group, never another
 *    Classification, never every Operator.
 *
 * Asked again for every cycle and never stored on the reminder, so a request
 * handed to another Operator warns the new one next time, and the previous
 * Operator is not kept on it because they received the first warning.
 *
 * ## Reachable means the person's own chat
 *
 * An Operator row is warned only at the chat its Platform User holds now
 * (`users.telegram_chat_id`), the identity the inbound Operator path already
 * insists on. A row left holding a chat its user has since relinked away from
 * is an old phone, and is skipped rather than written to.
 */
final readonly class StopDueReminderRecipients
{
    public function __construct(
        private IntakeRoutingService $routing,
        private IntakeAuthorizationService $authorization,
    ) {}

    /** @return Collection<int,IntakeOperator> */
    public function for(IntakeSubmission $submission): Collection
    {
        $owner = $submission->owner_operator_id === null
            ? null
            : IntakeOperator::query()->with('user')->find($submission->owner_operator_id);
        if ($owner !== null && $this->reachable($owner, $submission)) {
            return collect([$owner]);
        }

        $submission->loadMissing('classification');

        return $this->routing->operatorsFor($submission->classification)
            ->filter(fn (IntakeOperator $operator): bool => $this->reachable($operator, $submission))
            // One message per person and per chat: two rows of one user, or
            // two rows sharing a chat, are one recipient.
            ->unique('id')
            ->unique('user_id')
            ->unique('telegram_id')
            ->values();
    }

    private function reachable(IntakeOperator $operator, IntakeSubmission $submission): bool
    {
        $operator->loadMissing('user');
        $user = $operator->user;
        $chat = (string) $operator->telegram_id;

        return $operator->is_active
            && $user !== null
            && ! $user->isDisabled()
            && preg_match('/^\d{1,32}$/', $chat) === 1
            && (string) $user->telegram_chat_id === $chat
            && $this->authorization->operatorCanManage($operator, $submission);
    }
}
