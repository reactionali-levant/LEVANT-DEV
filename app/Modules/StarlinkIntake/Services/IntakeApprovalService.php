<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCardRecipients;
use App\Modules\StarlinkIntake\Services\Approval\SupervisorApprovalAuthority;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Conversion\ConversionApprovalDeliveryService;
use App\Modules\StarlinkIntake\Services\Conversion\ConversionDecisionService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\TrustedOwnRequestPolicy;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class IntakeApprovalService
{
    public function __construct(
        private readonly IntakeSubmissionForwardingService $forwarder,
        private readonly OperatorBotService $operators,
        private readonly IntakeTelegramClient $telegram,
        private readonly IntakeMessageCatalog $messages,
        private readonly AuditLogger $audit,
        private readonly ActivationWorkflowGate $workflowGate,
        private readonly ActivationApprovalService $activationApproval,
        private readonly ActivationOperationalNotifier $operationalNotifier,
        private readonly ActivationDispatchService $activationDispatch,
        private readonly CommandRegistry $registry,
        private readonly RequestInitiatorResolver $initiators,
        private readonly SupervisorApprovalAuthority $authority,
        private readonly ConversionDecisionService $conversionDecisions,
        private readonly ApprovalCardRecipients $recipients,
        private readonly ConversionApprovalDeliveryService $conversionCards,
        private readonly TrustedOwnRequestPolicy $ownRequests,
        private readonly RequestNoticeRelay $noticeRelay,
    ) {}

    /**
     * Is this sender the Classification Supervisor for their own request?
     *
     * The question the gate asks SECOND. `CommandRegistry` decides whether a
     * request type needs approval at all; this decides whether the person who
     * filed it is the person who would have approved it — in which case there
     * is nobody else to route to and the request follows the trusted path.
     *
     * A `requiresApproval(IntakeSender, string)` helper used to sit here and
     * answer both halves at once. It was unreferenced, and it hardcoded
     * `new_activation`, so extending the gate would have left a plausible,
     * wrong answer in the file for the next reader to believe.
     */
    public function senderSupervisor(IntakeSender $sender): ?IntakePartySupervisor
    {
        $sender->loadMissing('party.supervisors');
        $party = $sender->party;
        if ($party === null) {
            return null;
        }

        return $party->supervisors
            ->first(fn (IntakePartySupervisor $supervisor): bool => $supervisor->is_active && $supervisor->telegram_id === $sender->telegram_id);
    }

    public function activeSupervisorByTelegramIdForSubmission(string $telegramId, int $submissionId): ?IntakePartySupervisor
    {
        if ($telegramId === '') {
            return null;
        }

        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null || $submission->classification_id === null) {
            return null;
        }

        return IntakePartySupervisor::query()
            ->where('telegram_id', $telegramId)
            ->where('classification_id', $submission->classification_id)
            ->where('is_active', true)
            ->tap(fn (Builder $q) => ApprovalCardRecipients::scopeToLiveIdentities($q))
            ->first();
    }

    /** @return Collection<int,IntakePartySupervisor> */
    public function supervisorsForSubmission(IntakeSubmission $submission): Collection
    {
        return $this->recipients->candidatesFor($submission);
    }

    /**
     * The re-check inside approve()/reject() runs through here too, so the
     * transaction fails closed as well as the keyboard. The rule itself —
     * including when a Supervisor may approve a request they originally filed
     * — lives in `SupervisorApprovalAuthority`, and only there.
     */
    public function supervisorCanApprove(IntakePartySupervisor $supervisor, IntakeSubmission $submission): bool
    {
        return $this->authority->allows($supervisor, $submission);
    }

    /**
     * Why this Supervisor may not decide this request, audited when they may
     * not. For the surfaces that ask BEFORE the decision — the package
     * keyboard — so a refusal there leaves the same trail a refused press does.
     */
    public function refusalFor(IntakePartySupervisor $supervisor, IntakeSubmission $submission): ?string
    {
        $refusal = $this->authority->refusal($supervisor, $submission);
        if ($refusal !== null) {
            $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
                'submission_id' => $submission->id,
                'supervisor_id' => $supervisor->id,
                'reason' => $refusal,
            ]);
        }

        return $refusal;
    }

    /** Was this card drawn for the request as it is now? See `ApprovalCallback`. */
    public function isCurrentRevision(IntakeSubmission $submission, int $expectedRevision): bool
    {
        return $this->authority->isCurrentRevision($submission, $expectedRevision);
    }

    /**
     * A press from a chat that resolves to no live Supervisor row for the
     * request's Classification. It used to leave no trail at all, which made
     * «ليس ضمن نطاق إشرافك» impossible to explain after the fact: the chat id
     * that pressed is the one fact an investigation needs.
     */
    public function recordUnresolvedApprover(string $telegramId, int $submissionId): void
    {
        $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
            'submission_id' => $submissionId,
            'telegram_id' => $telegramId,
            'reason' => 'supervisor_not_found',
        ]);
    }

    public function requestApproval(IntakeSubmission $submission): void
    {
        /*
         * A conversion's card is a durable obligation, planned inside the
         * conversion transaction and retried until it lands
         * (`ConversionApprovalDeliveryService`). Sending it here as well
         * would put two cards on one Supervisor's phone.
         */
        $conversion = $submission->pendingConversion();
        if ($conversion !== null) {
            $this->conversionCards->deliverFor($conversion);

            return;
        }

        $candidates = $this->recipients->candidatesFor($submission);
        // A card is sent only to somebody the transaction behind its buttons
        // would accept (`ApprovalCardRecipients::eligibleFor`).
        $supervisors = $this->recipients->eligibleFor($submission);
        $withheld = $candidates->count() - $supervisors->count();

        if ($supervisors->isEmpty()) {
            Log::warning('intake.approval.no_supervisors', [
                'submission_id' => $submission->id,
                'classification_id' => $submission->classification_id,
                'withheld' => $withheld,
            ]);
            $this->audit->error('starlink-intake', 'intake.submission.approval_requested', null, [
                'submission_id' => $submission->id,
                'classification_id' => $submission->classification_id,
                'supervisors' => 0,
                'withheld' => $withheld,
            ]);

            return;
        }

        foreach ($supervisors as $supervisor) {
            $this->telegram->sendMessage(
                $supervisor->telegram_id,
                $this->messages->approvalRequestCard($submission),
                null,
                ApprovalCallback::keyboard($submission),
            );
        }

        $this->audit->success('starlink-intake', 'intake.submission.approval_requested', null, [
            'submission_id' => $submission->id,
            'classification_id' => $submission->classification_id,
            'supervisors' => $supervisors->count(),
            'withheld' => $withheld,
        ]);
    }

    /**
     * An approval that names no package: a New Activation filed with a
     * commercial selection is approved as `commercial` — the plan it was filed
     * with — and every other request as it is. The web surfaces decided this
     * themselves, for any command, so a dynamic Plan Change carrying a
     * selection was sent as a package approval and refused (2026-10-31
     * review); the rule lives here once.
     */
    public function approveAsFiled(IntakePartySupervisor $supervisor, int $submissionId, int $expectedRevision): ApprovalResult
    {
        $submission = IntakeSubmission::find($submissionId);
        $filedCommercial = $submission !== null
            && $this->registry->approvalSelectsPackage((string) $submission->command)
            && ! ActivationPackage::Commercial->contradicts($submission->payload);

        return $filedCommercial
            ? $this->approveWithPackage($supervisor, $submissionId, ActivationPackage::Commercial->value, $expectedRevision)
            : $this->approve($supervisor, $submissionId, $expectedRevision);
    }

    public function approveWithPackage(IntakePartySupervisor $supervisor, int $submissionId, string $package, int $expectedRevision): ApprovalResult
    {
        $activationPackage = ActivationPackage::tryFrom($package);
        if ($activationPackage === null) {
            return ApprovalResult::denied(IntakeSubmission::find($submissionId));
        }

        // Only a request whose approval IS a package choice may be approved
        // with one: handing a stop to the activation workflow would try to
        // activate a device somebody asked to stop. Read without a lock
        // because the answer cannot move — New Activation is never a
        // conversion source or target.
        $submission = IntakeSubmission::find($submissionId);
        if ($submission !== null && ! $this->registry->approvalSelectsPackage((string) $submission->command)) {
            return ApprovalResult::packageNotAccepted($submission);
        }

        if ($this->workflowGate->enabled()) {
            $result = $this->activationApproval->approve($supervisor, $submissionId, $activationPackage, $expectedRevision);
            $this->sendOperationalAlert($result);
            if ($result->activationJob !== null) {
                $this->activationDispatch->dispatch($result->activationJob);
            }
            $this->afterApproval($result);

            return $result;
        }

        return $this->approve($supervisor, $submissionId, $expectedRevision, $package);
    }

    public function approveTrustedWithPackage(User $actor, int $submissionId, string $package, int $expectedRevision): ApprovalResult
    {
        $activationPackage = ActivationPackage::tryFrom($package);
        if ($activationPackage === null || ! $this->workflowGate->enabled()) {
            return ApprovalResult::denied(IntakeSubmission::find($submissionId));
        }

        $result = $this->activationApproval->approveTrusted($actor, $submissionId, $activationPackage, $expectedRevision);
        $this->sendOperationalAlert($result);
        if ($result->activationJob !== null) {
            $this->activationDispatch->dispatch($result->activationJob);
        }
        $this->afterApproval($result);

        return $result;
    }

    /**
     * A trusted initiator approving their OWN gated request, with no package.
     *
     * The non-activation half of a rule that already existed. A Classification
     * Supervisor filing a stop for their own branch has nobody above them to
     * ask, exactly as they have nobody to ask for a New Activation — and the
     * existing answer there is `ActivationApprovalService::approveTrusted()`,
     * which commits the request attributed to the actor and deliberately does
     * NOT fabricate a self-approval row. `approved_by_supervisor_id` stays
     * null, because "this person approved it" and "this person did not need
     * approving" are different facts and the audit row says which.
     *
     * That method is activation-only by construction: it refuses a submission
     * whose `command` is not `new_activation`, allocates a serial and takes a
     * package. This is the same authorisation with none of the workflow, for
     * the three types whose approval is the whole action.
     *
     * The authority is re-derived inside the lock from the canonical user, not
     * taken from the callback: a supervisor demoted between filing and pressing
     * must not still be trusted, and the Telegram id that pressed the button
     * proves nothing about the row.
     */
    public function approveTrustedDirect(User $actor, int $submissionId): ApprovalResult
    {
        $result = DB::transaction(function () use ($actor, $submissionId): ApprovalResult {
            $canonical = User::query()->lockForUpdate()->find($actor->getKey());
            $submission = IntakeSubmission::whereKey($submissionId)->lockForUpdate()->first();

            if ($submission === null) {
                return ApprovalResult::notFound();
            }

            $identity = $canonical === null ? null : $this->initiators->fromUser($canonical)['identity'];

            $allowed = $canonical !== null
                && ! $canonical->isDisabled()
                && $identity !== null
                // Trusted, their own request, and inside the scope they hold by
                // assignment — filed elsewhere by the submit-anywhere
                // exception, it is that Classification's Supervisor's to decide.
                && $this->ownRequests->settles($identity, $submission)
                // Gated, and not the package flow — that one commits through
                // the activation workflow and must not be reachable from here.
                && $this->registry->requiresSupervisorApproval((string) $submission->command)
                && ! $this->registry->approvalSelectsPackage((string) $submission->command);

            if (! $allowed) {
                $this->audit->denied('starlink-intake', 'intake.submission.trusted_approval_denied', $canonical, [
                    'submission_id' => $submissionId,
                    'command' => $submission->command,
                ]);

                return ApprovalResult::denied($submission);
            }

            if ($submission->approval_status !== IntakeSubmission::APPROVAL_PENDING) {
                return ApprovalResult::alreadyHandled($submission);
            }

            $submission->approval_status = IntakeSubmission::APPROVAL_APPROVED;
            $submission->approved_at = now();
            $submission->save();

            $this->audit->success('starlink-intake', 'intake.submission.approved', $canonical, [
                'submission_id' => $submission->id,
                'command' => $submission->command,
                'approval_route' => 'trusted_'.$identity->initiatorType,
            ]);

            return ApprovalResult::approved($submission);
        }, 3);

        $this->afterApproval($result);

        return $result;
    }

    /**
     * A trusted initiator's own gated request, whichever surface filed it.
     *
     * The bot and the web used to disagree here: the bot committed a
     * Supervisor's or Operator's own stop through `approveTrustedDirect()`,
     * while the web sent the same request to the approval rota — where a
     * Supervisor received a card for their own request that could only refuse
     * them, and an Operator's request waited on somebody else's approval. One
     * method now, so the two cannot drift apart again.
     *
     * Only a DENIAL falls back to the rota: a trusted identity revoked between
     * filing and here is exactly what a Supervisor exists to catch. A request
     * somebody else already decided, or one that no longer exists, has nobody
     * left to ask.
     */
    public function settleTrustedOwnRequest(User $actor, IntakeSubmission $submission): ApprovalResult
    {
        $result = $this->approveTrustedDirect($actor, (int) $submission->getKey());

        if ($result->status === 'denied') {
            Log::warning('intake.approval.trusted_direct_refused', [
                'submission_id' => $submission->getKey(),
                'command' => $submission->command,
                'status' => $result->status,
            ]);

            $this->requestApproval($submission->refresh());
        }

        return $result;
    }

    /**
     * @param  int  $expectedRevision  the `command_revision` the card or page
     *                                 showed. Required: an approval that does
     *                                 not say which version of the request it
     *                                 approves can approve one nobody saw.
     */
    public function approve(IntakePartySupervisor $supervisor, int $submissionId, int $expectedRevision, ?string $legacyPackage = null): ApprovalResult
    {
        $result = DB::transaction(function () use ($supervisor, $submissionId, $expectedRevision, $legacyPackage): ApprovalResult {
            $submission = IntakeSubmission::whereKey($submissionId)->lockForUpdate()->first();
            if ($submission === null) {
                return ApprovalResult::notFound();
            }
            if (! $this->authority->isCurrentRevision($submission, $expectedRevision)) {
                return $this->staleDecision($supervisor, $submission, $expectedRevision);
            }
            $refusal = $this->authority->refusal($supervisor, $submission);
            if ($refusal !== null) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'reason' => $refusal,
                ]);

                return ApprovalResult::denied($submission);
            }
            // A request no longer pending — finished by an administrator while
            // this card was live — has nothing left to approve or reject.
            if ($submission->approval_status !== IntakeSubmission::APPROVAL_PENDING
                || $submission->status !== IntakeSubmission::STATUS_PENDING) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_already_handled', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'approval_status' => $submission->approval_status,
                    'status' => $submission->status,
                ]);

                return ApprovalResult::alreadyHandled($submission);
            }

            /*
             * New Activation is approved by choosing its package, and with the
             * activation workflow on that choice goes through
             * `ActivationApprovalService` — the serial decision table, the
             * stock and the job. This generic path does none of it, so it
             * takes a package-selecting request only in legacy mode and only
             * with the package. The web approve buttons used to call it bare
             * and mark a New Activation approved with no serial checked, no
             * stock bound and no job created.
             */
            if ($this->registry->approvalSelectsPackage((string) $submission->command)
                && ($legacyPackage === null || $this->workflowGate->enabled())) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'reason' => 'package_required',
                ]);

                return ApprovalResult::packageRequired($submission);
            }

            // The workflow's own rule, held here too: in legacy mode a package
            // that contradicts the request's commercial selection would be
            // recorded beside it, and the Operator would read the wrong one.
            if ($legacyPackage !== null && ActivationPackage::tryFrom($legacyPackage)?->contradicts($submission->payload) === true) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'reason' => 'package_contradicts_selection',
                    'package' => $legacyPackage,
                ]);

                return ApprovalResult::packageNotAccepted($submission);
            }
            if ($legacyPackage !== null) {
                $payload = is_array($submission->payload) ? $submission->payload : [];
                $payload['package'] = $legacyPackage;
                $submission->payload = $payload;
            }
            // An Operator's conversion waiting here is approved AS a
            // conversion: the decision is recorded against it, once.
            $conversion = $submission->pendingConversion();
            $submission->approval_status = IntakeSubmission::APPROVAL_APPROVED;
            $submission->approved_by_supervisor_id = $supervisor->id;
            $submission->approved_at = now();
            $submission->save();
            if ($conversion !== null) {
                $this->conversionDecisions->recordApproval($submission, $conversion, $supervisor);
            }

            $this->audit->success('starlink-intake', 'intake.submission.approved', null, [
                'submission_id' => $submission->id,
                'supervisor_id' => $supervisor->id,
            ]);

            return $conversion === null
                ? ApprovalResult::approved($submission)
                : ApprovalResult::conversionApproved($submission, $conversion);
        });

        $this->afterApproval($result);

        return $result;
    }

    private function sendOperationalAlert(ApprovalResult $result): void
    {
        if ($result->submission === null) {
            return;
        }

        /*
         * V2 approvals never create a waiting job, so the old job-status arm
         * is gone. What replaced it: a `no_stock` refusal is the same business
         * event — the estate is short of ready stock — and keeps raising the
         * same durable admin alert, just without a job idling behind it. A
         * duplicate serial keeps the promise the requester's reply makes
         * («تم إبلاغ الإدارة»): the administration actually hears about it.
         */
        $type = match (true) {
            $result->status === 'no_stock' => ActivationOperationalAlertType::WaitingForAccount,
            $result->status === 'serial_duplicate' => ActivationOperationalAlertType::SerialDuplicate,
            $result->status === 'prerequisite_failed' => ActivationOperationalAlertType::MissingDestinations,
            $result->status === 'incomplete_data' => ActivationOperationalAlertType::IncompleteData,
            default => null,
        };
        if ($type === null) {
            return;
        }

        $this->operationalNotifier->notify($type, $result->submission, $result->activationJob);
    }

    /**
     * The only door to the Operator, for every gated request type.
     *
     * Forwarding to the operational destination and notifying the Operator both
     * live behind an `approved` result, so no approval path can reach an
     * Operator without having committed the approval first — and a rejection
     * reaches neither.
     */
    private function afterApproval(ApprovalResult $result): void
    {
        if ($result->status !== 'approved' || $result->submission === null) {
            return;
        }

        $this->forwarder->forward($result->submission);
        $result->submission->refresh();

        // An approved CONVERSION goes back to the Operators saying so, and the
        // requester hears nothing: their request was not approved — its type
        // was changed, inside LEVANT, and their completion message will name
        // the type that was done.
        if ($result->conversion !== null) {
            $this->operators->notifyConversionDecided($result->submission, $result->conversion, true);

            return;
        }

        $this->operators->notifyNewSubmission($result->submission);
        $this->notifySenderApproved($result->submission);
    }

    /**
     * @param  string|null  $reason  kept with a rejected CONVERSION and shown to
     *                               the Operators; a rejected request's reason
     *                               goes through `saveRejectionReason()` instead,
     *                               because it is written to the requester
     */
    public function reject(IntakePartySupervisor $supervisor, int $submissionId, int $expectedRevision, ?string $reason = null): ApprovalResult
    {
        $result = DB::transaction(function () use ($supervisor, $submissionId, $expectedRevision, $reason): ApprovalResult {
            $submission = IntakeSubmission::whereKey($submissionId)->lockForUpdate()->first();
            if ($submission === null) {
                return ApprovalResult::notFound();
            }
            if (! $this->authority->isCurrentRevision($submission, $expectedRevision)) {
                return $this->staleDecision($supervisor, $submission, $expectedRevision);
            }
            $refusal = $this->authority->refusal($supervisor, $submission);
            if ($refusal !== null) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'reason' => $refusal,
                ]);

                return ApprovalResult::denied($submission);
            }
            // A request no longer pending — finished by an administrator while
            // this card was live — has nothing left to approve or reject.
            if ($submission->approval_status !== IntakeSubmission::APPROVAL_PENDING
                || $submission->status !== IntakeSubmission::STATUS_PENDING) {
                $this->audit->denied('starlink-intake', 'intake.submission.approval_already_handled', null, [
                    'submission_id' => $submission->id,
                    'supervisor_id' => $supervisor->id,
                    'approval_status' => $submission->approval_status,
                    'status' => $submission->status,
                ]);

                return ApprovalResult::alreadyHandled($submission);
            }

            // Rejecting an Operator's conversion does not reject the request
            // (owner decision, 2026-09-29): it goes back to what it was, still
            // pending, and the requester is told nothing.
            $conversion = $submission->pendingConversion();
            if ($conversion !== null) {
                $this->conversionDecisions->rejectLocked($submission, $conversion, $supervisor, $reason);

                return ApprovalResult::conversionRejected($submission, $conversion);
            }

            $submission->approval_status = IntakeSubmission::APPROVAL_REJECTED;
            $submission->status = IntakeSubmission::STATUS_NOT_DONE;
            $submission->rejected_by_supervisor_id = $supervisor->id;
            $submission->rejected_at = now();
            $submission->save();

            $this->audit->success('starlink-intake', 'intake.submission.rejected', null, [
                'submission_id' => $submission->id,
                'supervisor_id' => $supervisor->id,
            ]);

            return ApprovalResult::rejected($submission);
        });

        // After commit, as the approval's notice is. Sent inside, a Telegram
        // request held this row's lock, and a rejection that then rolled back
        // had already been announced to the requester.
        if ($result->status === 'rejected' && $result->submission !== null) {
            $this->notifySenderRejected($result->submission);
        }

        // After commit, and only for a rejected conversion: the Operators get
        // the request back, at its restored type, with fresh buttons.
        if ($result->status === 'conversion_rejected' && $result->submission !== null && $result->conversion !== null) {
            $this->operators->notifyConversionDecided($result->submission->refresh(), $result->conversion, false);
        }

        return $result;
    }

    /**
     * The reason that follows a rejection. The rejection itself was the
     * revision-bound decision and it ended the request — a rejected request
     * is `not_done`, and nothing converts a request that is not pending — so
     * the revision cannot move between the two. It is checked anyway, so the
     * reason can never be attached to a version of the request it was not
     * written about.
     */
    public function saveRejectionReason(IntakePartySupervisor $supervisor, int $submissionId, string $reason, int $expectedRevision): bool
    {
        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null
            || $submission->approval_status !== IntakeSubmission::APPROVAL_REJECTED
            || ! $this->authority->isCurrentRevision($submission, $expectedRevision)) {
            return false;
        }
        if ($submission->rejected_by_supervisor_id !== $supervisor->id && ! $this->supervisorCanApprove($supervisor, $submission)) {
            return false;
        }

        $submission->rejection_reason = mb_substr(trim($reason), 0, 2000);
        $submission->save();

        $this->audit->success('starlink-intake', 'intake.submission.rejection_reason_added', null, [
            'submission_id' => $submission->id,
            'supervisor_id' => $supervisor->id,
        ]);

        $this->notifyRequester($submission, $this->messages->customerApprovalRejectedWithReason($submission));

        return true;
    }

    public function notifySenderApproved(IntakeSubmission $submission): void
    {
        $this->notifyRequester($submission, $this->messages->customerApprovalApproved($submission));
    }

    public function notifySenderRejected(IntakeSubmission $submission): void
    {
        $this->notifyRequester($submission, $this->messages->customerApprovalRejected($submission));
    }

    /**
     * The decision, told to the requester and threaded onto their confirmation.
     * Copied into their support relay only where the request belongs to it
     * (`RequestNoticeRelay`), and only once they were actually told.
     */
    private function notifyRequester(IntakeSubmission $submission, string $text): void
    {
        if ($this->telegram->sendMessage($submission->sender_telegram_id, $text, replyToMessageId: $this->confirmationAnchor($submission))) {
            $this->noticeRelay->mirror($submission, $text);
        }
    }

    /**
     * The requester's own confirmation message, when one was recorded — the
     * approval outcome threads onto it as a visual reply. Null (historic
     * rows, web filings) means the plain send these always were.
     */
    private function confirmationAnchor(IntakeSubmission $submission): ?int
    {
        $anchor = $submission->confirmation_telegram_message_id;

        return $anchor === null ? null : (int) $anchor;
    }

    /**
     * A card approved or rejected against the request as it was drawn, never
     * as it may since have become. The DB revision decides; whether Telegram
     * still shows an old card changes nothing.
     */
    private function staleDecision(IntakePartySupervisor $supervisor, IntakeSubmission $submission, int $expectedRevision): ApprovalResult
    {
        $this->audit->denied('starlink-intake', 'intake.submission.approval_denied', null, [
            'submission_id' => $submission->id,
            'supervisor_id' => $supervisor->id,
            'reason' => 'stale_revision',
            'card_revision' => $expectedRevision,
            'current_revision' => (int) $submission->command_revision,
        ]);

        return ApprovalResult::stale($submission);
    }

    /** @return array<int,array<int,array<string,string>>> */
}
