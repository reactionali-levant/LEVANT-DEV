<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationTelegramHandler;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

/**
 * The ❌ flow's first question is now buttons, not a blank prompt.
 *
 * Pressing «لم يتم التفعيل» DMs Billing a reason keyboard: the structured
 * conclusions in one tap, and «سبب آخر» opening the typed flow exactly as the
 * old prompt did. Typing a reason directly still works — the keyboard is an
 * accelerator, not a gate.
 */
final class ActivationFailureReasonKeyboardTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => 20,
        ])->save();
    }

    public function test_pressing_fail_sends_the_reason_keyboard(): void
    {
        [$job] = $this->pendingJob();
        $this->tokenFor($job, ActivationActionType::Fail, 'fail_token_1234567890abc');

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')
            ->once()
            ->withArgs(function (string $chatId, string $text, $topic = null, $keyboard = null): bool {
                $buttons = collect($keyboard ?? [])->flatten(1)->pluck('callback_data')->all();

                // «الايميل مستخدم» joined the keyboard (2026-09-29). It is not
                // a conclusion: it offers «خذ التالي» — see
                // ActivationEmailUsedRolloverTest.
                return $chatId === '900'
                    && str_contains($text, 'سبب عدم التفعيل')
                    && $buttons === ['iafr:already_activated', 'iafr:invalid_serial', 'iafr:email_used', 'iafr:other'];
            })
            ->andReturn(TelegramSendResult::success(55));
        $telegram->shouldReceive('answerCallbackQuery')->andReturn(true);
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        app(ActivationTelegramHandler::class)->handleCallback([
            'id' => 'cb1', 'data' => 'ia:fail_token_1234567890abc',
            'from' => ['id' => 900],
        ]);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_a_structured_button_concludes_and_notifies(): void
    {
        [$job] = $this->pendingJob(status: ActivationStatus::AwaitingFailureReason, withPrompt: true);

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()
            ->withArgs(fn (string $id, string $text): bool => str_contains($text, 'تم'))
            ->andReturn(true);
        // The completion notifier tells the requester; it sends through the
        // same client, so allow it without pinning its copy here.
        $telegram->shouldReceive('sendMessage')->andReturn(true);
        $telegram->shouldReceive('sendMessageDetailed')->andReturn(TelegramSendResult::success(60));
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $handled = app(ActivationTelegramHandler::class)->handleCallback([
            'id' => 'cb2', 'data' => 'iafr:already_activated',
            'from' => ['id' => 900],
        ]);

        $this->assertTrue($handled);
        $fresh = $job->fresh();
        $this->assertSame(ActivationStatus::Failed, $fresh->status);
        $this->assertSame('already_activated', $fresh->failure_reason_code);
    }

    public function test_the_other_button_opens_the_typed_flow(): void
    {
        [$job] = $this->pendingJob(status: ActivationStatus::AwaitingFailureReason, withPrompt: true);

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('answerCallbackQuery')->andReturn(true);
        $telegram->shouldReceive('sendMessage')
            ->once()
            ->withArgs(fn (string $chatId, string $text): bool => $chatId === '900' && str_contains($text, 'اكتب سبب عدم التفعيل'))
            ->andReturn(true);
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        app(ActivationTelegramHandler::class)->handleCallback([
            'id' => 'cb3', 'data' => 'iafr:other',
            'from' => ['id' => 900],
        ]);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status, 'the typed flow must stay open');
        $this->assertSame(
            FailurePromptStatus::Ready,
            IntakeActivationFailurePrompt::query()->firstOrFail()->status,
        );
    }

    public function test_a_replayed_structured_button_answers_gracefully(): void
    {
        $this->pendingJob(status: ActivationStatus::AwaitingFailureReason, withPrompt: true);

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('answerCallbackQuery')->twice()->andReturn(true);
        $telegram->shouldReceive('sendMessage')->andReturn(true);
        $telegram->shouldReceive('sendMessageDetailed')->andReturn(TelegramSendResult::success(61));
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $handler = app(ActivationTelegramHandler::class);
        $handler->handleCallback(['id' => 'cb4', 'data' => 'iafr:invalid_serial', 'from' => ['id' => 900]]);
        $handled = $handler->handleCallback(['id' => 'cb5', 'data' => 'iafr:invalid_serial', 'from' => ['id' => 900]]);

        $this->assertTrue($handled);
        $this->assertSame(1, IntakeActivationJob::query()->where('status', ActivationStatus::Failed->value)->count());
    }

    // ---- helpers ----------------------------------------------------------------

    /** @return array{IntakeActivationJob} */
    private function pendingJob(ActivationStatus $status = ActivationStatus::Pending, bool $withPrompt = false): array
    {
        $billing = User::factory()->create();
        $billing->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();

        $company = Classification::create(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => '770']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::ReadyForActivation->value,
            'classification_id' => $company->id,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQK0001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910',
            'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $company->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $company->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910',
            'customer_name' => 'Ahmad Ali', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => $status,
        ]);

        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id, 'destination' => $destination,
            ], [
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        if ($withPrompt) {
            IntakeActivationFailurePrompt::create([
                'activation_job_id' => $job->id,
                'billing_user_id' => $billing->id,
                'telegram_user_id' => '900',
                'status' => FailurePromptStatus::Ready,
                'expires_at' => now()->addMinutes(10),
            ]);
        }

        return [$job];
    }

    private function tokenFor(IntakeActivationJob $job, ActivationActionType $type, string $token): void
    {
        IntakeActivationAction::firstOrCreate([
            'activation_job_id' => $job->id, 'action' => $type,
        ], [
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);
    }
}
