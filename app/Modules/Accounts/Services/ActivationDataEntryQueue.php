<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use Illuminate\Database\QueryException;

/**
 * Putting an activated account into the data-entry queue.
 *
 * Called from the activation workflow's own transition, not from the button
 * that triggers it. There are two buttons — a Telegram callback and a web
 * endpoint — and a third caller (the recovery command) that reaches the same
 * transition; queueing at the surface would mean three places to remember, and
 * the one that got forgotten would silently drop work items.
 *
 * ## Idempotent by the index, not by a check
 *
 * `firstOrCreate` on `activation_job_id`, which is unique. A read-then-write
 * would still have a window, and the window is the exact case this is for: an
 * operator who presses "تم التفعيل" twice because the first press did not
 * visibly do anything. The service call is also inside the activation's own
 * transaction, so a queue item never exists for an activation that rolled back.
 *
 * ## What a repeat must not do
 *
 * Re-queueing an activation whose details are already entered would put a
 * finished account back in front of somebody as outstanding work, and the
 * second entry would overwrite the first. `firstOrCreate` returns the completed
 * row untouched — the status is never reset here, and there is deliberately no
 * method that reopens one.
 */
final readonly class ActivationDataEntryQueue
{
    /**
     * Ensure this activation has a work item. Returns the existing one if it
     * already does, whatever state it is in.
     */
    public function enqueue(IntakeActivationJob $job, StarlinkAccount $account): ActivationDataEntryTask
    {
        $existing = ActivationDataEntryTask::query()
            ->where('activation_job_id', $job->getKey())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'activation_job_id' => $job->getKey(),
            'submission_id' => $job->submission_id,
            'operation' => ActivationDataEntryTask::OPERATION_NEW_ACTIVATION,
            'starlink_account_id' => $account->getKey(),
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ]);

        try {
            $task->save();
        } catch (QueryException $e) {
            /*
             * Somebody else queued it between the read above and this write.
             *
             * The read is a courtesy — it keeps the common repeat cheap and
             * keeps a needless insert out of the log. The unique index is the
             * guarantee, and this is what makes the guarantee usable: a race
             * ends with one row and both callers holding it, rather than with
             * one caller holding an exception it has no way to interpret.
             */
            $found = ActivationDataEntryTask::query()
                ->where('activation_job_id', $job->getKey())
                ->first();

            if ($found === null) {
                throw $e;
            }

            return $found;
        }

        return $task;
    }

    /**
     * Ensure this completed request has a work item, whatever the operation.
     *
     * The lifecycle twin of `enqueue()`. A stop, temporary stop or reactivation
     * leaves the site correct and the operational workbook stale, so each owes
     * Data Entry the same follow-up an activation does — but none of them has
     * an activation job to be unique on.
     *
     * Idempotent on the PAIR `(submission_id, operation)`, and the pair rather
     * than the submission for a reason: a request that is stopped and later
     * reactivated is two genuine pieces of work, and keying on the submission
     * alone would silently drop the second. Pressing إنهاء twice, meanwhile,
     * repeats one pair and returns the row that already exists.
     *
     * Never resets a completed row, for the same reason `enqueue()` does not:
     * finished work put back in front of somebody gets entered twice, and the
     * second entry overwrites the first.
     */
    public function enqueueForSubmission(
        IntakeSubmission $submission,
        StarlinkAccount $account,
        string $operation,
    ): ActivationDataEntryTask {
        return $this->enqueueRequestTask($submission, $account, $operation, null);
    }

    /**
     * Ensure this request's VERIFIED «تغيير الباقة» has a work item
     * (2026-10-22). Called in the transaction that turned the execution
     * verified, whichever path proved it — the claimant's report or a later
     * live sync — unless an earlier manual completion already queued the
     * request. Its original source and state then remain untouched.
     *
     * Idempotent on `(submission_id, plan_change)` like every request item: a
     * repeated report or sync returns the row that exists. The caller reads
     * `wasRecentlyCreated` to send its one notice.
     */
    public function enqueuePlanChange(
        IntakeSubmission $submission,
        StarlinkAccount $account,
        IntakePlanChangeExecution $execution,
    ): ActivationDataEntryTask {
        return $this->enqueueRequestTask($submission, $account, ActivationDataEntryTask::OPERATION_PLAN_CHANGE, (int) $execution->getKey());
    }

    /**
     * The authorized operator's completion, kept separate from provider proof.
     *
     * The pair is the stored request intent the caller validated, not a fresh
     * reading of an account that may already have changed packages. The same
     * request/operation key as provider verification makes the first task win;
     * a later verification or completion never rewrites or reopens it.
     */
    public function enqueueManualPlanChange(
        IntakeSubmission $submission,
        StarlinkAccount $account,
        PlanChangeIntent $intent,
        User $actor,
    ): ActivationDataEntryTask {
        return $this->enqueueRequestTask($submission, $account, ActivationDataEntryTask::OPERATION_PLAN_CHANGE, null, [
            'source' => ActivationDataEntryTask::PLAN_CHANGE_SOURCE_MANUAL_COMPLETION,
            'command_revision' => (int) $submission->command_revision,
            'account_number' => (string) $account->account_number,
            'submission_reference' => (string) $submission->reference,
            ...$intent->payload(),
            'completed_by_user_id' => (int) $actor->getKey(),
            'completed_at' => $submission->status_updated_at?->toIso8601String() ?? now()->toIso8601String(),
        ]);
    }

    /** @param array<string,mixed>|null $planChangeCompletion */
    private function enqueueRequestTask(
        IntakeSubmission $submission,
        StarlinkAccount $account,
        string $operation,
        ?int $planChangeExecutionId,
        ?array $planChangeCompletion = null,
    ): ActivationDataEntryTask {
        $existing = $this->findForSubmission($submission, $operation);
        if ($existing !== null) {
            return $existing;
        }

        $task = new ActivationDataEntryTask;
        $task->forceFill([
            // No activation job: this request was never an activation, and the
            // column is nullable precisely so that stays sayable.
            'activation_job_id' => null,
            'submission_id' => $submission->getKey(),
            'plan_change_execution_id' => $planChangeExecutionId,
            'plan_change_completion' => $planChangeCompletion,
            'operation' => $operation,
            'starlink_account_id' => $account->getKey(),
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ]);

        try {
            $task->save();
        } catch (QueryException $e) {
            // The unique index caught a concurrent completion. Same shape as
            // `enqueue()`: the read above is a courtesy, the index is the
            // guarantee, and a race ends with one row and both callers holding
            // it rather than with an exception nobody can interpret.
            // A surrounding transaction may have read before waiting on the
            // account lock. Under MySQL REPEATABLE READ its snapshot can
            // therefore miss a task the other transaction just committed.
            // This is a current read of the conflicting row, not a new
            // missing-row/gap lock before the insert.
            $found = $this->findForSubmission($submission, $operation, currentRead: true);
            if ($found === null) {
                throw $e;
            }

            return $found;
        }

        return $task;
    }

    private function findForSubmission(IntakeSubmission $submission, string $operation, bool $currentRead = false): ?ActivationDataEntryTask
    {
        return ActivationDataEntryTask::query()
            ->where('submission_id', $submission->getKey())
            ->where('operation', $operation)
            ->when($currentRead, fn ($query) => $query->sharedLock())
            ->first();
    }
}
