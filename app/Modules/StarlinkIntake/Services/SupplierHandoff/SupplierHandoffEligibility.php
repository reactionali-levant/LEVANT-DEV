<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;

/**
 * Whether a request may be handed to the supplier — the ONE rule behind the
 * web row's «إحالة للمورد», the Operator bot's button and the creation itself.
 *
 * Three readers used to mean the same thing three ways: the Request Center's
 * capability, the refusal inside `SupplierHandoffService::create()`, and now
 * the Telegram card. A button drawn on a rule its service does not share is a
 * button the service refuses, or — worse — a request the service would take
 * that nobody is offered. So the state rule lives here and every surface asks
 * it: `create()` under the request's row lock, the surfaces as a hint drawn
 * from the row they already hold.
 *
 * It deliberately has no dependency on the handoff service, the delivery
 * service or the Operator keyboard: the keyboard asks it, and the delivery
 * service draws that keyboard, so anything heavier here would be a cycle.
 */
final readonly class SupplierHandoffEligibility
{
    /**
     * Request types that are never handed to the supplier. «إضافة حساب تقني»
     * is an Operator's own work (owner, 2026-10-22), not a supplier task.
     */
    private const NEVER_HANDED_OFF = ['new_activation', 'plan_change', 'technical_account_addition'];

    public function __construct(
        private IntakeAuthorizationService $authorization,
        private ActivationSettingsService $settings,
        private ActivationDestinationValidator $destinations,
    ) {}

    /**
     * Why this request, as it stands, cannot go to the supplier — or null.
     *
     * A New Activation never can: it has its own supplier path, the
     * activation card. Neither can a plan change (owner, 2026-10-03): it was
     * not offered the supplier, and its payment consequence is a follow-up of
     * its own, not yet built. Everything else is the Operator's actionable work
     * (`isOperatorActionable()`: pending, not waiting on or refused by a
     * Supervisor, not already with the supplier) with no activation attempt
     * holding it.
     */
    public function stateRefusal(IntakeSubmission $submission): ?string
    {
        return match (true) {
            $submission->status !== IntakeSubmission::STATUS_PENDING => 'not_pending',
            in_array($submission->command, self::NEVER_HANDED_OFF, true) => 'not_handoffable',
            $submission->activeActivationJob()->exists() => 'activation_active',
            $submission->hasActiveSupplierHandoff() => 'already_with_supplier',
            ! $submission->isOperatorActionable() => 'awaiting_approval',
            default => null,
        };
    }

    /**
     * Whether the request is this Operator's to hand off: the request's own
     * Operator (`owner_operator_id`), still authorised over it. Missing, not
     * theirs and out of scope are one answer everywhere.
     */
    public function ownedBy(IntakeOperator $operator, IntakeSubmission $submission): bool
    {
        return (int) $submission->owner_operator_id === $operator->id
            && $this->authorization->operatorCanManage($operator, $submission);
    }

    /** The supplier group and topic the card is sent to are configured and valid. */
    public function supplierDestinationReady(): bool
    {
        $settings = $this->settings->get();

        return $this->destinations->validChat(trim((string) $settings->activation_group_chat_id))
            && $this->destinations->validTopic($settings->activation_group_topic_id);
    }

    /**
     * The web row's hint. The Request Center lists only an Operator's own
     * rows and reads the destination once per page, so it passes it in.
     */
    public function offerable(IntakeSubmission $submission, bool $supplierReachable): bool
    {
        return $supplierReachable && $this->stateRefusal($submission) === null;
    }

    /**
     * The Operator bot's hint. A card is sent to every Operator of the
     * Classification, not only the request's own, so the viewer is part of
     * the question: the button is drawn only for the Operator `create()`
     * would accept.
     */
    public function offerableTo(IntakeOperator $operator, IntakeSubmission $submission): bool
    {
        return $this->ownedBy($operator, $submission)
            && $this->offerable($submission, $this->supplierDestinationReady());
    }
}
