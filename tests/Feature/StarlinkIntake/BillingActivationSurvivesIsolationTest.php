<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billing lost every account permission. It must not have lost its job.
 *
 * The isolation work revoked `starlink-accounts.view` and
 * `starlink-accounts.sensitive-fields.view` from the role and closed the whole
 * account domain to it. The obvious worry is that the Telegram activation
 * workflow — which reads and mutates a `starlink_accounts` row on every
 * completion and every failure — would break with it.
 *
 * It does not, and the reason is worth stating: the workflow authorises on
 * `starlink-intake.activations.process` and touches the account row itself,
 * inside its own transaction, as part of an operation the actor is already
 * authorised for. It never asks whether the actor may *read accounts*. The
 * whole StarlinkIntake module references no `starlink-accounts.*` permission.
 *
 * So this file pins the four operations end to end, with the same account and
 * job transitions as before, using a billing user that holds nothing but its
 * activation permissions.
 */
final class BillingActivationSurvivesIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const BILLING_CHAT = '900';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        (new IntakeBotSetting)->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    public function test_the_billing_user_really_has_no_account_access(): void
    {
        // The premise of every other test in this file.
        $billing = $this->billingUser();
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACCOUNTS_VIEW));
        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW));
        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACCOUNTS_UPDATE));
        // And still holds exactly what the workflow checks.
        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
    }

    public function test_billing_still_completes_an_activation(): void
    {
        [$job, $account] = $this->reservedJob();
        $token = $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');
        $billing = $this->billingUser();

        $result = app(ActivationWorkflowService::class)->activate($token, self::BILLING_CHAT);

        $this->assertSame('activated', $result->status);
        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame($billing->id, (int) $job->fresh()->processed_by_user_id);
        $this->assertSame(AllocationStatus::Activated, $account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $job->submission->fresh()->status);
    }

    public function test_billing_still_begins_a_failure(): void
    {
        [$job] = $this->reservedJob();
        $token = $this->tokenFor($job, ActivationActionType::Fail, 'failure_token_12345678901');
        $this->billingUser();

        $workflow = app(ActivationWorkflowService::class);
        $started = $workflow->startFailure($token, self::BILLING_CHAT);

        // The prompt is created and claimed here; the job moves to
        // awaiting-reason once the prompt is confirmed as delivered.
        $this->assertSame('prompt_sending', $started->status);
        $this->assertNotNull($started->prompt);

        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_billing_still_submits_a_failure_reason_and_the_account_returns_to_the_queue(): void
    {
        [$job, $account] = $this->reservedJob();
        $token = $this->tokenFor($job, ActivationActionType::Fail, 'failure_token_12345678901');
        $this->billingUser();
        $workflow = app(ActivationWorkflowService::class);

        $started = $workflow->startFailure($token, self::BILLING_CHAT);
        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $result = $workflow->submitFailureReason(self::BILLING_CHAT, 'تعذر ربط الجهاز بالخدمة');

        $this->assertSame('failed', $result->status);
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame('تعذر ربط الجهاز بالخدمة', $job->fresh()->failure_reason);

        // Return-to-queue: the device is released back to available with its
        // allocation position intact, which is the behaviour the queue depends on.
        $account = $account->fresh();
        $this->assertSame(AllocationStatus::Available, $account->allocation_status);
        $this->assertNull($account->reserved_at);
        $this->assertSame(1, $account->allocation_order);
    }

    public function test_billing_still_cancels_a_failure_prompt(): void
    {
        [$job, $account] = $this->reservedJob();
        $token = $this->tokenFor($job, ActivationActionType::Fail, 'failure_token_12345678901');
        $this->billingUser();
        $workflow = app(ActivationWorkflowService::class);

        $started = $workflow->startFailure($token, self::BILLING_CHAT);
        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $result = $workflow->cancelFailurePrompt(self::BILLING_CHAT);

        $this->assertSame('cancelled', $result->status);
        // Cancelling puts the job back where it was; nothing was released.
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    // ---- fixtures -----------------------------------------------------------

    /** @return array{0:IntakeActivationJob,1:StarlinkAccount} */
    private function reservedJob(): array
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ-BILL-1', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'FAIZ SHIKH HAMAD', 'device_type' => 'standard',
            'sender_telegram_id' => '700998', 'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'classification_id' => $classification->id, 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => '500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $classification->id,
            'allocation_status' => AllocationStatus::Reserved, 'allocation_order' => 1,
            'inventory_service_status' => 'غير فعال', 'reserved_at' => now(),
        ])->save();

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'FAIZ SHIKH HAMAD',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);

        return [$job, $account->fresh()];
    }

    private function tokenFor(IntakeActivationJob $job, ActivationActionType $type, string $token): string
    {
        foreach ([['activation', 101, '-1001', 10], ['billing', 202, '-1002', 20]] as [$destination, $messageId, $chat, $topic]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id,
                'destination' => $destination,
            ], [
                'telegram_chat_id' => $chat,
                'telegram_topic_id' => $topic,
                'telegram_message_id' => $messageId,
                'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        IntakeActivationAction::firstOrCreate([
            'activation_job_id' => $job->id,
            'action' => $type,
        ], [
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    private function billingUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_BILLING,
            'is_admin' => false,
            'telegram_chat_id' => self::BILLING_CHAT,
            'disabled_at' => null,
        ])->save();

        return $user->fresh();
    }
}
