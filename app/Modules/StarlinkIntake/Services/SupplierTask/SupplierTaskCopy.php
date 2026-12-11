<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

use App\Modules\StarlinkIntake\Models\IntakeSupplierTask as Task;
use App\Modules\StarlinkIntake\Services\ActivationAccountFormatter;
use Throwable;

/**
 * Every word a supplier task puts on Telegram: the supplier's card and their
 * private «❌» note, and the requesting Operator's notice and bot flow.
 *
 * ## No hierarchy, no customer, no card
 *
 * The supplier is an external party, so the card is the activation card's
 * privacy contract: the account's company login, its number, who asked
 * («طلب من قسم العمليات») and the Operator's note — never a Classification,
 * Entity or Place (none is read here) and never a person. And it carries no
 * card number, because none is ever collected (`PaymentCardNumberGuard`).
 *
 * ## Nothing here is for a requester
 *
 * A supplier task has no requester. No sentence in this class is ever sent to
 * a customer's chat.
 */
final readonly class SupplierTaskCopy
{
    public const NOTE_MAX = 500;

    public const REASON_MIN = 1;

    public const REASON_MAX = 500;

    public function __construct(private ActivationAccountFormatter $accounts) {}

    public function title(string $type): string
    {
        return $type === Task::TYPE_ADD_CARD ? '💳 إضافة بطاقة للحساب' : '💳 طلب دفع';
    }

    /** @return array{0:string,1:string} the yes and the no of this task */
    public function answers(string $type): array
    {
        return $type === Task::TYPE_ADD_CARD
            ? ['تمت إضافة البطاقة', 'لم تتم إضافة البطاقة']
            : ['تم الدفع', 'لم يتم الدفع'];
    }

    // ---- the supplier ---------------------------------------------------------------

    public function supplierCard(Task $task): string
    {
        $lines = [$this->title($task->type), ''];
        $email = $this->email($task->account_number);
        if ($email !== null) {
            $lines[] = 'الحساب: '.$email;
        }
        $lines[] = 'الرقم: '.$task->account_number;
        $lines[] = 'طلب من قسم العمليات';
        if ($task->note !== null && $task->note !== '') {
            $lines[] = '';
            $lines[] = 'ملاحظة: '.$task->note;
        }

        return implode("\n", $lines);
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function supplierKeyboard(Task $task, string $token): array
    {
        [$yes, $no] = $this->answers($task->type);

        return [[
            ['text' => '✅ '.$yes, 'callback_data' => 'sk:y:'.$token],
            ['text' => '❌ '.$no, 'callback_data' => 'sk:n:'.$token],
        ]];
    }

    /** The card as it reads once answered — the buttons are gone. */
    public function supplierCardDecided(Task $task): string
    {
        return $this->supplierCard($task)."\n\n".'النتيجة: '.$this->outcome($task)
            .($task->outcome_note === null ? '' : "\n".'السبب: '.$task->outcome_note);
    }

    public function notePrompt(Task $task): string
    {
        [, $no] = $this->answers($task->type);

        return "«{$no}» — الحساب {$task->account_number}\n"
            .'اكتب السبب للفريق (حتى '.self::REASON_MAX.' حرف)، أو /الغاء. لا تكتب أرقام البطاقات.';
    }

    public function noteSaved(): string
    {
        return '✅ تم حفظ السبب وإبلاغ الفريق.';
    }

    public function noteInvalid(): string
    {
        return 'أرسل السبب من '.self::REASON_MIN.' إلى '.self::REASON_MAX.' حرف، أو /الغاء.';
    }

    public function noteCarriesCard(): string
    {
        return '⚠️ لا تُرسل أرقام البطاقات عبر LEVANT. أعد كتابة السبب دون رقم البطاقة، أو /الغاء.';
    }

    public function noteCancelled(): string
    {
        return 'تم الإلغاء. الطلب ما زال بانتظار ردك.';
    }

    public function noteGone(): string
    {
        return 'انتهت صلاحية هذا الإدخال أو تمت الإجابة على الطلب.';
    }

    public function callbackAnswer(string $code): string
    {
        return match ($code) {
            'done' => '✅ تم',
            'note_requested' => 'أرسل السبب في الرسالة الخاصة.',
            'note_open' => 'أكمل الإدخال المفتوح في الرسالة الخاصة أولاً، أو أرسل /الغاء.',
            'note_taken' => 'زميل يكتب السبب على هذا الطلب الآن.',
            'activation_prompt_open' => 'أكمل سبب عدم التفعيل المفتوح أولاً.',
            'operator_prompt_open' => 'أكمل الإدخال المفتوح في محادثتك أولاً، أو أرسل /إلغاء.',
            'dm_failed' => 'تعذر إرسال رسالة خاصة. افتح البوت واضغط /start ثم أعد المحاولة.',
            'decided' => 'تمت الإجابة على هذا الطلب مسبقاً.',
            'withdrawn' => '🚫 سُحب هذا الطلب، لا حاجة لأي إجراء.',
            'unauthorized' => 'غير مصرّح لك بهذا الإجراء.',
            default => 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.',
        };
    }

    // ---- the Operator ---------------------------------------------------------------

    /** The requesting Operator's notice of the supplier's answer. */
    public function operatorNotice(Task $task): string
    {
        $lines = [
            '📨 رد المورد — '.$this->title($task->type),
            '',
            'الرقم: '.$task->account_number,
            'النتيجة: '.$this->outcome($task),
        ];
        if ($task->outcome_note !== null) {
            $lines[] = 'السبب: '.$task->outcome_note;
        }

        return implode("\n", $lines);
    }

    public function outcome(Task $task): string
    {
        [$yes, $no] = $this->answers($task->type);

        return match ($task->status) {
            Task::STATUS_DONE => '✅ '.$yes,
            Task::STATUS_NOT_DONE => '❌ '.$no,
            Task::STATUS_CANCELLED => '🚫 سُحب الطلب — لا حاجة لأي إجراء',
            default => 'بانتظار المورد',
        };
    }

    public function flowAskDevice(): string
    {
        return "💳 طلبات المورد\n\nأرسل رقم الجهاز (أو السيريال أو KIT أو UT أو ACC)، أو /إلغاء.";
    }

    public function flowAskType(string $accountNumber): string
    {
        return "💳 طلبات المورد — الرقم {$accountNumber}\n\nماذا تطلب من المورد؟";
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function flowTypeKeyboard(string $flow, int $version): array
    {
        return [
            [['text' => '💳 طلب دفع', 'callback_data' => "os:p:{$flow}:{$version}"]],
            [['text' => '💳 إضافة بطاقة للحساب', 'callback_data' => "os:c:{$flow}:{$version}"]],
            [['text' => '❌ إلغاء', 'callback_data' => "os:x:{$flow}:{$version}"]],
        ];
    }

    public function flowAskNote(string $type, string $accountNumber): string
    {
        return $this->title($type)." — الرقم {$accountNumber}\n\n"
            .'اكتب ملاحظة للمورد (اختياري، حتى '.self::NOTE_MAX.' حرف)، أو اضغط «بدون ملاحظة». لا تكتب أرقام البطاقات.';
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function flowNoteKeyboard(string $flow, int $version): array
    {
        return [
            [['text' => '⏭️ بدون ملاحظة', 'callback_data' => "os:s:{$flow}:{$version}"]],
            [['text' => '❌ إلغاء', 'callback_data' => "os:x:{$flow}:{$version}"]],
        ];
    }

    public function flowReview(string $type, string $accountNumber, ?string $note): string
    {
        $lines = ['مراجعة الطلب قبل إرساله إلى المورد', '', $this->title($type), 'الرقم: '.$accountNumber];
        $email = $this->email($accountNumber);
        if ($email !== null) {
            $lines[] = 'الحساب: '.$email;
        }
        $lines[] = 'الملاحظة: '.($note === null || $note === '' ? '—' : $note);

        return implode("\n", $lines);
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function flowReviewKeyboard(string $flow, int $version): array
    {
        return [
            [['text' => '✅ إرسال إلى المورد', 'callback_data' => "os:y:{$flow}:{$version}"]],
            [['text' => '❌ إلغاء', 'callback_data' => "os:x:{$flow}:{$version}"]],
        ];
    }

    public function flowFailed(): string
    {
        return 'تعذّر إتمام الطلب. راجع «طلبات المورد» على الموقع قبل أن تطلب من جديد.';
    }

    public function flowSent(Task $task): string
    {
        return '📨 أُرسل '.$this->title($task->type).' للرقم '.$task->account_number.' إلى المورد. سيصلك رده هنا.';
    }

    public function flowCancelled(): string
    {
        return 'أُلغي طلب المورد قبل إرساله. لم يُرسل شيء.';
    }

    public function flowStale(): string
    {
        return 'انتهت صلاحية هذا الإجراء. ابدأ من جديد بـ /مورد.';
    }

    public function flowNoteTooLong(): string
    {
        return 'الملاحظة أطول من '.self::NOTE_MAX.' حرف. اختصرها، أو اضغط «بدون ملاحظة».';
    }

    public function flowNoteCarriesCard(): string
    {
        return '⚠️ لا تُرسل أرقام البطاقات عبر LEVANT. أعد كتابة الملاحظة دون رقم البطاقة، أو اضغط «بدون ملاحظة».';
    }

    /** Why nothing was sent. */
    public function flowRefused(string $code): string
    {
        return '⚠️ '.match ($code) {
            'supplier_task_exists' => 'يوجد طلب مماثل لهذا الحساب بانتظار المورد بالفعل.',
            'supplier_destination_missing' => 'لم تُضبط مجموعة المورد بعد، فلا يمكن الإرسال الآن.',
            'prompt_open' => 'لديك إدخال مفتوح في هذه المحادثة. أكمله أولاً أو أرسل /إلغاء.',
            'supplier_note_open' => 'أكمل ملاحظتك المفتوحة للمورد أولاً، أو أرسل /الغاء.',
            'activation_prompt_open' => 'أكمل سبب عدم التفعيل المفتوح أولاً.',
            'permission_denied' => 'لست مشغّلاً فعّالاً، فلا يمكنك إرسال طلبات للمورد.',
            default => 'لم يُعثر على هذا الجهاز ضمن تصنيفاتك.',
        };
    }

    private function email(string $accountNumber): ?string
    {
        try {
            return $this->accounts->emailForNumber($accountNumber);
        } catch (Throwable) {
            return null;
        }
    }
}
