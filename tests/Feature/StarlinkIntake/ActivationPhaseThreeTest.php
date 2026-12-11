<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationAccountFormatter;
use App\Modules\StarlinkIntake\Services\ActivationCompletionNotifier;
use App\Modules\StarlinkIntake\Services\ActivationDispatchService;
use App\Modules\StarlinkIntake\Services\ActivationMessageFactory;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class ActivationPhaseThreeTest extends TestCase
{
    private static int $serialSequence = 0;

    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.webhook_secret', 'phase3-secret');
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    public function test_standard_and_mini_messages_are_exact(): void
    {
        $standard = $this->job('500', DeviceType::Standard, 'FAIZ SHIKH HAMAD', '100gb');
        $factory = app(ActivationMessageFactory::class);
        $formatter = app(ActivationAccountFormatter::class);

        $this->assertSame('ahmadsyria500@shamstar.site', $formatter->email($standard));
        $this->assertSame(
            "ahmadsyria500@shamstar.site\n\n{$standard->identifier_value}\n\nFAIZ SHIKH HAMAD 500\n\nالباقة: 100 GB",
            $factory->activation($standard),
        );
        $this->assertSame("التصنيف: مدارس\nالجهة: المدير محمد\nالجهة الفرعية: مدرسة الزهور\n500", $factory->billing($standard));

        $mini = $this->job('M500', DeviceType::Mini, 'FAIZ SHIKH HAMAD', 'unlimited', 'REQ30002');
        $this->assertSame('ahmadsham500@shamstar.site', $formatter->email($mini));
        $this->assertSame(
            "ahmadsham500@shamstar.site\n\n{$mini->identifier_value}\n\nFAIZ SHIKH HAMAD M500\n\nالباقة: الباقة المفتوحة",
            $factory->activation($mini),
        );
        $this->assertSame("التصنيف: مدارس\nالجهة: المدير محمد\nالجهة الفرعية: مدرسة الزهور\nM500", $factory->billing($mini));
    }

    public function test_dispatch_sends_each_destination_once_and_uses_opaque_actions(): void
    {
        $job = $this->job('M500', DeviceType::Mini, 'FAIZ SHIKH HAMAD', 'unlimited');
        $calls = [];
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->twice()->andReturnUsing(function (...$args) use (&$calls): TelegramSendResult {
            $calls[] = $args;

            return TelegramSendResult::success(count($calls) === 1 ? 101 : 202);
        });
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $dispatch = app(ActivationDispatchService::class);

        $dispatch->dispatch($job);
        $dispatch->dispatch($job->fresh());

        $this->assertCount(2, $calls);
        $this->assertSame('-1001', $calls[0][0]);
        $this->assertSame(10, $calls[0][2]);
        $this->assertSame('-1002', $calls[1][0]);
        $this->assertSame(20, $calls[1][2]);
        $this->assertCount(3, $calls[1], 'Billing delivery must not include an inline keyboard.');
        $keyboard = $calls[0][3];
        foreach ([$keyboard[0][0]['callback_data'], $keyboard[0][1]['callback_data']] as $callback) {
            $this->assertMatchesRegularExpression('/^ia:[A-Za-z0-9_-]{24}$/', $callback);
            $this->assertStringNotContainsString('activate', $callback);
            $this->assertStringNotContainsString('fail', $callback);
            $this->assertStringNotContainsString('REQ', $callback);
        }
        $this->assertSame(2, IntakeActivationDelivery::where('status', 'sent')->count());
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $job->id, 'destination' => 'activation', 'telegram_message_id' => 101]);
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $job->id, 'destination' => 'billing', 'telegram_message_id' => 202]);
        $this->assertSame(2, IntakeActivationAction::count());
        $this->assertSame(64, strlen(IntakeActivationAction::firstOrFail()->getRawOriginal('token_hash')));
    }

    public function test_dispatch_to_general_omits_message_thread_id_for_both_destinations(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        IntakeBotSetting::query()->whereKey(1)->update([
            'activation_group_topic_id' => null,
            'billing_group_topic_id' => null,
        ]);
        $messageId = 100;
        Http::fake(function () use (&$messageId) {
            return Http::response(['ok' => true, 'result' => ['message_id' => ++$messageId]]);
        });
        $job = $this->job('M510', DeviceType::Mini, reference: 'REQGENERAL');

        app(ActivationDispatchService::class)->dispatch($job);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && ! array_key_exists('message_thread_id', $request->data()));
        $this->assertSame(2, IntakeActivationDelivery::query()->where('activation_job_id', $job->id)
            ->whereNull('telegram_topic_id')->where('status', 'sent')->count());
    }

    public function test_waiting_job_never_dispatches_and_uncertain_is_not_retried(): void
    {
        $waiting = $this->job('M500', DeviceType::Mini);
        $waiting->status = ActivationStatus::WaitingForAccount;
        $waiting->save();
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldNotReceive('sendMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        app(ActivationDispatchService::class)->dispatch($waiting);
        $this->assertSame(0, IntakeActivationDelivery::count());

        $pending = $this->job('M501', DeviceType::Mini, reference: 'REQ30003');
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->twice()->andReturn(TelegramSendResult::uncertain());
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $dispatch = app(ActivationDispatchService::class);
        $dispatch->dispatch($pending);
        $dispatch->dispatch($pending->fresh());
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $pending->id, 'destination' => 'activation', 'status' => 'uncertain']);
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $pending->id, 'destination' => 'billing', 'status' => 'uncertain']);
    }

    public function test_explicit_dispatch_failure_is_tracked_and_job_is_recoverable(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->twice()->andReturn(
            TelegramSendResult::failure('403'),
            TelegramSendResult::success(202),
        );
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        app(ActivationDispatchService::class)->dispatch($job);

        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $job->id, 'destination' => 'activation', 'status' => 'failed', 'error_code' => '403']);
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $job->id, 'destination' => 'billing', 'status' => 'sent']);
        $this->assertSame(ActivationStatus::DispatchFailed, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
    }

    public function test_sent_activation_with_failed_billing_blocks_both_actions_without_mutation(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate, $fail] = $this->actions($job);
        $this->billingUser('840');
        $this->setDeliveryStatus($job, 'billing', ActivationDeliveryStatus::Failed);
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('dispatch_incomplete', $workflow->activate($activate, '840')->status);
        $this->assertSame('dispatch_incomplete', $workflow->startFailure($fail, '840')->status);
        $this->assertPhaseThreeStateUntouched($job);
    }

    public function test_sent_activation_with_uncertain_billing_blocks_both_actions_and_prompt(): void
    {
        $job = $this->job('501', DeviceType::Standard);
        [$activate, $fail] = $this->actions($job);
        $this->billingUser('841');
        $this->setDeliveryStatus($job, 'billing', ActivationDeliveryStatus::Uncertain);
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('dispatch_incomplete', $workflow->activate($activate, '841')->status);
        $this->assertSame('dispatch_incomplete', $workflow->startFailure($fail, '841')->status);
        $this->assertPhaseThreeStateUntouched($job);
    }

    public function test_sent_billing_with_failed_activation_blocks_processing(): void
    {
        $job = $this->job('502', DeviceType::Standard);
        [$activate, $fail] = $this->actions($job);
        $this->billingUser('842');
        $this->setDeliveryStatus($job, 'activation', ActivationDeliveryStatus::Failed);
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('dispatch_incomplete', $workflow->activate($activate, '842')->status);
        $this->assertSame('dispatch_incomplete', $workflow->startFailure($fail, '842')->status);
        $this->assertPhaseThreeStateUntouched($job);
    }

    public function test_sent_activation_without_message_id_is_not_dispatch_ready(): void
    {
        $job = $this->job('504', DeviceType::Standard);
        [$activate, $fail] = $this->actions($job);
        $this->billingUser('844');
        IntakeActivationDelivery::where('activation_job_id', $job->id)
            ->where('destination', 'activation')
            ->update(['telegram_message_id' => null]);
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('dispatch_incomplete', $workflow->activate($activate, '844')->status);
        $this->assertSame('dispatch_incomplete', $workflow->startFailure($fail, '844')->status);
        $this->assertPhaseThreeStateUntouched($job);
    }

    public function test_incomplete_dispatch_callback_replay_is_inert_and_answers_safely(): void
    {
        $job = $this->job('503', DeviceType::Standard);
        [$activate] = $this->actions($job);
        $this->billingUser('843');
        $this->setDeliveryStatus($job, 'billing', ActivationDeliveryStatus::Pending);
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('dispatch_incomplete', $workflow->activate($activate, '843')->status);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()
            ->with('cb-partial', 'لم يكتمل إرسال طلب التفعيل إلى الجهات المطلوبة.')
            ->andReturn(true);
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $this->postJson('/api/starlink-intake/telegram/webhook', [
            'callback_query' => [
                'id' => 'cb-partial', 'from' => ['id' => '843'],
                'message' => ['chat' => ['id' => '-1001']], 'data' => 'ia:'.$activate,
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'phase3-secret'])->assertOk();

        $this->assertPhaseThreeStateUntouched($job);
        $this->assertDatabaseCount('intake_activation_completion_deliveries', 0);
    }

    public function test_authorized_billing_activation_is_atomic_and_replay_safe(): void
    {
        $job = $this->job('M500', DeviceType::Mini);
        [$activate, $fail] = $this->actions($job);
        $billing = $this->billingUser('800');
        $workflow = app(ActivationWorkflowService::class);

        $result = $workflow->activate($activate, '800');
        $replay = $workflow->activate($activate, '800');
        $opposite = $workflow->startFailure($fail, '800');

        $this->assertSame('activated', $result->status);
        $this->assertSame('already_processed', $replay->status);
        $this->assertSame('already_processed', $opposite->status);
        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertNull($job->fresh()->active_slot);
        $account = $job->account->fresh();
        $this->assertSame(AllocationStatus::Activated, $account->allocation_status);
        $this->assertSame('فعال', $account->service_status);
        // V2 writes the serial identity to serial_number; ut_number survives
        // only for jobs created before the cutover.
        $this->assertSame($job->identifier_value, $account->serial_number);
        $this->assertSame($billing->id, $account->activated_by_user_id);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $job->submission->fresh()->status);
    }

    public function test_success_transaction_rolls_back_on_forced_internal_failure(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate] = $this->actions($job);
        $this->billingUser('804');
        $audit = Mockery::mock(AuditLogger::class);
        $audit->shouldReceive('success')->andThrow(new \RuntimeException('forced rollback'));
        $audit->shouldReceive('denied')->zeroOrMoreTimes();
        $this->app->instance(AuditLogger::class, $audit);

        try {
            app(ActivationWorkflowService::class)->activate($activate, '804');
            $this->fail('Expected forced rollback exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('forced rollback', $e->getMessage());
        }

        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        $this->assertNull(IntakeActivationAction::where('action', 'activate')->firstOrFail()->consumed_at);
    }

    public function test_admin_without_process_permission_and_disabled_billing_are_denied(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate] = $this->actions($job);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true, 'telegram_chat_id' => '801']);
        $disabled = $this->billingUser('802');
        $disabled->forceFill(['disabled_at' => now()])->save();
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('unauthorized', $workflow->activate($activate, '801')->status);
        $this->assertSame('unauthorized', $workflow->activate($activate, '802')->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertNull(IntakeActivationAction::where('action', 'activate')->firstOrFail()->consumed_at);
    }

    public function test_stale_billing_permission_removal_operator_and_supervisor_are_denied(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate] = $this->actions($job);
        $billing = $this->billingUser('820');
        $billing->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('unauthorized', $workflow->activate($activate, '820')->status);
        $this->assertSame('unauthorized', $workflow->activate($activate, '821')->status);
        $this->assertSame('unauthorized', $workflow->activate($activate, '822')->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
    }

    public function test_failure_dm_and_reason_release_account_and_resolve_submission(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [, $fail] = $this->actions($job);
        $billing = $this->billingUser('800');
        $workflow = app(ActivationWorkflowService::class);

        $started = $workflow->startFailure($fail, '800');
        $this->assertSame('prompt_sending', $started->status);
        $ready = $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $this->assertSame('awaiting_reason', $ready->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $failed = $workflow->submitFailureReason('800', 'تعذر ربط الجهاز بالخدمة');

        $this->assertSame('failed', $failed->status);
        $this->assertSame('تعذر ربط الجهاز بالخدمة', $job->fresh()->failure_reason);
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame($billing->id, $job->fresh()->processed_by_user_id);
        $account = $job->account->fresh();
        $this->assertSame(AllocationStatus::Available, $account->allocation_status);
        $this->assertSame('غير فعال', $account->service_status);
        $this->assertNull($account->reserved_at);
        $this->assertNull($account->entity);
        $this->assertNull($account->distribution_place);
        $this->assertNull($account->package);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $job->submission->fresh()->status);
        $this->assertDatabaseMissing('audit_events', ['metadata' => 'تعذر ربط الجهاز بالخدمة']);
    }

    public function test_failure_dm_rejection_and_cancel_keep_reservation_and_actions(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate, $fail] = $this->actions($job);
        $this->billingUser('800');
        $workflow = app(ActivationWorkflowService::class);
        $started = $workflow->startFailure($fail, '800');
        $failedDm = $workflow->confirmFailurePrompt($started->prompt->id, false, null);
        $this->assertSame('dm_failed', $failedDm->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertNull(IntakeActivationAction::where('token_hash', hash('sha256', $activate))->firstOrFail()->invalidated_at);

        $retry = $workflow->startFailure($fail, '800');
        $workflow->confirmFailurePrompt($retry->prompt->id, true, 304);
        $cancelled = $workflow->cancelFailurePrompt('800');
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
    }

    public function test_serial_activation_populates_only_serial_field(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        $job->forceFill(['identifier_type' => 'serial', 'identifier_value' => 'SERIAL-CANONICAL-500'])->save();
        $this->assertSame(
            "ahmadsyria500@shamstar.site\n\nSERIAL-CANONICAL-500\n\nFAIZ SHIKH HAMAD 500\n\nالباقة: 100 GB",
            app(ActivationMessageFactory::class)->activation($job),
        );
        [$activate] = $this->actions($job);
        $this->billingUser('803');

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activate($activate, '803')->status);
        $account = $job->account->fresh();
        $this->assertSame('SERIAL-CANONICAL-500', $account->serial_number);
        $this->assertNull($account->ut_number);
    }

    public function test_webhook_denies_admin_without_process_permission_and_returns_ok(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [$activate] = $this->actions($job);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true, 'telegram_chat_id' => '810']);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()->with('cb-denied', 'ليس لديك صلاحية معالجة طلبات التفعيل.')->andReturn(true);
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->postJson('/api/starlink-intake/telegram/webhook', [
            'callback_query' => [
                'id' => 'cb-denied', 'from' => ['id' => '810'],
                'message' => ['chat' => ['id' => '-1001']],
                'data' => 'ia:'.$activate,
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'phase3-secret'])->assertOk();

        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertNull(IntakeActivationAction::where('action', 'activate')->firstOrFail()->consumed_at);
    }

    public function test_webhook_routes_private_failure_reason_before_other_bot_paths(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [, $fail] = $this->actions($job);
        $this->billingUser('811');
        $workflow = app(ActivationWorkflowService::class);
        $started = $workflow->startFailure($fail, '811');
        $workflow->confirmFailurePrompt($started->prompt->id, true, 500);
        $senderText = null;
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessage')->once()->with('811', 'تم حفظ سبب عدم التفعيل.')->andReturn(true);
        $telegram->shouldReceive('sendMessageDetailed')->once()->andReturnUsing(function ($chat, $text) use (&$senderText): TelegramSendResult {
            $this->assertSame('500', $chat);
            $senderText = $text;

            return TelegramSendResult::success(501);
        });
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->postJson('/api/starlink-intake/telegram/webhook', [
            'message' => ['message_id' => 9, 'chat' => ['id' => '811', 'type' => 'private'], 'from' => ['id' => '811'], 'text' => 'سبب عربي واضح'],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'phase3-secret'])->assertOk();

        $this->assertSame(
            "⚠️ لم يتم تفعيل الجهاز\n\nنوع الطلب: تفعيل جديد\nالحالة: لم يتم التفعيل\nالسبب: سبب عربي واضح\nتم إنهاء الطلب بعد قرار قسم التفعيل.\n\nرقم الطلب: REQ30001",
            $senderText,
        );
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertDatabaseMissing('intake_relay_threads', ['telegram_user_id' => '811']);
    }

    public function test_failure_reason_owner_validation_length_and_expiry_are_enforced(): void
    {
        $job = $this->job('500', DeviceType::Standard);
        [, $fail] = $this->actions($job);
        $this->billingUser('830');
        $this->billingUser('831');
        $workflow = app(ActivationWorkflowService::class);
        $started = $workflow->startFailure($fail, '830');
        $ready = $workflow->confirmFailurePrompt($started->prompt->id, true, 700);

        $this->assertSame('no_prompt', $workflow->submitFailureReason('831', 'سبب من مستخدم آخر')->status);
        $this->assertSame('invalid_reason', $workflow->submitFailureReason('830', '')->status);
        $this->assertSame('invalid_reason', $workflow->submitFailureReason('830', str_repeat('س', 501))->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);

        $ready->prompt->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertSame('prompt_expired', $workflow->submitFailureReason('830', 'سبب متأخر')->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame('prompt_sending', $workflow->startFailure($fail, '830')->status);
    }

    public function test_completion_notifications_are_exact_and_idempotent(): void
    {
        $job = $this->job('M500', DeviceType::Mini);
        $job->status = ActivationStatus::Activated;
        $job->processed_at = now();
        $job->save();
        IntakeActivationDelivery::create([
            'activation_job_id' => $job->id, 'destination' => 'activation',
            'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
            'telegram_message_id' => 101, 'status' => 'sent',
        ]);
        $calls = [];
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->once()->andReturnUsing(function (...$args) use (&$calls): TelegramSendResult {
            $calls[] = $args;

            return TelegramSendResult::success(404);
        });
        $telegram->shouldReceive('editMessageReplyMarkupDetailed')->once()->with('-1001', 101)->andReturn(TelegramSendResult::success(101));
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $notifier = app(ActivationCompletionNotifier::class);
        $notifier->success($job);
        $notifier->success($job);

        $this->assertSame(
            "✅ تم تفعيل الجهاز M500\n\nنوع الطلب: تفعيل جديد\nالحالة: تم التفعيل\nملاحظة: سيعمل الجهاز خلال 4 ساعات\n\nرقم الطلب: REQ30001",
            $calls[0][1],
        );
        /*
         * This asserted `true`: the send itself asked the client to mirror the
         * notice into every relay topic the requester had. The copy is now
         * `RequestNoticeRelay`'s, made after the delivery is recorded and only
         * for a request of the relay's own Classification (owner, 2026-10-18),
         * so the requester's send carries no mirror of its own.
         */
        $this->assertFalse($calls[0][4]);
    }

    /** @return array{string,string} */
    private function actions(IntakeActivationJob $job): array
    {
        $activate = 'activate_token_1234567890';
        $fail = 'failure_token_12345678901';
        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id,
                'destination' => $destination,
            ], [
                'telegram_chat_id' => $destination === 'activation' ? '-1001' : '-1002',
                'telegram_topic_id' => $destination === 'activation' ? 10 : 20,
                'telegram_message_id' => $messageId,
                'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        foreach ([[ActivationActionType::Activate, $activate], [ActivationActionType::Fail, $fail]] as [$type, $token]) {
            IntakeActivationAction::create([
                'activation_job_id' => $job->id,
                'token_hash' => hash('sha256', $token),
                'action' => $type,
                'expires_at' => now()->addHour(),
            ]);
        }

        return [$activate, $fail];
    }

    private function setDeliveryStatus(IntakeActivationJob $job, string $destination, ActivationDeliveryStatus $status): void
    {
        IntakeActivationDelivery::where('activation_job_id', $job->id)
            ->where('destination', $destination)
            ->update([
                'status' => $status->value,
                'telegram_message_id' => $status === ActivationDeliveryStatus::Sent ? 202 : null,
            ]);
    }

    private function assertPhaseThreeStateUntouched(IntakeActivationJob $job): void
    {
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        $this->assertSame(0, IntakeActivationAction::where('activation_job_id', $job->id)
            ->where(fn ($query) => $query->whereNotNull('claimed_at')->orWhereNotNull('consumed_at')->orWhereNotNull('invalidated_at'))
            ->count());
        $this->assertSame(0, IntakeActivationFailurePrompt::where('activation_job_id', $job->id)->count());
    }

    private function billingUser(string $chatId): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_BILLING,
            'is_admin' => false,
            'telegram_chat_id' => $chatId,
            'disabled_at' => null,
        ])->save();

        return $user;
    }

    private function job(
        string $accountNumber,
        DeviceType $deviceType,
        string $customer = 'FAIZ SHIKH HAMAD',
        string $package = '100gb',
        string $reference = 'REQ30001',
    ): IntakeActivationJob {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => sprintf('M1HT%08d', ++self::$serialSequence),
            'holder_name' => $customer, 'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'device_type' => $deviceType->value, 'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party), 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => $package,
        ]);
        $account = StarlinkAccount::createWithNumber(['account_number' => $accountNumber, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => $deviceType, 'classification_id' => $this->classificationFor($party),
            // Distinct queue positions: several jobs in one test share the
            // classification, and the bucket only holds one account per slot.
            'allocation_status' => AllocationStatus::Reserved,
            'allocation_order' => StarlinkAccount::query()->count(),
            'service_status' => 'غير فعال',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'package' => $package, 'reserved_at' => now(),
        ])->save();

        return IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->classificationFor($party),
            'classification_name_snapshot' => 'مدارس', 'device_type' => $deviceType,
            'package' => $package, 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => $customer,
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);
    }
}
