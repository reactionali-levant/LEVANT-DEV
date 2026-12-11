<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

/** Owner-approved requester notice, shared by web and Telegram. Not policy enforcement. */
final class NewActivationNotice
{
    // Immutable mapping: changing approved copy requires a new version.
    public const VERSION = '2026-11-18-v1';

    public const ACCEPT = 'أوافق وأتحمل مسؤولية الطلب';

    public const CANCEL = 'إلغاء';

    public const TEXT = <<<'NOTICE'
⚠️ تنبيه مهم
بناءً على سياسات الشركة الأم Starlink، تقرر إيقاف التفعيلات الجديدة حالياً. قبل 01/12/2026، قد تستمر الخدمة حتى 60 يوماً إجمالاً عند التحويل من Roam Unlimited إلى Local Priority. اعتباراً من 01/12/2026 يصبح الحد الدولي للباقة المحلية 30 يوماً أيضاً. استمرار الخدمة وإعادة نقل الجهاز يخضعان لشروط Starlink وأهلية الجهاز.
بمتابعة الطلب، أقرّ بإبلاغ صاحب الجهاز بهذه القيود وأتحمل مسؤولية تقديم الطلب.
NOTICE;

    /** @return array{version:string,text:string,accept_label:string,cancel_label:string} */
    public static function presentation(): array
    {
        return ['version' => self::VERSION, 'text' => self::TEXT, 'accept_label' => self::ACCEPT, 'cancel_label' => self::CANCEL];
    }

    /** Internal consent metadata; presenters never interpolate this payload key. */
    public static function receipt(?int $userId, string $source): array
    {
        return ['version' => self::VERSION, 'accepted_at' => now()->utc()->toIso8601String(), 'user_id' => $userId, 'source' => $source];
    }

    /** Keep the approved copy whole; only a very long draft preview is shortened. */
    public static function telegramReview(string $review): string
    {
        $suffix = "\n\n".self::TEXT;
        $budget = 4096 - intdiv(strlen(mb_convert_encoding($suffix, 'UTF-16LE', 'UTF-8')), 2);
        $utf16 = mb_convert_encoding($review, 'UTF-16LE', 'UTF-8');
        if (strlen($utf16) > $budget * 2) {
            $label = "\n… عرض مختصر؛ بيانات الطلب كاملة محفوظة.";
            $budget -= intdiv(strlen(mb_convert_encoding($label, 'UTF-16LE', 'UTF-8')), 2);
            $review = mb_convert_encoding(mb_strcut($utf16, 0, $budget * 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE').$label;
        }

        return $review.$suffix;
    }
}
