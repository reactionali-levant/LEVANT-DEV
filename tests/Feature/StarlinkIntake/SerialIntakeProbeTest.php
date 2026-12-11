<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The serial is judged when the request is filed, not only when it is
 * approved.
 *
 * A request that can never activate — the device is already active, belongs
 * to another Entity, or its serial is duplicated in the estate — used to sit
 * in a supervisor's queue until the approval discovered it. The probe answers
 * the sender at filing time instead, through the same decision table the
 * approval uses, so the two can never disagree about what a serial means.
 *
 * What deliberately does NOT refuse at filing: an empty ready pool. Stock can
 * arrive between filing and approval, and refusing early would force a
 * re-file for a condition that fixes itself.
 */
final class SerialIntakeProbeTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Entity $mine;

    private Entity $other;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);

        $this->mine = $this->entity('جهة أ');
        $this->other = $this->entity('جهة ب');

        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->mine->id, 'name' => 'المستودع'])->save();
        app(DistributionPlacePublicCodeService::class)->assign($this->place);

        $senderUser = User::factory()->create(['telegram_chat_id' => '700200']);
        $senderUser->forceFill(['role' => User::ROLE_SENDER])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $senderUser->id, 'entity_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => '700200', 'label' => 'مرسل',
            'classification_id' => $this->company->id, 'entity_id' => $this->mine->id,
            'user_id' => $senderUser->id, 'is_active' => true,
        ])->save();
    }

    public function test_an_unknown_serial_files_normally_and_is_stored_normalised(): void
    {
        $result = $this->submit(' m1ht12345678 ');

        $this->assertNull($result['error']);
        $submission = $result['submission'];
        $this->assertInstanceOf(IntakeSubmission::class, $submission);
        $this->assertSame('serial', $submission->identifier_type);
        $this->assertSame('M1HT12345678', $submission->identifier_value);
    }

    public function test_an_empty_ready_pool_does_not_refuse_at_filing_time(): void
    {
        // No ready stock exists at all; the request still files, because
        // stock may arrive before the approval runs.
        $result = $this->submit('4PBA05918910');

        $this->assertNull($result['error']);
    }

    public function test_m1fv_is_probed_as_mini_even_for_a_request_filed_with_the_old_standard_choice(): void
    {
        $result = $this->submit('M1FV01061750TRK', 'standard');

        $this->assertNull($result['error']);
        $this->assertSame('mini', $result['submission']?->device_type);
        $this->assertSame('M1FV01061750TRK', $result['submission']?->identifier_value);
    }

    public function test_an_m1fv_serial_with_a_digit_in_its_suffix_is_filed_through_the_web_form(): void
    {
        // The shape a real request was refused on (2026-11-14): `…D9D`.
        $result = $this->submit('m1fv00012345d9d', null);

        $this->assertNull($result['error']);
        $this->assertSame(['M1FV00012345D9D', 'mini'], [$result['submission']?->identifier_value, $result['submission']?->device_type]);
        $this->assertSame(1, IntakeSubmission::count());
    }

    public function test_m1fv_is_probed_as_mini_when_no_device_type_was_stored(): void
    {
        $result = $this->submit('M1FV01061751TRK', null);

        $this->assertNull($result['error']);
        $this->assertSame('mini', $result['submission']?->device_type);
    }

    public function test_a_serial_whose_status_forbids_activation_refuses_with_the_status(): void
    {
        $this->account('720', ServiceStatus::Active->value, serial: 'M1HT12345678', entity: $this->mine, notes: 'ملاحظة');

        $result = $this->submit('M1HT12345678');

        $this->assertSame('serial_not_eligible', $result['error']);
        $this->assertSame(ServiceStatus::Active->value, $result['refusal']?->serviceStatus);
        $this->assertSame('ملاحظة', $result['refusal']?->notes);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_foreign_serial_refuses_without_a_refusal_payload(): void
    {
        $this->account('721', ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->other);

        $result = $this->submit('M1HT12345678');

        $this->assertSame('serial_foreign', $result['error']);
        $this->assertNull($result['refusal']?->serviceStatus);
        $this->assertNull($result['refusal']?->notes);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_duplicated_serial_refuses(): void
    {
        // Two different raw spellings of one normalised serial: the only way
        // duplicates can exist now that the raw column is UNIQUE.
        $this->account('722', ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->mine);
        $this->account('723', ServiceStatus::NotYetActivated->value, serial: ' m1ht12345678 ', entity: $this->mine);

        $result = $this->submit('M1HT12345678');

        $this->assertSame('serial_duplicate', $result['error']);
    }

    public function test_a_serial_with_a_running_activation_refuses(): void
    {
        $held = $this->account('724', ServiceStatus::ReadyForActivation->value);
        $submission = IntakeSubmission::create([
            'reference' => 'REQX0001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'عميل', 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $this->company->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $held->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'customer_name' => 'عميل', 'entity' => 'جهة أ', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);

        $result = $this->submit('M1HT12345678');

        $this->assertSame('serial_in_flight', $result['error']);
    }

    public function test_a_malformed_serial_refuses_at_the_service_boundary_too(): void
    {
        // The wizard validates before it ever calls submit(); the web form
        // must not be a way around that.
        $result = $this->submit('KIT301846868');

        $this->assertSame('invalid_serial_number', $result['error']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    // ---- helpers ----------------------------------------------------------------

    /** @return array{submission:?IntakeSubmission,error:?string,refusal?:mixed} */
    private function submit(string $serial, ?string $deviceType = 'standard'): array
    {
        $identity = app(SenderIdentityResolver::class)->fromTelegramChat('700200')['identity'];
        $this->assertNotNull($identity, 'fixture identity failed to resolve');

        return app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'new_activation',
            [
                'identifier_type' => 'serial',
                'identifier_value' => $serial,
                'holder_name' => 'عميل',
                ...($deviceType === null ? [] : ['device_type' => $deviceType]),
            ],
            $this->place->fresh()->public_code,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
        );
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->company->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function account(
        string $number,
        ?string $status,
        ?string $serial = null,
        ?Entity $entity = null,
        ?string $notes = null,
    ): StarlinkAccount {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => $status,
            'serial_number' => $serial,
            'classification_id' => $entity?->classification_id ?? $this->company->id,
            'entity_id' => $entity?->id,
            'notes' => $notes,
        ])->saveQuietly();

        return $account->fresh();
    }
}
