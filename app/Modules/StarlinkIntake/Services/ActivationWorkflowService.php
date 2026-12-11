<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\ActivationProcessResult;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationFailureReason;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

final readonly class ActivationWorkflowService
{
    private const PROMPT_TTL_MINUTES = 15;

    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationAuthorizationService $authorization,
        private ActivationDispatchReadinessService $dispatchReadiness,
        private ActivationAccountFormatter $formatter,
        private AuditLogger $audit,
        private ActivationDataEntryQueue $dataEntry,
        private RequestDestinationService $destinations,
        private AccountCommercialPlanHistory $planHistory,
    ) {}

    public function activate(string $token, string $telegramActor): ActivationProcessResult
    {
        if (! $this->gate->enabled()) {
            return new ActivationProcessResult('disabled');
        }

        return DB::transaction(function () use ($token, $telegramActor): ActivationProcessResult {
            $action = $this->lockAction($token);
            if ($action === null || $action->action !== ActivationActionType::Activate) {
                return $this->invalidAction('invalid');
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($action->activation_job_id);
            if ($job === null) {
                return $this->invalidAction('invalid');
            }
            if (! $this->actionUsable($action)) {
                $status = $job->status->isActive() ? 'invalid' : 'already_processed';
                $this->audit->denied('starlink-intake', 'intake.activation.callback_replayed', null, [
                    'activation_action_id' => $action->id,
                    'reason' => $action->expires_at->isPast() ? 'expired' : 'consumed_or_invalidated',
                ]);

                return new ActivationProcessResult($status, $job);
            }
            $account = $job->starlink_account_id === null ? null : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            $submission = IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
            $actor = $this->authorization->lockProcessor($telegramActor);
            if ($actor === null) {
                $this->audit->denied('starlink-intake', 'intake.activation.callback_denied', null, ['activation_action_id' => $action->id]);

                return new ActivationProcessResult('unauthorized', $job);
            }
            if ($account === null || $submission === null || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid_relationship', $job);
            }
            $readiness = $this->dispatchReadiness->lockAndCheck($job);
            if (! $readiness->ready) {
                $this->audit->denied('starlink-intake', 'intake.activation.dispatch_incomplete', $actor, [
                    'activation_job_id' => $job->id,
                    'activation_action_id' => $action->id,
                    ...$readiness->auditMetadata(),
                ]);

                return new ActivationProcessResult('dispatch_incomplete', $job);
            }

            $prompt = IntakeActivationFailurePrompt::query()
                ->where('activation_job_id', $job->id)->where('active_slot', 1)->lockForUpdate()->first();
            if ($prompt !== null) {
                if ($prompt->expires_at->isPast()) {
                    $prompt->status = FailurePromptStatus::Abandoned;
                    $prompt->save();
                } else {
                    return new ActivationProcessResult('failure_prompt_active', $job, $prompt);
                }
            }
            if (! in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                return new ActivationProcessResult($job->status->isActive() ? 'invalid_state' : 'already_processed', $job);
            }

            $action->forceFill([
                'claimed_by_user_id' => $actor->id,
                'claimed_at' => $action->claimed_at ?? now(),
                'consumed_at' => now(),
            ])->save();

            return $this->applyActivation($job, $account, $submission, $actor);
        }, 3);
    }

    public function startFailure(string $token, string $telegramActor): ActivationProcessResult
    {
        if (! $this->gate->enabled()) {
            return new ActivationProcessResult('disabled');
        }

        return DB::transaction(function () use ($token, $telegramActor): ActivationProcessResult {
            $action = $this->lockAction($token);
            if ($action === null || $action->action !== ActivationActionType::Fail) {
                return $this->invalidAction('invalid');
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($action->activation_job_id);
            if ($job === null || ! $this->actionUsable($action)) {
                if ($job !== null) {
                    $this->audit->denied('starlink-intake', 'intake.activation.callback_replayed', null, [
                        'activation_action_id' => $action->id,
                        'reason' => $action->expires_at->isPast() ? 'expired' : 'consumed_or_invalidated',
                    ]);
                }

                return new ActivationProcessResult($job !== null && ! $job->status->isActive() ? 'already_processed' : 'invalid', $job);
            }
            $account = $job->starlink_account_id === null ? null : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            $actor = $this->authorization->lockProcessor($telegramActor);
            if ($actor === null) {
                $this->audit->denied('starlink-intake', 'intake.activation.callback_denied', null, ['activation_action_id' => $action->id]);

                return new ActivationProcessResult('unauthorized', $job);
            }
            if ($account === null || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid_relationship', $job);
            }
            $readiness = $this->dispatchReadiness->lockAndCheck($job);
            if (! $readiness->ready) {
                $this->audit->denied('starlink-intake', 'intake.activation.dispatch_incomplete', $actor, [
                    'activation_job_id' => $job->id,
                    'activation_action_id' => $action->id,
                    ...$readiness->auditMetadata(),
                ]);

                return new ActivationProcessResult('dispatch_incomplete', $job);
            }
            $existing = IntakeActivationFailurePrompt::query()
                ->where('activation_job_id', $job->id)->where('active_slot', 1)->lockForUpdate()->first();
            if ($existing !== null && $existing->expires_at->isPast()) {
                $this->abandonExpired($existing, $job, $actor);
                $existing = null;
            }
            if ($existing !== null) {
                return new ActivationProcessResult('prompt_exists', $job, $existing);
            }
            if (! in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                return new ActivationProcessResult('invalid_state', $job);
            }

            /*
             * One open failure question per supplier (TG-02). A typed reason
             * names no device, and two questions open in one chat meant the
             * answer to the one asked last closed whichever the database
             * returned first — another customer's request failed with these
             * words, and the requester told. A second «❌» waits until the
             * first question is answered or cancelled; its own buttons stay
             * usable. A question past its time holds nothing back.
             *
             * Two presses at once cannot both see none open, twice over: the
             * supplier's user row, locked by `lockProcessor()` above, makes
             * them take turns, and on MySQL this locking read's gap lock
             * would make their two inserts deadlock, the loser retried by the
             * transaction. Each holds alone and the race opens two questions
             * only without both (MySqlActivationFailureQuestionConcurrencyTest
             * and its mutations, 2026-10-10).
             */
            $open = IntakeActivationFailurePrompt::query()
                ->where('billing_user_id', $actor->id)->where('active_slot', 1)
                ->where('activation_job_id', '!=', $job->id)->lockForUpdate()->get();
            foreach ($open as $other) {
                if (! $other->expires_at->isPast()) {
                    return new ActivationProcessResult('failure_prompt_open', $job, $other);
                }
                $otherJob = IntakeActivationJob::query()->lockForUpdate()->find($other->activation_job_id);
                $this->abandonExpired($other, $otherJob, $actor);
            }

            /*
             * One private question per supplier at a time. The bot reads a
             * private line as THIS reason before anything else, so a
             * «إحالة للمورد» note left open in the same chat would be taken
             * as a failure reason for this device — another request's words,
             * filed here, with nobody told. The handoff side refuses the same
             * way while a reason is open (`SupplierHandoffService::requestNote`).
             * An expired note holds nothing back.
             */
            if (IntakeSupplierHandoff::query()
                ->where('note_prompt_chat_id', (string) $actor->telegram_chat_id)
                ->where('note_prompt_open', 1)
                ->where('note_prompt_expires_at', '>', now())
                ->exists()) {
                return new ActivationProcessResult('handoff_note_open', $job);
            }
            // And an Operator's «سبب آخر» for a «إحالة للمورد» asked in this
            // chat: its words would be read here first and filed as this
            // device's failure reason.
            if (OperatorSupplierHandoffFlow::reasonOpenIn((string) $actor->telegram_chat_id)) {
                return new ActivationProcessResult('handoff_reason_open', $job);
            }
            // A supplier task's «❌» reason, the same way as a handoff's note.
            if (SupplierTaskService::noteOpenIn((string) $actor->telegram_chat_id)) {
                return new ActivationProcessResult('supplier_task_note_open', $job);
            }
            // And an Operator's «طلبات المورد» flow, whose device and note
            // would be read here first.
            if (SupplierTaskOperatorFlow::openIn((string) $actor->telegram_chat_id)) {
                return new ActivationProcessResult('supplier_task_flow_open', $job);
            }

            $prompt = IntakeActivationFailurePrompt::create([
                'activation_job_id' => $job->id,
                'billing_user_id' => $actor->id,
                'telegram_user_id' => (string) $actor->telegram_chat_id,
                'status' => FailurePromptStatus::Sending,
                'expires_at' => now()->addMinutes(self::PROMPT_TTL_MINUTES),
            ]);
            $this->audit->success('starlink-intake', 'intake.activation.failure_action_claimed', $actor, [
                'activation_job_id' => $job->id,
                'failure_prompt_id' => $prompt->id,
            ]);

            return new ActivationProcessResult('prompt_sending', $job, $prompt);
        }, 3);
    }

    public function confirmFailurePrompt(int $promptId, bool $sent, ?int $messageId, bool $uncertain = false): ActivationProcessResult
    {
        return DB::transaction(function () use ($promptId, $sent, $messageId, $uncertain): ActivationProcessResult {
            $prompt = IntakeActivationFailurePrompt::query()->lockForUpdate()->find($promptId);
            if ($prompt === null || $prompt->status !== FailurePromptStatus::Sending) {
                return new ActivationProcessResult('invalid');
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($prompt->activation_job_id);
            $account = $job?->starlink_account_id === null ? null : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            if ($job === null || $account === null || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid');
            }
            $actor = $this->authorization->lockProcessor($prompt->telegram_user_id);
            if ($sent && ($actor === null || $actor->id !== $prompt->billing_user_id)) {
                $prompt->status = FailurePromptStatus::Abandoned;
                $prompt->save();
                $this->audit->denied('starlink-intake', 'intake.activation.failure_dm_authorization_lost', null, [
                    'activation_job_id' => $job->id,
                    'failure_prompt_id' => $prompt->id,
                ]);

                return new ActivationProcessResult('unauthorized', $job, $prompt);
            }
            if (! $sent) {
                if (! $uncertain) {
                    $prompt->status = FailurePromptStatus::Abandoned;
                    $prompt->save();
                }
                $this->audit->error('starlink-intake', 'intake.activation.failure_dm_failed', $actor, [
                    'activation_job_id' => $job->id,
                    'uncertain' => $uncertain,
                ]);

                return new ActivationProcessResult($uncertain ? 'dm_uncertain' : 'dm_failed', $job, $prompt);
            }
            if (! in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                $prompt->status = FailurePromptStatus::Abandoned;
                $prompt->save();

                return new ActivationProcessResult('already_processed', $job, $prompt);
            }

            $failure = IntakeActivationAction::query()->where('activation_job_id', $job->id)
                ->where('action', ActivationActionType::Fail->value)->lockForUpdate()->first();
            if ($failure === null || ! $this->actionUsable($failure)) {
                $prompt->status = FailurePromptStatus::Abandoned;
                $prompt->save();

                return new ActivationProcessResult('invalid', $job, $prompt);
            }
            $prompt->forceFill(['status' => FailurePromptStatus::Ready, 'telegram_message_id' => $messageId])->save();
            $job->status = ActivationStatus::AwaitingFailureReason;
            $job->save();
            $failure->forceFill([
                'claimed_by_user_id' => $prompt->billing_user_id,
                'claimed_at' => now(),
            ])->save();
            IntakeActivationAction::where('activation_job_id', $job->id)
                ->where('action', ActivationActionType::Activate->value)->update(['invalidated_at' => now(), 'updated_at' => now()]);
            $this->audit->success('starlink-intake', 'intake.activation.failure_dm_succeeded', $actor, [
                'activation_job_id' => $job->id,
                'failure_prompt_id' => $prompt->id,
            ]);

            return new ActivationProcessResult('awaiting_reason', $job->fresh(), $prompt->fresh());
        }, 3);
    }

    /**
     * Conclude a failure from one of the structured reason buttons.
     *
     * `other` is deliberately refused here: it is the button that OPENS the
     * typed flow, not a conclusion, and accepting it would store «سبب آخر» as
     * if it explained anything. `email_used` is refused too: it offers «خذ
     * التالي» and must never close the request and tell the requester their
     * activation failed. Only the listed conclusions pass — the catalog's
     * `structured()` is the validator, so a reason added to the enum is not a
     * conclusion until somebody decides it is one.
     */
    /**
     * @param  int|null  $messageId  the message carrying the tapped button — the question it answers
     */
    public function submitStructuredFailureReason(string $telegramActor, string $code, ?int $messageId = null): ActivationProcessResult
    {
        $reason = ActivationFailureReason::tryFrom($code);
        if ($reason === null || ! in_array($reason, ActivationFailureReason::structured(), true)) {
            return new ActivationProcessResult('invalid_reason');
        }

        return $this->concludeFailure($telegramActor, $reason->label(), $reason->value, $messageId);
    }

    /**
     * @param  int|null  $replyTo  the message the supplier replied to, when they replied
     */
    public function submitFailureReason(string $telegramActor, string $reason, ?int $replyTo = null): ActivationProcessResult
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > 500 || str_starts_with($reason, '/')) {
            return new ActivationProcessResult('invalid_reason');
        }

        // Every typed reason is `other`: the code column answers "which button",
        // and free text means the button was «سبب آخر» — or the older typed
        // path, which is the same fact.
        return $this->concludeFailure($telegramActor, $reason, ActivationFailureReason::Other->value, $replyTo);
    }

    private function concludeFailure(string $telegramActor, string $reason, string $reasonCode, ?int $messageId): ActivationProcessResult
    {

        $actorId = User::query()->where('telegram_chat_id', $telegramActor)->value('id');
        if (! is_int($actorId)) {
            return new ActivationProcessResult('unauthorized');
        }

        return DB::transaction(function () use ($telegramActor, $actorId, $reason, $reasonCode, $messageId): ActivationProcessResult {
            [$found, $prompt] = $this->answeredPrompt($actorId, $messageId, lock: true);
            if ($found !== 'ok' || $prompt === null) {
                return new ActivationProcessResult($found, null, $prompt);
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($prompt->activation_job_id);
            if ($prompt->expires_at->isPast()) {
                $expiredActor = $this->authorization->lockProcessor($telegramActor);
                if ($expiredActor === null || $expiredActor->id !== $actorId) {
                    return new ActivationProcessResult('unauthorized', $job, $prompt);
                }
                $prompt->status = FailurePromptStatus::Abandoned;
                $prompt->save();
                if ($job?->status === ActivationStatus::AwaitingFailureReason) {
                    $job->status = ActivationStatus::Pending;
                    $job->save();
                }
                IntakeActivationAction::where('activation_job_id', $prompt->activation_job_id)->update([
                    'claimed_by_user_id' => null, 'claimed_at' => null, 'invalidated_at' => null, 'updated_at' => now(),
                ]);
                $this->audit->error('starlink-intake', 'intake.activation.failure_prompt_expired', $expiredActor, [
                    'activation_job_id' => $prompt->activation_job_id,
                    'failure_prompt_id' => $prompt->id,
                ]);

                return new ActivationProcessResult('prompt_expired', $job, $prompt);
            }
            $account = $job?->starlink_account_id === null ? null : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            $submission = $job === null ? null : IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
            $actor = $this->authorization->lockProcessor($telegramActor);
            if ($actor === null || $actor->id !== $actorId) {
                return new ActivationProcessResult('unauthorized', $job, $prompt);
            }
            if ($job === null || $account === null || $submission === null
                || $job->status !== ActivationStatus::AwaitingFailureReason
                || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid_state', $job, $prompt);
            }

            $this->applyFailure($job, $account, $submission, $actor, $reason, $prompt, $reasonCode);

            return new ActivationProcessResult('failed', $job->fresh(), $prompt->fresh(), true);
        }, 3);
    }

    /**
     * @param  int|null  $replyTo  the message the supplier replied to, when they replied
     */
    public function cancelFailurePrompt(string $telegramActor, ?int $replyTo = null): ActivationProcessResult
    {
        return DB::transaction(function () use ($telegramActor, $replyTo): ActivationProcessResult {
            $actor = $this->authorization->lockProcessor($telegramActor);
            if ($actor === null) {
                return new ActivationProcessResult('unauthorized');
            }
            [$found, $prompt] = $this->answeredPrompt($actor->id, $replyTo, lock: true);
            if ($found !== 'ok' || $prompt === null) {
                return new ActivationProcessResult($found, null, $prompt);
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($prompt->activation_job_id);
            if ($job === null) {
                return new ActivationProcessResult('invalid');
            }
            $prompt->status = FailurePromptStatus::Closed;
            $prompt->save();
            if ($job->status === ActivationStatus::AwaitingFailureReason) {
                $job->status = ActivationStatus::Pending;
                $job->save();
            }
            IntakeActivationAction::where('activation_job_id', $job->id)->update([
                'claimed_by_user_id' => null,
                'claimed_at' => null,
                'consumed_at' => null,
                'invalidated_at' => null,
                'updated_at' => now(),
            ]);
            $this->audit->success('starlink-intake', 'intake.activation.failure_prompt_cancelled', $actor, [
                'activation_job_id' => $job->id,
                'failure_prompt_id' => $prompt->id,
            ]);

            return new ActivationProcessResult('cancelled', $job->fresh(), $prompt->fresh());
        }, 3);
    }

    /**
     * The open question an answer from this chat belongs to — read-only, for
     * the «الايميل مستخدم» offer and the «سبب آخر» button; the transitions ask
     * again under their locks. Null when there is none, the answer names a
     * question no longer open, or it names none and two are open.
     */
    public function promptAnsweredBy(string $telegramActor, ?int $messageId): ?IntakeActivationFailurePrompt
    {
        if (! $this->gate->enabled() || preg_match('/^\d{1,32}$/', $telegramActor) !== 1) {
            return null;
        }
        $actorId = User::query()->where('telegram_chat_id', $telegramActor)->value('id');
        if (! is_int($actorId)) {
            return null;
        }
        [$found, $prompt] = $this->answeredPrompt($actorId, $messageId, lock: false);

        return $found === 'ok' ? $prompt : null;
    }

    /**
     * Whether ANY failure question is open in this chat. A gate, never a
     * choice: which question an answer closes is `answeredPrompt()`'s.
     */
    public function readyPromptFor(string $telegramActor): ?IntakeActivationFailurePrompt
    {
        if (! $this->gate->enabled() || preg_match('/^\d{1,32}$/', $telegramActor) !== 1) {
            return null;
        }

        return IntakeActivationFailurePrompt::query()
            ->where('telegram_user_id', $telegramActor)
            ->where('status', FailurePromptStatus::Ready->value)
            ->where('active_slot', 1)
            ->first();
    }

    // ---- web entry points ------------------------------------------------------
    //
    // Telegram identifies the actor by chat id and the work by a callback token
    // delivered in a message. A browser session has neither, and inventing them
    // — a synthetic token, a fake prompt row — would mean the web and the bot
    // could disagree about what happened.
    //
    // So the two surfaces share the *transition* and differ only in how they
    // establish who is acting and on what. Everything below reaches
    // `applyActivation` / `applyFailure`, the same methods the Telegram path
    // reaches, under the same locks and the same status guards. Both paths
    // consume and invalidate the job's action tokens, so a stale Telegram
    // button cannot re-decide something the web already decided, or the
    // reverse.

    /**
     * Complete an activation from the web.
     *
     * The job is the unit of work rather than a token: a signed-in processor
     * already proved who they are far more strongly than a chat id does, and
     * requiring a token would mean the web could only act on work Telegram had
     * already offered it.
     */
    public function activateForUser(User $actor, int $jobId): ActivationProcessResult
    {
        if (! $this->gate->enabled()) {
            return new ActivationProcessResult('disabled');
        }

        return DB::transaction(function () use ($actor, $jobId): ActivationProcessResult {
            $job = IntakeActivationJob::query()->lockForUpdate()->find($jobId);
            if ($job === null) {
                return new ActivationProcessResult('invalid');
            }

            $processor = $this->authorization->lockProcessorUser($actor);
            if ($processor === null) {
                $this->audit->denied('starlink-intake', 'intake.activation.web_denied', $actor, [
                    'activation_job_id' => $job->id,
                ]);

                return new ActivationProcessResult('unauthorized', $job);
            }

            // Somebody is part-way through failing this job in Telegram. Two
            // people deciding opposite outcomes at once is exactly what the
            // prompt slot exists to prevent, so the web waits too — and this is
            // asked first, because "somebody is deciding" is a better answer
            // than "the state looks wrong".
            $prompt = IntakeActivationFailurePrompt::query()
                ->where('activation_job_id', $job->id)->where('active_slot', 1)->lockForUpdate()->first();
            if ($prompt !== null) {
                if ($prompt->expires_at->isPast()) {
                    $prompt->status = FailurePromptStatus::Abandoned;
                    $prompt->save();
                    if ($job->status === ActivationStatus::AwaitingFailureReason) {
                        $job->status = ActivationStatus::Pending;
                        $job->save();
                    }
                } else {
                    return new ActivationProcessResult('failure_prompt_active', $job, $prompt);
                }
            }

            // Asked and answered. Checked before anything about the account,
            // because a decided job has already moved the account out of the
            // reserved state and "the relationship looks wrong" would be a
            // confusing way to say "somebody already did this".
            if (! in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                return new ActivationProcessResult($job->status->isActive() ? 'invalid_state' : 'already_processed', $job);
            }

            $account = $job->starlink_account_id === null
                ? null
                : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            $submission = IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
            if ($account === null || $submission === null || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid_relationship', $job);
            }

            $readiness = $this->dispatchReadiness->lockAndCheck($job);
            if (! $readiness->ready) {
                $this->audit->denied('starlink-intake', 'intake.activation.dispatch_incomplete', $processor, [
                    'activation_job_id' => $job->id,
                    ...$readiness->auditMetadata(),
                ]);

                return new ActivationProcessResult('dispatch_incomplete', $job);
            }

            return $this->applyActivation($job, $account, $submission, $processor);
        }, 3);
    }

    /**
     * Fail an activation from the web, with its reason, in one step.
     *
     * Telegram needs two steps because it has to deliver a prompt message and
     * wait for a reply; a form already has the reason when it posts. The final
     * state is identical — same job status, same account release, same audit —
     * because it is the same method underneath. No prompt row is fabricated to
     * make the shapes match.
     */
    public function failForUser(User $actor, int $jobId, string $reason): ActivationProcessResult
    {
        if (! $this->gate->enabled()) {
            return new ActivationProcessResult('disabled');
        }

        $reason = $this->normaliseReason($reason);
        if ($reason === null) {
            return new ActivationProcessResult('invalid_reason');
        }

        return DB::transaction(function () use ($actor, $jobId, $reason): ActivationProcessResult {
            $job = IntakeActivationJob::query()->lockForUpdate()->find($jobId);
            if ($job === null) {
                return new ActivationProcessResult('invalid');
            }

            $processor = $this->authorization->lockProcessorUser($actor);
            if ($processor === null) {
                $this->audit->denied('starlink-intake', 'intake.activation.web_denied', $actor, [
                    'activation_job_id' => $job->id,
                ]);

                return new ActivationProcessResult('unauthorized', $job);
            }

            // A job someone is failing through Telegram right now is theirs to
            // finish; an expired prompt is nobody's and gets stood down.
            $prompt = IntakeActivationFailurePrompt::query()
                ->where('activation_job_id', $job->id)->where('active_slot', 1)->lockForUpdate()->first();
            if ($prompt !== null) {
                if (! $prompt->expires_at->isPast()) {
                    return new ActivationProcessResult('failure_prompt_active', $job, $prompt);
                }
                $prompt->status = FailurePromptStatus::Abandoned;
                $prompt->save();
                if ($job->status === ActivationStatus::AwaitingFailureReason) {
                    $job->status = ActivationStatus::Pending;
                    $job->save();
                }
            }

            // Asked and answered — see activateForUser.
            if (! in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                return new ActivationProcessResult($job->status->isActive() ? 'invalid_state' : 'already_processed', $job);
            }

            $account = $job->starlink_account_id === null
                ? null
                : StarlinkAccount::query()->lockForUpdate()->find($job->starlink_account_id);
            $submission = IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
            if ($account === null || $submission === null || ! $this->processableRelationship($job, $account)) {
                return new ActivationProcessResult('invalid_relationship', $job);
            }

            $this->applyFailure($job, $account, $submission, $processor, $reason, null, ActivationFailureReason::Other->value);

            return new ActivationProcessResult('failed', $job->fresh(), null, true);
        }, 3);
    }

    // ---- shared transitions -------------------------------------------------------
    //
    // The only places these two outcomes are written. Both surfaces call them,
    // so "the web did something slightly different" is not a state this system
    // can reach.

    private function applyActivation(
        IntakeActivationJob $job,
        StarlinkAccount $account,
        IntakeSubmission $submission,
        User $actor,
    ): ActivationProcessResult {
        $job->forceFill([
            'status' => ActivationStatus::Activated,
            'processed_by_user_id' => $actor->id,
            'processed_at' => now(),
            'failure_reason' => null,
        ])->save();

        /*
         * The one moment the account row learns anything from this activation.
         *
         * Binding wrote nothing — the active job was the hold — so success
         * writes it all in one stroke: the identity, the status, the actor,
         * the timestamps, and the destination hierarchy the request was
         * authorised for. A pool account may have arrived from any
         * classification (the ready pool is global); from here it belongs to
         * the branch that activated it.
         */
        /*
         * The attempt's Place, while it is still a live pair with the
         * attempt's Entity: one retired between approval and this moment is
         * not written onto the account (owner, 2026-10-20 — a Place is
         * optional, an invalid pair is never written). The completed audit
         * row says so.
         */
        $place = $job->entity_id === null
            ? null
            : $this->destinations->usablePlaceOf((int) $job->entity_id, $job->distribution_place_id === null ? null : (int) $job->distribution_place_id);
        $placeDropped = $job->entity_id !== null && $job->distribution_place_id !== null && $place === null;

        $accountData = [
            'entity' => $job->entity,
            'distribution_place' => $placeDropped ? null : $job->distribution_place,
            'package' => $job->package->value,
            'manual_package_confirmed_at' => null,
            'commercial_plan_id' => $job->commercial_plan_id,
            'commercial_plan_price_id' => $job->commercial_plan_price_id,
            // One frozen price per account: a fixed plan's version or a
            // configuration's quote. The job carries at most one of them.
            'commercial_price_quote_id' => $job->commercial_price_quote_id,
            'account_name' => $this->formatter->customerAccountLine($job),
            'service_status' => ServiceStatus::Active->value,
            'activated_at' => now(),
            'activated_by_user_id' => $actor->id,
            'classification_id' => $job->classification_id ?? $account->classification_id,
            'entity_id' => $job->entity_id ?? $account->entity_id,
            /*
             * The attempt's live Place — none included — whenever the
             * attempt names its Entity. A New Activation may finish with no
             * «الجهة الفرعية» (owner, 2026-10-20), and falling back to the
             * account's own column then would hand the new branch whatever
             * Place a pool account carried from its previous life: another
             * Entity's, an invalid pair nobody chose. Only an attempt from
             * before the hierarchy existed, with no Entity, leaves it alone.
             */
            'distribution_place_id' => $job->entity_id !== null
                ? $place?->id
                : $account->distribution_place_id,
        ];

        /*
         * `ut` survives only for jobs created before V2; every new job is
         * `serial`. The serial lands normalised so the stored value and any
         * later lookup meet on one form.
         */
        if ($job->identifier_type === 'ut') {
            $accountData['ut_number'] = $job->identifier_value;
        } else {
            $accountData['serial_number'] = SerialNumber::normalize($job->identifier_value);
        }

        /*
         * An import once left this account half-mapped and a human was going
         * to decide its classification. The activation just did, with more
         * authority than any mapping screen — and MySQL's CHECK refuses a
         * classification_id while the pending pair is set, so clearing it is
         * correctness, not tidiness.
         */
        if ($account->pending_classification_hash !== null) {
            $accountData['pending_classification_name'] = null;
            $accountData['pending_classification_hash'] = null;
        }

        /*
         * V1-era compatibility, removed with the allocation columns: a job
         * approved before V2 reserved its account through `allocation_status`,
         * and leaving that hold behind would strand the row as "reserved"
         * forever. V2-era accounts never carry it, so this never fires for
         * them.
         */
        if ($account->allocation_status === AllocationStatus::Reserved) {
            $accountData['allocation_status'] = AllocationStatus::Activated;
            $accountData['reserved_at'] = null;
        }

        $planBefore = AccountCommercialPlanHistory::stateOf($account);
        $account->forceFill($accountData)->save();
        $this->planHistory->record($account, $planBefore, AccountCommercialPlanHistory::SOURCE_NEW_ACTIVATION, (string) $submission->reference, $actor);

        $submission->forceFill([
            'status' => IntakeSubmission::STATUS_DONE,
            'status_updated_by_user_id' => $actor->id,
            'status_updated_at' => now(),
        ])->save();

        // Whatever is still outstanding for this job stops being pressable, so
        // a stale Telegram button cannot overturn this.
        IntakeActivationAction::where('activation_job_id', $job->id)
            ->where('action', ActivationActionType::Fail->value)
            ->update(['invalidated_at' => now(), 'updated_at' => now()]);
        IntakeActivationAction::where('activation_job_id', $job->id)
            ->whereNull('consumed_at')
            ->update(['invalidated_at' => now(), 'updated_at' => now()]);

        $this->audit->success('starlink-intake', 'intake.activation.completed', $actor, [
            'activation_job_id' => $job->id,
            'submission_id' => $submission->id,
            'starlink_account_id' => $account->id,
            ...($placeDropped ? ['place_note' => ExistingAccountResolution::PLACE_NOT_SELECTABLE] : []),
        ]);
        $this->audit->success('starlink-intake', 'intake.activation.account_activated', $actor, [
            'activation_job_id' => $job->id,
            'starlink_account_id' => $account->id,
        ]);

        /*
         * The account is active and its provider details are still unknown.
         *
         * Queued here, in the transition, rather than at either button that
         * reaches it: there is a Telegram callback, a web endpoint and a
         * recovery command, and queueing at the surface would be three places
         * to remember with one of them eventually forgotten.
         *
         * Inside the transaction on purpose — a work item for an activation
         * that rolled back would be a queue entry for something that never
         * happened. Idempotent on the activation, so pressing "تم التفعيل"
         * twice does not queue the account twice or reopen finished work.
         */
        $this->dataEntry->enqueue($job, $account);

        return new ActivationProcessResult('activated', $job->fresh(), newlyProcessed: true);
    }

    private function applyFailure(
        IntakeActivationJob $job,
        StarlinkAccount $account,
        IntakeSubmission $submission,
        User $actor,
        string $reason,
        ?IntakeActivationFailurePrompt $prompt,
        string $reasonCode,
    ): void {
        $job->forceFill([
            'status' => ActivationStatus::Failed,
            'failure_reason' => $reason,
            'failure_reason_code' => $reasonCode,
            'processed_by_user_id' => $actor->id,
            'processed_at' => now(),
        ])->save();

        /*
         * Failure is case-shaped, and the shape is decided by whether the
         * account owned this serial BEFORE the request:
         *
         *  - Case A (it did): the device exists and still awaits activation,
         *    so the serial stays and the status returns to `غير مفعل بعد` —
         *    the retry arrives as a fresh Case A request.
         *  - Case C (it did not): binding deliberately wrote nothing, so there
         *    is nothing to undo. The account walks away still `جاهز للتفعيل`,
         *    never having seen the serial.
         *
         * Either way the operational hierarchy, notes, row colour, financial
         * fields, ownership and availability survive untouched — covered by
         * ActivationFailurePreservesOperationalDataTest.
         */
        $accountData = [];

        if ($this->accountOwnsSerial($job, $account)) {
            $accountData['service_status'] = ServiceStatus::NotYetActivated->value;
        }

        /*
         * V1-era compatibility, the failure half: an account reserved by the
         * old allocator must be released the way the old workflow released it,
         * or it stays "reserved" with no job holding it. Never fires for a
         * V2-era account — V2 never wrote these columns at binding.
         */
        if ($account->allocation_status === AllocationStatus::Reserved) {
            $accountData['allocation_status'] = AllocationStatus::Available;
            $accountData['inventory_service_status'] = InventoryServiceStatus::INACTIVE;
            $accountData['entity'] = null;
            $accountData['distribution_place'] = null;
            $accountData['package'] = null;
            $accountData['manual_package_confirmed_at'] = null;
            $accountData['reserved_at'] = null;
        }

        if ($accountData !== []) {
            // Quiet: the mirror shim must not reinterpret a failure write.
            $account->forceFill($accountData)->saveQuietly();
        }

        /*
         * The activation outcome is failed, but Billing has still made the
         * terminal decision for this request. Leaving the submission pending
         * made it reappear in the Operator queue after the active job stopped
         * masking the generic completion buttons.
         */
        $submission->forceFill([
            'status' => IntakeSubmission::STATUS_NOT_DONE,
            'status_updated_by_user_id' => $actor->id,
            'status_updated_at' => now(),
        ])->save();

        // Only the Telegram path has one; the web supplies its reason directly.
        if ($prompt !== null) {
            $prompt->status = FailurePromptStatus::Consumed;
            $prompt->save();
        }

        IntakeActivationAction::where('activation_job_id', $job->id)->update([
            'consumed_at' => now(),
            'invalidated_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->success('starlink-intake', 'intake.activation.failure_reason_accepted', $actor, [
            'activation_job_id' => $job->id,
            'failure_prompt_id' => $prompt?->id,
            'reason_present' => true,
            'reason_code' => $reasonCode,
        ]);
        $this->audit->success('starlink-intake', 'intake.activation.failed', $actor, [
            'activation_job_id' => $job->id,
            'submission_id' => $submission->id,
            'starlink_account_id' => $account->id,
            'reason_present' => true,
        ]);
        $this->audit->success('starlink-intake', 'intake.activation.account_released', $actor, [
            'activation_job_id' => $job->id,
            'starlink_account_id' => $account->id,
        ]);
    }

    /** The same shape the Telegram reply must satisfy. Null when unusable. */
    private function normaliseReason(string $reason): ?string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > 500 || str_starts_with($reason, '/')) {
            return null;
        }

        return $reason;
    }

    /**
     * Which open failure question an answer closes — never a guess (TG-02).
     *
     * An answer that names its question is bound to it and to nothing else: a
     * button on the question's message, or a reply to it. Named but no longer
     * open (answered, cancelled, abandoned) is `stale_prompt`, and nothing
     * changes — a late reply to an old question never closes the new one. An
     * answer that names none is taken only when exactly one question is open;
     * two — rows from before one-question-per-supplier — are
     * `ambiguous_prompt`, and the supplier is asked to reply to the one they
     * mean. A reply to some other message names nothing.
     *
     * @return array{0:string,1:?IntakeActivationFailurePrompt} `ok`, `no_prompt`, `stale_prompt` or `ambiguous_prompt`
     */
    private function answeredPrompt(int $actorId, ?int $messageId, bool $lock): array
    {
        $named = $messageId === null ? null : IntakeActivationFailurePrompt::query()
            ->where('billing_user_id', $actorId)->where('telegram_message_id', $messageId)
            ->orderByDesc('id')->first();
        if ($named !== null) {
            $prompt = $lock ? IntakeActivationFailurePrompt::query()->lockForUpdate()->find($named->id) : $named;

            return $prompt !== null && $prompt->status === FailurePromptStatus::Ready
                ? ['ok', $prompt]
                : ['stale_prompt', $prompt];
        }

        $open = IntakeActivationFailurePrompt::query()
            ->where('billing_user_id', $actorId)->where('active_slot', 1)
            ->where('status', FailurePromptStatus::Ready->value)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderBy('id')->limit(2)->get();

        return match ($open->count()) {
            0 => ['no_prompt', null],
            1 => ['ok', $open->first()],
            default => ['ambiguous_prompt', null],
        };
    }

    /**
     * A question whose time ran out, found when the supplier pressed «❌»
     * again: abandoned, its job back to waiting and its buttons usable again.
     */
    private function abandonExpired(IntakeActivationFailurePrompt $prompt, ?IntakeActivationJob $job, User $actor): void
    {
        $prompt->status = FailurePromptStatus::Abandoned;
        $prompt->save();
        if ($job?->status === ActivationStatus::AwaitingFailureReason) {
            $job->status = ActivationStatus::Pending;
            $job->save();
        }
        IntakeActivationAction::where('activation_job_id', $prompt->activation_job_id)->update([
            'claimed_by_user_id' => null, 'claimed_at' => null, 'consumed_at' => null,
            'invalidated_at' => null, 'updated_at' => now(),
        ]);
        $this->audit->error('starlink-intake', 'intake.activation.failure_prompt_expired', $actor, [
            'activation_job_id' => $prompt->activation_job_id,
            'failure_prompt_id' => $prompt->id,
        ]);
    }

    private function lockAction(string $token): ?IntakeActivationAction
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token) !== 1) {
            return null;
        }

        return IntakeActivationAction::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
    }

    private function actionUsable(IntakeActivationAction $action): bool
    {
        return $action->expires_at->isFuture()
            && $action->consumed_at === null
            && $action->invalidated_at === null;
    }

    /**
     * Case A: the account carried this job's serial before the request — the
     * device is the account's own. Case C (a pool account) never received the
     * serial, because binding writes nothing to the account.
     */
    public function accountOwnsSerial(IntakeActivationJob $job, StarlinkAccount $account): bool
    {
        return $job->identifier_type !== 'ut'
            && $account->serial_number !== null
            && SerialNumber::normalize($account->serial_number) === SerialNumber::normalize($job->identifier_value);
    }

    /**
     * Whether a decision may be taken on this job with this account — shared
     * by every transition here and by `ActivationRolloverService`.
     */
    public function processableRelationship(IntakeActivationJob $job, StarlinkAccount $account): bool
    {
        /*
         * V2 dropped two clauses deliberately. `allocation_status = reserved`
         * described the old allocator's hold; the hold is now the active job
         * itself, already proven by the status guards and the unique
         * active-slot index before this runs. The classification equality
         * described the old per-classification pool; the ready pool is global,
         * so a job may legitimately hold an account filed under any
         * classification. Device type stays: the activation email and the
         * account-number grammar both depend on it.
         */
        return $job->starlink_account_id === $account->id
            && $job->classification_id !== null
            && $account->device_type === $job->device_type;
    }

    private function invalidAction(string $status): ActivationProcessResult
    {
        $this->audit->denied('starlink-intake', 'intake.activation.callback_invalid', null, ['reason' => $status]);

        return new ActivationProcessResult($status);
    }
}
