<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The V2 inventory verifier: read-only, and its exit code is the gate.
 *
 * Restated from the محجوز-era file, whose two contradictions — stranded
 * reservations and stale queue rows — died with the queue. The V2 estate can
 * lie in different ways: pool stock that carries a serial or a history,
 * duplicated serials, active jobs with no account. Those fail the run; the
 * `غير مفعل بعد`-without-serial count and the legacy-status census are
 * reported without failing, because both are staged migration work rather
 * than corruption.
 */
final class ActivationInventoryVerifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_healthy_estate_passes(): void
    {
        $this->account('3001', ServiceStatus::ReadyForActivation->value);
        $this->account('3002', ServiceStatus::NotYetActivated->value, serial: 'M1HT00003002');
        $this->account('3003', ServiceStatus::Active->value, serial: 'M1HT00003003', activated: true);

        $this->artisan('accounts:activation-inventory-verify')->assertExitCode(0);
    }

    public function test_ready_stock_carrying_a_serial_blocks(): void
    {
        $this->account('3004', ServiceStatus::ReadyForActivation->value, serial: 'M1HT00003004');

        $this->artisan('accounts:activation-inventory-verify')->assertExitCode(1);
    }

    public function test_ready_stock_with_an_activation_history_blocks(): void
    {
        $this->account('3005', ServiceStatus::ReadyForActivation->value, activated: true);

        $this->artisan('accounts:activation-inventory-verify')->assertExitCode(1);
    }

    public function test_a_duplicated_serial_blocks_whatever_its_spelling(): void
    {
        $this->account('3006', ServiceStatus::NotYetActivated->value, serial: 'M1HT00003006');
        $this->account('3007', ServiceStatus::NotYetActivated->value, serial: ' m1ht00003006 ');

        $this->artisan('accounts:activation-inventory-verify')->assertExitCode(1);
    }

    public function test_a_known_device_without_its_serial_is_reported_not_blocking(): void
    {
        // §8 staged validation: production rows may predate serial capture,
        // so the gap is a census line for the owner, never a red run.
        $this->account('3008', ServiceStatus::NotYetActivated->value);

        $this->artisan('accounts:activation-inventory-verify')
            ->expectsOutputToContain('not_yet_activated_without_serial: 1')
            ->assertExitCode(0);
    }

    public function test_legacy_statuses_are_counted_and_named_on_demand(): void
    {
        $this->account('3009', 'محجوز');
        $this->account('3010', 'غير فعال');
        $this->account('3011', 'عطل كهربائي');

        $this->artisan('accounts:activation-inventory-verify --legacy-detail')
            ->expectsOutputToContain('محجوز: 1')
            ->expectsOutputToContain('غير فعال: 1')
            ->expectsOutputToContain('عطل كهربائي: 1')
            ->expectsOutputToContain('3011')
            ->assertExitCode(0);
    }

    public function test_a_device_held_by_a_running_activation_is_healthy(): void
    {
        $held = $this->account('3012', ServiceStatus::ReadyForActivation->value);
        $this->activeJob($held, '4PBA00003012');

        $this->artisan('accounts:activation-inventory-verify')->assertExitCode(0);
    }

    public function test_json_reports_the_same_verdict(): void
    {
        $this->account('3013', ServiceStatus::ReadyForActivation->value, serial: 'M1HT00003013');

        // Called directly rather than through the pending-command matcher:
        // the JSON is one long line and the matcher proved unreliable on it,
        // while str_contains on the captured buffer asserts the same contract.
        $code = Artisan::call('accounts:activation-inventory-verify', ['--json' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('"ready_with_serial":1', $output);
        $this->assertStringContainsString('"ok":false', $output);
    }

    // ---- helpers ----------------------------------------------------------------

    private function account(string $number, ?string $status, ?string $serial = null, bool $activated = false): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => $status,
            'serial_number' => $serial,
            'activated_at' => $activated ? now()->subDay() : null,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function activeJob(StarlinkAccount $account, string $identifier): void
    {
        $classification = Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($identifier), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $identifier,
            'holder_name' => 'عميل', 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $classification->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $identifier,
            'customer_name' => 'عميل', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
    }
}
