<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Modules\StarlinkIntake\Services\ActivationAccountFormatter;
use Throwable;

/**
 * Every word a reactivation payment follow-up puts on Telegram.
 *
 * ## The supplier's card carries no hierarchy and no customer
 *
 * The supplier is an external party. Its card is the account — the company
 * login it pays under, and the number — and the two dates the rule compared:
 * the same shape as the activation and handoff cards, which are the supplier
 * privacy contract. No Classification, Entity or Distribution Place, no
 * request, no requester, no financial status and no amount is read here, so
 * none can leak.
 *
 * ## The Operator hears that it was paid, and nothing else
 *
 * The request reference and the number — a request they own — and never the
 * supplier's identity. The requester is told nothing at all: this is the
 * supplier's money, not the customer's request.
 */
final readonly class ReactivationPaymentCopy
{
    public const CALLBACK_PREFIX = 'rpf:p:';

    public function __construct(private ActivationAccountFormatter $accounts) {}

    public function supplierCard(FollowUp $followUp): string
    {
        $lines = ['💳 مطلوب دفع بعد إعادة تفعيل', ''];
        $email = $this->email($followUp->account_number);
        if ($email !== null) {
            $lines[] = 'الحساب: '.$email;
        }
        $lines[] = 'الرقم: '.$followUp->account_number;
        $lines[] = 'تاريخ الاستحقاق: '.$followUp->payment_due_date->format('Y-m-d');
        $lines[] = 'تاريخ إعادة التفعيل: '.$followUp->reactivated_on->format('Y-m-d');
        $lines[] = '';
        $lines[] = 'أُعيد تفعيل الجهاز بعد تاريخ استحقاق دفعته، فلن يظهر في دفعة ذلك التاريخ. يرجى إتمام الدفع ثم الضغط على «تم الدفع».';

        return implode("\n", $lines);
    }

    /** @return array<int,array<int,array<string,string>>> */
    public function supplierKeyboard(string $token): array
    {
        return [[['text' => '✅ تم الدفع', 'callback_data' => self::CALLBACK_PREFIX.$token]]];
    }

    /** The card once paid — the button is gone. */
    public function supplierCardCompleted(FollowUp $followUp): string
    {
        return $this->supplierCard($followUp)."\n\n".'✅ تمت معالجة الدفع.';
    }

    public function operatorNotice(FollowUp $followUp, IntakeSubmission $submission): string
    {
        return implode("\n", [
            '💳 تمت معالجة الدفع بعد إعادة التفعيل',
            '',
            'رقم الطلب: '.$submission->reference,
            'الرقم: '.$followUp->account_number,
        ]);
    }

    public function callbackAnswer(string $code): string
    {
        return match ($code) {
            'completed' => '✅ تم تسجيل الدفع',
            'completed_already' => 'تمت معالجة هذه الدفعة مسبقاً.',
            'unauthorized' => 'غير مصرّح لك بهذا الإجراء.',
            default => 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.',
        };
    }

    /**
     * The company login the supplier pays under, from the number through the
     * activation card's formatter — or nothing, when the number is not one the
     * login can be built from.
     */
    private function email(string $accountNumber): ?string
    {
        try {
            return $this->accounts->emailForNumber($accountNumber);
        } catch (Throwable) {
            return null;
        }
    }
}
