<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use LogicException;

/**
 * What Data Entry is told, and no more.
 *
 * Enough to find the row in the workbook and change it: which operation, which
 * account, what the service status became, and the two optional fields only
 * when the operator actually entered them.
 *
 * ## What is deliberately absent
 *
 * Hierarchy names. The channel rule holds here as everywhere: a classification
 * or distribution-place name never reaches Telegram, and Data Entry does not
 * need one — the account number identifies the row. The requester's note and
 * the customer-facing completion note are absent too; neither is a workbook
 * field, and repeating them here would put request correspondence into an
 * operational thread.
 *
 * ## The Entity opt-in does NOT reach here, and that is the exception
 *
 * `classifications.telegram_show_entity_names` lets a branch have its Entity
 * named across Telegram. This destination is one of the two the owner excluded
 * from it outright — `TelegramEntityContext::CompletedOperations` — and the
 * reason is the audience rather than the content.
 *
 * Every other surface that may name a branch is addressed to somebody the scope
 * system already authorised for that branch: a supervisor deciding on their own
 * classification's request, an operator holding it, a requester reading about
 * their own device. This is a broad operational topic, and a name here reaches
 * readers nobody checked.
 *
 * So there is no call to `EntityTelegramNamePolicy` below, and adding one would
 * be the defect: the guarantee is that this message is built from the account
 * number and the operation, and nothing that resolves a branch is in scope.
 * `EntityNameTelegramExceptionsTest` asserts it with the flag ON.
 *
 * The internal account note IS included, because that is the audience it was
 * written for: it is the note the operator wrote for whoever touches the
 * account next, and Data Entry is exactly that person.
 */
final readonly class DataEntryMessage
{
    public function __construct(private IntakeMessageCatalog $messages) {}

    public function forCompletion(CompletedRequest $completed): string
    {
        $lines = [
            '🗂 استكمال بيانات — عملية مكتملة',
            'العملية: '.$this->operationLabel($completed),
            'رقم الحساب: '.($completed->account?->account_number ?? '—'),
            'رقم الطلب: '.($completed->submission->reference ?? '—'),
            'حالة الخدمة: '.$completed->effect->serviceStatus->value,
        ];

        // Only what changed. A field the operator skipped has no business in a
        // list of things to copy into the workbook.
        if ($completed->financialStatus !== null) {
            $lines[] = 'الحالة المالية: '.$completed->financialStatus;
        }
        if ($completed->accountNote !== null) {
            $lines[] = 'ملاحظة داخلية: '.$completed->accountNote;
        }

        return implode("\n", $lines);
    }

    /**
     * A «تغيير الباقة» follow-up: which account, which request and the move.
     * The source is explicit — verified execution or the immutable manual
     * completion snapshot — never the account's current package. A manual
     * completion is not described as confirmed by Starlink. No price, product
     * id or hierarchy name reaches either message.
     *
     * The arrow points the way an Arabic line reads: «←» from the package the
     * line was on to the one it is on now. «→» in a right-to-left line points
     * back at the old package.
     */
    public function forPlanChange(ActivationDataEntryTask $task, ?IntakePlanChangeExecution $execution): string
    {
        if ($execution === null) {
            $intent = $task->manualPlanChangeIntent();
            if ($intent === null) {
                throw new LogicException('A manual plan-change notice requires its stored completion evidence.');
            }
            $completion = $task->plan_change_completion;

            return implode("\n", [
                '🗂 استكمال بيانات — تغيير باقة بإنهاء يدوي للطلب',
                'العملية: '.$this->labelFor(ActivationDataEntryTask::OPERATION_PLAN_CHANGE),
                'رقم الحساب: '.((string) ($completion['account_number'] ?? '') !== '' ? $completion['account_number'] : '—'),
                'رقم الطلب: '.((string) ($completion['submission_reference'] ?? '') !== '' ? $completion['submission_reference'] : '—'),
                'الباقة: '.$intent->currentLabel().' ← '.$intent->targetLabel(),
            ]);
        }

        return implode("\n", [
            '🗂 استكمال بيانات — تغيير باقة مؤكَّد من Starlink',
            'العملية: '.$this->labelFor(ActivationDataEntryTask::OPERATION_PLAN_CHANGE),
            'رقم الحساب: '.((string) $execution->account_number !== '' ? $execution->account_number : '—'),
            'رقم الطلب: '.((string) $execution->submission_reference !== '' ? $execution->submission_reference : '—'),
            'الباقة: '.$this->packageMove($execution),
        ]);
    }

    /** «باقة 100 GB ← الباقة المفتوحة», from the execution's own pair. */
    public function packageMove(IntakePlanChangeExecution $execution): string
    {
        $intent = PlanChangeIntent::fromPayload($execution->intent_snapshot);
        if ($intent !== null) {
            return $intent->currentLabel().' ← '.$intent->targetLabel();
        }

        return (PlanChangeIntent::labelOf($execution->current_package) ?? '—')
            .' ← '
            .(PlanChangeIntent::labelOf($execution->target_package) ?? '—');
    }

    /**
     * The operation in the operator's words.
     *
     * Read from the stored operation, never from the resulting status: stop and
     * temporary stop both end at إيقاف مؤقت, so the status cannot tell Data
     * Entry which of the two they are looking at.
     */
    private function operationLabel(CompletedRequest $completed): string
    {
        return $this->labelFor($completed->effect->operation);
    }

    /**
     * The notice of a follow-up a newer Starlink reading made stale, as it
     * replaces the original: what it was, and that nobody should enter it.
     * No internal note — the item will not be entered, so its words are not
     * Data Entry's to copy any more.
     */
    public function superseded(ActivationDataEntryTask $task, string $accountNumber): string
    {
        return implode("\n", [
            '🗂 استكمال بيانات — تم تجاوزه',
            'العملية: '.$this->labelFor((string) $task->operation),
            'رقم الحساب: '.$accountNumber,
            '',
            '⏭️ تم تجاوزه بسبب مزامنة أحدث من Starlink، فلا حاجة لإدخاله.',
        ]);
    }

    private function labelFor(string $operation): string
    {
        return match ($operation) {
            RequestLifecycleEffect::OPERATION_STOP => 'إيقاف الجهاز',
            RequestLifecycleEffect::OPERATION_TEMPORARY_STOP => 'إيقاف مؤقت',
            RequestLifecycleEffect::OPERATION_REACTIVATION => 'إعادة تفعيل جهاز موقوف',
            ActivationDataEntryTask::OPERATION_PLAN_CHANGE => 'تغيير الباقة',
            default => 'تفعيل جديد',
        };
    }
}
