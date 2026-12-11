<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Approval\SupervisorApprovalAuthority;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\Lifecycle\ServiceStateNoOp;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Converting a pending request into the operation it actually needs.
 *
 * A Sender files «عطل»; the Operator opens the account at Starlink and finds
 * it temporarily stopped. The work is a reactivation, and without this the
 * Operator had to abandon the fault and have somebody file a second request so
 * that LEVANT's account lifecycle reflected what was done. The Sender often
 * cannot know the provider-side truth, and LEVANT's own `service_status` can be
 * stale, so this is the Operator's decision, made where the truth is visible.
 *
 * ## What may become what
 *
 * An explicit allow-list, never a command string from a callback. Any pending
 * existing-account request may become a reactivation, a stop, a temporary stop,
 * a fault or a plan change — never a New Activation, never a password change,
 * and never the type it already is. A New Activation is never a source either:
 * Billing owns its decision.
 *
 * ## One transaction, under the row lock
 *
 * The submission is locked; the Operator is re-authorised against the locked
 * row; it must be pending, actionable (not waiting on or refused by a
 * Supervisor), at the revision the Operator's card was drawn at, with no
 * completion draft staged and no activation job live. Staging an outcome
 * (`CompletionCardService::open`) and finishing take the same lock, so a
 * conversion racing either produces exactly one of them, and two conversions
 * racing each other produce exactly one conversion — the second finds the
 * revision moved and is refused.
 *
 * ## Every conversion waits for the Classification Supervisor
 *
 * Owner decision, 2026-09-29: the conversion ITSELF is a decision the
 * Classification Supervisor approves — whatever the target type's own
 * approval policy. It replaced "re-evaluate the gate for the target", under
 * which fault → reactivation waited for a Supervisor but reactivation → fault
 * took effect at once, on the Operator's word alone.
 *
 * So every conversion sets `approval_status = pending`, which takes the
 * request out of every Operator's actionable work — the queue, the buttons
 * and the completion transaction all ask `IntakeSubmission::isOperatorActionable()`.
 * The Supervisors' cards are OWED inside this transaction and sent after
 * commit, retried until they land (`ConversionApprovalDeliveryService`, with
 * a card that says it is a TYPE CHANGE). Approving it makes the request
 * actionable as its new type — one approval, not a second trip round the gate
 * for the same decision; rejecting it puts the request back exactly as it was
 * (`ConversionDecisionService`). A previous approval never carries across to
 * the new type: a Supervisor who approved a stop did not approve a temporary
 * stop. It is snapshotted in `from_approval`, only so a rejection can restore it.
 *
 * A conversion nobody can approve is refused, with nothing changed: the
 * request would sit waiting on a Supervisor who does not exist — or who is
 * the converter, and may not decide their own conversion — and nobody could
 * act on it any more. Every Supervisor of the request's Classification is
 * asked `SupervisorApprovalAuthority`, against the conversion as written, in
 * the same transaction.
 *
 * ## The target's own data shape
 *
 * The reason the Operator types becomes what the target type requires: the
 * `stop_reason` of a stop, the `problem` of a fault; a reactivation carries
 * none. A dynamic plan change carries the explicitly selected published plan,
 * current identity and frozen customer-price/timing snapshot. The service checks
 * these against the immutable preview under account/request/catalog locks.
 * Legacy changes still derive their pair and compare expectedTargetPackage.
 * The conversion row retains the prior payload and approval for exact rejection
 * restoration. No provider SKU or financial policy is supplied by this UI.
 *
 * The requester is told nothing: a conversion is internal routing, not an
 * outcome, and their completion message later names the type that was done.
 */
final readonly class RequestConversionService
{
    /** Callback code => target command. The whole allow-list. */
    public const TARGETS = [
        'r' => 'stopped_device_reactivation',
        's' => 'device_stop',
        't' => 'device_temporary_stop',
        'f' => 'fault',
        'p' => 'plan_change',
    ];

    /** Types a pending request may be converted FROM: the existing-account requests. */
    public const SOURCES = [
        'fault',
        'password_change',
        'device_stop',
        'device_temporary_stop',
        'stopped_device_reactivation',
        'plan_change',
    ];

    public const REASON_MIN = 3;

    public const REASON_MAX = 1000;

    public function __construct(
        private IntakeAuthorizationService $authorization,
        private SupervisorApprovalAuthority $approvals,
        private ConversionApprovalDeliveryService $cards,
        private AuditLogger $audit,
        private PlanChangeIntentResolver $planChanges,
    ) {}

    /**
     * The target commands offered for this request, in display order.
     *
     * @return list<string>
     */
    public function targetsFor(IntakeSubmission $submission): array
    {
        if (! in_array((string) $submission->command, self::SOURCES, true)) {
            return [];
        }

        // A type whose state the device already holds is not offered: the
        // conversion would be a request that changes nothing.
        $account = $this->accountOf($submission);

        return array_values(array_filter(
            self::TARGETS,
            fn (string $target): bool => $target !== $submission->command
                && ServiceStateNoOp::alreadyIn($target, $account) === null,
        ));
    }

    /** The account a stored request names by its number, as it stands now. */
    private function accountOf(IntakeSubmission $submission): ?StarlinkAccount
    {
        $number = trim((string) $submission->identifier_value);
        if ($submission->identifier_type !== 'account_number' || $number === '') {
            return null;
        }

        return StarlinkAccount::query()->where('account_number', $number)->first();
    }

    /**
     * Why this Operator may not convert this request now, or null when they may.
     *
     * A read for the UI — deciding whether to offer the menu and the targets.
     * `convert()` re-asks every one of these under the lock and is the only
     * decision.
     */
    public function refusalFor(IntakeOperator $operator, IntakeSubmission $submission, int $expectedRevision): ?string
    {
        return $this->refusal($operator, $submission, $expectedRevision);
    }

    /**
     * @param  ?string  $expectedTargetPackage  for a plan change: the target
     *                                          package the Operator's preview
     *                                          showed. Required there, and only
     *                                          compared — never written.
     */
    public function convert(
        IntakeOperator $operator,
        int $submissionId,
        int $expectedRevision,
        string $target,
        string $reason,
        ?string $expectedTargetPackage = null,
        ?array $commercialPreview = null,
    ): ConversionResult {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        if (! in_array($target, self::TARGETS, true)) {
            return $this->deny($operator, $submissionId, 'invalid_target');
        }
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            return ConversionResult::refused('invalid_reason');
        }

        try {
            $result = $this->convertLocked($operator, $submissionId, $expectedRevision, $target, $reason, $expectedTargetPackage, $commercialPreview);
        } catch (NoConversionApprover) {
            // Rolled back: the request is exactly as it was.
            $result = ConversionResult::refused('no_approver');
        }

        if (! $result->ok() && $result->refusal !== 'invalid_reason') {
            $this->deny($operator, $submissionId, (string) $result->refusal);
        }

        return $result;
    }

    private function convertLocked(IntakeOperator $operator, int $submissionId, int $expectedRevision, string $target, string $reason, ?string $expectedTargetPackage, ?array $commercialPreview): ConversionResult
    {
        // A lock hint only, outside the transaction so it cannot establish a
        // repeatable-read snapshot before a concurrent provider sync commits.
        $initial = IntakeSubmission::find($submissionId);
        $accountId = $initial === null ? null : $this->accountOf($initial)?->id;

        return DB::transaction(function () use ($operator, $submissionId, $expectedRevision, $target, $reason, $expectedTargetPackage, $commercialPreview, $accountId): ConversionResult {
            // Use the same account → request order as provider sync and execution.
            $account = $accountId === null ? null : StarlinkAccount::query()->whereKey($accountId)->lockForUpdate()->first();
            $locked = IntakeSubmission::query()->whereKey($submissionId)->lockForUpdate()->first();
            if ($locked === null) {
                return ConversionResult::refused('not_found');
            }
            if ($target === 'plan_change' && config('accounts.dynamic_plans_enabled')) {
                CommercialPlan::query()->whereKey($commercialPreview['intent']['target_plan_id'] ?? 0)->sharedLock()->first();
                CommercialPlanPrice::query()->whereKey($commercialPreview['selection']['price_id'] ?? 0)->sharedLock()->first();
            }

            $refusal = $this->refusal($operator, $locked, $expectedRevision);
            // Under the lock, from the account as it is now: a sync may have
            // moved the device since the menu was drawn.
            if ($refusal === null && ServiceStateNoOp::alreadyIn($target, $this->accountOf($locked)) !== null) {
                $refusal = 'already_in_state';
            }
            if ($refusal === null && ! in_array($target, $this->targetsFor($locked), true)) {
                $refusal = 'invalid_target';
            }
            if ($refusal === null && IntakeCompletionDraft::query()->where('submission_id', $locked->id)->lockForUpdate()->exists()) {
                // A staged outcome belongs to the type it was staged for. It is
                // refused rather than silently discarded: the operator may have
                // typed a financial status or a customer note into it.
                $refusal = 'draft_staged';
            }
            if ($refusal !== null) {
                return ConversionResult::refused($refusal);
            }

            // Derived under the lock, from the account as it is now, and held
            // to what the Operator was shown.
            $planChange = null;
            $selection = null;
            if ($target === 'plan_change') {
                if (config('accounts.dynamic_plans_enabled')) {
                    $shown = PlanChangeIntent::fromPayload($commercialPreview['intent'] ?? []);
                    if ($account === null || (string) $account->account_number !== (string) $locked->identifier_value || ! $shown?->isCommercial()) {
                        return ConversionResult::refused('intent_changed');
                    }
                    $planChange = $this->planChanges->resolve($account, $shown->targetPlanId);
                    $price = $commercialPreview['selection'] ?? [];
                    $selection = app(CustomerPlanSelection::class)->snapshot((int) $shown->targetPlanId, (int) ($price['price_id'] ?? 0), 'plan_change', 'USD', (string) $account->account_number, $price['plan_change_timing'] ?? null);
                    if ($planChange === null || ! $shown->equals($planChange) || $selection === null
                        || array_diff_assoc(array_diff_key($selection, ['selected_at' => true]), array_diff_key($price, ['selected_at' => true])) !== []) {
                        return ConversionResult::refused('intent_changed');
                    }
                } else {
                    $planChange = $this->planChanges->forSubmission($locked);
                }
                if ($planChange === null) {
                    return ConversionResult::refused('package_unknown');
                }
                if (! $planChange->isCommercial() && ($expectedTargetPackage === null || $planChange->targetPackage !== $expectedTargetPackage)) {
                    return ConversionResult::refused('intent_changed');
                }
            }

            $from = (string) $locked->command;
            $previousApproval = (string) $locked->approval_status;
            $fromPayload = is_array($locked->payload) ? $locked->payload : [];
            // Who had approved the request as it stands, exactly as stored — a
            // rejected conversion writes it back.
            $fromApproval = [
                'approval_requested_at' => $locked->getRawOriginal('approval_requested_at'),
                'approved_at' => $locked->getRawOriginal('approved_at'),
                'approved_by_operator_id' => $locked->approved_by_operator_id,
                'approved_by_supervisor_id' => $locked->approved_by_supervisor_id,
            ];
            $revision = (int) $locked->command_revision + 1;

            $locked->forceFill([
                'command' => $target,
                'command_revision' => $revision,
                'payload' => $this->payloadFor($target, $reason, $planChange) + ($selection === null ? [] : ['commercial_selection' => $selection]),
                'approval_status' => IntakeSubmission::APPROVAL_PENDING,
                'approval_requested_at' => now(),
                'approved_at' => null,
                'approved_by_operator_id' => null,
                'approved_by_supervisor_id' => null,
                'rejected_at' => null,
                'rejected_by_operator_id' => null,
                'rejected_by_supervisor_id' => null,
                'rejection_reason' => null,
            ])->save();

            $conversion = new IntakeSubmissionConversion;
            $conversion->forceFill([
                'submission_id' => $locked->id,
                'revision' => $revision,
                'from_command' => $from,
                'to_command' => $target,
                'from_payload' => $fromPayload,
                'previous_approval_status' => $previousApproval,
                'new_approval_status' => (string) $locked->approval_status,
                'from_approval' => $fromApproval,
                'requires_approval' => true,
                'reason' => $reason,
                'converted_by_user_id' => $operator->user_id,
                'converted_by_operator_id' => $operator->id,
                'created_at' => now(),
            ])->save();

            if (! $this->someoneMayApprove($locked)) {
                throw new NoConversionApprover;
            }
            // The Supervisors' cards are owed from this moment: written with
            // the conversion, so a card that fails to send after commit is
            // still somebody's to send (`ConversionApprovalDeliveryService`).
            $this->cards->planLocked($locked, $conversion);

            $this->audit->success('starlink-intake', 'intake.submission.converted', $operator->user, [
                'submission_id' => $locked->id,
                'reference' => $locked->reference,
                'from' => $from,
                'to' => $target,
                'revision' => $revision,
                'approval_required' => true,
                'previous_approval_status' => $previousApproval,
                // The reason is kept on the history row; the audit trail
                // records that there was one, not a copy of it.
                'reason_length' => mb_strlen($reason),
            ] + ($planChange === null ? [] : ['plan_change' => $planChange->payload()]));

            return ConversionResult::converted($locked->fresh() ?? $locked, $conversion);
        }, 3);
    }

    /**
     * Could any Supervisor decide this conversion, as written? The authority
     * reads the conversion row this transaction just wrote — the converter is
     * excluded by the same rule that refuses them at the button — and a row
     * reachable by neither the bot nor the web page could never press anything.
     */
    private function someoneMayApprove(IntakeSubmission $locked): bool
    {
        if ($locked->classification_id === null) {
            return false;
        }

        return IntakePartySupervisor::query()
            ->where('classification_id', $locked->classification_id)
            ->where('is_active', true)
            ->get()
            ->contains(fn (IntakePartySupervisor $supervisor): bool => ((string) $supervisor->telegram_id !== '' || $supervisor->user_id !== null)
                && $this->approvals->allows($supervisor, $locked));
    }

    /**
     * The data the TARGET type carries: from the Operator's reason, or — for
     * a plan change — the pair derived from the account, never the reason.
     *
     * @return array<string,string>
     */
    private function payloadFor(string $target, string $reason, ?PlanChangeIntent $planChange): array
    {
        return match ($target) {
            'device_stop', 'device_temporary_stop' => ['stop_reason' => $reason],
            'fault' => ['problem' => $reason],
            'plan_change' => $planChange?->payload() ?? [],
            default => [],
        };
    }

    private function refusal(IntakeOperator $operator, IntakeSubmission $submission, int $expectedRevision): ?string
    {
        // Only the request's own Operator converts it (owner, 2026-10-22).
        if (! $this->authorization->operatorMayWork($operator, $submission)) {
            return 'forbidden';
        }
        if ($submission->status !== IntakeSubmission::STATUS_PENDING) {
            return 'not_pending';
        }
        if (! in_array((string) $submission->command, self::SOURCES, true)) {
            return 'not_convertible';
        }
        if ((int) $submission->command_revision !== $expectedRevision) {
            return 'stale';
        }
        if (! $submission->isOperatorActionable()) {
            return $submission->hasActiveSupplierHandoff() ? 'awaiting_supplier' : 'awaiting_approval';
        }
        if ($submission->identifier_type !== 'account_number' || trim((string) $submission->identifier_value) === '') {
            // Every target is an operation on an existing account; without the
            // account number the target's lifecycle effect has nothing to act on.
            return 'no_device';
        }
        if ($submission->activeActivationJob()->exists()) {
            return 'activation_active';
        }

        return null;
    }

    private function deny(IntakeOperator $operator, int $submissionId, string $code): ConversionResult
    {
        $this->audit->denied('starlink-intake', 'intake.submission.conversion_denied', $operator->user instanceof User ? $operator->user : null, [
            'submission_id' => $submissionId,
            'operator_id' => $operator->id,
            'reason' => $code,
        ]);

        return ConversionResult::refused($code);
    }
}
