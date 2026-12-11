<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Every requester-facing update is device-first.
 *
 * People know their device — «الجهاز 1036» — not the request reference the
 * bot minted. So the headline names the device and what happened to it, the
 * body keeps the type and status vocabulary, and the reference stays visible
 * but LAST: still there for support conversations, no longer the identity of
 * the message.
 *
 * Historic rows degrade honestly: a submission whose identifier is a raw
 * serial/UT string (pre-canonicalisation) falls back to the neutral wording —
 * nothing invents a device number that was never resolved.
 */
final class DeviceCentricNotificationTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private function catalog(): IntakeMessageCatalog
    {
        return $this->app->make(IntakeMessageCatalog::class);
    }

    private function submission(array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create($overrides + [
            'reference' => '8PYMEMAV',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1036',
            'sender_telegram_id' => '500',
            'status' => 'done',
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);
    }

    /** Device line before reference line — the ordering that makes it device-first. */
    private function assertDeviceBeforeReference(string $message, string $device = '1036', string $reference = '8PYMEMAV'): void
    {
        $deviceAt = mb_strpos($message, $device);
        $referenceAt = mb_strpos($message, "رقم الطلب: {$reference}");
        $this->assertNotFalse($deviceAt, "the device number is missing from: {$message}");
        $this->assertNotFalse($referenceAt, "the reference is missing from: {$message}");
        $this->assertLessThan($referenceAt, $deviceAt, 'the reference leads the message — not device-first');
    }

    // ---- T26/T27: the redesigned templates ------------------------------------

    public function test_status_update_headline_names_the_device_and_the_outcome(): void
    {
        $message = $this->catalog()->customerStatusUpdated($this->submission());

        $this->assertStringContainsString('✅ تم حل عطل الجهاز 1036', $message);
        $this->assertStringContainsString('نوع الطلب: بلاغ عطل', $message);
        $this->assertStringContainsString('الحالة: تم الحل', $message);
        $this->assertDeviceBeforeReference($message);
    }

    public function test_a_not_done_status_update_says_so_in_the_headline(): void
    {
        $message = $this->catalog()->customerStatusUpdated(
            $this->submission(['status' => 'not_done', 'command' => 'device_stop']),
        );

        $this->assertStringContainsString('⚠️ لم يتم إيقاف الجهاز 1036', $message);
        $this->assertDeviceBeforeReference($message);
    }

    public function test_note_added_names_the_device_and_keeps_the_note_verbatim(): void
    {
        $message = $this->catalog()->customerNoteAdded(
            $this->submission(['note' => 'سنزوركم غداً بين 9 و11 صباحاً']),
        );

        $this->assertStringContainsString('📝 ملاحظة على طلب الجهاز 1036', $message);
        $this->assertStringContainsString('الملاحظة: سنزوركم غداً بين 9 و11 صباحاً', $message);
        $this->assertDeviceBeforeReference($message);
    }

    public function test_completion_copy_is_device_first(): void
    {
        $message = $this->app->make(CompletionCardCopy::class)->customerCompleted(
            $this->submission(['command' => 'device_temporary_stop']),
        );

        $this->assertStringContainsString('✅ تم الإيقاف المؤقت للجهاز 1036', $message);
        $this->assertDeviceBeforeReference($message);
    }

    public function test_the_inquiry_reply_leads_with_the_device_and_ends_with_the_reference(): void
    {
        $message = $this->catalog()->statusInquiry($this->submission([
            'status' => 'pending',
            'priority' => 'normal',
            'note' => 'ملاحظة المشغّل',
        ]));

        $this->assertStringContainsString('📋 تفاصيل الطلب', $message);
        $this->assertStringContainsString('رقم الجهاز: 1036', $message);
        $this->assertStringContainsString('الحالة: قيد المعالجة', $message);
        $this->assertStringContainsString('الأولوية: عادي', $message);
        $this->assertStringContainsString('ملاحظة: ملاحظة المشغّل', $message);
        $this->assertDeviceBeforeReference($message);
    }

    public function test_the_inquiry_reply_is_stage_aware(): void
    {
        $awaiting = $this->catalog()->statusInquiry($this->submission([
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT00012345',
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]));
        $this->assertStringContainsString('الحالة: بانتظار موافقة المشرف', $awaiting);

        $rejected = $this->catalog()->statusInquiry($this->submission([
            'reference' => '8PYMEMAW',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT00012346',
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_REJECTED,
            'rejection_reason' => 'خارج التغطية',
        ]));
        $this->assertStringContainsString('الحالة: مرفوض', $rejected);
        $this->assertStringContainsString('السبب: خارج التغطية', $rejected);
    }

    // ---- historic rows degrade cleanly -----------------------------------------

    public function test_a_historic_serial_identifier_falls_back_to_the_neutral_wording(): void
    {
        $historic = $this->submission([
            'identifier_type' => 'serial',
            'identifier_value' => '4PBA00012345',
        ]);

        $status = $this->catalog()->customerStatusUpdated($historic);
        $this->assertStringContainsString('📋 تحديث على طلبك', $status);
        $this->assertStringNotContainsString('الجهاز 4PBA00012345', $status, 'a raw serial was presented as a device number');
        $this->assertStringContainsString('المعرّف: 4PBA00012345', $status);
        $this->assertStringContainsString('رقم الطلب: 8PYMEMAV', $status);

        $inquiry = $this->catalog()->statusInquiry($historic);
        $this->assertStringContainsString('المعرّف: 4PBA00012345', $inquiry);
    }

    // ---- T26 end-to-end: the operator's press reaches the requester device-first

    public function test_an_operator_done_press_notifies_the_requester_device_first(): void
    {
        $user = User::factory()->create([
            'is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '1036']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Active->value,
        ])->saveQuietly();

        $submission = $this->submission([
            'status' => 'pending',
            'owner_operator_id' => $operator->id,
        ]);

        $tg = $this->fakeIntakeTelegram();

        /*
         * Two presses. The outcome is staged first and the requester is told
         * only at إنهاء — this test is about the WORDING of that notification,
         * which is unchanged, so it simply has to reach the point where one is
         * sent.
         */
        $bot = $this->app->make(IntakeBotService::class);
        foreach (["st:done:{$submission->id}", "cf:done:{$submission->id}"] as $index => $data) {
            $bot->handle(['callback_query' => [
                'id' => 'cbq'.$index,
                'from' => ['id' => '700'],
                'message' => ['chat' => ['id' => '700']],
                'data' => $data,
            ]]);
        }

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500'
            && is_string($m)
            && str_contains($m, 'تم حل عطل الجهاز 1036')
            && str_contains($m, 'رقم الطلب: 8PYMEMAV'))->once();
    }
}
