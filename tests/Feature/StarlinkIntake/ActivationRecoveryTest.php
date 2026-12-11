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
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationReconciliationService;
use App\Modules\StarlinkIntake\Services\ActivationRecoveryService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class ActivationRecoveryTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.activation_workflow.recovery.retry_backoff_minutes', 1);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1, 'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    public function test_disabled_recovery_command_is_successful_noop(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $this->artisan('intake:activation-recover')->expectsOutput('activation_recovery: disabled_noop')->assertSuccessful();
    }

    public function test_disabled_dry_run_remains_read_only_and_reports_eligible_records(): void
    {
        $job = $this->waitingJob();
        config()->set('starlink_intake.activation_workflow.enabled', false);

        $this->artisan('intake:activation-recover', ['--dry-run' => true, '--type' => 'waiting-for-account'])
            ->expectsOutput('activation_recovery: dry_run')->expectsOutput('examined: 1')->expectsOutput('changed: 0')->assertSuccessful();
        $this->assertSame(ActivationStatus::WaitingForAccount, $job->fresh()->status);
    }

    public function test_waiting_job_reuses_existing_job_allocates_exact_deterministic_account_then_dispatches(): void
    {
        // Restated for V2: a stranded pre-cutover waiting job drains through
        // the same serial decision table every approval uses — ready pool by
        // device type, lowest id, active job as the only hold, and no account
        // columns written at binding.
        $job = $this->waitingJob();
        StarlinkAccount::createWithNumber(['account_number' => '900', 'type' => 'legacy']);
        $later = StarlinkAccount::createWithNumber(['account_number' => '901', 'type' => 'legacy']);
        foreach (StarlinkAccount::all() as $account) {
            $account->forceFill([
                'device_type' => DeviceType::Standard, 'classification_id' => $job->classification_id,
                'service_status' => 'جاهز للتفعيل',
            ])->saveQuietly();
        }
        $wrong = StarlinkAccount::createWithNumber(['account_number' => 'M902', 'type' => 'legacy']);
        $wrong->forceFill([
            'device_type' => DeviceType::Mini, 'classification_id' => $job->classification_id,
            'service_status' => 'جاهز للتفعيل',
        ])->saveQuietly();
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->twice()->andReturn(TelegramSendResult::success(101), TelegramSendResult::success(202));
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $result = app(ActivationRecoveryService::class)->recoverWaiting($job->id);

        $this->assertSame('allocated_and_dispatched', $result->status);
        $this->assertSame($job->id, IntakeActivationJob::sole()->id);
        $this->assertSame('900', $job->fresh()->account->account_number);
        // The job is the hold; the account row is untouched at binding.
        $this->assertNotSame(AllocationStatus::Reserved, $job->fresh()->account->allocation_status);
        $this->assertSame('جاهز للتفعيل', $later->fresh()->service_status);
        $this->assertSame('جاهز للتفعيل', $wrong->fresh()->service_status);
        $this->assertSame(2, IntakeActivationDelivery::where('status', 'sent')->count());
    }

    public function test_no_inventory_and_repeated_recovery_are_idempotent(): void
    {
        $job = $this->waitingJob();
        $service = app(ActivationRecoveryService::class);

        $this->assertSame('inventory_unavailable', $service->recoverWaiting($job->id)->status);
        $this->assertSame('inventory_unavailable', $service->recoverWaiting($job->id)->status);
        $this->assertSame(ActivationStatus::WaitingForAccount, $job->fresh()->status);
        $this->assertNull($job->fresh()->starlink_account_id);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    public function test_failed_destination_retry_does_not_resend_sent_destination(): void
    {
        $job = $this->reservedJob();
        IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'activation', 'telegram_chat_id' => '-1001',
            'telegram_topic_id' => 10, 'telegram_message_id' => 101, 'status' => ActivationDeliveryStatus::Sent,
            'attempt_count' => 1, 'last_attempt_at' => now()->subMinutes(10),
        ]);
        IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'billing', 'telegram_chat_id' => '-1002',
            'telegram_topic_id' => 20, 'status' => ActivationDeliveryStatus::Failed,
            'attempt_count' => 1, 'last_attempt_at' => now()->subMinutes(10),
        ]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->once()->with('-1002', Mockery::type('string'), 20)
            ->andReturn(TelegramSendResult::success(202));
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $result = app(ActivationRecoveryService::class)->retryDispatch($job->id, 'billing');

        $this->assertSame('retried', $result->status);
        $this->assertDatabaseHas('intake_activation_deliveries', ['activation_job_id' => $job->id, 'destination' => 'billing', 'status' => 'sent', 'telegram_message_id' => 202]);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
    }

    public function test_retry_exhaustion_is_bounded_and_operational_alert_is_deduplicated(): void
    {
        config()->set('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 2);
        $job = $this->reservedJob();
        IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'billing', 'telegram_chat_id' => '-1002',
            'telegram_topic_id' => 20, 'status' => ActivationDeliveryStatus::Failed,
            'attempt_count' => 2, 'last_attempt_at' => now()->subHour(),
        ]);
        IntakeBotAdmin::query()->create([
            'telegram_id' => '990', 'name' => 'Ops', 'is_active' => true,
            'can_receive_operational_alerts' => true,
        ]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldNotReceive('sendMessageDetailed');
        $telegram->shouldReceive('sendMessage')->once()->andReturn(true);
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $service = app(ActivationRecoveryService::class);

        $this->assertSame('retry_deferred_or_exhausted', $service->retryDispatch($job->id, 'billing')->status);
        $this->assertSame('retry_deferred_or_exhausted', $service->retryDispatch($job->id, 'billing')->status);
        $this->assertSame(2, IntakeActivationDelivery::firstOrFail()->attempt_count);
        $this->assertSame(1, IntakeOperationalAlertDelivery::count());
    }

    public function test_stale_sending_becomes_uncertain_without_send_while_fresh_sending_remains(): void
    {
        $job = $this->reservedJob();
        $stale = IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'activation', 'telegram_chat_id' => '-1001',
            'telegram_topic_id' => 10, 'status' => ActivationDeliveryStatus::Sending,
            'attempt_count' => 1, 'last_attempt_at' => now()->subHour(),
        ]);
        $fresh = IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'billing', 'telegram_chat_id' => '-1002',
            'telegram_topic_id' => 20, 'status' => ActivationDeliveryStatus::Sending,
            'attempt_count' => 1, 'last_attempt_at' => now(),
        ]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldNotReceive('sendMessageDetailed');
        $telegram->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $service = app(ActivationRecoveryService::class);

        $this->assertSame('marked_uncertain', $service->recoverStaleSending($stale->id)->status);
        $this->assertSame('not_eligible', $service->recoverStaleSending($fresh->id)->status);
        $this->assertSame(ActivationDeliveryStatus::Uncertain, $stale->fresh()->status);
        $this->assertSame(ActivationDeliveryStatus::Sending, $fresh->fresh()->status);
    }

    public function test_failed_terminal_completion_retries_but_uncertain_never_retries(): void
    {
        $job = $this->reservedJob();
        $job->status = ActivationStatus::Activated;
        $job->processed_at = now();
        $job->save();
        $job->account->forceFill(['allocation_status' => AllocationStatus::Activated])->save();
        $failed = IntakeActivationCompletionDelivery::query()->create([
            'activation_job_id' => $job->id, 'event' => 'sender_success', 'status' => ActivationDeliveryStatus::Failed,
            'attempt_count' => 1, 'last_attempt_at' => now()->subHour(),
        ]);
        $uncertain = IntakeActivationCompletionDelivery::query()->create([
            'activation_job_id' => $job->id, 'event' => 'button_cleanup', 'status' => ActivationDeliveryStatus::Uncertain,
            'attempt_count' => 1, 'last_attempt_at' => now()->subHour(),
        ]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessageDetailed')->once()->andReturn(TelegramSendResult::success(700));
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        $service = app(ActivationRecoveryService::class);

        $this->assertSame('retried', $service->retryCompletion($failed->id)->status);
        $this->assertSame(ActivationDeliveryStatus::Sent, $failed->fresh()->status);
        $this->assertSame('not_eligible', $service->retryCompletion($uncertain->id)->status);
        $this->assertSame(ActivationDeliveryStatus::Uncertain, $uncertain->fresh()->status);
    }

    public function test_uncertain_completion_requires_explicit_reconciliation_and_is_never_blindly_retried(): void
    {
        $job = $this->reservedJob();
        $job->status = ActivationStatus::Activated;
        $job->save();
        $delivery = IntakeActivationCompletionDelivery::query()->create([
            'activation_job_id' => $job->id, 'event' => 'sender_success', 'status' => ActivationDeliveryStatus::Uncertain,
            'attempt_count' => 1, 'last_attempt_at' => now()->subHour(),
        ]);
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant($actor, PlatformPermissionService::ACTIVATIONS_RECOVER, new GrantExplicitPermissionCommand);

        $this->assertSame('not_eligible', app(ActivationRecoveryService::class)->retryCompletion($delivery->id)->status);
        $result = app(ActivationReconciliationService::class)->reconcileCompletion(
            $actor, $delivery->id, $job->id, 'confirmed_delivered', 'تم التحقق من رسالة المرسل', '500', null, 701,
        );
        $this->assertSame('reconciled', $result->status);
        $this->assertSame(ActivationDeliveryStatus::Sent, $delivery->fresh()->status);
        $this->assertDatabaseHas('intake_activation_reconciliations', ['completion_delivery_id' => $delivery->id]);
    }

    public function test_uncertain_reconciliation_requires_explicit_current_actor_and_activation_message_id(): void
    {
        $job = $this->reservedJob();
        $delivery = IntakeActivationDelivery::query()->create([
            'activation_job_id' => $job->id, 'destination' => 'activation', 'telegram_chat_id' => '-1001',
            'telegram_topic_id' => 10, 'status' => ActivationDeliveryStatus::Uncertain,
            'attempt_count' => 1, 'last_attempt_at' => now()->subHour(),
        ]);
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $permissions = app(PlatformPermissionService::class);
        $service = app(ActivationReconciliationService::class);

        try {
            $service->reconcile($actor, $delivery->id, $job->id, 'confirmed_delivered', 'تحقق من سجل المجموعة', '-1001', 10, 500);
            $this->fail('Expected explicit permission denial.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('permission_denied', $e->getMessage());
        }
        $permissions->bootstrapGrant($actor, PlatformPermissionService::ACTIVATIONS_RECOVER, new GrantExplicitPermissionCommand);
        $this->assertSame('context_conflict', $service->reconcile(
            $actor, $delivery->id, $job->id, 'confirmed_delivered', 'تحقق دون رقم رسالة', '-1001', 10, null,
        )->status);
        $result = $service->reconcile(
            $actor, $delivery->id, $job->id, 'confirmed_delivered', 'تم التحقق من سجل المجموعة', '-1001', 10, 500,
        );

        $this->assertSame('reconciled', $result->status);
        $this->assertSame(ActivationDeliveryStatus::Sent, $delivery->fresh()->status);
        $this->assertSame(500, $delivery->fresh()->telegram_message_id);
        $this->assertDatabaseHas('intake_activation_reconciliations', ['activation_delivery_id' => $delivery->id, 'decision' => 'confirmed_delivered']);
        $this->assertSame('state_conflict', $service->reconcile(
            $actor, $delivery->id, $job->id, 'confirmed_not_delivered', 'محاولة ثانية', '-1001', 10, null,
        )->status);
    }

    public function test_expired_prompt_restores_actions_and_reservation_without_reopening_terminal_job(): void
    {
        $job = $this->reservedJob();
        $job->status = ActivationStatus::AwaitingFailureReason;
        $job->save();
        $prompt = IntakeActivationFailurePrompt::query()->create([
            'activation_job_id' => $job->id, 'billing_user_id' => User::factory()->create()->id,
            'telegram_user_id' => '900', 'status' => FailurePromptStatus::Ready, 'expires_at' => now()->subMinute(),
        ]);
        IntakeActivationAction::query()->create([
            'activation_job_id' => $job->id, 'token_hash' => hash('sha256', 'recovery_action_token_12345'),
            'action' => ActivationActionType::Activate, 'expires_at' => now()->addHour(),
            'invalidated_at' => now(),
        ]);

        $result = app(ActivationRecoveryService::class)->recoverExpiredPrompt($prompt->id);

        $this->assertSame('prompt_abandoned', $result->status);
        $this->assertSame(FailurePromptStatus::Abandoned, $prompt->fresh()->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertNull(IntakeActivationAction::firstOrFail()->invalidated_at);
    }

    public function test_expired_prompt_on_terminal_job_closes_prompt_without_reopening_or_releasing_account(): void
    {
        $job = $this->reservedJob();
        $job->status = ActivationStatus::Failed;
        $job->failure_reason = 'Terminal reason';
        $job->save();
        $prompt = IntakeActivationFailurePrompt::query()->create([
            'activation_job_id' => $job->id, 'billing_user_id' => User::factory()->create()->id,
            'telegram_user_id' => '901', 'status' => FailurePromptStatus::Ready, 'expires_at' => now()->subMinute(),
        ]);

        $this->assertSame('prompt_abandoned', app(ActivationRecoveryService::class)->recoverExpiredPrompt($prompt->id)->status);
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame(FailurePromptStatus::Abandoned, $prompt->fresh()->status);
    }

    private function waitingJob(): IntakeActivationJob
    {
        [$party, $submission] = $this->submission();

        return IntakeActivationJob::query()->create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'classification_id' => $this->classificationFor($party),
            'classification_name_snapshot' => $party->name, 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $submission->identifier_value,
            'customer_name' => 'Test User', 'entity' => 'Entity', 'distribution_place' => 'Place',
            'status' => ActivationStatus::WaitingForAccount,
        ]);
    }

    private function reservedJob(): IntakeActivationJob
    {
        [$party, $submission] = $this->submission();
        $account = StarlinkAccount::createWithNumber(['account_number' => '900', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $this->classificationFor($party),
            'allocation_status' => AllocationStatus::Reserved, 'allocation_order' => 1,
            'entity' => 'Entity', 'distribution_place' => 'Place', 'package' => '100gb', 'reserved_at' => now(),
        ])->save();

        return IntakeActivationJob::query()->create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'classification_id' => $this->classificationFor($party), 'classification_name_snapshot' => $party->name,
            'device_type' => DeviceType::Standard, 'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'Test User',
            'entity' => 'Entity', 'distribution_place' => 'Place', 'status' => ActivationStatus::DispatchFailed,
        ]);
    }

    /** @return array{IntakeParty,IntakeSubmission} */
    private function submission(): array
    {
        $party = IntakeParty::query()->create(['name' => 'Recovery '.bin2hex(random_bytes(3))]);
        $submission = IntakeSubmission::query()->create([
            'reference' => 'REC'.random_int(100000, 999999), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Test User', 'entity' => 'Entity', 'distribution_place' => 'Place',
            'device_type' => 'standard', 'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party),
            'party_name_snapshot' => $party->name, 'priority' => 'normal', 'status' => 'pending',
            'approval_status' => 'approved', 'package' => '100gb',
        ]);

        return [$party, $submission];
    }
}
