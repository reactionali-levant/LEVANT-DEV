<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Exceptions\ActivationPrerequisiteFailed;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowGate;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One serial, one account — enforced by the database, and V2 fails closed
 * without it.
 *
 * The engineer's blocker: the active-job unique holds Activation-vs-Activation
 * races, but Smart Import never touches activation jobs, so while a Case C
 * job carried an unwritten serial an import could stamp the same serial onto
 * a different account and the success write would mint a twin. The answer is
 * structural, not architectural: `UNIQUE (serial_number)` on
 * `starlink_accounts`, every writer normalising before it writes (so raw and
 * normalised are one form going forward), and the workflow gate refusing to
 * run at all if the index is missing — enabling V2 before the data-cleanup
 * phase must be impossible, not merely inadvisable.
 */
final class SerialUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_accounts_cannot_carry_the_same_raw_serial(): void
    {
        $this->account('7001', serial: 'M1HT77000001');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->account('7002', serial: 'M1HT77000001');
    }

    public function test_accounts_without_serials_do_not_collide(): void
    {
        $this->account('7003');
        $this->account('7004');

        $this->assertSame(2, StarlinkAccount::query()->count());
    }

    public function test_the_import_writes_serials_normalised(): void
    {
        $account = $this->account('7005');

        $this->import("رقم الحساب,S/N\n7005, m1ht77000005 \n");

        $this->assertSame('M1HT77000005', $account->fresh()->serial_number, 'the import must write the lookup form');
    }

    public function test_an_emptied_serial_cell_never_writes_an_empty_string(): void
    {
        // '' is a value to a unique index; two of them would collide. A serial
        // column carries a serial or NULL, nothing in between.
        $account = $this->account('7006');

        $this->import("رقم الحساب,S/N\n7006,\n");

        $this->assertNull($account->fresh()->serial_number);
    }

    public function test_the_workflow_fails_closed_without_the_unique_index(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();

        Schema::table('starlink_accounts', function ($table): void {
            $table->dropUnique('starlink_accounts_serial_number_unique');
        });

        $this->expectException(ActivationPrerequisiteFailed::class);

        app(ActivationWorkflowGate::class)->assertReady();
    }

    public function test_the_workflow_is_ready_with_the_index_in_place(): void
    {
        // The control, or the fail-closed test proves nothing.
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();

        $settings = app(ActivationWorkflowGate::class)->assertReady();

        $this->assertNotNull($settings);
    }

    public function test_an_import_cannot_mint_a_twin_for_a_serial_held_by_a_running_activation(): void
    {
        /*
         * The engineer's exact race: a Case C job holds serial S unwritten;
         * an import stamps S onto another account; Billing then presses
         * تم التفعيل. Whatever order the pieces land in, the estate must end
         * with exactly ONE account carrying S — the unique index makes the
         * losing write fail loudly instead of minting a twin.
         */
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();

        $pool = $this->account('7007', status: ServiceStatus::ReadyForActivation->value);
        $other = $this->account('7008');
        $job = $this->activeJobFor($pool, '4PBA77000007');

        // The import wins the first write: S lands on the other account.
        $this->import("رقم الحساب,S/N\n7008,4pba77000007\n");
        $this->assertSame('4PBA77000007', $other->fresh()->serial_number);

        // Billing confirms; the success write must not create a twin.
        $billing = User::factory()->create();
        $billing->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();

        try {
            app(ActivationWorkflowService::class)->activateForUser($billing->fresh(), $job->id);
        } catch (UniqueConstraintViolationException) {
            // The honest outcome: the transaction rolled back whole.
        }

        $holders = StarlinkAccount::query()
            ->whereRaw('UPPER(TRIM(serial_number)) = ?', ['4PBA77000007'])->count();
        $this->assertSame(1, $holders, 'two accounts ended up with one serial');
        $this->assertNull($pool->fresh()->serial_number);
        $this->assertSame(
            ActivationStatus::Pending,
            $job->fresh()->status,
            'the rolled-back activation must stay retryable once the conflict is resolved',
        );
    }

    // ---- helpers ----------------------------------------------------------------

    private function account(string $number, ?string $serial = null, ?string $status = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'serial_number' => $serial,
            'service_status' => $status,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function import(string $body): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'serial-unique-');
        file_put_contents($path, $body);

        $batch = app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    private function activeJobFor(StarlinkAccount $account, string $serial): IntakeActivationJob
    {
        $classification = Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($serial), 0, 5), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $serial,
            'holder_name' => 'عميل', 'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $serial,
            'customer_name' => 'عميل', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id, 'destination' => $destination,
            ], [
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        return $job;
    }

    private function validSettings(): void
    {
        $settings = IntakeBotSetting::query()->find(IntakeBotSetting::SINGLETON_ID) ?? new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => 20,
        ])->save();
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user,
                PlatformPermissionService::ACCOUNTS_IMPORT,
                new GrantExplicitPermissionCommand,
            );
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
