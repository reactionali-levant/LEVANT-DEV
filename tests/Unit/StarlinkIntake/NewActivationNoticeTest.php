<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\NewActivationNotice as Notice;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Tests\TestCase;

final class NewActivationNoticeTest extends TestCase
{
    public function test_only_new_activation_review_contains_the_complete_approved_notice(): void
    {
        $catalog = app(IntakeMessageCatalog::class);
        foreach ([true, false] as $enabled) {
            config()->set('starlink_intake.activation_workflow.enabled', $enabled);
            $this->assertStringContainsString(Notice::TEXT, $catalog->reviewFor('new_activation', []));
            foreach (['fault', 'device_stop', 'password_change', 'plan_change'] as $command) {
                $this->assertStringNotContainsString(Notice::TEXT, $catalog->reviewFor($command, []));
            }
        }
        $this->assertSame('أوافق وأتحمل مسؤولية الطلب', Notice::presentation()['accept_label']);
        $this->assertSame('إلغاء', Notice::presentation()['cancel_label']);
    }

    /**
     * A version names one approved copy, character for character.
     *
     * Receipts store the version, not the text, and a web or Telegram screen
     * is accepted by its version. Copy edited under an unchanged version would
     * let an old screen's acceptance — and every receipt already filed — stand
     * for words nobody approved. Nothing failed on such an edit before: the
     * only exact pin lived in the browser harness, which is skipped where no
     * Chromium is installed. A new approved copy is a new VERSION and a new
     * entry here; an existing entry is never edited.
     */
    public function test_each_version_is_bound_to_its_exact_approved_copy(): void
    {
        $approved = [
            '2026-11-18-v1' => [
                'version' => '2026-11-18-v1',
                'text' => implode("\n", [
                    '⚠️ تنبيه مهم',
                    'بناءً على سياسات الشركة الأم Starlink، تقرر إيقاف التفعيلات الجديدة حالياً. قبل 01/12/2026، قد تستمر الخدمة حتى 60 يوماً إجمالاً عند التحويل من Roam Unlimited إلى Local Priority. اعتباراً من 01/12/2026 يصبح الحد الدولي للباقة المحلية 30 يوماً أيضاً. استمرار الخدمة وإعادة نقل الجهاز يخضعان لشروط Starlink وأهلية الجهاز.',
                    'بمتابعة الطلب، أقرّ بإبلاغ صاحب الجهاز بهذه القيود وأتحمل مسؤولية تقديم الطلب.',
                ]),
                'accept_label' => 'أوافق وأتحمل مسؤولية الطلب',
                'cancel_label' => 'إلغاء',
            ],
        ];

        $this->assertArrayHasKey(Notice::VERSION, $approved, 'a new notice version needs its approved copy recorded here');
        $this->assertSame($approved[Notice::VERSION], Notice::presentation());
    }

    public function test_telegram_limit_preserves_full_notice_even_with_long_emoji_note(): void
    {
        $text = app(IntakeMessageCatalog::class)->reviewFor('new_activation', ['note' => str_repeat('😀', 2000), 'holder_name' => str_repeat('س', 255)]);
        $this->assertLessThanOrEqual(4096, intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2));
        $this->assertStringEndsWith(Notice::TEXT, $text);
        $this->assertStringContainsString('عرض مختصر', $text);
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
    }
}
