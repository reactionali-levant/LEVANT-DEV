<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One active activation attempt per serial — enforced by the database, not by
 * a check that can race.
 *
 * V2 deliberately does not write a previously unknown serial onto the account
 * until Billing confirms success, so the account table cannot dedupe two
 * concurrent attempts carrying the same new serial. The job table can:
 * `UNIQUE (identifier_value, active_slot)` makes the second binding lose at
 * commit even if both requests passed every application check in the same
 * instant. Terminal jobs park `active_slot` at NULL, so history and retries
 * are unconstrained.
 */
final class ActivationJobIdentifierUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_active_jobs_cannot_carry_the_same_identifier(): void
    {
        $this->job('4PBA05918910', '801', ActivationStatus::Pending);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->job('4PBA05918910', '802', ActivationStatus::Pending);
    }

    public function test_a_terminal_job_frees_the_identifier_for_a_new_attempt(): void
    {
        $first = $this->job('4PBA05918910', '803', ActivationStatus::Pending);
        $first->forceFill(['status' => ActivationStatus::Failed])->save();

        $second = $this->job('4PBA05918910', '804', ActivationStatus::Pending);

        $this->assertNotNull($second->fresh(), 'a failed attempt must not block the retry');
    }

    public function test_different_identifiers_may_be_active_at_once(): void
    {
        $this->job('4PBA05918910', '805', ActivationStatus::Pending);
        $other = $this->job('M1HT12345678', '806', ActivationStatus::Pending);

        $this->assertNotNull($other->fresh());
    }

    private function job(string $identifier, string $number, ActivationStatus $status): IntakeActivationJob
    {
        $classification = Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => DeviceType::Standard->value])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($identifier.$number), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'holder_name' => 'Ahmad Ali',
            'device_type' => 'standard',
            'sender_telegram_id' => '500',
            'classification_id' => $classification->id,
            'status' => 'pending',
        ]);

        return IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام',
            'device_type' => DeviceType::Standard,
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'customer_name' => 'Ahmad Ali',
            'entity' => 'الفرع الأول',
            'distribution_place' => 'المستودع',
            'status' => $status,
            'starlink_account_id' => $account->id,
        ]);
    }
}
