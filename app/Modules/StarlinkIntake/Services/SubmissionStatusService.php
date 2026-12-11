<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\ActiveActivationWorkflow;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Exceptions\SubmissionNotActionable;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\PlanChange\ManualCommercialPlanApplication;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeDataEntryFollowUp;
use App\Platform\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single entry point for changing a submission's status / note, used by BOTH
 * the admin SPA controller and the operator bot flow. Keeps the audit row and
 * actor-stamping identical regardless of which surface drove the change.
 */
final class SubmissionStatusService
{
    /** Matches the SPA's UpdateIntakeSubmissionRequest cap so all callers are consistent. */
    private const NOTE_MAX = 2000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly IntakeAuthorizationService $authorization,
        private readonly OperatorHierarchyScopeResolver $operatorScope,
        private readonly PlanChangeDataEntryFollowUp $planChangeDataEntry,
        private readonly ManualCommercialPlanApplication $manualCommercialPlan,
    ) {}

    public function change(User $actor, IntakeSubmission $submission, ?string $status, ?string $note, bool $noteProvided): IntakeSubmission
    {
        $canonicalActor = null;

        try {
            $updated = DB::transaction(function () use ($actor, $submission, $status, $note, $noteProvided, &$canonicalActor): ?IntakeSubmission {
                // Lock the account before the request, matching provider
                // verification's account -> request order. An immediate manual
                // plan change WRITES it (exclusive lock inside
                // lockAccountBeforeCompletion); this read still grants no
                // authority — the locked request and actor below decide.
                $planChangeContext = $status === IntakeSubmission::STATUS_DONE
                    ? $this->planChangeDataEntry->lockAccountBeforeCompletion($submission) : null;
                $locked = IntakeSubmission::query()->lockForUpdate()->findOrFail($submission->id);
                $canonicalActor = User::query()->lockForUpdate()->find($actor->id);
                if ($canonicalActor === null || ! $this->actorCanManage($canonicalActor, $locked)) {
                    return null;
                }

                $old = $locked->status;
                /*
                 * A New Activation is not Operator work (owner, 2026-10-16), so
                 * nobody but an administrator writes its status or the note the
                 * requester reads through this path — not even while pending.
                 * Operators kept a note «while the workflow is genuinely in
                 * flight»; the supplier and Billing own that workflow now. Once
                 * Billing has resolved one, nobody writes here at all.
                 */
                if (! IntakeSubmission::isOperatorWork((string) $locked->command)
                    && (! $canonicalActor->isAdmin() || $locked->status !== IntakeSubmission::STATUS_PENDING)) {
                    return null;
                }
                if ($status !== null) {
                    if (in_array($status, [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE], true)
                        && $locked->activeActivationJob()->exists()) {
                        throw new ActiveActivationWorkflow;
                    }
                    // An Operator finishes only what they may act on: not a
                    // request waiting on its Supervisor — including an
                    // Operator's type conversion awaiting a decision, which
                    // closing would leave a live approval card for a request
                    // that no longer exists. The bot's completion always asked
                    // this; the web's direct status change did not.
                    if (! $canonicalActor->isAdmin()
                        && in_array($status, [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE], true)
                        && ! $locked->isOperatorActionable()) {
                        throw new SubmissionNotActionable;
                    }
                    // New Activation outcomes belong exclusively to Billing's
                    // ActivationWorkflowService. Once that workflow is terminal,
                    // the generic status path must not reopen or overwrite the
                    // decision merely because no active job remains.
                    if ($locked->command === 'new_activation') {
                        return null;
                    }
                    $locked->status = $status;
                }
                if ($noteProvided) {
                    $locked->note = $note === null ? null : mb_substr($note, 0, self::NOTE_MAX);
                }
                /*
                 * Stamped only when the STATUS moved. `status_updated_at` is when
                 * a request reached the status it holds — the completion time the
                 * operations dashboard files it under — and a note added in
                 * October to a fault finished in September used to move that
                 * completion into October. The note is still saved, and the
                 * model's own `updated_at` still records the edit.
                 */
                if ($locked->status !== $old) {
                    $locked->status_updated_by_user_id = $canonicalActor->id;
                    $locked->status_updated_at = now();
                }
                $locked->save();

                $planChangeTask = null;
                $manualPlan = null;
                if ($locked->command === 'plan_change'
                    && $old !== IntakeSubmission::STATUS_DONE
                    && $locked->status === IntakeSubmission::STATUS_DONE) {
                    // Apply the commercial plan operator-confirmed (immediate
                    // only; next-cycle defers), the SAME applier the Telegram /
                    // Requests-page completion uses — so every authorized manual
                    // completion path writes the account identically, atomically
                    // and idempotently. A stale/moved selection throws and rolls
                    // the whole transaction back, leaving the account unchanged.
                    if ($planChangeContext?->account !== null) {
                        $manualPlan = $this->manualCommercialPlan->apply($locked, $planChangeContext->account, $canonicalActor);
                    }
                    $planChangeTask = $this->planChangeDataEntry->queueManualCompletion($locked, $canonicalActor, $planChangeContext);
                }

                $this->audit->success('starlink-intake', 'intake.submission.status_changed', $canonicalActor, [
                    'submission_id' => $locked->id,
                    'old_status' => $old,
                    'new_status' => $locked->status,
                    'note_set' => $locked->note !== null && $locked->note !== '',
                    'data_entry_task_id' => $planChangeTask?->id,
                    'manual_plan_outcome' => $manualPlan['outcome'] ?? null,
                    'account_fields' => array_keys($manualPlan['fields'] ?? []),
                ]);

                return $locked;
            }, 3);
        } catch (CompletionAccountNotFound $e) {
            $this->audit->error('starlink-intake', 'intake.request.completion_refused', $canonicalActor, [
                'submission_id' => $e->submissionId,
                'reason' => $e->getMessage(),
                'account_number' => $e->accountNumber,
            ]);
            throw $e;
        } catch (ValidationException $e) {
            $this->audit->error('starlink-intake', 'intake.request.completion_refused', $canonicalActor, [
                'submission_id' => $submission->id,
                'reason' => 'invalid_plan_change_completion',
            ]);
            throw $e;
        } catch (ActiveActivationWorkflow $e) {
            $this->audit->denied('starlink-intake', 'intake.submission.status_blocked_by_activation', $canonicalActor, [
                'submission_id' => $submission->id,
                'requested_status' => $status,
            ]);
            throw $e;
        } catch (SubmissionNotActionable $e) {
            $this->audit->denied('starlink-intake', 'intake.submission.status_change_denied', $canonicalActor, [
                'submission_id' => $submission->id,
                'requested_status' => $status,
                'reason' => $submission->hasActiveSupplierHandoff() ? 'awaiting_supplier' : 'awaiting_approval',
            ]);
            throw $e;
        }

        if ($updated === null) {
            $this->audit->denied('starlink-intake', 'intake.submission.status_change_denied', $canonicalActor, [
                'submission_id' => $submission->id,
                'requested_actor_user_id' => $actor->id,
            ]);
            throw new AuthorizationException;
        }

        $submission->setRawAttributes($updated->getAttributes(), true);

        return $submission;
    }

    private function actorCanManage(User $actor, IntakeSubmission $submission): bool
    {
        if ($actor->disabled_at !== null) {
            return false;
        }
        if ($actor->isAdmin()) {
            return true;
        }

        // The same definition of "active operator" every other surface uses.
        // It was a fifth hand-written copy of this query, and the copies
        // disagreed about the Telegram binding and about disabled users — which
        // is how the same person ends up able to act on one screen and not
        // another.
        $operator = $this->operatorScope->operatorFor($actor);

        // The request's own Operator (owner, 2026-10-22), still holding its
        // Classification.
        return $operator !== null && $this->authorization->operatorMayWork($operator, $submission);
    }
}
