<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationSerialResolver;
use App\Modules\StarlinkIntake\Services\SerialResolution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Activation V2 decision table, exercised at the service level.
 *
 * One serial in, one typed answer out:
 *
 *  - Case A — the serial exists once, `غير مفعل بعد`, same hierarchy → that
 *    exact account, never a pool account.
 *  - Case B — the serial exists in any other status → refused, carrying the
 *    status and the notes for the presentation layer to gate.
 *  - Foreign — the serial exists under another hierarchy → refused BEFORE the
 *    status is even looked at, carrying neither status nor notes, so a foreign
 *    serial confirms nothing about the account it names.
 *  - Case C — unknown serial → the global `جاهز للتفعيل` pool, filtered by
 *    device type and nothing else. No classification, no FIFO: lowest id wins.
 *  - Duplicates, active jobs and an empty pool each get their own refusal.
 */
final class ActivationSerialResolverTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Entity $branch;

    private Entity $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = $this->entity($this->company, 'الفرع الأول');
        $this->otherBranch = $this->entity($this->company, 'الفرع الثاني');
    }

    // ---- Case A --------------------------------------------------------------

    public function test_a_known_serial_awaiting_activation_resolves_to_that_exact_account(): void
    {
        $ready = $this->readyStock('700', DeviceType::Standard);
        $mine = $this->account('701', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->branch);

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::EXISTING_ACCOUNT, $resolution->outcome);
        $this->assertSame($mine->id, $resolution->account?->id);
        $this->assertNull($ready->fresh()->serial_number, 'a pool account was touched for a known serial');
    }

    public function test_a_stored_serial_that_predates_normalisation_still_matches(): void
    {
        // Historic rows may hold the serial lowercased or padded; the lookup
        // must meet them on the normalised form rather than miss and consume
        // fresh stock for a device that already has an account.
        $mine = $this->account('702', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: ' m1ht12345678 ', entity: $this->branch);

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::EXISTING_ACCOUNT, $resolution->outcome);
        $this->assertSame($mine->id, $resolution->account?->id);
    }

    public function test_a_known_serial_with_an_active_job_is_refused(): void
    {
        $mine = $this->account('703', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->branch);
        $this->activeJob($mine, 'M1HT12345678');

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_IN_FLIGHT, $resolution->outcome);
    }

    // ---- Case B --------------------------------------------------------------

    /**
     * Every status a KNOWN serial may not be activated from.
     *
     * Derived from the enum, not hand-written. Case B refuses a known serial in
     * ANY status other than `غير مفعل بعد`, so this list is the vocabulary minus
     * that one — and a case added to the enum arrives here on its own.
     *
     * The hand-written version silently stopped meaning "any other status" the
     * moment `محجوز للنقل` joined the vocabulary: it kept passing while no
     * longer covering the new value, which is the failure mode of writing a
     * closed list against an open set.
     *
     * `جاهز للتفعيل` is in here deliberately. It is pool stock for an UNKNOWN
     * serial (Case C); a serial we already know does not get to consume it.
     *
     * @return array<string, array{string}>
     */
    public static function nonEligibleStatuses(): array
    {
        $statuses = [];
        foreach (ServiceStatus::cases() as $case) {
            if ($case === ServiceStatus::NotYetActivated) {
                continue;
            }
            $statuses[$case->name] = [$case->value];
        }

        // Legacy words the estate still carries. They are not enum members, so
        // they cannot come from `cases()` and are named here.
        $statuses['legacy reserved'] = [ServiceStatus::LEGACY_RESERVED];
        $statuses['legacy inactive'] = [ServiceStatus::LEGACY_INACTIVE];
        $statuses['legacy free text'] = ['عطل كهرباء'];

        return $statuses;
    }

    #[DataProvider('nonEligibleStatuses')]
    public function test_a_known_serial_in_any_other_status_is_refused_with_that_status(string $status): void
    {
        $this->account('704', DeviceType::Standard, $status, serial: 'M1HT12345678', entity: $this->branch, notes: 'ملاحظة المشغل');

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_STATUS, $resolution->outcome);
        $this->assertSame($status, $resolution->serviceStatus);
        $this->assertSame('ملاحظة المشغل', $resolution->notes);
    }

    // ---- Foreign hierarchy ---------------------------------------------------

    public function test_a_serial_under_another_entity_is_refused_without_status_or_notes(): void
    {
        $this->account('705', DeviceType::Standard, ServiceStatus::Active->value, serial: 'M1HT12345678', entity: $this->otherBranch, notes: 'سري');

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_FOREIGN, $resolution->outcome);
        // Checked before the status branch: a foreign serial must confirm
        // nothing about the account it names.
        $this->assertNull($resolution->serviceStatus);
        $this->assertNull($resolution->notes);
        $this->assertNull($resolution->account);
    }

    public function test_a_serial_under_another_classification_is_refused_even_without_an_entity(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $this->account('706', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', classification: $other);

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_FOREIGN, $resolution->outcome);
    }

    public function test_an_unplaced_account_is_not_foreign(): void
    {
        // Spare stock that learned its serial but never a hierarchy belongs to
        // nobody yet; refusing it as another Entity's would strand it forever.
        $mine = $this->account('707', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678');

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::EXISTING_ACCOUNT, $resolution->outcome);
        $this->assertSame($mine->id, $resolution->account?->id);
    }

    // ---- Duplicate serial ----------------------------------------------------

    public function test_a_duplicated_serial_is_refused_audited_and_neither_row_is_touched(): void
    {
        $first = $this->account('708', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->branch);
        $second = $this->account('709', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'm1ht12345678', entity: $this->branch);

        $resolution = $this->resolve('M1HT12345678', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_DUPLICATE, $resolution->outcome);
        $this->assertNull($resolution->account, 'first-match is exactly the behaviour this refusal exists to prevent');
        $this->assertSame(ServiceStatus::NotYetActivated->value, $first->fresh()->service_status);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $second->fresh()->service_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.activation.serial_ambiguous', 'result' => 'error']);
    }

    // ---- Case C --------------------------------------------------------------

    public function test_an_unknown_serial_takes_the_lowest_id_ready_account_of_the_right_type(): void
    {
        $standard = $this->readyStock('710', DeviceType::Standard);
        $this->readyStock('711', DeviceType::Standard);
        $this->readyStock('M712', DeviceType::Mini);

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NEW_STOCK, $resolution->outcome);
        $this->assertSame($standard->id, $resolution->account?->id);
    }

    public function test_the_pool_is_global_across_classifications(): void
    {
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $stock = $this->readyStock('713', DeviceType::Standard, classification: $foreign);

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NEW_STOCK, $resolution->outcome);
        $this->assertSame($stock->id, $resolution->account?->id, 'classification must not partition the ready pool');
    }

    public function test_a_mini_request_never_consumes_standard_stock(): void
    {
        $this->readyStock('714', DeviceType::Standard);

        $resolution = $this->resolve('4PBA05918910', DeviceType::Mini);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_a_standard_request_never_consumes_mini_stock(): void
    {
        $this->readyStock('M715', DeviceType::Mini);

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_a_ready_account_already_carrying_a_serial_is_not_stock(): void
    {
        // `جاهز للتفعيل` with a serial is an inconsistent row the verifier
        // reports; selecting it would hand one device two identities.
        $this->readyStock('716', DeviceType::Standard, serial: '4PBA00000001');

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_a_ready_account_with_an_activation_history_is_not_stock(): void
    {
        $stale = $this->readyStock('717', DeviceType::Standard);
        $stale->forceFill(['activated_at' => now()->subDay()])->saveQuietly();

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_a_ready_account_held_by_an_active_job_is_not_stock(): void
    {
        $held = $this->readyStock('718', DeviceType::Standard);
        $this->activeJob($held, '4PBA00000002');

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_a_half_mapped_import_leftover_is_not_stock(): void
    {
        // Success stamps the request's classification onto the account, and
        // MySQL's pending-classification CHECK refuses that while the pending
        // pair is set — so such a row must fail selection as "no stock", not
        // fail activation as a constraint violation.
        $leftover = $this->readyStock('725', DeviceType::Standard);
        $leftover->forceFill([
            'classification_id' => null,
            'pending_classification_name' => 'جهة معلقة',
            'pending_classification_hash' => str_repeat('a', 64),
        ])->saveQuietly();

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    /**
     * A device held for a transfer is not stock for an unknown serial either.
     *
     * The Case B provider above covers the KNOWN-serial half. This is the other
     * half and the one that matters operationally: `محجوز للنقل` means the
     * device is spoken for because it is being moved, so drawing it from the
     * global pool would hand one device to two places.
     *
     * It holds because the pool query names `جاهز للتفعيل` rather than asking
     * whether a status is an approved enum member — a property of how
     * `ActivationSerialResolver` is written, which `ReservedForTransferStatusTest`
     * asserts structurally. This asserts the behaviour that property produces.
     */
    public function test_a_device_reserved_for_transfer_is_not_stock(): void
    {
        $this->account('730', DeviceType::Standard, ServiceStatus::ReservedForTransfer->value);

        $resolution = $this->resolve('4PBA00000730', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    public function test_availability_status_does_not_gate_the_pool(): void
    {
        // Owner decision: availability_status is an operator display switch
        // and must NOT become an eligibility gate.
        $stock = $this->readyStock('719', DeviceType::Standard);
        $stock->forceFill(['availability_status' => 'unavailable'])->saveQuietly();

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NEW_STOCK, $resolution->outcome);
    }

    public function test_an_unknown_serial_with_an_active_attempt_elsewhere_is_refused(): void
    {
        // Two requests carrying the same brand-new serial: the first bound a
        // pool account, the second must not bind another.
        $held = $this->readyStock('720', DeviceType::Standard);
        $this->activeJob($held, '4PBA05918910');
        $this->readyStock('721', DeviceType::Standard);

        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::REFUSED_IN_FLIGHT, $resolution->outcome);
    }

    public function test_an_empty_pool_answers_no_stock(): void
    {
        $resolution = $this->resolve('4PBA05918910', DeviceType::Standard);

        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome);
    }

    // ---- helpers -------------------------------------------------------------

    private function resolve(string $serial, DeviceType $deviceType): SerialResolution
    {
        return app(ActivationSerialResolver::class)->resolve(
            SerialNumber::from($serial),
            $deviceType,
            $this->company->id,
            $this->branch->id,
        );
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function account(
        string $number,
        DeviceType $deviceType,
        ?string $status,
        ?string $serial = null,
        ?Entity $entity = null,
        ?Classification $classification = null,
        ?string $notes = null,
    ): StarlinkAccount {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => $deviceType->value,
            'service_status' => $status,
            'serial_number' => $serial,
            'classification_id' => $classification?->id ?? $entity?->classification_id,
            'entity_id' => $entity?->id,
            'notes' => $notes,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function readyStock(
        string $number,
        DeviceType $deviceType,
        ?Classification $classification = null,
        ?string $serial = null,
    ): StarlinkAccount {
        return $this->account(
            $number,
            $deviceType,
            ServiceStatus::ReadyForActivation->value,
            serial: $serial,
            classification: $classification ?? $this->company,
        );
    }

    private function activeJob(StarlinkAccount $account, string $identifier): IntakeActivationJob
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($identifier.$account->id), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'holder_name' => 'Ahmad Ali',
            'device_type' => $account->device_type?->value ?? 'standard',
            'sender_telegram_id' => '500',
            'classification_id' => $this->company->id,
            'status' => 'pending',
        ]);

        return IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'classification_id' => $this->company->id,
            'classification_name_snapshot' => 'شركة الشام',
            'device_type' => $account->device_type ?? DeviceType::Standard,
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'customer_name' => 'Ahmad Ali',
            'entity' => 'الفرع الأول',
            'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
            'starlink_account_id' => $account->id,
        ]);
    }
}
