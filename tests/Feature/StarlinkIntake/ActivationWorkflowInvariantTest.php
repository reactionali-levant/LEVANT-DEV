<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class ActivationWorkflowInvariantTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_model_sets_active_slot_for_every_status(): void
    {
        foreach (ActivationStatus::cases() as $index => $status) {
            $job = $this->createJob($status, attempt: $index + 1);
            $this->assertSame($status->activeSlot(), $job->active_slot, $status->value);
            if ($status->isActive()) {
                $job->forceFill(['status' => ActivationStatus::Cancelled])->save();
            }
        }
    }

    public function test_database_rejects_active_job_with_null_slot(): void
    {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $submission = $this->submission($party);

        $this->expectException(QueryException::class);
        DB::table('intake_activation_jobs')->insert($this->rawJob($submission, $party, 'pending', null));
    }

    public function test_database_rejects_terminal_job_with_active_slot(): void
    {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $submission = $this->submission($party);

        $this->expectException(QueryException::class);
        DB::table('intake_activation_jobs')->insert($this->rawJob($submission, $party, 'failed', 1));
    }

    public function test_submission_cannot_have_two_active_jobs(): void
    {
        $first = $this->createJob(ActivationStatus::WaitingForAccount);

        $this->expectException(QueryException::class);
        IntakeActivationJob::create(array_merge($this->jobAttributesFor($first->submission, (int) $first->classification_id), [
            'attempt_number' => 2,
            'status' => ActivationStatus::Pending,
        ]));
    }

    public function test_account_cannot_have_two_active_jobs(): void
    {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $account = $this->account($party, '500');
        $first = $this->createJob(ActivationStatus::Pending, party: $party, account: $account);
        $secondSubmission = $this->submission($party, 'REQB2345');

        $this->expectException(QueryException::class);
        IntakeActivationJob::create(array_merge($this->jobAttributes($secondSubmission, $party), [
            'starlink_account_id' => $first->starlink_account_id,
            'status' => ActivationStatus::Pending,
        ]));
    }

    public function test_only_one_sending_or_ready_failure_prompt_can_own_job(): void
    {
        $job = $this->createJob(ActivationStatus::Pending);
        $billing = User::factory()->create();
        IntakeActivationFailurePrompt::create([
            'activation_job_id' => $job->id,
            'billing_user_id' => $billing->id,
            'telegram_user_id' => '700',
            'status' => FailurePromptStatus::Sending,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->expectException(QueryException::class);
        IntakeActivationFailurePrompt::create([
            'activation_job_id' => $job->id,
            'billing_user_id' => $billing->id,
            'telegram_user_id' => '700',
            'status' => FailurePromptStatus::Ready,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function createJob(ActivationStatus $status, int $attempt = 1, ?IntakeParty $party = null, ?StarlinkAccount $account = null): IntakeActivationJob
    {
        $party ??= IntakeParty::create(['name' => 'مدارس '.$attempt]);
        $submission = $this->submission($party, 'REQA'.str_pad((string) $attempt, 4, '0', STR_PAD_LEFT));

        return IntakeActivationJob::create(array_merge($this->jobAttributes($submission, $party), [
            'attempt_number' => $attempt,
            'starlink_account_id' => $account?->id,
            'status' => $status,
        ]));
    }

    private function submission(IntakeParty $party, string $reference = 'REQA2345'): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference,
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'device_type' => 'standard',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party),
            'status' => 'pending',
        ]);
    }

    private function account(IntakeParty $party, string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classificationFor($party),
            'allocation_status' => AllocationStatus::Available->value,
            'service_status' => 'غير فعال',
            'allocation_order' => (int) $number,
        ])->save();

        return $account;
    }

    private function jobAttributes(IntakeSubmission $submission, IntakeParty $party): array
    {
        return $this->jobAttributesFor($submission, $this->classificationFor($party));
    }

    /** @return array<string,mixed> */
    private function jobAttributesFor(IntakeSubmission $submission, int $classificationId): array
    {
        return [
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس',
            'device_type' => DeviceType::Standard,
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value,
            'customer_name' => 'Ahmad Ali',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
        ];
    }

    private function rawJob(IntakeSubmission $submission, IntakeParty $party, string $status, ?int $slot): array
    {
        return array_merge($this->jobAttributes($submission, $party), [
            'device_type' => 'standard',
            'package' => '100gb',
            'status' => $status,
            'active_slot' => $slot,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
