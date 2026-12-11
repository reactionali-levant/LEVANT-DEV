<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * Which private-chat traffic may be mirrored into a requester's support relay.
 *
 * ## The rule (owner, 2026-10-18)
 *
 * A request draft opened while the requester holds
 * `starlink-intake.requests.submit-anywhere` is mirrored to NO relay group for
 * as long as it exists: not the requester's messages, not the bot's questions,
 * not the refusals that belong to it. The filed request's own confirmation
 * comes after the draft has ended, and follows `RequestNoticeRelay`: into the
 * relay of the request's own Classification, and no other.
 *
 * The relay is the person's general support conversation, and it is copied
 * into the support group of their own Classification. A holder may build a
 * request for any Classification in that chat, and the building is the leak:
 * another Classification's branch codes and names in the questions, its
 * device numbers and reasons in the answers. Nor is the conversation moved to
 * the destination's group — the relay is not the request. The request reaches
 * its Classification through intake routing once it is filed; the person's
 * support chat stays where it was, and one draft does not decide who answers
 * them next.
 *
 * Every draft a holder opens is held, a home one too: when it opens, nobody
 * knows where it will go.
 *
 * ## What it is not
 *
 * Not authorization. The marker is read here and nowhere else, and every
 * destination and every submission still asks `RequestDestinationService`,
 * which reads the grant live. That is also why it is a marker rather than the
 * grant read again: a revocation stops the request at once, but what is typed
 * after it still answers the widened draft, and must not start appearing in
 * the home group.
 *
 * Not a switch on the person. Outside a held draft their relay is unchanged —
 * free-form support, help, the device list and the inquiries mirror as
 * before, and so do those typed in the middle of a held draft: they read, and
 * do not belong to it.
 *
 * ## When an update belongs to a held draft
 *
 * - it opens a request (a type the registry knows, typed or tapped) while the
 *   requester holds the permission — read live, for the platform user the chat
 *   is linked to, never from anything the client sent; or
 * - it continues, cancels or restarts the draft open in the chat, and that
 *   draft is held.
 *
 * Decided before the update is acted on, and kept for the whole update. The
 * relay copy of a message runs before its command does, so `/new` would be
 * mirrored before its draft existed; and the line after a cancel is sent
 * after its draft was closed, when there is no conversation left to ask.
 *
 * A draft opened without the permission and continued while it is held
 * (granted mid-draft) is held from then on: from that update the routing
 * offers the whole estate, and that must not reach the home group either.
 *
 * A restart discards the old draft and opens a new one, and the new one is
 * held only if the permission is held now — nothing is carried over. The
 * restarting update itself still belongs to the old draft when that was held.
 */
final readonly class IntakeRelayPolicy
{
    public function __construct(
        private ConversationService $conversations,
        private CommandRegistry $registry,
        private RequestInitiatorResolver $initiators,
        private PlatformPermissionService $permissions,
    ) {}

    /**
     * @param  bool  $opensRequest  the update starts a request type the registry knows
     * @param  bool  $continuesDraft  the update is for the conversation open in the
     *                                chat: an answer, a wizard button, a cancel
     */
    public function forUpdate(string $chatId, bool $opensRequest, bool $continuesDraft): RelayHold
    {
        $newDraft = $opensRequest && $this->holdsPermission($chatId);

        return new RelayHold(
            update: $newDraft || (($opensRequest || $continuesDraft) && $this->draftHeld($chatId)),
            newDraft: $newDraft,
        );
    }

    private function draftHeld(string $chatId): bool
    {
        $conversation = $this->conversations->current($chatId);
        if ($conversation === null) {
            return false;
        }
        if ($conversation->relay_suppressed) {
            return true;
        }
        if ($this->registry->handlerFor((string) $conversation->command) === null || ! $this->holdsPermission($chatId)) {
            return false;
        }

        $this->conversations->suppressRelay($conversation);

        return true;
    }

    private function holdsPermission(string $chatId): bool
    {
        $identity = $this->initiators->fromTelegramChat($chatId)['identity'];

        return $identity !== null
            && $this->permissions->allows($identity->user, PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE);
    }
}
