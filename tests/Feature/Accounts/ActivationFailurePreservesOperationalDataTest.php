<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The single most important guarantee of the unified account table: a failed
 * activation returns the row to the inventory queue WITHOUT touching anything
 * an operator authored or the business owns.
 *
 * Before the unified design the failure path reset service_status alongside the
 * reservation snapshot. With one shared table that would silently destroy live
 * operational state on every failed activation.
 */
final class ActivationFailurePreservesOperationalDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    public function test_activation_failure_resets_inventory_state_only(): void
    {
        [$job, $account] = $this->reservedAccountWithOperationalData();
        $account->forceFill(['manual_package_confirmed_at' => now()->subDay()])->saveQuietly();
        $fail = $this->failureToken($job);
        $this->billingUser('900');
        $workflow = app(ActivationWorkflowService::class);

        $started = $workflow->startFailure($fail, '900');
        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $result = $workflow->submitFailureReason('900', 'تعذر ربط الجهاز بالخدمة');

        $this->assertSame('failed', $result->status);
        $account = $account->fresh();

        // Inventory + reservation state released back to the queue.
        $this->assertSame(AllocationStatus::Available, $account->allocation_status);
        $this->assertSame('غير فعال', $account->inventory_service_status);
        $this->assertNull($account->reserved_at);
        $this->assertNull($account->package);
        $this->assertNull($account->manual_package_confirmed_at);
        $this->assertNull($account->entity);
        $this->assertNull($account->distribution_place);

        // Operational hierarchy survives untouched.
        $this->assertNotNull($account->classification_id);
        $this->assertNotNull($account->entity_id);
        $this->assertNotNull($account->distribution_place_id);

        // Operator-authored data survives untouched.
        $this->assertSame('ملاحظة تشغيلية مهمة', $account->notes);
        $this->assertSame('#ff8800', $account->row_color);

        // Operational and financial state survive untouched.
        $this->assertSame('ايقاف مؤقت', $account->service_status);
        $this->assertSame(AvailabilityStatus::Unavailable, $account->availability_status);
        $this->assertSame('متأخر', $account->financial_status);
        $this->assertSame('BILL-42', $account->billing_account);
        $this->assertSame('ملك الشركة', $account->ownership_type);
        $this->assertSame('حاجة مؤقتة', $account->ameen_code);
    }

    /**
     * Restated for V2: `service_status` is the single business truth, so
     * success moves it alone. The machine column stopped being written when
     * the booted() mirror retired — it holds whatever it last held until the
     * contract phase drops it, and asserting it stays put is the sabotage
     * control for the mirror staying dead.
     */
    public function test_activation_success_moves_the_business_status_only(): void
    {
        [$job, $account] = $this->reservedAccountWithOperationalData();
        $machineBefore = $account->inventory_service_status;
        $activate = $this->activateToken($job);
        $this->billingUser('901');

        $result = app(ActivationWorkflowService::class)->activate($activate, '901');

        $this->assertSame('activated', $result->status);
        $account = $account->fresh();
        $this->assertSame(AllocationStatus::Activated, $account->allocation_status);
        $this->assertSame($machineBefore, $account->inventory_service_status, 'the retired machine column moved');
        $this->assertSame('فعال', $account->service_status);

        // Success is a real state change, but it still must not touch the
        // operator's own data.
        $this->assertSame('ملاحظة تشغيلية مهمة', $account->notes);
        $this->assertSame('#ff8800', $account->row_color);
        $this->assertSame('متأخر', $account->financial_status);
        $this->assertNotNull($account->classification_id);
    }

    /** @return array{IntakeActivationJob,StarlinkAccount} */
    private function reservedAccountWithOperationalData(): array
    {
        // One classification. Before the consolidation the account carried the
        // hierarchy classification while the job carried the intake party; the
        // two are the same record now, so a mismatch is no longer possible.
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $submission = IntakeSubmission::create([
            'reference' => 'REQ90001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'FAIZ SHIKH HAMAD', 'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور', 'device_type' => DeviceType::Standard->value,
            'sender_telegram_id' => '500', 'classification_id' => $classification->id, 'party_name_snapshot' => $classification->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => '700', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'allocation_status' => AllocationStatus::Reserved,
            'allocation_order' => 1,
            'inventory_service_status' => 'غير فعال',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
            'package' => '100gb',
            'reserved_at' => now(),
            // Operational payload that must survive a failed activation.
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'availability_status' => AvailabilityStatus::Unavailable->value,
            'service_status' => 'ايقاف مؤقت',
            'financial_status' => 'متأخر',
            'billing_account' => 'BILL-42',
            'ownership_type' => 'ملك الشركة',
            'ameen_code' => 'حاجة مؤقتة',
            'notes' => 'ملاحظة تشغيلية مهمة',
            'row_color' => '#ff8800',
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

        return [$job, $account];
    }

    private function failureToken(IntakeActivationJob $job): string
    {
        return $this->tokenFor($job, ActivationActionType::Fail, 'failure_token_12345678901');
    }

    private function activateToken(IntakeActivationJob $job): string
    {
        return $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');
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
}
