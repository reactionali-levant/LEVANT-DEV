<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Approval;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;

/**
 * May this Classification Supervisor decide this request, as it stands NOW?
 *
 * The one answer every approval surface uses — the Telegram card, the
 * Request Center, the legacy approvals API, and New Activation's package
 * approval — so the button a Supervisor is shown and the transaction that
 * runs when they press it can never disagree.
 *
 * ## Nobody approves their own decision
 *
 * The rule is about who decided the CURRENT command, not who filed the row:
 *
 *  - At revision 0 the command is the one the requester chose. A Supervisor
 *    who filed it — by linked platform user or by Telegram chat — may not
 *    approve it. (Their own gated request never needs a card: it commits
 *    through `IntakeApprovalService::settleTrustedOwnRequest()`.)
 *
 *  - At revision N > 0 the command is the one an Operator chose when they
 *    converted the request, and `intake_submission_conversions` holds that
 *    decision at exactly `revision = N` (written in the same transaction
 *    that bumps `command_revision`, unique per submission and revision).
 *    The Supervisor is approving THAT Operator's decision, so a Supervisor
 *    who filed the original may approve it — the owner's rule — and the
 *    converter may not.
 *
 * "A Supervisor who filed the original" means exactly that: the request was
 * filed by this row's own linked platform user, who holds the Supervisor
 * role. A row that merely shares the filer's chat, or a row whose linked user
 * is a Sender (the drift `IntakeIdentityLinkGuard` now prevents), is the
 * requester by the data and gets no exception — otherwise a stale Supervisor
 * row would let a Sender approve their own request once it was converted.
 *
 * Bound to the CURRENT revision only. An older conversion in the history
 * grants nothing: a Supervisor cannot approve their own unchanged request
 * because somebody once converted it, since an unchanged request is
 * revision 0 and has no current conversion at all.
 *
 * Fails closed: a revision with no matching conversion row, a row naming a
 * different command, or a conversion whose author can no longer be
 * identified is refused rather than assumed independent.
 */
final class SupervisorApprovalAuthority
{
    public const LINKED_USER_DISABLED = 'linked_user_disabled';

    public const SUPERVISOR_INACTIVE = 'supervisor_inactive';

    public const CLASSIFICATION_MISMATCH = 'classification_mismatch';

    public const SELF_ORIGINAL_REQUEST = 'self_original_request';

    public const SELF_CONVERSION = 'self_conversion';

    public const CONVERSION_UNVERIFIABLE = 'conversion_unverifiable';

    /** Why this Supervisor may not decide this request now, or null when they may. */
    public function refusal(IntakePartySupervisor $supervisor, IntakeSubmission $submission): ?string
    {
        // First, and separately from the rota flag: a linked identity is only
        // as live as the person behind it.
        if (! $this->linkedUserIsLive($supervisor)) {
            return self::LINKED_USER_DISABLED;
        }
        if (! $supervisor->is_active) {
            return self::SUPERVISOR_INACTIVE;
        }
        if ($submission->classification_id === null
            || $supervisor->classification_id === null
            || (int) $supervisor->classification_id !== (int) $submission->classification_id) {
            return self::CLASSIFICATION_MISMATCH;
        }

        return $this->authorshipRefusal($supervisor, $submission);
    }

    public function allows(IntakePartySupervisor $supervisor, IntakeSubmission $submission): bool
    {
        return $this->refusal($supervisor, $submission) === null;
    }

    /**
     * Was the approval card this press came from drawn for the request as it
     * is now?
     *
     * `command_revision` changes exactly when the request's command does. A
     * press carrying any other revision was drawn for an operation that no
     * longer exists, and deciding it would decide something the Supervisor
     * was never shown.
     */
    public function isCurrentRevision(IntakeSubmission $submission, int $expectedRevision): bool
    {
        return (int) $submission->command_revision === $expectedRevision;
    }

    private function authorshipRefusal(IntakePartySupervisor $supervisor, IntakeSubmission $submission): ?string
    {
        $revision = (int) $submission->command_revision;
        if ($revision === 0) {
            return $this->isOriginalRequester($supervisor, $submission) ? self::SELF_ORIGINAL_REQUEST : null;
        }
        if ($this->isOriginalRequester($supervisor, $submission) && ! $this->filedAsThisSupervisor($supervisor, $submission)) {
            return self::SELF_ORIGINAL_REQUEST;
        }

        $conversion = IntakeSubmissionConversion::query()
            ->where('submission_id', $submission->getKey())
            ->where('revision', $revision)
            ->first();
        if ($conversion === null || (string) $conversion->to_command !== (string) $submission->command) {
            return self::CONVERSION_UNVERIFIABLE;
        }

        $converter = $this->converterIdentity($conversion);
        if ($converter === null) {
            return self::CONVERSION_UNVERIFIABLE;
        }

        return $this->isSamePerson($supervisor, $converter['user_ids'], $converter['telegram_ids'])
            ? self::SELF_CONVERSION
            : null;
    }

    private function isOriginalRequester(IntakePartySupervisor $supervisor, IntakeSubmission $submission): bool
    {
        return ($supervisor->user_id !== null && (int) $submission->created_by_user_id === (int) $supervisor->user_id)
            || (string) $submission->sender_telegram_id === (string) $supervisor->telegram_id;
    }

    /** Filed by this row's own linked user, acting as the Supervisor they are. */
    private function filedAsThisSupervisor(IntakePartySupervisor $supervisor, IntakeSubmission $submission): bool
    {
        if ($supervisor->user_id === null || (int) $submission->created_by_user_id !== (int) $supervisor->user_id) {
            return false;
        }

        return User::query()->whereKey($supervisor->user_id)->value('role') === User::ROLE_CLASSIFICATION_SUPERVISOR;
    }

    /**
     * Everything that identifies the Operator who made the current decision:
     * the platform user recorded on the conversion, and the Operator row's own
     * user and Telegram chat. Null when none of it survives.
     *
     * @return array{user_ids:list<int>,telegram_ids:list<string>}|null
     */
    private function converterIdentity(IntakeSubmissionConversion $conversion): ?array
    {
        $userIds = [];
        $telegramIds = [];

        if ($conversion->converted_by_user_id !== null) {
            $userIds[] = (int) $conversion->converted_by_user_id;
        }

        $operator = $conversion->converted_by_operator_id === null
            ? null
            : IntakeOperator::query()->find($conversion->converted_by_operator_id);
        if ($operator !== null) {
            $userIds[] = (int) $operator->user_id;
            $telegramIds[] = (string) $operator->telegram_id;
        }

        foreach (array_unique($userIds) as $userId) {
            $chat = User::query()->whereKey($userId)->value('telegram_chat_id');
            if ($chat !== null && $chat !== '') {
                $telegramIds[] = (string) $chat;
            }
        }

        if ($userIds === [] && $telegramIds === []) {
            return null;
        }

        return ['user_ids' => array_values(array_unique($userIds)), 'telegram_ids' => array_values(array_unique($telegramIds))];
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<string>  $telegramIds
     */
    private function isSamePerson(IntakePartySupervisor $supervisor, array $userIds, array $telegramIds): bool
    {
        if ($supervisor->user_id !== null && in_array((int) $supervisor->user_id, $userIds, true)) {
            return true;
        }

        $supervisorChats = [(string) $supervisor->telegram_id];
        if ($supervisor->user_id !== null) {
            $linkedChat = User::query()->whereKey($supervisor->user_id)->value('telegram_chat_id');
            if ($linkedChat !== null && $linkedChat !== '') {
                $supervisorChats[] = (string) $linkedChat;
            }
        }

        return array_intersect($supervisorChats, $telegramIds) !== [];
    }

    /**
     * `intake_party_supervisors.is_active` says whether somebody is on the
     * approval rota; it does not say whether they still work here. A row with
     * no linked user has nobody to revoke and is judged on the rota flag
     * alone; a linked row is live only while its user exists and is enabled.
     */
    private function linkedUserIsLive(IntakePartySupervisor $supervisor): bool
    {
        if ($supervisor->user_id === null) {
            return true;
        }

        $user = $supervisor->relationLoaded('user')
            ? $supervisor->getRelation('user')
            : $supervisor->user()->first();

        return $user !== null && ! $user->isDisabled();
    }
}
