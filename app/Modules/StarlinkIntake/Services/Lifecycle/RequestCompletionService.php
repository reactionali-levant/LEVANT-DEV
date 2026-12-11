<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\PlanChange\ManualCommercialPlanApplication;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeCompletionContext;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeDataEntryFollowUp;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Finalising a request — ONE boundary, for every type and both outcomes.
 *
 * ## The outcome comes from the draft, never from the button
 *
 * `cf:done:<id>` says "finish this request" and nothing else. WHICH outcome is
 * read from `intake_completion_drafts.target_status`, written when the operator
 * pressed «تم …» or «لم يتم …» and durable ever since.
 *
 * That is not ceremony. A callback is a string a phone sent minutes ago: an
 * operator who staged `done`, changed their mind, staged `not_done` and then
 * tapped a إنهاء button rendered before the correction would otherwise commit
 * the outcome they had already replaced. The draft is the business truth and
 * the button is a request to act on it.
 *
 * A draft with NO staged outcome — every one open when this deployed — is
 * refused rather than guessed. Inferring `done` would be almost always right,
 * and "almost always" is not a basis for completing somebody's request,
 * changing an account and telling a customer it happened. The operator presses
 * the outcome again; the draft is reused and nothing they typed is lost.
 *
 * ## The account effect is conditional on BOTH facts
 *
 * `done` AND a request type that has a lifecycle effect. A `not_done` means the
 * operation did not happen, so there is nothing to write however the type is
 * classified; a fault has nothing to write whatever the outcome. In either case
 * no service status moves, no financial status is applied, no note is appended
 * and NO data-entry task is created — a completion card existing is not a
 * reason to queue workbook work for an account nobody touched.
 *
 * A successful manual plan change has no account write either, but explicitly
 * owes a Data Entry task (2026-10-24). Its immutable request snapshot is marked
 * manual and never promoted to provider-verification evidence.
 *
 * ## Nothing reaches the customer until this commits
 *
 * The requester used to be told the moment an outcome was pressed, and offered
 * a note afterwards. The owner reversed it. Now the note is captured first and
 * travels WITH the completion notice, and a rolled-back transaction produces
 * zero "your request is complete" messages — because the only send is after the
 * commit returned.
 *
 * One transaction writes the request, the account and the follow-up task, and
 * every Telegram call happens after it has committed. That order is the whole
 * design:
 *
 *   * a customer told "تم الإيقاف" for a write that then rolled back has been
 *     lied to, and nothing later un-tells them;
 *   * an HTTP call inside a transaction holds row locks open for as long as
 *     Telegram feels like taking, and a timeout there would roll back an
 *     account change that was already correct.
 *
 * ## Idempotent by the state it reads, not by a token
 *
 * The `st:`/`cf:` buttons carry no one-time token — unlike the activation
 * workflow, whose `intake_activation_actions` rows are consumed under a lock.
 * Adding that machinery here would be the more uniform answer; the reason this
 * does not is that the guard is already available and cheaper: the submission's
 * own status, read under `lockForUpdate()` inside the transaction. A second
 * press finds the request no longer pending and does nothing at all — no second
 * status write, no second appended note, no second task, no second
 * notification.
 *
 * The draft row is deleted on success, so a repeat cannot re-apply what it
 * held either.
 */
final readonly class RequestCompletionService
{
    public function __construct(
        private IntakeAuthorizationService $authorization,
        private ActivationDataEntryQueue $dataEntry,
        private CompletionCardCopy $copy,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
        private DataEntryNotifier $dataEntryNotifier,
        private RequestNoticeRelay $noticeRelay,
        private PlanChangeDataEntryFollowUp $planChangeDataEntry,
        private ManualCommercialPlanApplication $manualCommercialPlan,
    ) {}

    /**
     * Finalise the request and run every effect it carries — surface-neutral.
     *
     * This is `finish()` without the operator's Telegram chat: the transaction,
     * the requester's notification and the data-entry notice, and nothing that
     * assumes the operator is standing in a chat window. The Requests page
     * calls it directly, which is how the web stopped writing `status = done`
     * and calling that a completion.
     *
     * Returns the completed request, or null when there was nothing left to do
     * — the caller turns that into a conflict rather than a second completion.
     *
     * @throws CompletionAccountNotFound when a lifecycle `done` names no
     *                                   account; nothing changed and the request is still pending
     * @throws Throwable when the transaction fails; the caller decides what to
     *                   tell whoever asked, and nobody is told it worked.
     */
    /**
     * @param  ?int  $expectedRevision  when given, the completion aborts under
     *                                  the lock if the request's `command_revision`
     *                                  has moved since the caller decided — so a
     *                                  conversion racing the completion cannot turn
     *                                  a verified-plan-change `done` into a write
     *                                  for a different command with no evidence.
     *                                  Conversion/restoration always bump the
     *                                  revision, so pinning it pins the command too.
     * @param  array<string,mixed>  $auditContext  merged into the completion audit
     *                                             row (e.g. `channel`, the evidence
     *                                             execution) — never secret values.
     */
    public function complete(
        IntakeOperator $operator,
        IntakeSubmission $submission,
        string $targetStatus = IntakeSubmission::STATUS_DONE,
        ?int $expectedRevision = null,
        array $auditContext = [],
    ): ?CompletedRequest {
        /*
         * The web states its own outcome, because it has no card to read one
         * from. The Requests page is a form the operator just submitted, so the
         * choice is current and explicit — which is exactly the thing a stale
         * Telegram callback is not, and why `finish()` refuses to take one.
         */
        $outcome = $this->commit($operator, $submission, $targetStatus, $expectedRevision, $auditContext);
        if ($outcome === null) {
            return null;
        }

        $this->notifyCustomer($outcome->submission, $outcome->status);
        $this->dataEntryNotifier->notify($outcome);

        return $outcome;
    }

    /**
     * Commit the completion, then tell everybody who needs to know.
     */
    /**
     * Finalise the request.
     *
     * Returns whether THIS call finalised it, which the caller needs in order
     * to offer the customer-facing note exactly once: a second press of إنهاء
     * is idempotent and must not re-open a prompt the operator already answered.
     */
    public function finish(IntakeOperator $operator, string $chatId, IntakeSubmission $submission): ?CompletedRequest
    {
        try {
            $outcome = $this->commit($operator, $submission);
        } catch (CompletionAccountNotFound $e) {
            /*
             * Not a database fault, and told apart from one: the number this
             * request was filed under names no account, so the stop or
             * reactivation had nowhere to land and nothing was written. The
             * request is still pending with its draft, and the operator is
             * told what to check — and that «لم يتم» is still open to them.
             */
            $this->telegram->sendMessage($chatId, $this->copy->refused($this->copy->accountNotFound($e->accountNumber)));

            return null;
        } catch (ValidationException $e) {
            $this->telegram->sendMessage($chatId, $this->copy->refused(
                $e->errors()['status'][0] ?? 'تعذّر إنهاء الطلب. راجع بياناته ثم أعد المحاولة.',
            ));

            return null;
        } catch (Throwable $e) {
            /*
             * The database refused. The customer is deliberately told nothing:
             * "your request is complete" for a write that did not happen is the
             * one message that cannot be corrected afterwards, because the
             * person has already acted on it.
             */
            Log::error('intake.completion.failed', [
                'submission_id' => $submission->id,
                'command' => $submission->command,
                'exception' => $e->getMessage(),
            ]);
            $this->telegram->sendMessage($chatId, $this->copy->refused('حدث خطأ أثناء الحفظ. لم يتم إنهاء الطلب.'));

            return null;
        }

        if ($outcome === null) {
            /*
             * Three reasons, told apart because the operator's next move
             * differs.
             *
             * A request that is no longer pending was finished by an earlier
             * press and there is nothing to do. One awaiting a Supervisor is not
             * the operator's yet. A draft with no staged outcome is a card from
             * before staging existed, and pressing the outcome again both
             * rescues it and keeps whatever was typed.
             */
            $fresh = $submission->fresh();
            $this->telegram->sendMessage(
                $chatId,
                match (true) {
                    $fresh?->status !== IntakeSubmission::STATUS_PENDING => $this->copy->alreadyFinished(),
                    $fresh->hasActiveSupplierHandoff() => $this->copy->refused($this->copy->awaitingSupplier()),
                    ! $fresh->isOperatorActionable() => $this->copy->refused($this->copy->awaitingApproval()),
                    default => $this->copy->refused($this->copy->outcomeMissing()),
                },
            );

            return null;
        }

        /*
         * Customer and lifecycle notices follow the commit.
         *
         * The requester's notification is the one message that cannot be
         * un-sent, so it happens only once the transaction has returned.
         * Lifecycle Data Entry is told when an account moved. A manual plan
         * change registered its own after-commit notice with an explicit manual
         * source; `notify()` has no lifecycle effect to announce for that task.
         * A `not_done` and a fault produce no task.
         */
        $this->notifyCustomer($outcome->submission, $outcome->status);
        $this->dataEntryNotifier->notify($outcome);

        return $outcome;
    }

    /**
     * The transaction. Returns null when there was nothing left to do.
     */
    private function commit(
        IntakeOperator $operator,
        IntakeSubmission $submission,
        ?string $explicitTarget = null,
        ?int $expectedRevision = null,
        array $auditContext = [],
    ): ?CompletedRequest {
        try {
            return $this->commitInTransaction($operator, $submission, $explicitTarget, $expectedRevision, $auditContext);
        } catch (CompletionAccountNotFound $e) {
            // Audited after the rollback, so the refusal is recorded even
            // though everything the completion would have written is gone.
            $this->audit->error('starlink-intake', 'intake.request.completion_refused', $operator->user, [
                'submission_id' => $e->submissionId,
                'reason' => $e->getMessage(),
                // Ours, and already printed on the request itself.
                'account_number' => $e->accountNumber,
            ]);

            throw $e;
        } catch (ValidationException $e) {
            $this->audit->error('starlink-intake', 'intake.request.completion_refused', $operator->user, [
                'submission_id' => $submission->id,
                'reason' => 'invalid_plan_change_completion',
            ]);

            throw $e;
        }
    }

    /**
     * @throws CompletionAccountNotFound when the account effect has nowhere to land
     */
    private function commitInTransaction(
        IntakeOperator $operator,
        IntakeSubmission $submission,
        ?string $explicitTarget,
        ?int $expectedRevision = null,
        array $auditContext = [],
    ): ?CompletedRequest {
        return DB::transaction(function () use ($operator, $submission, $explicitTarget, $expectedRevision, $auditContext): ?CompletedRequest {
            // A manual plan change only reads its account. Take that shared
            // lock before the request, matching provider verification's order;
            // the context is checked only after the normal authority checks.
            $planChangeContext = $explicitTarget === IntakeSubmission::STATUS_NOT_DONE ? null
                : $this->planChangeDataEntry->lockAccountBeforeCompletion($submission);
            $locked = IntakeSubmission::query()->whereKey($submission->getKey())->lockForUpdate()->first();

            // The idempotency guard. Read under the lock, so two presses
            // arriving together serialise and the second sees a finished row.
            if ($locked === null || $locked->status !== IntakeSubmission::STATUS_PENDING) {
                return null;
            }

            // The caller's evidence was gathered against a specific revision
            // (the agent's verified-execution gate). A conversion racing between
            // that gate and this lock bumps the revision and may change the
            // command, so refuse rather than complete a different request than
            // the one the evidence proved. The web passes null and is unaffected.
            if ($expectedRevision !== null && (int) $locked->command_revision !== $expectedRevision) {
                return null;
            }

            // Telegram resolved and eager-loaded this actor before the account
            // wait. A cached user must not keep working after being disabled
            // or rebound while waiting. Refresh the SAME identity only after
            // the locks, without borrowing a new user's rights on that row.
            $actingOperator = $locked->command === 'plan_change'
                ? $this->currentPlanChangeOperator($operator, $explicitTarget === null)
                : $operator;
            if ($actingOperator === null) {
                return null;
            }

            // Re-checked inside the transaction rather than trusted from the
            // callback: an operator's assignment can change between the press
            // and the write — and so can who owns the request (2026-10-22).
            if (! $this->authorization->operatorMayWork($actingOperator, $locked)) {
                return null;
            }

            /*
             * The Supervisor approval gate, enforced here and not only in the
             * menus. A request waiting on a Supervisor — or refused by one — is
             * not an Operator's to complete, from Telegram or from the web.
             *
             * It matters most for a converted request: fault → reactivation
             * puts the request back to `approval_status = pending`, and a draft
             * or a web form from before the conversion must not finish it
             * without the approval the new type needs.
             */
            if (! $locked->isOperatorActionable()) {
                return null;
            }

            $draft = IntakeCompletionDraft::query()
                ->where('submission_id', $locked->getKey())
                ->lockForUpdate()
                ->first();

            /*
             * The outcome, from the durable draft. See the class note: a
             * callback is a string a phone sent minutes ago, and a draft with
             * no staged outcome is refused rather than guessed.
             */
            /*
             * The caller's own outcome wins where it has one, and only the web
             * does: it is a form somebody just submitted. Telegram passes none,
             * so the DRAFT decides there — a callback is a string a phone sent
             * minutes ago, and a draft with no staged outcome is refused rather
             * than guessed.
             */
            $target = $explicitTarget ?? $draft?->stagedStatus();
            if (! in_array($target, [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE], true)) {
                return null;
            }

            /*
             * An account effect needs BOTH facts. `not_done` means the operation
             * did not happen; a request type with no lifecycle effect has
             * nothing to write either way.
             */
            return $this->finalise($locked, $draft, $target, $actingOperator->user, $auditContext, $planChangeContext);
        }, 3);
    }

    /**
     * Fresh authority for the same caller, not a replacement identity.
     *
     * Telegram must still answer the original sender's chat, using the same
     * predicates as OperatorBotService::activeOperator(). The web proves its
     * identity through the session, so a linked chat is not required there.
     */
    private function currentPlanChangeOperator(IntakeOperator $operator, bool $fromTelegram): ?IntakeOperator
    {
        $query = IntakeOperator::query()
            ->with('user')
            ->whereKey($operator->getKey())
            ->where('user_id', $operator->user_id)
            ->where('is_active', true);

        if ($fromTelegram) {
            $chatId = trim((string) $operator->telegram_id);
            if ($chatId === '') {
                return null;
            }
            $query->where('telegram_id', $chatId)
                ->whereHas('user', fn ($user) => $user->whereNull('disabled_at')->where('telegram_chat_id', $chatId));
        }

        return $query->first();
    }

    /**
     * The supplier's «✅» on a «إحالة للمورد» finishes the request it was
     * asked about — through this boundary, so it obeys every invariant an
     * Operator's «إنهاء» does: the request row lock, idempotency by the
     * request's own status, the lifecycle account effect on the account the
     * request names (locked, matched exactly, or nothing is written), the
     * Data Entry work that effect owes, and an audit row.
     *
     * It is not an Operator's completion, and does not pretend to be one. No
     * Operator identity is borrowed: the actor is the supplier who answered,
     * named on `status_updated_by_user_id` and on the audit row beside the
     * handoff that carried the answer. And the gate is not
     * `isOperatorActionable()` — which is false for exactly this request,
     * because the supplier holds it — but the same facts asked of the
     * supplier: still pending, its approval settled, THIS handoff the one it
     * is waiting on, and no Operator outcome already staged.
     *
     * The answer is `done` and nothing else: the supplier says the one open
     * question is settled. No financial status, internal account note or
     * customer note is written — those are an Operator's words, and the
     * supplier typed none.
     *
     * Runs INSIDE the caller's transaction (`SupplierHandoffService::resolve()`),
     * which has already locked the request row and then the handoff row — the
     * one order every handoff decision takes. A refusal writes nothing, so the
     * caller can still record the answer and hand the request back.
     *
     * @return CompletedRequest|string the completion, or why there was none —
     *                                 an `IntakeSupplierHandoff::COMPLETION_*` value
     */
    public function completeForSupplierLocked(IntakeSubmission $locked, IntakeSupplierHandoff $handoff, User $supplier): CompletedRequest|string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A supplier completion runs inside the handoff decision transaction.');
        }

        // Finished some other way first: nothing to do, and nothing owed.
        if ($locked->status !== IntakeSubmission::STATUS_PENDING) {
            return IntakeSupplierHandoff::COMPLETION_REQUEST_NOT_OPEN;
        }
        if (! $handoff->isActive() || (int) $handoff->submission_id !== (int) $locked->getKey()
            || ! in_array($locked->approval_status, [IntakeSubmission::APPROVAL_NOT_REQUIRED, IntakeSubmission::APPROVAL_APPROVED], true)) {
            return IntakeSupplierHandoff::COMPLETION_NOT_ACTIONABLE;
        }

        /*
         * A handoff cannot be created over a draft and no draft can be opened
         * while one is active, so this is the guard behind those two rather
         * than a path anybody takes. Should it ever fire, the Operator's
         * staged outcome is theirs to finish: the supplier's answer never
         * overrides it, and it is never published as the supplier's.
         */
        if (IntakeCompletionDraft::query()->where('submission_id', $locked->getKey())->lockForUpdate()->exists()) {
            return IntakeSupplierHandoff::COMPLETION_DRAFT_STAGED;
        }

        try {
            return $this->finalise($locked, null, IntakeSubmission::STATUS_DONE, $supplier, [
                'channel' => 'supplier_handoff',
                'handoff_id' => $handoff->id,
            ]);
        } catch (CompletionAccountNotFound $e) {
            // Thrown by the account lookup, before any write: the request is
            // untouched and goes back to its Operator, exactly as an Operator's
            // «تم» on the same request is refused.
            $this->audit->error('starlink-intake', 'intake.request.completion_refused', $supplier, [
                'submission_id' => $e->submissionId,
                'reason' => $e->getMessage(),
                'account_number' => $e->accountNumber,
                'channel' => 'supplier_handoff',
                'handoff_id' => $handoff->id,
            ]);

            return IntakeSupplierHandoff::COMPLETION_ACCOUNT_NOT_MATCHED;
        }
    }

    /**
     * After a supplier completion committed: Data Entry hears about an account
     * that moved, exactly as after an Operator's. The requester's message is
     * the handoff's own durable delivery (`SupplierHandoffDeliveryService`), so
     * a Telegram failure here is retried rather than lost.
     */
    public function announceSupplierCompletion(CompletedRequest $completed): void
    {
        try {
            $this->dataEntryNotifier->notify($completed);
        } catch (Throwable $e) {
            // The completion committed; the task is in the queue and on the web page.
            report($e);
        }
    }

    /**
     * The completion itself, whoever decided it: the account effect, the
     * request's status, the Data Entry work it owes, the draft's end and the
     * audit row. The caller holds the request's row lock and has decided this
     * completion may happen.
     *
     * @param  array<string,mixed>  $context  how it was decided, for the audit row
     *
     * @throws CompletionAccountNotFound rolls back every write in this completion
     */
    private function finalise(
        IntakeSubmission $locked,
        ?IntakeCompletionDraft $draft,
        string $target,
        User $actor,
        array $context,
        ?PlanChangeCompletionContext $planChangeContext = null,
    ): CompletedRequest {
        $effect = $target === IntakeSubmission::STATUS_DONE
            ? RequestLifecycleEffect::forCommand((string) $locked->command)
            : null;

        $manualPlanChange = $target === IntakeSubmission::STATUS_DONE && $locked->command === 'plan_change';
        $account = $effect === null ? ($manualPlanChange ? $planChangeContext?->account : null) : $this->lockAccountFor($locked);

        $applied = [];
        if ($account !== null && $effect !== null) {
            $applied = $this->applyToAccount($account, $draft, $effect, $locked);
        }

        /*
         * The customer-facing note moves out of the draft and onto the
         * request, which is its canonical home — the column `/ملاحظة` reads
         * and the requester's own screens render. It was held in the draft
         * until now precisely so a half-finished card could not publish an
         * operator's draft to the person they were still deciding what to
         * tell.
         *
         * `note` is set rather than appended: this is the completion's own
         * message, and the append path belongs to `/ملاحظة` afterwards.
         */
        $fields = [
            'status' => $target,
            'status_updated_by_user_id' => $actor->id,
            'status_updated_at' => now(),
        ];
        if ($draft?->hasCustomerNote() === true) {
            $fields['note'] = (string) $draft->customer_note;
        }
        $locked->forceFill($fields)->save();

        // Lifecycle work follows an account write. A manual plan change makes
        // its OWN commercial account write — operator-confirmed, never
        // provider-verified — applying the request's authorized target plan and
        // frozen price, then still owes Data Entry.
        $manualPlan = null;
        $task = null;
        if ($account !== null && $effect !== null) {
            $task = $this->dataEntry->enqueueForSubmission($locked, $account, $effect->operation);
        } elseif ($manualPlanChange) {
            if ($account !== null) {
                $manualPlan = $this->manualCommercialPlan->apply($locked, $account, $actor);
            }
            $task = $this->planChangeDataEntry->queueManualCompletion($locked, $actor, $planChangeContext);
        }

        $draft?->delete();

        $this->audit->success('starlink-intake', 'intake.request.completed', $actor, $context + [
            'submission_id' => $locked->id,
            'reference' => $locked->reference,
            'status' => $target,
            'operation' => $effect?->operation ?? ($manualPlanChange ? ActivationDataEntryTask::OPERATION_PLAN_CHANGE : null),
            'service_status' => $effect?->serviceStatus->value,
            // Names of what changed, never the values: an account note is
            // business content and the audit trail is not a copy of it. A
            // manual plan change's commercial fields are named here too.
            'account_fields' => array_values(array_unique(array_merge(
                array_keys($applied),
                $manualPlan !== null ? array_keys($manualPlan['fields']) : [],
            ))),
            'account_id' => $account?->id,
            'data_entry_task_id' => $task?->id,
            'customer_note_present' => $draft?->hasCustomerNote() === true,
            // operator-confirmed commercial application: applied | deferred
            // (next cycle) | skipped (legacy); null for non-plan-change.
            'manual_plan_outcome' => $manualPlan['outcome'] ?? null,
        ]);

        return new CompletedRequest(
            submission: $locked,
            account: $account,
            effect: $effect,
            task: $task,
            financialStatus: $applied['financial_status'] ?? null,
            accountNote: $applied['notes'] ?? null,
            status: $target,
        );
    }

    /**
     * The account this request names, locked — or the completion is refused.
     *
     * This used to return null and let the request complete anyway, on the
     * reasoning that the operator had done the work. The result was a request
     * reading «تم» over a device that was never stopped or reactivated, no
     * data-entry item, and a log line nobody read. A completion whose account
     * effect cannot find its target is not a success, so it now throws and the
     * transaction rolls back: the request stays pending, the draft keeps what
     * was typed, and the operator is told which number did not resolve.
     *
     * Matched exactly on the number the request was filed under, and nothing
     * else: no fallback to a serial, a KIT or a similar number. Choosing a
     * different account to write to is a decision, not a lookup.
     *
     * @throws CompletionAccountNotFound
     */
    private function lockAccountFor(IntakeSubmission $submission): StarlinkAccount
    {
        $number = trim((string) $submission->identifier_value);

        $account = $number === '' ? null : StarlinkAccount::query()
            ->where('account_number', $number)
            ->lockForUpdate()
            ->first();

        if ($account === null) {
            throw new CompletionAccountNotFound((int) $submission->id, $number);
        }

        return $account;
    }

    /**
     * Write the effect and whatever optional fields were given.
     *
     * @return array<string,string> the columns written, for the audit row
     */
    private function applyToAccount(
        StarlinkAccount $account,
        ?IntakeCompletionDraft $draft,
        RequestLifecycleEffect $effect,
        IntakeSubmission $submission,
    ): array {
        $fields = ['service_status' => $effect->serviceStatus->value];

        /*
         * Optional means optional. A skipped financial status leaves whatever
         * the account already had — clearing it because nobody typed one would
         * destroy a value somebody else entered, and "I had nothing to add" is
         * not "there is nothing".
         */
        if ($draft?->hasFinancialStatus() === true) {
            $fields['financial_status'] = (string) $draft->financial_status;
        }

        if ($draft?->hasAccountNote() === true) {
            $fields['notes'] = $this->appendNote($account, $submission, (string) $draft->account_note);
        }

        // Quiet: this is a lifecycle write, and the model's observers exist for
        // domain transitions this is not making.
        $account->forceFill($fields)->saveQuietly();

        return $fields;
    }

    /**
     * Add to the account's notes without destroying what is there.
     *
     * Appended rather than replaced, with the request reference so a reader can
     * tell which operation left it. Anything else loses the note somebody wrote
     * last month to whoever completes a request today.
     */
    private function appendNote(StarlinkAccount $account, IntakeSubmission $submission, string $note): string
    {
        $stamp = '['.($submission->reference ?? $submission->id).']';
        $line = $stamp.' '.$note;

        $existing = trim((string) $account->notes);

        return $existing === '' ? $line : $existing."\n".$line;
    }

    /**
     * The customer hears that their request is done, and nothing else.
     *
     * Explicitly NOT the internal account note. That note is written for
     * whoever opens the account next; sending it to the customer would publish
     * an internal remark to the person it is about.
     */
    private function notifyCustomer(IntakeSubmission $submission, string $status): void
    {
        $chat = (string) $submission->sender_telegram_id;
        if (preg_match('/^\d{1,32}$/', $chat) !== 1) {
            return;
        }

        $anchor = $submission->confirmation_telegram_message_id;
        $text = $this->copy->customerCompleted($submission, $status);
        $sent = $this->telegram->sendMessage(
            $chat,
            $text,
            // Threaded onto the requester's own confirmation when one was
            // recorded; a null anchor is a plain send, exactly as before.
            replyToMessageId: $anchor === null ? null : (int) $anchor,
        );
        // Their support relay sees it only for a request of its own
        // Classification (`RequestNoticeRelay`).
        if ($sent) {
            $this->noticeRelay->mirror($submission, $text);
        }
    }
}
