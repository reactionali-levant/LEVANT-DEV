<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\RequestCenter;

use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoffDelivery;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\TechnicalAccountAdditionCommand;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;

/**
 * What each view is allowed to see, built field by field.
 *
 * Every projection here is an allow-list. Nothing serialises a model and then
 * removes what it should not have sent — that order is how a new column ends up
 * in a payload nobody meant to widen, and it fails silently when it does.
 *
 * A submission carries a customer name, a Telegram chat id, an account
 * identifier, free-text notes and a routing snapshot. Most viewers need almost
 * none of it. The rule applied throughout: send what this actor needs to
 * understand or decide the request, and stop.
 */
final readonly class RequestCenterProjector
{
    public function __construct(
        private RequestStatusPresenter $presenter,
        private CommandRegistry $registry,
    ) {}

    /**
     * The business state, on every projection that shows one.
     *
     * Added to the shared base rather than to one view, because the two
     * surfaces disagreeing about the same request is exactly what happened
     * when `stage` lived in `forAdmin()` alone.
     *
     * @param  array{key:string,label:string,tone:string}  $display
     * @return array<string,mixed>
     */
    private function display(array $display): array
    {
        return [
            'stage' => $display['key'],
            'display_status' => $display['label'],
            'display_status_tone' => $display['tone'],
        ];
    }

    /**
     * Shared across every view. Nothing here identifies a person or a chat.
     *
     * @return array<string,mixed>
     */
    private function base(IntakeSubmission $submission, bool $internal = true): array
    {
        return $this->fields($submission, (string) $submission->command, $submission->payload)
            + $this->display($this->presenter->display($submission, $internal));
    }

    /**
     * The shared fields, describing the request as the given type and data.
     *
     * Every view but the requester's passes the row's own. «طلباتي» passes
     * `IntakeSubmission::requesterFacing()`: the type and data from before an
     * Operator's conversion that still waits on the Supervisor.
     *
     * @return array<string,mixed>
     */
    private function fields(IntakeSubmission $submission, string $command, mixed $payload): array
    {
        $commercial = is_array($payload) && is_array($payload['commercial_selection'] ?? null)
            ? $payload['commercial_selection']
            : null;

        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'type' => $command,
            'status' => $submission->status,
            'approval_status' => $submission->approval_status,
            'priority' => $submission->priority,
            'requested_at' => $submission->created_at?->toIso8601String(),
            'updated_at' => $submission->status_updated_at?->toIso8601String()
                ?? $submission->updated_at?->toIso8601String(),
            // A plan change's package pair, as raw canonical values; null for
            // every other type. The requester's own device's packages, which
            // every view of the request already may see — never a price.
            'plan_change' => $command === 'plan_change'
                ? PlanChangeIntent::fromPayload($payload)?->payload()
                : null,
            'commercial_selection' => $commercial === null ? null : [
                'plan_name_ar' => (string) ($commercial['plan_name_ar'] ?? ''),
                'currency' => (string) ($commercial['currency'] ?? 'USD'),
                'sell_price_minor' => (int) ($commercial['sell_price_minor'] ?? 0),
                'minor_unit_exponent' => (int) ($commercial['minor_unit_exponent'] ?? 2),
                'billing_cycle' => (string) ($commercial['billing_cycle'] ?? ''),
                ...(in_array($commercial['plan_change_timing'] ?? null, ['immediate', 'next_cycle'], true)
                    ? ['plan_change_timing' => $commercial['plan_change_timing']]
                    : []),
            ],
        ];
    }

    /**
     * «طلباتي» — what the person who filed a request may see of it.
     *
     * The owner's view, and the narrowest of the five. It carries what somebody
     * needs to recognise their own request and know where it has got to: the
     * reference, the type, the status, the approval outcome, the delivery
     * location they chose, and the reason if it was rejected — which they are
     * entitled to, because it is a decision about their request.
     *
     * The place name and code are safe here for the same reason: this row is
     * theirs, and the place is one of their own entity's. It is not an
     * enumeration surface — the list is filtered to this user before the
     * projection ever runs.
     *
     * Deliberately absent: any operator, supervisor or billing identity, any
     * Telegram id, the internal note, the owning operator, activation job
     * state, action tokens, and every hierarchy id. A sender needs none of them
     * and several of them name other people.
     *
     * Capabilities are always empty. There is no action a sender can take on a
     * request after filing it, and an empty list is how the page knows not to
     * draw a column of buttons.
     *
     * @param  array<string,bool>  $capabilities
     * @return array<string,mixed>
     */
    public function forSender(IntakeSubmission $submission, array $capabilities = []): array
    {
        // A handoff to the supplier is internal and reads as «قيد المعالجة»
        // here — the requester is not told the supplier's «no», so they are
        // not shown that the question was asked either. An Operator's type
        // change waiting on the Supervisor is internal too: the row keeps the
        // type and plan pair the requester filed, and reads as the plain
        // «بانتظار موافقة المشرف», exactly as `/استعلام` answers.
        $filed = $submission->requesterFacing();

        return $this->fields($submission, $filed['command'], $filed['payload'])
            + $this->display($this->presenter->requesterDisplay($submission))
            + [
                'identifier_type' => $submission->identifier_type,
                'identifier_value' => $submission->identifier_value,
                'holder_name' => $submission->holder_name,
                // Snapshot strings and the place's own code — never an id, so
                // nothing here can be walked.
                'distribution_place' => $submission->distribution_place,
                'distribution_place_public_code' => $submission->distributionPlace?->public_code,
                'rejection_reason' => $submission->rejection_reason,
                'approved_at' => $submission->approved_at?->toIso8601String(),
                'rejected_at' => $submission->rejected_at?->toIso8601String(),
                'capabilities' => $capabilities,
            ];
    }

    /**
     * A supervisor decides whether the request may proceed.
     *
     * It needs the identifier to recognise the request and the sender label to
     * know who asked. Not the sender's chat id — the label is what the request
     * was filed under, and the id is a routing detail.
     *
     * @param  array<string,bool>  $capabilities
     * @return array<string,mixed>
     */
    public function forSupervisor(IntakeSubmission $submission, array $capabilities): array
    {
        // `false`, as for the Sender: a Classification Supervisor is the
        // customer's side of the business — and files requests themselves —
        // so a request with the supplier reads «قيد المعالجة» here. Nothing on
        // a requester's surface says a payment was due or the supplier asked.
        return $this->base($submission, false) + [
            // Sent back with approve/reject, so the decision is about the
            // version of the request this row showed.
            'command_revision' => (int) $submission->command_revision,
            // Approving this request IS choosing its package (New Activation):
            // the page asks for one before it approves.
            'approval_selects_package' => $this->registry->approvalSelectsPackage((string) $submission->command)
                && ! is_array($submission->payload['commercial_selection'] ?? null),
            'identifier_type' => $submission->identifier_type,
            'identifier_value' => $submission->identifier_value,
            'sender_label' => $submission->sender_label,
            // «رقم الكتاب», where the request was asked it; null otherwise and
            // on every other type (`BookNumber::projection()`).
            'book_number' => BookNumber::of($submission)->projection(),
            'rejection_reason' => $submission->rejection_reason,
            'approved_at' => $submission->approved_at?->toIso8601String(),
            'rejected_at' => $submission->rejected_at?->toIso8601String(),
            // When this approval is an Operator's TYPE CHANGE: from, to, why,
            // by whom — so the page can never present it as the request filed.
            'pending_conversion' => $this->pendingConversion($submission),
            'activation_hold' => $this->activationHold($submission, withAccount: true),
            'capabilities' => $capabilities,
        ];
    }

    /**
     * The live attempt is held for internal handling («الايميل مستخدم» on its
     * own serial), or null. Never on the Sender's projection: the requester is
     * not told about this at all, and their row keeps reading as an activation
     * in progress. The account number goes only to the people already told it
     * on Telegram (Operators) and the Supervisor of the same Classification.
     *
     * @return array{code:string,reason_code:string,account_number?:?string}|null
     */
    private function activationHold(IntakeSubmission $submission, bool $withAccount): ?array
    {
        $job = $submission->activeActivationJob;
        if ($job === null || $job->hold_code === null) {
            return null;
        }

        return ['code' => (string) $job->hold_code, 'reason_code' => 'email_used']
            + ($withAccount ? ['account_number' => $job->account?->account_number] : []);
    }

    /**
     * An Operator's conversion awaiting its Supervisor, or null.
     *
     * @return array{from:string,to:string,reason:string,converted_by:?string}|null
     */
    private function pendingConversion(IntakeSubmission $submission): ?array
    {
        $conversion = $submission->pendingConversion();
        if ($conversion === null) {
            return null;
        }
        $conversion->loadMissing('convertedByOperator.user');

        return [
            'from' => (string) $conversion->from_command,
            'to' => (string) $conversion->to_command,
            'reason' => (string) $conversion->reason,
            'converted_by' => $conversion->convertedByOperator?->user?->name,
        ];
    }

    /**
     * An operator handles the request that was assigned to them.
     *
     * It needs the identifier, who asked, and the operational note — the same
     * things the bot puts in front of them.
     *
     * @param  array<string,bool>  $capabilities
     * @return array<string,mixed>
     */
    public function forOperator(IntakeSubmission $submission, array $capabilities): array
    {
        return $this->base($submission) + [
            'identifier_type' => $submission->identifier_type,
            'identifier_value' => $submission->identifier_value,
            'sender_label' => $submission->sender_label,
            'holder_name' => $submission->holder_name,
            'device_type' => $submission->device_type,
            'book_number' => BookNumber::of($submission)->projection(),
            'note' => $submission->note,
            // The Operator's own type change, while it waits on the Supervisor.
            'pending_conversion' => $this->pendingConversion($submission),
            'activation_hold' => $this->activationHold($submission, withAccount: true),
            // Sent back with a handoff, so it is about the version shown.
            'command_revision' => (int) $submission->command_revision,
            'supplier_handoffs' => $this->supplierHandoffs($submission),
            // «إضافة حساب تقني»: its e-mail and «الرقم», for the Operator who
            // works it. No other projection carries them (owner, 2026-10-22).
            'technical_account' => $submission->command === TechnicalAccountAdditionCommand::KEY
                ? TechnicalAccountDetails::fromPayload($submission->payload)?->payload()
                : null,
            'capabilities' => $capabilities,
            // Named after what they do to this device, and only the ones this
            // actor may actually perform.
            'available_actions' => $this->presenter->actions($submission, $capabilities),
        ];
    }

    /**
     * «إحالة للمورد», newest first: the Operator's own record of what was asked
     * and what the supplier said. Delivery shows whether the supplier's card
     * reached Telegram; no token, chat id or message id leaves the server.
     *
     * @return list<array<string,mixed>>
     */
    private function supplierHandoffs(IntakeSubmission $submission): array
    {
        return $submission->supplierHandoffs()
            ->with(['requestedBy:id,name', 'decidedBy:id,name', 'deliveries'])
            ->limit(10)
            ->get()
            ->map(fn (IntakeSupplierHandoff $handoff): array => [
                'id' => $handoff->id,
                'status' => $handoff->status,
                'reason_code' => $handoff->reason_code,
                'reason_text' => $handoff->reason_text,
                'outcome_note' => $handoff->outcome_note,
                // What a «✅» did to the request: finished it, or handed it
                // back (and why). Null for every other answer.
                'completion_outcome' => $handoff->completion_outcome,
                'requested_by' => $handoff->requestedBy?->name,
                'requested_at' => $handoff->created_at?->toIso8601String(),
                'decided_by' => $handoff->decidedBy?->name,
                'decided_at' => $handoff->decided_at?->toIso8601String(),
                'supplier_delivery' => $handoff->deliveries
                    ->firstWhere('recipient', IntakeSupplierHandoffDelivery::TO_SUPPLIER)?->status,
            ])
            ->values()
            ->all();
    }

    /**
     * Billing activates the account, and needs only what that takes.
     *
     * Bounded by what the activation group already receives over Telegram —
     * account line, identifier, package — plus the job's own status so the page
     * can say where the work stands. Deliberately absent: the account row, its
     * financial fields, its id, and every hierarchy id. The entity and place
     * appear as the snapshot strings the job stores, which is what the message
     * shows; they are labels, not navigation.
     *
     * @param  array<string,bool>  $capabilities
     * @return array<string,mixed>
     */
    public function forBilling(IntakeActivationJob $job, array $capabilities): array
    {
        return [
            'job_id' => $job->id,
            'reference' => $job->submission?->reference,
            // An activation job only ever exists for a new-activation request,
            // so fault and password-change work is structurally absent here
            // rather than filtered out.
            'type' => 'new_activation',
            'attempt_number' => $job->attempt_number,
            'job_status' => $job->status->value,
            'identifier_type' => $job->identifier_type,
            'identifier_value' => $job->identifier_value,
            'device_type' => $job->device_type?->value,
            'package' => $job->package?->value,
            'customer_name' => $job->customer_name,
            // Informational, from the request — the one place it is kept —
            // exactly as the billing group's message carries it.
            'book_number' => $job->submission === null ? null : BookNumber::of($job->submission)->projection(),
            // Snapshot labels, exactly as the Telegram message carries them.
            'classification_name' => $job->classification_name_snapshot,
            'entity_name' => $job->entity,
            'distribution_place_name' => $job->distribution_place,
            'failure_reason' => $job->failure_reason,
            // Held for internal handling: the attempt is live, its buttons
            // work, and it is waiting on people rather than on Billing.
            'hold_code' => $job->hold_code,
            'processed_at' => $job->processed_at?->toIso8601String(),
            'requested_at' => $job->created_at?->toIso8601String(),
            'updated_at' => $job->updated_at?->toIso8601String(),
            'capabilities' => $capabilities,
        ];
    }

    /**
     * An administrator watches; it does not process.
     *
     * Enough to answer "what is happening and where is it stuck" across every
     * classification, and nothing that would let the page act on somebody
     * else's behalf. No rejection text, no note, no identifier — an overview
     * does not need to read the contents of the work.
     *
     * @param  array<string,bool>  $capabilities
     * @return array<string,mixed>
     */
    public function forAdmin(IntakeSubmission $submission, array $capabilities): array
    {
        return $this->base($submission) + [
            'classification_name' => $submission->classification?->name,
            'sender_label' => $submission->sender_label,
            'activation_hold' => $this->activationHold($submission, withAccount: false),
            'capabilities' => $capabilities,
        ];
    }
}
