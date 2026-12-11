<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationFailureReason;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Structured billing failure reasons.
 *
 * Pressing «لم يتم التفعيل» now offers reason buttons before the free-text
 * prompt: `الجهاز مفعل بالفعل` and `Serial Number غير صحيح` conclude the
 * failure in one tap, and `سبب آخر` falls through to the existing typed
 * reason. Machine code and human label are stored separately — the Arabic is
 * presentation, the code is the analytics key — and every path that produces
 * a free-text reason stamps `other`, so the code column is never a guess.
 */
final class ActivationFailureReasonsTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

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
        $this->company = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_the_catalog_maps_codes_to_arabic_labels(): void
    {
        $this->assertSame('الجهاز مفعل بالفعل', ActivationFailureReason::AlreadyActivated->label());
        $this->assertSame('Serial Number غير صحيح', ActivationFailureReason::InvalidSerial->label());
        $this->assertSame('سبب آخر', ActivationFailureReason::Other->label());
        // The keyboard offers the concluding reasons; `other` opens the typed
        // flow instead and must not appear as a one-tap conclusion.
        $this->assertSame(
            [ActivationFailureReason::AlreadyActivated, ActivationFailureReason::InvalidSerial],
            ActivationFailureReason::structured(),
        );
    }

    public function test_a_structured_reason_concludes_the_failure_with_code_and_label(): void
    {
        [$job, $account] = $this->awaitingReason();

        $result = app(ActivationWorkflowService::class)
            ->submitStructuredFailureReason('900', ActivationFailureReason::AlreadyActivated->value);

        $this->assertSame('failed', $result->status);
        $fresh = $job->fresh();
        $this->assertSame(ActivationStatus::Failed, $fresh->status);
        $this->assertSame('already_activated', $fresh->failure_reason_code);
        $this->assertSame('الجهاز مفعل بالفعل', $fresh->failure_reason);
        $this->assertNull($fresh->active_slot, 'the structured conclusion must release the hold');
        // A pool account walks away untouched, same as the typed path.
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $account->fresh()->service_status);
        $this->assertNull($account->fresh()->serial_number);
    }

    public function test_a_typed_reason_stamps_the_other_code(): void
    {
        [$job] = $this->awaitingReason();

        $result = app(ActivationWorkflowService::class)->submitFailureReason('900', 'العميل رفض الاستلام');

        $this->assertSame('failed', $result->status);
        $this->assertSame('other', $job->fresh()->failure_reason_code);
        $this->assertSame('العميل رفض الاستلام', $job->fresh()->failure_reason);
    }

    public function test_the_web_reason_stamps_the_other_code_too(): void
    {
        [$job] = $this->awaitingReason(promptStatus: null);
        $job->forceFill(['status' => ActivationStatus::Pending])->save();

        app(ActivationWorkflowService::class)->failForUser($this->billing(), $job->id, 'سبب من الويب');

        $this->assertSame('other', $job->fresh()->failure_reason_code);
    }

    public function test_other_is_not_a_concluding_structured_code(): void
    {
        [$job] = $this->awaitingReason();

        $result = app(ActivationWorkflowService::class)
            ->submitStructuredFailureReason('900', ActivationFailureReason::Other->value);

        $this->assertSame('invalid_reason', $result->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_an_unknown_structured_code_is_refused(): void
    {
        [$job] = $this->awaitingReason();

        $result = app(ActivationWorkflowService::class)->submitStructuredFailureReason('900', 'nonsense');

        $this->assertSame('invalid_reason', $result->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_a_replayed_structured_reason_is_idempotent(): void
    {
        $this->awaitingReason();
        $workflow = app(ActivationWorkflowService::class);

        $this->assertSame('failed', $workflow->submitStructuredFailureReason('900', 'invalid_serial')->status);
        $this->assertSame('no_prompt', $workflow->submitStructuredFailureReason('900', 'invalid_serial')->status);
    }

    // ---- helpers ----------------------------------------------------------------

    /** @return array{IntakeActivationJob, StarlinkAccount} */
    private function awaitingReason(?FailurePromptStatus $promptStatus = FailurePromptStatus::Ready): array
    {
        $billing = $this->billing();

        $account = StarlinkAccount::createWithNumber(['account_number' => '760']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::ReadyForActivation->value,
            'classification_id' => $this->company->id,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQF0001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910',
            'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $this->company->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910',
            'customer_name' => 'Ahmad Ali', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => $promptStatus === null ? ActivationStatus::Pending : ActivationStatus::AwaitingFailureReason,
        ]);

        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id, 'destination' => $destination,
            ], [
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        if ($promptStatus !== null) {
            IntakeActivationFailurePrompt::create([
                'activation_job_id' => $job->id,
                'billing_user_id' => $billing->id,
                'telegram_user_id' => '900',
                'status' => $promptStatus,
                'expires_at' => now()->addMinutes(10),
            ]);
        }

        return [$job, $account];
    }

    private function billing(): User
    {
        $user = User::query()->where('telegram_chat_id', '900')->first();
        if ($user !== null) {
            return $user;
        }

        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();

        return $user->fresh();
    }
}
