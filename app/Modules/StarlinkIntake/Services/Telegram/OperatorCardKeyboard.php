<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestOfferCards;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;

/**
 * The buttons under an Operator's request card, and nothing else.
 *
 * One place, because several surfaces draw them — the card itself, the
 * conversion and handoff flows when they hand the card back, and the
 * supplier's answer returning a request — and a keyboard drawn two ways is how
 * a stale button ends up on a phone.
 *
 * ## Every action button carries the type's revision
 *
 * `st:done:{id}:{rev}`, `cv:{id}:{rev}` and `oh:…:{id}:{rev}`. A request
 * converted after its card was sent has moved to a new revision, and the press
 * is refused as stale (`CompletionCardService::open`, `RequestConversionService`,
 * `SupplierHandoffService`). The older three-part `st:done:{id}` buttons
 * already on people's phones are read as revision 0, which is every request
 * that was never converted.
 *
 * ## Drawn for one Operator
 *
 * A card goes to every Operator of the Classification, but only the request's
 * own Operator may hand it to the supplier or withdraw it, so the viewer is an
 * argument. «إحالة للمورد» is offered exactly when
 * `SupplierHandoffEligibility::offerableTo()` says so — the rule the web row
 * and `SupplierHandoffService::create()` read — and never re-decided here.
 * While the supplier holds a request, nothing on its card can act except that
 * Operator's «إلغاء الإحالة للمورد».
 */
final readonly class OperatorCardKeyboard
{
    /** «📌 حجز الطلب» — the claim button on an unowned request's card. */
    public const CLAIM_LABEL = '📌 حجز الطلب';

    public function __construct(
        private IntakeMessageCatalog $messages,
        private RequestConversionService $conversions,
        private SupplierHandoffEligibility $handoffs,
    ) {}

    /** @return array<int,array<int,array<string,mixed>>> */
    public function for(IntakeSubmission $submission, IntakeOperator $viewer): array
    {
        $copy = $this->messages->copyKeyboardFor($submission);

        // Billing owns a New Activation's decision; the Operator sees it for
        // visibility and gets only the copy buttons.
        if ($submission->command === 'new_activation') {
            return $copy;
        }

        if ($submission->activeActivationJob()->exists()) {
            return $copy;
        }

        $handoff = $submission->currentSupplierHandoff();
        if ($handoff !== null) {
            // Withdrawable whatever the request's status, as on the web: a
            // question left open must never hold anything.
            if (! $this->handoffs->ownedBy($viewer, $submission)) {
                return $copy;
            }

            return [...$copy, [[
                'text' => '🚫 إلغاء الإحالة للمورد',
                'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::WITHDRAW, $submission, $handoff->id),
            ]]];
        }

        if (! $submission->isOperatorActionable()) {
            return $copy;
        }

        /*
         * Nobody's yet: the one action is to claim it (owner, 2026-10-22). No
         * work button before ownership — `RequestClaimService` decides the
         * press, and the work actions ask `operatorMayWork()` regardless.
         */
        if ($submission->owner_operator_id === null) {
            return [...$copy, [[
                'text' => self::CLAIM_LABEL,
                'callback_data' => RequestOfferCards::CALLBACK_PREFIX.$submission->id,
            ]]];
        }

        // Another Operator's request is theirs to work; this card offers none of it.
        if ((int) $submission->owner_operator_id !== (int) $viewer->id) {
            return $copy;
        }

        $rows = [...$copy, $this->statusRow($submission)];
        if ($this->conversions->targetsFor($submission) !== []) {
            $rows[] = [[
                'text' => '🔄 تحويل الطلب',
                'callback_data' => "cv:{$submission->id}:{$this->revision($submission)}",
            ]];
        }
        if ($this->handoffs->offerableTo($viewer, $submission)) {
            $rows[] = [[
                'text' => '📨 إحالة للمورد',
                'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::MENU, $submission),
            ]];
        }

        return $rows;
    }

    /**
     * The conversion targets, with a way back.
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    public function targets(IntakeSubmission $submission): array
    {
        $codes = array_flip(RequestConversionService::TARGETS);
        $rows = [];
        foreach ($this->conversions->targetsFor($submission) as $target) {
            $rows[] = [[
                // The plan change wears its menu face: a package, not a
                // service state, and the one target that opens a preview.
                'text' => $target === 'plan_change' ? '📦 '.$this->messages->requestTypeLabel($target) : $this->messages->requestTypeLabel($target),
                'callback_data' => "cvt:{$submission->id}:{$this->revision($submission)}:{$codes[$target]}",
            ]];
        }
        $rows[] = [[
            'text' => '↩️ رجوع',
            'callback_data' => "cvx:{$submission->id}:{$this->revision($submission)}",
        ]];

        return $rows;
    }

    /**
     * The plan-change preview's two buttons. «متابعة» carries the target
     * package the preview showed, which the conversion holds the account to;
     * «رجوع» goes back to the targets.
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    public function planChangePreview(IntakeSubmission $submission, PlanChangeIntent $intent): array
    {
        $rev = $this->revision($submission);

        return [
            [['text' => '✅ متابعة التحويل', 'callback_data' => "cvp:{$submission->id}:{$rev}:{$intent->targetPackage}"]],
            [['text' => '↩️ رجوع', 'callback_data' => "cv:{$submission->id}:{$rev}"]],
        ];
    }

    /**
     * «إحالة للمورد»: the two reasons, with a way back.
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    public function handoffReasons(IntakeSubmission $submission): array
    {
        return [
            [['text' => '💳 عليه دفع', 'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::PAYMENT_DUE, $submission)]],
            [['text' => '📝 سبب آخر', 'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::OTHER, $submission)]],
            [['text' => '↩️ رجوع', 'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::BACK, $submission)]],
        ];
    }

    /**
     * «إلغاء الإحالة للمورد» asks once more: the supplier's card is retired
     * by it, and the web asks the same question before it acts.
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    public function withdrawConfirmation(IntakeSubmission $submission, int $handoffId): array
    {
        return [
            [['text' => '🚫 تأكيد إلغاء الإحالة', 'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::WITHDRAW_CONFIRMED, $submission, $handoffId)]],
            [['text' => '↩️ رجوع', 'callback_data' => OperatorSupplierHandoffFlow::callback(OperatorSupplierHandoffFlow::BACK, $submission)]],
        ];
    }

    /** @return array<int,array<string,string>> */
    private function statusRow(IntakeSubmission $submission): array
    {
        $rev = $this->revision($submission);

        return [
            [
                'text' => '✅ '.$this->messages->statusLabel($submission->command, IntakeSubmission::STATUS_DONE),
                'callback_data' => "st:done:{$submission->id}:{$rev}",
            ],
            [
                'text' => '❌ '.$this->messages->statusLabel($submission->command, IntakeSubmission::STATUS_NOT_DONE),
                'callback_data' => "st:notdone:{$submission->id}:{$rev}",
            ],
        ];
    }

    private function revision(IntakeSubmission $submission): int
    {
        return (int) $submission->command_revision;
    }
}
