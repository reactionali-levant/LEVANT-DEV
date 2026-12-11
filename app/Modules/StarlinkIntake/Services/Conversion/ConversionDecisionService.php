<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderLifecycle;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The Classification Supervisor's decision on a conversion — the half of the
 * approval transaction that is particular to a conversion.
 *
 * Called only from `IntakeApprovalService::approve()` / `reject()`, inside
 * their transaction and after everything they check under the row lock: the
 * revision the card was drawn for, `SupervisorApprovalAuthority` (the
 * converter never decides their own conversion), and that the request still
 * waits on a Supervisor. This class decides nothing about WHO; it records
 * what the decision does.
 *
 * ## Approved
 *
 * The conversion stands: the request is its new type, at the revision the
 * conversion gave it, and the ordinary approval the caller writes makes it
 * actionable. ONE approval — the Supervisor approved the type change, and the
 * converted request is not sent round the gate a second time for the same
 * decision, whatever the target type's own policy.
 *
 * ## Rejected (owner decision, 2026-09-29)
 *
 * The request is NOT closed. It goes back to exactly what it was before the
 * Operator proposed the change — its previous type, payload and approval —
 * still pending and actionable, at a NEW revision: every card drawn for the
 * proposal, and every card drawn before it, is stale from that moment, so
 * nothing on anybody's phone can act on a version that no longer exists. The
 * Operator is told; the requester is not, because nothing happened to their
 * request.
 *
 * Either way the decision is its own append-only row, one per conversion
 * (`UNIQUE conversion_id`), and the conversion row stays exactly as written.
 */
final readonly class ConversionDecisionService
{
    public function __construct(
        private AuditLogger $audit,
        private StopDueReminderLifecycle $stopDueReminders,
    ) {}

    public function recordApproval(IntakeSubmission $locked, IntakeSubmissionConversion $conversion, IntakePartySupervisor $supervisor): IntakeSubmissionConversionDecision
    {
        $this->assertLocked();

        $decision = $this->record($conversion, IntakeSubmissionConversionDecision::APPROVED, $supervisor, null, null);
        // The new type takes effect here, and with it the near-due reminder's
        // answer: carried between the two stop types, ended out of them, and
        // evaluated on today's due date for a stop the request has just become.
        $this->stopDueReminders->applyApprovedConversionLocked($locked, $conversion);

        $this->audit->success('starlink-intake', 'intake.submission.conversion_approved', null, [
            'submission_id' => $locked->id,
            'reference' => $locked->reference,
            'conversion_id' => $conversion->id,
            'from' => $conversion->from_command,
            'to' => $conversion->to_command,
            'revision' => (int) $conversion->revision,
            'supervisor_id' => $supervisor->id,
        ]);

        return $decision;
    }

    public function rejectLocked(
        IntakeSubmission $locked,
        IntakeSubmissionConversion $conversion,
        IntakePartySupervisor $supervisor,
        ?string $reason,
    ): IntakeSubmissionConversionDecision {
        $this->assertLocked();

        $restoredRevision = (int) $locked->command_revision + 1;
        $before = is_array($conversion->from_approval) ? $conversion->from_approval : [];

        $locked->forceFill([
            'command' => $conversion->from_command,
            'command_revision' => $restoredRevision,
            'payload' => is_array($conversion->from_payload) ? $conversion->from_payload : [],
            // The approval it held before the proposal, and who gave it. A
            // conversion is only ever proposed on an actionable request, so
            // this is `approved` or `not_required` — never a wait.
            'approval_status' => (string) $conversion->previous_approval_status,
            'approval_requested_at' => $before['approval_requested_at'] ?? null,
            'approved_at' => $before['approved_at'] ?? null,
            'approved_by_operator_id' => $before['approved_by_operator_id'] ?? null,
            'approved_by_supervisor_id' => $before['approved_by_supervisor_id'] ?? null,
            'rejected_at' => null,
            'rejected_by_operator_id' => null,
            'rejected_by_supervisor_id' => null,
            'rejection_reason' => null,
        ])->save();

        // The request is back as it was, and so is its near-due reminder.
        $this->stopDueReminders->carryForRestoredLocked($locked, $conversion);

        $trimmed = $reason === null ? null : trim($reason);
        $decision = $this->record(
            $conversion,
            IntakeSubmissionConversionDecision::REJECTED,
            $supervisor,
            $trimmed === '' || $trimmed === null ? null : mb_substr($trimmed, 0, 2000),
            $restoredRevision,
        );

        $this->audit->success('starlink-intake', 'intake.submission.conversion_rejected', null, [
            'submission_id' => $locked->id,
            'reference' => $locked->reference,
            'conversion_id' => $conversion->id,
            'from' => $conversion->from_command,
            'to' => $conversion->to_command,
            'revision' => (int) $conversion->revision,
            'restored_revision' => $restoredRevision,
            'restored_command' => $conversion->from_command,
            'supervisor_id' => $supervisor->id,
            // The reason is kept on the decision row; the audit trail records
            // that there was one, not a copy of it.
            'reason_length' => $decision->reason === null ? 0 : mb_strlen((string) $decision->reason),
        ]);

        return $decision;
    }

    private function record(
        IntakeSubmissionConversion $conversion,
        string $decision,
        IntakePartySupervisor $supervisor,
        ?string $reason,
        ?int $restoredRevision,
    ): IntakeSubmissionConversionDecision {
        $row = new IntakeSubmissionConversionDecision;
        $row->forceFill([
            'conversion_id' => $conversion->id,
            'decision' => $decision,
            'decided_by_supervisor_id' => $supervisor->id,
            'decided_by_user_id' => $supervisor->user_id,
            'reason' => $reason,
            'restored_revision' => $restoredRevision,
            'created_at' => now(),
        ])->save();

        return $row;
    }

    /** Only ever inside the approval transaction that holds the submission's row lock. */
    private function assertLocked(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A conversion is decided only inside the approval transaction.');
        }
    }
}
