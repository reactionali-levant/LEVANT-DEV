<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Services\ActivationAccountFormatter;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Throwable;

/**
 * Every word a supplier handoff puts on Telegram, for the supplier and the
 * Operator — and the Operator's own prompts when they hand a request off from
 * the bot.
 *
 * ## The supplier's card carries no hierarchy
 *
 * The supplier is an external party. Its card is the reference, the request
 * type, the account's company login and number, and the reason — the same
 * shape as the activation card (`ActivationMessageFactory::activation()`),
 * which is the supplier privacy contract. No Classification, Entity or
 * Distribution Place is read here, so none can leak; there is deliberately no
 * call to `EntityTelegramNamePolicy`.
 *
 * ## Nothing here is for the requester
 *
 * A requester never hears that a payment was due, that the supplier was asked,
 * or what the supplier answered. A «✅» that finishes the request owes them
 * that request's ORDINARY completion message, which is
 * `CompletionCardCopy::customerCompleted()` — the Operator's own completion
 * wording, derived from the request alone — and never a sentence from this
 * class. «تمت تسوية الدفع، وطلبك ما زال قيد المتابعة» was one, and is gone.
 */
final readonly class SupplierHandoffCopy
{
    public const NOTE_MIN = 1;

    public const NOTE_MAX = 500;

    public function __construct(
        private ActivationAccountFormatter $accounts,
        private IntakeMessageCatalog $messages,
    ) {}

    public function supplierCard(Handoff $handoff, IntakeSubmission $submission): string
    {
        $lines = ['📨 إحالة من قسم العمليات', '', 'رقم الطلب: '.$submission->reference, 'نوع الطلب: '.$this->messages->requestTypeLabel((string) $submission->command)];
        $email = $this->email($submission);
        if ($email !== null) {
            $lines[] = 'الحساب: '.$email;
        }
        $lines[] = 'الرقم: '.$submission->identifier_value;
        $lines[] = '';
        $lines[] = 'السبب: '.$this->reason($handoff);

        return implode("\n", $lines);
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function supplierKeyboard(Handoff $handoff, string $token): array
    {
        [$yes, $no] = $this->answers($handoff);

        return [[
            ['text' => '✅ '.$yes, 'callback_data' => 'sh:y:'.$token],
            ['text' => '❌ '.$no, 'callback_data' => 'sh:n:'.$token],
        ]];
    }

    /** The card as it reads once answered, or withdrawn — the buttons are gone. */
    public function supplierCardDecided(Handoff $handoff, IntakeSubmission $submission): string
    {
        if ($handoff->status === Handoff::STATUS_CANCELLED) {
            return $this->supplierCard($handoff, $submission)."\n\n".'🚫 تم إلغاء هذه الإحالة من LEVANT، ولا حاجة لأي إجراء.';
        }

        return $this->supplierCard($handoff, $submission)."\n\n".'النتيجة: '.$this->outcome($handoff)
            .($handoff->outcome_note === null ? '' : "\n".'الملاحظة: '.$handoff->outcome_note);
    }

    /**
     * The Operator's notice: a «❌» with the supplier's note, or a «✅» whose
     * completion refused — either way the request is back with them, and the
     * card below it carries its actions again.
     */
    public function operatorNotice(Handoff $handoff, IntakeSubmission $submission): string
    {
        $lines = [
            '📨 رد المورد على الإحالة',
            '',
            'رقم الطلب: '.$submission->reference,
            'نوع الطلب: '.$this->messages->requestTypeLabel((string) $submission->command),
            'الرقم: '.$submission->identifier_value,
            'السبب: '.$this->reason($handoff),
            'النتيجة: '.$this->outcome($handoff),
        ];
        if ($handoff->outcome_note !== null) {
            $lines[] = 'ملاحظة المورد: '.$handoff->outcome_note;
        }
        $lines[] = '';
        $lines[] = $handoff->returnedToOperator()
            ? '⚠️ '.$this->notCompleted((string) $handoff->completion_outcome).' الطلب عاد إليك لإنهائه.'
            : 'الطلب عاد إليك للمتابعة، وما زال قيد المعالجة.';

        return implode("\n", $lines);
    }

    /** Why a «✅» could not finish the request by itself. */
    private function notCompleted(string $outcome): string
    {
        return match ($outcome) {
            Handoff::COMPLETION_ACCOUNT_NOT_MATCHED => 'تعذّر إنهاء الطلب تلقائياً: لا يوجد حساب بهذا الرقم.',
            Handoff::COMPLETION_DRAFT_STAGED => 'تعذّر إنهاء الطلب تلقائياً: توجد نتيجة محددة له مسبقاً.',
            default => 'تعذّر إنهاء الطلب تلقائياً.',
        };
    }

    public function notePrompt(Handoff $handoff, IntakeSubmission $submission): string
    {
        [, $no] = $this->answers($handoff);

        return "«{$no}» — الطلب {$submission->reference}\n"
            .'اكتب ملاحظتك للفريق (من '.self::NOTE_MIN.' إلى '.self::NOTE_MAX.' حرف)، أو /الغاء. لا تكتب أرقام البطاقات.';
    }

    public function noteCarriesCard(): string
    {
        return '⚠️ لا تُرسل أرقام البطاقات عبر LEVANT. أعد كتابة الملاحظة دون رقم البطاقة، أو /الغاء.';
    }

    public function noteSaved(): string
    {
        return '✅ تم حفظ الملاحظة، وأُعيد الطلب إلى الفريق.';
    }

    public function noteInvalid(): string
    {
        return 'أرسل ملاحظة من '.self::NOTE_MIN.' إلى '.self::NOTE_MAX.' حرف، أو /الغاء.';
    }

    public function noteCancelled(): string
    {
        return 'تم الإلغاء. الإحالة ما زالت بانتظار ردك.';
    }

    public function noteGone(): string
    {
        return 'انتهت صلاحية هذا الإدخال أو تمت الإجابة على الإحالة.';
    }

    /**
     * The callback's answer, by outcome code.
     */
    public function callbackAnswer(string $code): string
    {
        return match ($code) {
            'resolved' => '✅ تم',
            'resolved_returned' => '✅ تم تسجيل الرد، وأُعيد الطلب إلى الفريق لإنهائه.',
            'note_requested' => 'أرسل الملاحظة في الرسالة الخاصة.',
            'note_open' => 'أكمل الملاحظة المفتوحة في الرسالة الخاصة أولاً، أو أرسل /الغاء.',
            'note_taken' => 'زميل يكتب الملاحظة على هذه الإحالة الآن.',
            'activation_prompt_open' => 'أكمل سبب عدم التفعيل المفتوح أولاً.',
            'handoff_reason_open' => 'أكمل سبب الإحالة للمورد المفتوح أولاً، أو أرسل /إلغاء.',
            'operator_prompt_open' => 'أكمل الإدخال المفتوح في محادثتك أولاً، أو أرسل /إلغاء.',
            'dm_failed' => 'تعذر إرسال رسالة خاصة. افتح البوت واضغط /start ثم أعد المحاولة.',
            'decided' => 'تمت الإجابة على هذه الإحالة مسبقاً.',
            'unauthorized' => 'غير مصرّح لك بهذا الإجراء.',
            default => 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.',
        };
    }

    public function reason(Handoff $handoff): string
    {
        return self::reasonOf($handoff);
    }

    /**
     * The reason as the supplier and the Operators read it. Static so the
     * Operator's request card (`IntakeMessageCatalog::operatorCard()`), which
     * this class itself depends on, can say it the same way.
     */
    public static function reasonOf(Handoff $handoff): string
    {
        return $handoff->reason_code === Handoff::REASON_PAYMENT_DUE
            ? 'عليه دفع'
            : 'سبب آخر: '.(string) $handoff->reason_text;
    }

    // ---- the Operator, in the bot -----------------------------------------------------

    public function operatorReasonPrompt(IntakeSubmission $submission): string
    {
        return "📝 اكتب سبب إحالة الطلب {$submission->reference} إلى المورد (حتى ".SupplierHandoffService::REASON_TEXT_MAX.' حرف)، أو أرسل /إلغاء. لا تكتب أرقام البطاقات.';
    }

    /** The callback's answer once the handoff exists. */
    public function operatorHandedOff(): string
    {
        return '📨 تمت الإحالة للمورد';
    }

    /** The message after a typed reason: the handoff exists, the requester was not told. */
    public function operatorHandedOffWithReason(Handoff $handoff, IntakeSubmission $submission): string
    {
        return "📨 أُحيل الطلب {$submission->reference} إلى المورد ({$this->reason($handoff)}).
"
            .'الطلب بانتظار رد المورد، ولم يُبلَّغ مقدم الطلب.';
    }

    public function operatorReasonCancelled(): string
    {
        return 'أُلغيت الإحالة للمورد قبل إرسالها. لم يتغيّر شيء في الطلب.';
    }

    public function operatorConfirmWithdrawal(): string
    {
        return 'اضغط «تأكيد إلغاء الإحالة» لإلغائها. لن يُبلَّغ مقدم الطلب.';
    }

    public function operatorWithdrawn(): string
    {
        return '🚫 أُلغيت الإحالة للمورد، والطلب متاح لك من جديد.';
    }

    /** Why nothing happened. Short: most of these are a callback's toast. */
    public function operatorRefused(string $reason): string
    {
        return '⚠️ '.match ($reason) {
            'stale' => 'تغيّر هذا الطلب بعد إرسال هذه البطاقة، فلم يتغيّر شيء. استخدم بطاقة الطلب الحالية.',
            'not_pending' => 'تمت معالجة هذا الطلب مسبقاً، فلا يمكن إحالته.',
            'not_handoffable' => 'طلبات التفعيل الجديد لا تُحال إلى المورد من هنا.',
            'activation_active' => 'توجد عملية تفعيل جارية على هذا الطلب، فلا يمكن إحالته الآن.',
            'already_with_supplier' => 'هذا الطلب محال إلى المورد بالفعل وبانتظار رده.',
            'awaiting_approval' => 'هذا الطلب بانتظار قرار المشرف، فلا يمكن إحالته الآن.',
            'draft_staged' => 'تم اختيار إجراء لهذا الطلب مسبقاً. أنهِه من بطاقة الإنهاء أولاً.',
            'supplier_destination_missing' => 'لم تُضبط مجموعة المورد بعد، فلا يمكن الإحالة الآن.',
            'invalid_reason' => 'اكتب سبباً حتى '.SupplierHandoffService::REASON_TEXT_MAX.' حرف، أو أرسل /إلغاء.',
            'card_number' => 'لا تُرسل أرقام البطاقات عبر LEVANT. أعد كتابة السبب دون رقم البطاقة، أو أرسل /إلغاء.',
            'handoff_not_active' => 'انتهت هذه الإحالة مسبقاً: أجاب المورد أو أُلغيت.',
            'prompt_open' => 'لديك إدخال مفتوح في هذه المحادثة. أكمله أولاً أو أرسل /إلغاء.',
            'supplier_note_open' => 'أكمل ملاحظتك المفتوحة على إحالة للمورد أولاً، أو أرسل /الغاء.',
            'activation_prompt_open' => 'أكمل سبب عدم التفعيل المفتوح أولاً.',
            default => 'هذا الطلب ليس ضمن طلباتك، فلا يمكنك إحالته.',
        };
    }

    public function outcome(Handoff $handoff): string
    {
        [$yes, $no] = $this->answers($handoff);

        return match ($handoff->status) {
            Handoff::STATUS_RESOLVED => '✅ '.$yes,
            Handoff::STATUS_UNRESOLVED => '❌ '.$no,
            Handoff::STATUS_CANCELLED => 'أُلغيت الإحالة',
            default => 'بانتظار المورد',
        };
    }

    /** @return array{0:string,1:string} the yes and no of this question */
    private function answers(Handoff $handoff): array
    {
        return $handoff->reason_code === Handoff::REASON_PAYMENT_DUE
            ? ['تم الدفع', 'لم يتم الدفع']
            : ['تم الحل', 'لم يتم الحل'];
    }

    /**
     * The company login the supplier works under, from the request's own
     * number through the activation card's formatter — or nothing, when the
     * number is not one the login can be built from.
     */
    private function email(IntakeSubmission $submission): ?string
    {
        if ($submission->identifier_type !== 'account_number') {
            return null;
        }

        try {
            return $this->accounts->emailForNumber((string) $submission->identifier_value);
        } catch (Throwable) {
            return null;
        }
    }
}
