<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * A verified change or an authorized manual «تم تغيير الباقة» owes Data Entry
 * a follow-up (owner, 2026-10-24).
 *
 * Provider evidence still queues on the first VERIFIED report or live sync.
 * Manual completion queues its own immutable request snapshot, explicitly
 * labelled manual: it does not invent an execution, prove a provider result,
 * change account state or release an uncertain provider write.
 *
 * In the triggering transaction, so the task commits with that decision; its
 * one Telegram notice goes after that commit, and only for an item created by
 * this call — a repeated report, sync or completion finds the item
 * already there (`(submission_id, operation)` is unique) and sends nothing.
 */
final readonly class PlanChangeDataEntryFollowUp
{
    public function __construct(
        private ActivationDataEntryQueue $queue,
        private DataEntryNotifier $notices,
    ) {}

    /**
     * Lock the candidate account BEFORE either completion takes its request
     * lock. Provider verification holds the account before inserting a task
     * whose foreign key reads the request; reversing that order here would
     * deadlock completion against a live sync.
     *
     * An EXCLUSIVE lock, because a manual «تم التغيير» now WRITES the account's
     * commercial plan (operator-confirmed) — it is no longer a read-only
     * completion. Taken in the same account-before-request order provider
     * verification uses, so the write serialises with a concurrent execution
     * claim or sync rather than deadlocking or losing an update. This supplied
     * request is only a lock hint: it authorizes nothing and refuses nothing.
     * Reading a fresh candidate here with an ordinary SELECT would open a MySQL
     * repeatable-read snapshot before the wait, hiding an access revocation
     * committed while waiting. The first database read here is the locked
     * current read; the caller checks authority on the locked request and then
     * revalidates this hint's exact identity and revision.
     */
    public function lockAccountBeforeCompletion(IntakeSubmission $submission): ?PlanChangeCompletionContext
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A plan-change completion context belongs to its completion transaction.');
        }

        if ($submission->command !== 'plan_change') {
            return null;
        }

        $number = trim((string) $submission->identifier_value);
        $account = $submission->identifier_type !== 'account_number' || $number === '' ? null
            : StarlinkAccount::query()->where('account_number', $number)->lockForUpdate()->first();

        return new PlanChangeCompletionContext(
            (int) $submission->getKey(),
            (int) $submission->command_revision,
            (string) $submission->identifier_type,
            $number,
            $account,
        );
    }

    /**
     * Called only after the completion's normal authorization checks and its
     * real transition to done, while the same transaction still holds the
     * request. A stale identity, missing account or malformed request pair
     * rolls back that transition; no target or provider confirmation is guessed.
     */
    public function queueManualCompletion(
        IntakeSubmission $submission,
        User $actor,
        ?PlanChangeCompletionContext $context,
    ): ActivationDataEntryTask {
        if (DB::transactionLevel() === 0 || $submission->command !== 'plan_change'
            || $submission->status !== IntakeSubmission::STATUS_DONE) {
            throw new LogicException('A manual plan-change follow-up belongs to its authorized completion transaction.');
        }
        if ($context === null || ! $context->matches($submission)) {
            throw ValidationException::withMessages([
                'status' => 'تغيّرت بيانات الطلب أثناء الإنهاء. حدّث الطلب ثم أعد المحاولة.',
            ]);
        }

        $account = $context->account;
        if ($submission->identifier_type !== 'account_number' || $account === null
            || (string) $account->account_number !== trim((string) $submission->identifier_value)) {
            throw new CompletionAccountNotFound((int) $submission->getKey(), trim((string) $submission->identifier_value));
        }

        $intent = PlanChangeIntent::fromPayload($submission->payload);
        if ($intent === null) {
            throw ValidationException::withMessages([
                'status' => 'بيانات الباقة في الطلب غير مكتملة أو غير صالحة. راجع الطلب قبل إنهائه؛ لم يُحفَظ أي تغيير.',
            ]);
        }

        $task = $this->queue->enqueueManualPlanChange($submission, $account, $intent, $actor);
        $this->announceNewTask($task);

        return $task;
    }

    /**
     * Call inside the transaction, right after the execution was saved as
     * verified: the item then commits or rolls back with the verification,
     * and the notice waits for the commit.
     */
    public function queue(Execution $execution): void
    {
        if ($execution->state !== Execution::STATE_VERIFIED) {
            throw new LogicException('Only a verified plan change is queued for Data Entry.');
        }

        $submission = IntakeSubmission::query()->find($execution->submission_id);
        $account = $execution->starlink_account_id === null ? null : StarlinkAccount::query()->find($execution->starlink_account_id);
        if ($submission === null || $account === null) {
            // The account row is gone (its key is nullOnDelete): the change is
            // still verified, there is just no workbook row to point at.
            Log::warning('intake.plan_change.data_entry_unqueued', [
                'execution_id' => $execution->public_id,
                'submission_id' => $execution->submission_id,
                'has_account' => $account !== null,
            ]);

            return;
        }

        $task = $this->queue->enqueuePlanChange($submission, $account, $execution);
        $this->announceNewTask($task);
    }

    private function announceNewTask(ActivationDataEntryTask $task): void
    {
        if ($task->wasRecentlyCreated) {
            $taskId = (int) $task->getKey();
            DB::afterCommit(function () use ($taskId): void {
                try {
                    $this->notices->notifyPlanChange($taskId);
                } catch (Throwable $e) {
                    // The decision and task already committed. An uncertain
                    // notice must not make completion look rolled back, nor
                    // cause a second automatic send on another completion.
                    Log::warning('intake.data_entry.delivery_failed', [
                        'task_id' => $taskId,
                        'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
                        'exception_class' => $e::class,
                    ]);
                }
            });
        }
    }
}
