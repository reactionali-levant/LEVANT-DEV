<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Carbon\CarbonInterface;

/**
 * Every Arabic string the conversion flow shows the Operator. Plain text, like
 * the rest of the bot. None of it ever reaches the requester.
 */
final readonly class RequestConversionCopy
{
    public function __construct(private IntakeMessageCatalog $messages) {}

    public function reasonPrompt(IntakeSubmission $submission, string $target): string
    {
        $example = $target === 'plan_change'
            ? 'المطلوب فعلياً تغيير باقة الجهاز.'
            : 'الجهاز موجود بحالة إيقاف مؤقت في Starlink.';

        return "🔄 تحويل الطلب {$submission->reference} إلى «{$this->messages->requestTypeLabel($target)}»\n"
            ."اكتب سبب التحويل، مثلاً: {$example}\n"
            .'أرسل /cancel للإلغاء.';
    }

    /**
     * What a request becomes as a plan change, before the Operator commits to
     * it. The pair is the server's, from the account; nothing here is chosen.
     */
    public function planChangePreview(IntakeSubmission $submission, PlanChangeIntent $intent, ?CarbonInterface $syncedAt): string
    {
        return implode("\n", [
            '📦 تحويل الطلب إلى تغيير باقة',
            "رقم الطلب: {$submission->reference}",
            "رقم الجهاز: {$submission->identifier_value}",
            "الباقة الحالية حسب LEVANT: {$intent->currentLabel()}",
            $this->messages->planChangeSyncLine($syncedAt),
            "سيصبح الطلب: تغيير الباقة إلى «{$intent->targetLabel()}»",
            // The Operator has Starlink open: the live line decides, and the
            // panel there says when LEVANT's record is behind.
            'تحقّق من الباقة في Starlink قبل المتابعة.',
            'بعد المتابعة اكتب سبب التحويل، ثم يُرسل التحويل لمشرف التصنيف للموافقة.',
        ]);
    }

    /**
     * What the request card becomes once the conversion is proposed — no
     * buttons, and what happens next, so the Operator is never left wondering
     * whether the change took: it did not yet, a Supervisor decides it, and
     * they will hear the decision.
     */
    public function converted(IntakeSubmission $submission, IntakeSubmissionConversion $conversion): string
    {
        $lines = [
            '📨 تم إرسال طلب تحويل النوع إلى مشرف التصنيف للموافقة.',
            "رقم الطلب: {$submission->reference}",
            'من: '.$this->messages->requestTypeLabel($conversion->from_command),
            'إلى: '.$this->messages->requestTypeLabel($conversion->to_command),
            'سبب التحويل: '.$this->short($conversion->reason),
        ];
        foreach ($this->messages->requestSummaryLines($submission) as $line) {
            // The type and the reference are already said above; the rest identifies it.
            if (! str_starts_with($line, 'نوع الطلب:') && ! str_starts_with($line, 'رقم الطلب:')) {
                $lines[] = $line;
            }
        }
        $lines[] = 'لا يمكن إنهاء الطلب حتى يقرر المشرف. سيصلك إشعار بالقرار.';

        return implode("\n", $lines);
    }

    /**
     * The Supervisor's decision, as the Operators hear it — put above the
     * request's current card, which carries fresh buttons.
     */
    public function decided(IntakeSubmission $submission, IntakeSubmissionConversion $conversion, bool $approved, ?string $reason): string
    {
        $from = $this->messages->requestTypeLabel($conversion->from_command);
        $to = $this->messages->requestTypeLabel($conversion->to_command);

        if ($approved) {
            return implode("\n", [
                "✅ وافق مشرف التصنيف على تحويل نوع الطلب {$submission->reference}.",
                "من: {$from}",
                "إلى: {$to}",
                "نوع الطلب الآن: {$this->messages->requestTypeLabel((string) $submission->command)}",
            ]);
        }

        $lines = [
            "↩️ رفض مشرف التصنيف تحويل نوع الطلب {$submission->reference}.",
            "التحويل المرفوض: من «{$from}» إلى «{$to}»",
            "بقي الطلب «{$this->messages->requestTypeLabel((string) $submission->command)}» كما كان، وهو متاح للمتابعة.",
        ];
        if ($reason !== null && trim($reason) !== '') {
            $lines[] = 'سبب الرفض: '.$this->short($reason);
        }

        return implode("\n", $lines);
    }

    public function refused(string $code): string
    {
        return '⚠️ '.match ($code) {
            'not_pending' => 'تمت معالجة الطلب مسبقاً، ولا يمكن تحويله.',
            'stale' => 'تغيّر نوع هذا الطلب بعد إرسال هذه البطاقة. استخدم بطاقة الطلب الحالية.',
            'awaiting_approval' => 'هذا الطلب بانتظار موافقة المشرف، ولا يمكن تحويله قبلها.',
            'awaiting_supplier' => 'هذا الطلب محال إلى المورد وبانتظار رده، ولا يمكن تحويله قبل ذلك.',
            'no_approver' => 'لا يوجد مشرف تصنيف يمكنه الموافقة على هذا التحويل، فلم يُرسل ولم يتغيّر شيء. تواصل مع الإدارة.',
            'draft_staged' => 'تم اختيار إجراء لهذا الطلب مسبقاً. أنهِ الطلب من بطاقة الإنهاء؛ لا يمكن تحويله بعد التجهيز.',
            'not_convertible' => 'لا يمكن تحويل هذا النوع من الطلبات.',
            'no_device' => 'الطلب غير مرتبط برقم جهاز، ولا يمكن تحويله.',
            'activation_active' => 'توجد عملية تفعيل جارية على هذا الطلب، ولا يمكن تحويله الآن.',
            'invalid_target' => 'نوع التحويل غير متاح لهذا الطلب.',
            'package_unknown' => 'تعذّر تحديد الباقة الحالية لهذا الجهاز، ولا يمكن تحويل الطلب إلى تغيير باقة. لم يتغيّر شيء.',
            'no_plan_change_target' => 'لا توجد باقة تغيير منشورة ومناسبة لهذا الجهاز حالياً، فلم يُحوَّل الطلب ولم يتغيّر شيء.',
            'already_in_state' => 'الجهاز في الحالة التي يطلبها هذا النوع بالفعل، فلم يُحوَّل الطلب ولم يتغيّر شيء.',
            'intent_changed' => 'تغيّرت باقة الجهاز بعد عرض المعاينة، فلم يُحوَّل الطلب ولم يتغيّر شيء. افتح «تحويل الطلب» من جديد.',
            'invalid_reason' => 'سبب التحويل يجب أن يكون بين '.RequestConversionService::REASON_MIN.' و'.RequestConversionService::REASON_MAX.' حرف. أعد كتابته.',
            default => 'غير مصرّح لك بتحويل هذا الطلب.',
        };
    }

    public function cancelled(): string
    {
        return 'تم إلغاء تحويل الطلب. لم يتغيّر شيء.';
    }

    private function short(string $value): string
    {
        $value = trim($value);

        return mb_strlen($value) > 80 ? mb_substr($value, 0, 80).'…' : $value;
    }
}
