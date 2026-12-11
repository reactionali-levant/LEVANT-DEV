<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * An unresolved billing cycle, said in a sentence a person can act on.
 *
 * ## Why this exists rather than printing the reason code
 *
 * `billing_period_reason` is a machine string — and worse, part of it is
 * HISTORICAL machine vocabulary from a rule that no longer runs. A supplier
 * looking at a review queue needs to know whether to wait, re-open the account,
 * or call somebody; `unreadable_payment_history:mixed` tells them none of that.
 *
 * ## Nothing from the provider reaches this
 *
 * Every branch maps a value THIS codebase wrote. No provider status, no
 * response body, no error text: a third party's string rendered in our UI is a
 * string we did not choose and cannot bound. An unrecognised code falls through
 * to the generic sentence rather than being echoed, which also means a future
 * reason with no translation degrades to "look at this" instead of leaking a
 * code into an operator's screen.
 *
 * ## Historical rows still read correctly
 *
 * The withdrawn payment-history vocabulary is kept here on purpose. Those rows
 * are live in production, they are never rewritten (Decision 6), and a review
 * queue that could not explain them would be a queue that hides the oldest
 * problems.
 */
final readonly class BillingCycleReasonText
{
    /**
     * The Arabic sentence for a reason code, or the generic one.
     *
     * The generic sentence is deliberately not an apology or a code: it says
     * the cycle is unresolved and that the account can be re-checked, which is
     * the action available whatever the cause.
     */
    public static function arabic(?string $reason): string
    {
        return match (true) {
            // ---- the current rule -------------------------------------------
            $reason === BillingCycle::REASON_EVIDENCE_ABSENT => 'لم تصل بيانات دورة الفوترة من Starlink',
            $reason === BillingCycle::REASON_NOT_CURRENT => 'لم تتوفر دورة فوترة حالية من Starlink',
            $reason === BillingCycle::REASON_ACCOUNT_MISMATCH => 'الحساب المرتجع من Starlink لا يطابق الحساب المطلوب',
            $reason === BillingCycle::REASON_DATES_UNREADABLE => 'تعذّر قراءة تواريخ دورة الفوترة',
            $reason === BillingCycle::REASON_DATES_INVALID => 'تواريخ دورة الفوترة غير متسقة',

            // ---- what the client reported seeing ----------------------------
            $reason === 'cycle_absent' => 'لم تتوفر دورة فوترة حالية من Starlink',
            is_string($reason) && str_starts_with($reason, 'cycle_read_failed') => 'تعذّر الوصول إلى Starlink وقت التسجيل',
            is_string($reason) && str_starts_with($reason, 'cycle_script_error') => 'خطأ تقني في الإضافة وقت التسجيل',

            /*
             * ---- the WITHDRAWN payment-history vocabulary --------------------
             *
             * No longer produced. Kept because rows carrying it are live and are
             * never rewritten, and a queue that cannot explain its oldest items
             * is a queue people stop trusting.
             */
            $reason === BillingPeriod::REASON_NO_HISTORY,
            $reason === 'history_empty',
            is_string($reason) && str_starts_with($reason, 'history_failed') => 'سجل قديم: لم يصل سجل محاولات الدفع',
            $reason === BillingPeriod::REASON_NO_PREVIOUS_SUCCESS => 'سجل قديم: لا توجد دفعة ناجحة سابقة',
            $reason === BillingPeriod::REASON_NO_FAILURE_AFTER_SUCCESS => 'سجل قديم: لا توجد محاولة فاشلة بعد آخر دفعة',
            $reason === BillingPeriod::REASON_NO_CAPTURED_PAYMENT => 'سجل قديم: لا توجد دفعة ناجحة للحساب',
            $reason === BillingPeriod::REASON_UNKNOWN_STATUS => 'سجل قديم: حالة دفع غير معروفة',
            $reason === BillingPeriod::REASON_AMBIGUOUS_ORDER => 'سجل قديم: تعذّر ترتيب محاولات الدفع',
            is_string($reason) && str_starts_with($reason, BillingPeriod::REASON_UNREADABLE_HISTORY) => 'سجل قديم: تعذّرت قراءة تواريخ محاولات الدفع',

            default => 'دورة الفوترة غير محددة — يمكن إعادة الفحص من حساب Starlink',
        };
    }
}
