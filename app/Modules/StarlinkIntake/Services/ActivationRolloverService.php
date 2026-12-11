<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\ActivationRolloverOffer;
use App\Modules\StarlinkIntake\Data\ActivationRolloverResult;
use App\Modules\StarlinkIntake\Enums\ActivationFailureReason;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Exceptions\ActivationPrerequisiteFailed;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «الايميل مستخدم» → «خذ التالي»: the supplier found the generated Starlink
 * email already taken, so the account is unusable — and that is LEVANT's
 * stock problem, not the requester's.
 *
 * The request is NOT failed and the requester is told nothing. In ONE
 * transaction, under the same locks the failure path takes (prompt → job →
 * account → submission → processor):
 *
 *  1. the attempt ends — `failed`, code `email_used` — and its action tokens
 *     and prompt are spent, so no old button can decide anything again;
 *  2. its account leaves activation stock for good: `محظور` through
 *     `ServiceStatusTransitionService` (legal only now that no active job holds
 *     it), plus «الايميل مستخدم» appended to its notes. Nothing else on the
 *     row moves — not the hierarchy, money, colour or ownership;
 *  3. the SAME request continues as attempt N+1 — same serial, customer,
 *     destination and package — bound through `ActivationSerialResolver`,
 *     the same decision table an approval uses. No stock is not a failure:
 *     the attempt waits in `waiting_for_account` and the existing drain
 *     (`ActivationRecoveryService::recoverWaiting`) binds it when stock lands.
 *
 * The old attempt is terminal before the new one is inserted, so the unique
 * active-slot indexes — one active job per request, per account, per serial —
 * never see two. Anything the resolver refuses other than "no stock" (the
 * serial became known elsewhere, a duplicate, a job in flight) commits
 * nothing: the supplier chooses another reason instead.
 *
 * ## A known serial is HELD, never rolled over (owner decision, 2026-09-29)
 *
 * When the serial is registered on that very account (Case A), the device is
 * that account's: no other account may take the serial, and moving it is not
 * something this service may decide. So nothing moves: the account is not
 * blocked, the serial is not rebound, no attempt is created, the request is
 * not failed and the requester hears nothing. The attempt goes back to
 * `pending` — still active, still holding its account and serial, its
 * supplier buttons usable again for whoever resolves it — marked
 * `hold_code = email_used_known_serial` (`holdLocked()`). After commit the
 * operational-alert recipients are told it needs internal handling
 * (`ActivationOperationalNotifier`, `known_serial_hold`, once per attempt).
 *
 * After commit: the old supplier message loses its buttons and the new attempt
 * goes through the normal dispatch (fresh tokens, the supplier gets the new
 * email and Billing the new number). No Telegram failure un-commits anything.
 *
 * ## Nobody's Operator hears about it (2026-10-17)
 *
 * New Activation is supplier, activation and Data Entry work, not Operator
 * work. The rollover and the hold used to owe the Classification's Operators a
 * «الايميل مستخدم» notice (`intake_activation_operator_notices`). A rollover
 * needs nobody: the account is blocked and the request continues on its own
 * (a shortage that lasts is the existing `waiting_for_account` alert), and the
 * audit and the attempt history record it. A hold needs a person, so it is an
 * operational alert. Rows owed before are retired by the recovery, never sent
 * (`ActivationOperatorNoticeService`).
 */
final readonly class ActivationRolloverService
{
    public const NOTE = 'الايميل مستخدم';

    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationWorkflowService $workflow,
        private ActivationAuthorizationService $authorization,
        private ActivationSerialResolver $resolver,
        private ServiceStatusTransitionService $statuses,
        private ActivationAccountFormatter $formatter,
        private ActivationDispatchService $dispatch,
        private ActivationCompletionNotifier $completion,
        private ActivationOperationalNotifier $alerts,
        private AuditLogger $audit,
    ) {}

    /**
     * What choosing «الايميل مستخدم» leads to for this supplier's open failure
     * prompt: `available` (offer «خذ التالي»), `known_serial` (hold it —
     * `holdKnownSerial()`), or a refusal. Read-only; the press asks again
     * under the locks. `$messageId` is the question message the tapped button
     * is on: the offer is for THAT question, never whichever the chat has open
     * (TG-02).
     */
    public function offer(string $telegramActor, ?int $messageId = null): ActivationRolloverOffer
    {
        $prompt = $this->workflow->promptAnsweredBy($telegramActor, $messageId);
        if ($prompt === null) {
            return new ActivationRolloverOffer('no_prompt');
        }
        $job = IntakeActivationJob::query()->with('account')->find($prompt->activation_job_id);
        if ($job === null || $job->account === null || $job->status !== ActivationStatus::AwaitingFailureReason) {
            return new ActivationRolloverOffer('no_prompt');
        }

        try {
            $email = $this->formatter->email($job);
        } catch (\InvalidArgumentException) {
            $email = null;
        }

        if ($this->workflow->accountOwnsSerial($job, $job->account)) {
            return new ActivationRolloverOffer('known_serial', $prompt->id, $email);
        }
        $refusal = $this->refusalFor($job, $job->account);
        if ($refusal !== null) {
            return new ActivationRolloverOffer($refusal, $prompt->id);
        }

        return new ActivationRolloverOffer('available', $prompt->id, $email);
    }

    /** «خذ التالي»: roll the attempt over — or, for a known serial, hold it. */
    public function takeNext(string $telegramActor, int $promptId): ActivationRolloverResult
    {
        return $this->decide($telegramActor, $promptId, holdOnly: false);
    }

    /**
     * «الايميل مستخدم» on a known serial: hold the attempt for internal
     * handling. Never rolls over — if the serial is not (or no longer) the
     * account's own, this refuses and the supplier is offered «خذ التالي».
     */
    public function holdKnownSerial(string $telegramActor, int $promptId): ActivationRolloverResult
    {
        return $this->decide($telegramActor, $promptId, holdOnly: true);
    }

    private function decide(string $telegramActor, int $promptId, bool $holdOnly): ActivationRolloverResult
    {
        if (! $this->gate->enabled()) {
            return ActivationRolloverResult::refused('disabled');
        }
        $actorId = User::query()->where('telegram_chat_id', $telegramActor)->value('id');
        if (! is_int($actorId)) {
            return ActivationRolloverResult::refused('unauthorized');
        }

        try {
            $result = DB::transaction(fn (): ActivationRolloverResult => $this->decideLocked($telegramActor, $actorId, $promptId, $holdOnly), 3);
        } catch (UniqueConstraintViolationException) {
            // An account, a serial or an attempt number was taken by another
            // transaction between our read and our insert. Rolled back whole:
            // the attempt is still open and the supplier may press again.
            $result = ActivationRolloverResult::refused('concurrent');
        } catch (ActivationPrerequisiteFailed) {
            $result = ActivationRolloverResult::refused('prerequisite');
        }

        if (! $result->isCommitted()) {
            $this->audit->denied('starlink-intake', 'intake.activation.rollover_refused', null, [
                'failure_prompt_id' => $promptId,
                'activation_job_id' => $result->previous?->id,
                'reason' => $result->status,
            ]);

            return $result;
        }

        $this->afterCommit($result);

        return $result;
    }

    /**
     * Why this attempt cannot roll over, or null when it can. Both refusals
     * leave the ordinary failure reasons available. (A known serial is not a
     * refusal: it is held — see the class note.)
     *
     * - `legacy_reservation`: an account the retired V1 allocator reserved;
     *   blocking it would leave that reservation behind, and the V1 failure
     *   path is the one that knows how to release it.
     * - `not_resolvable`: a UT-era attempt the decision table cannot resolve.
     */
    private function refusalFor(IntakeActivationJob $job, StarlinkAccount $account): ?string
    {
        if ($account->allocation_status === AllocationStatus::Reserved) {
            return 'legacy_reservation';
        }
        if ($job->identifier_type !== 'serial' || SerialNumber::tryFrom($job->identifier_value) === null) {
            return 'not_resolvable';
        }

        return null;
    }

    private function decideLocked(string $telegramActor, int $actorId, int $promptId, bool $holdOnly): ActivationRolloverResult
    {
        $prompt = IntakeActivationFailurePrompt::query()->lockForUpdate()->find($promptId);
        // Bound to the prompt the button was drawn for, and to its owner: a
        // «خذ التالي» left over from an earlier prompt decides nothing.
        if ($prompt === null || (int) $prompt->billing_user_id !== $actorId
            || $prompt->active_slot !== 1 || $prompt->status !== FailurePromptStatus::Ready) {
            return ActivationRolloverResult::refused('no_prompt');
        }
        $job = IntakeActivationJob::query()->lockForUpdate()->find($prompt->activation_job_id);
        if ($prompt->expires_at->isPast()) {
            // The expired-prompt recovery stands it down; nothing here.
            return ActivationRolloverResult::refused('prompt_expired', $job);
        }
        $account = $job?->starlink_account_id === null ? null : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
        $submission = $job === null ? null : IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
        $actor = $this->authorization->lockProcessor($telegramActor);
        if ($actor === null || $actor->id !== $actorId) {
            return ActivationRolloverResult::refused('unauthorized', $job);
        }
        if ($job === null || $account === null || $submission === null
            || $job->status !== ActivationStatus::AwaitingFailureReason
            || $submission->status !== IntakeSubmission::STATUS_PENDING
            || ! $this->workflow->processableRelationship($job, $account)) {
            return ActivationRolloverResult::refused('invalid_state', $job);
        }
        if ($this->workflow->accountOwnsSerial($job, $account)) {
            return $this->holdLocked($job, $account, $submission, $prompt, $actor);
        }
        if ($holdOnly) {
            return ActivationRolloverResult::refused('not_known_serial', $job);
        }
        $refusal = $this->refusalFor($job, $account);
        if ($refusal !== null) {
            return ActivationRolloverResult::refused($refusal, $job);
        }
        $this->gate->assertReady();

        /*
         * The decision table first, before anything is written. `ignoreJobId`
         * because the attempt being replaced still holds the serial's active
         * slot; its own account is excluded from stock by that same active job
         * now and by `محظور` once this commits. A refusal other than "no stock"
         * leaves the attempt exactly as it was.
         */
        $resolution = $this->resolver->resolve(
            SerialNumber::from($job->identifier_value),
            $job->device_type,
            $job->classification_id,
            $job->entity_id,
            forUpdate: true,
            ignoreJobId: $job->id,
        );
        $replacement = $resolution->account;
        if (! $resolution->isUsable() && $resolution->outcome !== SerialResolution::NO_STOCK) {
            return ActivationRolloverResult::refused('serial_refused', $job);
        }
        if ($replacement !== null && ! $this->validInventory($replacement)) {
            $this->audit->error('starlink-intake', 'intake.activation.inventory_invalid', null, [
                'submission_id' => $submission->id,
                'starlink_account_id' => $replacement->id,
            ]);

            return ActivationRolloverResult::refused('inventory_invalid', $job);
        }

        // 1. The attempt ends. Terminal BEFORE the next one exists.
        $job->forceFill([
            'status' => ActivationStatus::Failed,
            'failure_reason' => ActivationFailureReason::EmailUsed->label(),
            'failure_reason_code' => ActivationFailureReason::EmailUsed->value,
            'processed_by_user_id' => $actor->id,
            'processed_at' => now(),
        ])->save();
        $prompt->status = FailurePromptStatus::Consumed;
        $prompt->save();
        IntakeActivationAction::where('activation_job_id', $job->id)->update([
            'consumed_at' => now(),
            'invalidated_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Its account leaves stock. The status through the domain service,
        // which refuses under an active job — there is none now.
        $this->statuses->applyLocked($actor, $account, ServiceStatus::Blocked->value);
        $account->notes = $this->appendNote($account, $submission);
        $account->saveQuietly();

        // 3. The same request, next attempt. The submission row is locked, so
        // the number cannot race; the unique (submission, attempt) index is the
        // backstop.
        $attempt = (int) IntakeActivationJob::query()->where('submission_id', $submission->id)->max('attempt_number') + 1;
        $next = IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => $attempt,
            'starlink_account_id' => $replacement?->id,
            'classification_name_snapshot' => $job->classification_name_snapshot,
            // Case A binds the serial's own account; its device type is the
            // physical truth, exactly as at approval.
            'device_type' => $replacement?->device_type ?? $job->device_type,
            'package' => $job->package,
            // The request's frozen commercial choice travels with every
            // attempt. Dropping it here activated the next attempt with no
            // plan and no price, so a commercial New Activation that rolled
            // over was billed by the legacy rules instead of the price the
            // requester was shown.
            'commercial_plan_id' => $job->commercial_plan_id,
            'commercial_plan_price_id' => $job->commercial_plan_price_id,
            'commercial_price_quote_id' => $job->commercial_price_quote_id,
            'commercial_plan_name_snapshot' => $job->commercial_plan_name_snapshot,
            'identifier_type' => $job->identifier_type,
            'identifier_value' => $job->identifier_value,
            'customer_name' => $job->customer_name,
            'entity' => $job->entity,
            'distribution_place' => $job->distribution_place,
            'status' => $replacement === null ? ActivationStatus::WaitingForAccount : ActivationStatus::Pending,
            'classification_id' => $job->classification_id,
            'entity_id' => $job->entity_id,
            'distribution_place_id' => $job->distribution_place_id,
        ]);

        $status = $replacement === null ? ActivationRolloverResult::WAITING_FOR_ACCOUNT : ActivationRolloverResult::REPLACED;
        $this->audit->success('starlink-intake', 'intake.activation.email_used', $actor, [
            'activation_job_id' => $job->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'attempt_number' => (int) $job->attempt_number,
            'starlink_account_id' => $account->id,
            'account_number' => $account->account_number,
            'account_blocked' => true,
            'next_activation_job_id' => $next->id,
        ]);
        $this->audit->success('starlink-intake', 'intake.activation.attempt_created', $actor, [
            'activation_job_id' => $next->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'attempt_number' => $attempt,
            'previous_activation_job_id' => $job->id,
            'starlink_account_id' => $replacement?->id,
            'account_number' => $replacement?->account_number,
            'outcome' => $status,
            'allocation' => $resolution->outcome,
        ]);

        return ActivationRolloverResult::committed($status, $job->fresh(), $next->fresh(), (string) $account->account_number);
    }

    /**
     * The known-serial exception: nothing moves, the attempt waits for people.
     *
     * The prompt is spent (the supplier answered it) and the attempt returns to
     * `pending` with its action tokens usable again — exactly what cancelling
     * the reason prompt does — so whoever resolves the email can still activate
     * or fail THIS attempt through the ordinary buttons or the web. The account
     * is untouched: not blocked, no note, its serial exactly where it was. No
     * attempt is created, the request stays pending and approved, and nothing
     * is sent to the requester. A second «الايميل مستخدم» on the same attempt
     * keeps the first hold's time and author, and alerts nobody a second time
     * (the alert is keyed by the attempt).
     */
    private function holdLocked(
        IntakeActivationJob $job,
        StarlinkAccount $account,
        IntakeSubmission $submission,
        IntakeActivationFailurePrompt $prompt,
        User $actor,
    ): ActivationRolloverResult {
        $prompt->status = FailurePromptStatus::Consumed;
        $prompt->save();

        $firstHold = $job->hold_code === null;
        $job->forceFill([
            'status' => ActivationStatus::Pending,
            'hold_code' => IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL,
            'held_at' => $firstHold ? now() : $job->held_at,
            'held_by_user_id' => $firstHold ? $actor->id : $job->held_by_user_id,
        ])->save();
        IntakeActivationAction::where('activation_job_id', $job->id)->update([
            'claimed_by_user_id' => null,
            'claimed_at' => null,
            'consumed_at' => null,
            'invalidated_at' => null,
            'updated_at' => now(),
        ]);

        $this->audit->success('starlink-intake', 'intake.activation.email_used_known_serial_held', $actor, [
            'activation_job_id' => $job->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'attempt_number' => (int) $job->attempt_number,
            'starlink_account_id' => $account->id,
            'account_number' => $account->account_number,
            'first_hold' => $firstHold,
        ]);

        return ActivationRolloverResult::held($job->fresh());
    }

    /** The approval's inventory check: a replacement must be issuable as an activation email. */
    private function validInventory(StarlinkAccount $account): bool
    {
        if ($account->device_type === null) {
            return false;
        }

        try {
            AccountNumber::from($account->account_number, $account->device_type);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * «الايميل مستخدم» appended, stamped with the request, never replacing what
     * somebody wrote before — the same shape completion notes take.
     */
    private function appendNote(StarlinkAccount $account, IntakeSubmission $submission): string
    {
        $line = '['.($submission->reference ?? $submission->id).'] '.self::NOTE;
        $existing = trim((string) $account->notes);

        return $existing === '' ? $line : $existing."\n".$line;
    }

    private function afterCommit(ActivationRolloverResult $result): void
    {
        $previous = $result->previous;
        if ($previous === null) {
            return;
        }
        if ($result->status === ActivationRolloverResult::HELD) {
            // The attempt is still live and its buttons are meant to work;
            // only the operational-alert recipients are told.
            $submission = IntakeSubmission::query()->find($previous->submission_id);
            if ($submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::KnownSerialHold, $submission, $previous->loadMissing('account'));
            }

            return;
        }
        $next = $result->next;
        if ($next === null) {
            return;
        }

        // The old supplier message loses its buttons. Its tokens are already
        // spent; this only stops the message from looking actionable. No
        // requester message: this is not their failure.
        try {
            $this->completion->retireAttempt($previous);
        } catch (Throwable $e) {
            report($e);
        }

        if ($next->status === ActivationStatus::Pending) {
            $this->dispatch->dispatch($next);
        }
    }
}
