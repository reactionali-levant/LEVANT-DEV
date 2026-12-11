<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * What the provider writer refuses, and that a refusal leaves nothing behind.
 *
 * Every test here writes an ordinary field BESIDE the thing being refused — an
 * account name, a KIT — and asserts that field did not land either. A refusal
 * that still wrote the neighbouring columns would pass a test that only looked
 * at the refused one.
 */
final class ProviderWriteHardeningTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create();
    }

    // ---- identifiers owned by another account ----------------------------------

    /**
     * @return array<string,array{string,string,string}>
     */
    public static function identifierCollisions(): array
    {
        return [
            // column, the other account's stored value, what the provider sends
            'serial' => ['serial_number', '4PBA059189104K8', '4pba059189104k8'],
            'KIT' => ['kit_number', 'KIT4059010954MQ', 'KIT4059010954MQ'],
            'UT, bare against prefixed' => ['ut_number', 'ut21401101-03128002-9996f08d', '21401101-03128002-9996f08d'],
            'ACC' => ['acc_number', 'ACC-DF-14897372-36983-66', 'ACC-DF-14897372-36983-66'],
        ];
    }

    #[DataProvider('identifierCollisions')]
    public function test_an_identifier_another_account_holds_is_refused_with_nothing_written(
        string $column,
        string $theirs,
        string $sent,
    ): void {
        $owner = $this->account('1301', [$column => $theirs]);
        $mine = $this->account('1300', ['account_name' => 'BEFORE', 'service_status' => ServiceStatus::Active->value]);

        try {
            $this->write($mine, [
                'account_name' => 'AFTER',
                'service_status' => ServiceStatus::Suspended,
                'financial_value_amount' => '130.00',
                $column => $sent,
            ]);
            $this->fail('a duplicate '.$column.' was accepted');
        } catch (ProviderWriteRefused $refused) {
            $this->assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
            $this->assertSame($column, $refused->column);
            $this->assertSame($owner->id, $refused->conflictingAccountId);
        }

        $fresh = $mine->fresh();
        $this->assertNull($fresh->getAttribute($column));
        $this->assertSame('BEFORE', $fresh->account_name, 'a neighbouring field landed beside a refused identifier');
        $this->assertSame(ServiceStatus::Active->value, $fresh->service_status, 'the status moved beside a refused identifier');
        $this->assertNull($fresh->financial_value_amount);
        $this->assertSame($theirs, $owner->fresh()->getAttribute($column), 'the other account was touched');
    }

    public function test_an_account_resending_its_own_identifiers_is_not_a_conflict(): void
    {
        $mine = $this->account('1300', [
            'serial_number' => '4PBA059189104K8',
            'kit_number' => 'KIT4059010954MQ',
            'ut_number' => '21401101-03128002-9996f08d',
            'acc_number' => 'ACC-DF-14897372-36983-66',
        ]);

        // Different spellings of the SAME values: case, whitespace, and the UT
        // with the prefix the stored row lacks.
        $this->write($mine, [
            'serial_number' => ' 4pba059189104k8 ',
            'kit_number' => 'kit4059010954mq',
            'ut_number' => 'UT21401101-03128002-9996F08D',
            'acc_number' => 'acc-df-14897372-36983-66',
            'account_name' => 'RENAMED',
        ]);

        $fresh = $mine->fresh();
        // Normalisation-only equality writes nothing: the spelling the estate
        // already holds is kept, never churned.
        $this->assertSame('4PBA059189104K8', $fresh->serial_number);
        $this->assertSame('KIT4059010954MQ', $fresh->kit_number);
        $this->assertSame('21401101-03128002-9996f08d', $fresh->ut_number);
        $this->assertSame('ACC-DF-14897372-36983-66', $fresh->acc_number);
        $this->assertSame('RENAMED', $fresh->account_name, 'the write itself did not happen');
    }

    public function test_a_new_identifier_is_stored_canonically(): void
    {
        $mine = $this->account('1300', []);

        $this->write($mine, [
            'serial_number' => ' 4pba059189104k8',
            'ut_number' => '21401101-03128002-9996F08D',
            'kit_number' => " KIT4059010954MQ\u{00A0}",
        ]);

        $fresh = $mine->fresh();
        $this->assertSame('4PBA059189104K8', $fresh->serial_number);
        $this->assertSame('ut21401101-03128002-9996f08d', $fresh->ut_number);
        $this->assertSame('KIT4059010954MQ', $fresh->kit_number);
    }

    public function test_a_race_the_pre_check_missed_is_the_same_clean_conflict(): void
    {
        /*
         * The pre-check reads other rows without locking them, so a second
         * writer can claim the value between the check and the save. Simulated
         * exactly: the moment the pre-check query runs, another account takes
         * the KIT. The unique index then refuses the save, and the caller must
         * see the domain code — never the database's exception — with nothing
         * of the write left behind.
         */
        $mine = $this->account('1300', ['account_name' => 'BEFORE']);

        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_contains($query->sql, 'LOWER(kit_number)')) {
                return;
            }
            $raced = true;
            $this->account('1302', ['kit_number' => 'KIT-RACED']);
        });

        try {
            $this->write($mine, ['kit_number' => 'KIT-RACED', 'account_name' => 'AFTER']);
            $this->fail('the race was not refused');
        } catch (ProviderWriteRefused $refused) {
            $this->assertTrue($raced, 'the race was never staged, so this proves nothing');
            $this->assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
            $this->assertNull($refused->conflictingAccountId);
        }

        $this->assertSame('BEFORE', $mine->fresh()->account_name);
        $this->assertNull($mine->fresh()->kit_number);
    }

    // ---- service status ----------------------------------------------------------

    public function test_active_and_not_active_are_the_only_statuses_a_provider_writes(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Suspended->value]);

        $this->write($mine, ['service_status' => ServiceStatus::Active]);
        $this->assertSame('فعال', $mine->fresh()->service_status);

        $this->write($mine, ['service_status' => ServiceStatus::Suspended]);
        $this->assertSame('إيقاف مؤقت', $mine->fresh()->service_status);
    }

    public function test_a_raw_provider_word_cannot_reach_the_column(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Active->value, 'account_name' => 'BEFORE']);

        foreach (['موقوف', 'غير فعال', 'paused', 'suspended'] as $word) {
            try {
                $this->write($mine, ['service_status' => $word, 'account_name' => 'AFTER']);
                $this->fail('a raw provider word was stored: '.$word);
            } catch (ProviderWriteRefused $refused) {
                $this->assertSame(ServiceStatusTransitionService::ERR_NOT_APPROVED, $refused->code());
            }
        }

        $this->assertSame('فعال', $mine->fresh()->service_status);
        $this->assertSame('BEFORE', $mine->fresh()->account_name);
    }

    public function test_a_provider_write_never_puts_an_account_into_the_ready_pool(): void
    {
        // Every LEVANT decision a provider reading must not produce, the ready
        // pool first among them.
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Suspended->value]);

        foreach ([ServiceStatus::ReadyForActivation, ServiceStatus::NotYetActivated, ServiceStatus::ReservedForTransfer, ServiceStatus::Blocked] as $status) {
            try {
                $this->write($mine, ['service_status' => $status]);
                $this->fail('a provider write set '.$status->value);
            } catch (ProviderWriteRefused $refused) {
                $this->assertSame(ServiceStatusTransitionService::ERR_NOT_APPROVED, $refused->code());
            }
        }

        $this->assertSame(ServiceStatus::Suspended->value, $mine->fresh()->service_status);
    }

    public function test_a_status_change_is_a_domain_transition_and_moves_no_allocation(): void
    {
        $mine = $this->account('1300', [
            'service_status' => ServiceStatus::Active->value,
            'allocation_status' => 'activated',
            'availability_status' => 'available',
            'inventory_service_status' => 'فعال',
            'allocation_order' => 4,
        ]);
        $before = $mine->fresh();

        $this->write($mine, ['service_status' => ServiceStatus::Suspended]);

        $after = $mine->fresh();
        $this->assertSame('إيقاف مؤقت', $after->service_status);
        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertSame($before->inventory_service_status, $after->inventory_service_status);
        $this->assertSame($before->allocation_order, $after->allocation_order);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_reporting_the_status_the_row_already_holds_is_not_a_transition(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Active->value]);

        $this->write($mine, ['service_status' => ServiceStatus::Active, 'account_name' => 'X']);

        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
        $this->assertSame('X', $mine->fresh()->account_name);
    }

    // ---- Starlink is authoritative for service_status -----------------------------

    /**
     * Every status an account can hold today, against both provider readings.
     *
     * This block first asserted the opposite: that `محجوز للنقل`, `محظور`,
     * `مفعل من قبل الجهة`, `جاهز للتفعيل`, `غير مفعل بعد` and the retired
     * `محجوز` KEPT their status and the provider's was withheld. The owner
     * revoked that ruling: when a sync happens, Starlink's reading IS the
     * status — `فعال` for active, `إيقاف مؤقت` for anything else — whatever
     * the account held, legacy words and an empty status included.
     *
     * @return array<string,array{?string,ServiceStatus}>
     */
    public static function everyHeldStatus(): array
    {
        $cases = [];
        foreach ([
            'active' => ServiceStatus::Active->value,
            'temporarily stopped' => ServiceStatus::Suspended->value,
            'reserved for transfer' => ServiceStatus::ReservedForTransfer->value,
            'blocked' => ServiceStatus::Blocked->value,
            'activated by the entity' => ServiceStatus::ActivatedByEntity->value,
            'ready for activation' => ServiceStatus::ReadyForActivation->value,
            'not yet activated' => ServiceStatus::NotYetActivated->value,
            'the retired reservation' => ServiceStatus::LEGACY_RESERVED,
            'the retired inactive' => ServiceStatus::LEGACY_INACTIVE,
            'an unapproved legacy word' => 'موقوف',
            'no status' => null,
            'an empty status' => '',
        ] as $label => $held) {
            $cases[$label.' / provider active'] = [$held, ServiceStatus::Active];
            $cases[$label.' / provider not active'] = [$held, ServiceStatus::Suspended];
        }

        return $cases;
    }

    #[DataProvider('everyHeldStatus')]
    public function test_the_provider_status_overwrites_whatever_the_account_held(?string $held, ServiceStatus $reported): void
    {
        $classification = Classification::create(['name' => 'تصنيف']);
        $mine = $this->account('1300', [
            'service_status' => $held,
            'account_name' => 'BEFORE',
            'classification_id' => $classification->id,
            'allocation_status' => 'reserved',
            'availability_status' => 'unavailable',
            'inventory_service_status' => 'محجوز',
            'allocation_order' => 9,
            'reserved_at' => now()->subDay(),
        ]);
        $before = $mine->fresh();

        $this->write($mine, [
            'service_status' => $reported,
            'account_name' => 'AFTER',
            'kit_number' => 'KIT-NEW',
            'financial_value_amount' => '130.00',
        ]);

        $after = $mine->fresh();

        // Starlink's reading is the status, whatever was there.
        $this->assertSame($reported->value, $after->service_status);

        // The safe neighbouring fields landed in the same write.
        $this->assertSame('AFTER', $after->account_name);
        $this->assertSame('KIT-NEW', $after->kit_number);
        $this->assertSame('130.00', (string) $after->financial_value_amount);

        // The authority is over `service_status` alone. Nothing about
        // allocation, inventory, reservation, activation, the hierarchy, the
        // number or the device type is inferred from "the service is on".
        foreach ([
            'allocation_status', 'availability_status', 'inventory_service_status', 'allocation_order',
            'reserved_at', 'activated_at', 'activated_by_user_id',
            'classification_id', 'entity_id', 'distribution_place_id', 'account_number', 'device_type',
        ] as $column) {
            $this->assertEquals($before->getAttribute($column), $after->getAttribute($column), $column.' moved');
        }

        // A real change is a domain transition and is audited as one; the
        // same status re-reported is neither.
        $changed = (string) $held !== $reported->value;
        $transitions = DB::table('audit_events')->where('action', 'account.service_status_transitioned')->count();
        $this->assertSame($changed ? 1 : 0, $transitions);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.provider_service_status_suppressed']);
    }

    public function test_a_conflict_rolls_the_status_overwrite_back_with_everything_else(): void
    {
        // No partial-write regression: the status overwrite is part of the
        // write, so a conflicting identifier refuses it with the rest.
        $this->account('1301', ['kit_number' => 'KIT-TAKEN']);
        $mine = $this->account('1300', ['service_status' => ServiceStatus::ReservedForTransfer->value, 'account_name' => 'BEFORE']);

        try {
            $this->write($mine, ['service_status' => ServiceStatus::Active, 'account_name' => 'AFTER', 'kit_number' => 'KIT-TAKEN']);
            $this->fail('the conflict was not refused');
        } catch (ProviderWriteRefused $refused) {
            $this->assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
        }

        $this->assertSame('BEFORE', $mine->fresh()->account_name);
        $this->assertSame(ServiceStatus::ReservedForTransfer->value, $mine->fresh()->service_status);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_the_normal_pair_still_moves_both_ways(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Active->value]);

        $this->write($mine, ['service_status' => ServiceStatus::Suspended]);
        $this->assertSame('إيقاف مؤقت', $mine->fresh()->service_status);

        $this->write($mine, ['service_status' => ServiceStatus::Active]);
        $this->assertSame('فعال', $mine->fresh()->service_status);
    }

    public function test_the_hamza_less_spelling_is_overwritten_canonically(): void
    {
        $mine = $this->account('1300', ['service_status' => 'ايقاف مؤقت']);

        $this->write($mine, ['service_status' => ServiceStatus::Active]);

        $this->assertSame('فعال', $mine->fresh()->service_status);
    }

    // ---- one plan for live and shadow ------------------------------------------------

    public function test_a_preview_reports_the_changes_and_writes_nothing(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::Suspended->value, 'account_name' => 'OLD', 'financial_value_amount' => '65.00']);
        $before = $mine->fresh()->getAttributes();

        $plan = app(ProviderDetailsWriter::class)->preview($mine, [
            'service_status' => ServiceStatus::Active,
            'account_name' => 'NEW',
            'financial_value_amount' => '130.00',
            'kit_number' => 'KIT-NEW',
        ]);

        self::assertSame(['account_name', 'financial_value_amount', 'kit_number', 'service_status'], array_values(array_intersect(
            ['account_name', 'financial_value_amount', 'kit_number', 'service_status'],
            $plan->changedFields(),
        )));
        self::assertSame(['from' => '65.00', 'to' => '130.00'], $plan->changes['financial_value_amount']);
        self::assertSame(['from' => 'إيقاف مؤقت', 'to' => 'فعال'], $plan->changes['service_status']);
        self::assertSame($before, $mine->fresh()->getAttributes(), 'a preview wrote to the row');
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_a_preview_raises_the_same_refusals_as_the_write(): void
    {
        $this->account('1301', ['kit_number' => 'KIT-TAKEN']);
        $mine = $this->account('1300', []);

        try {
            app(ProviderDetailsWriter::class)->preview($mine, ['kit_number' => 'KIT-TAKEN']);
            $this->fail('a preview accepted what the write would refuse');
        } catch (ProviderWriteRefused $refused) {
            self::assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
        }
    }

    public function test_a_reading_the_row_already_holds_changes_nothing_and_stamps_nothing(): void
    {
        $mine = $this->account('1300', [
            'service_status' => ServiceStatus::Active->value,
            'account_name' => 'SAME',
            'financial_value_amount' => '130.00',
            'serial_number' => '4PBA059189104K8',
            'payment_due_date' => '2026-09-13',
        ]);
        $before = $mine->fresh();
        $this->travel(5)->seconds();

        $plan = app(ProviderDetailsWriter::class)->apply($mine, [
            'service_status' => ServiceStatus::Active,
            'account_name' => 'SAME',
            'financial_value_amount' => '130',
            'serial_number' => '4pba059189104k8',
            'payment_due_date' => '2026-09-13',
        ], $this->actor);

        self::assertTrue($plan->isEmpty(), 'a no-op reported changes: '.json_encode($plan->changes));
        self::assertNull($mine->fresh()->updated_by_user_id, 'a no-op restamped who last touched the row');
        self::assertEquals($before->updated_at, $mine->fresh()->updated_at);
    }

    public function test_the_write_reports_exactly_what_it_wrote(): void
    {
        $mine = $this->account('1300', ['account_name' => 'OLD']);

        $plan = app(ProviderDetailsWriter::class)->apply($mine, ['account_name' => 'NEW', 'kit_number' => 'KIT-1'], $this->actor);

        self::assertSame(['from' => 'OLD', 'to' => 'NEW'], $plan->changes['account_name']);
        self::assertSame(['from' => null, 'to' => 'KIT-1'], $plan->changes['kit_number']);
        self::assertSame('NEW', $mine->fresh()->account_name);
        self::assertSame($this->actor->id, (int) $mine->fresh()->updated_by_user_id);
    }

    // ---- an activation in flight -------------------------------------------------

    public function test_a_running_activation_refuses_a_provider_write_whole(): void
    {
        $mine = $this->account('1300', ['service_status' => ServiceStatus::NotYetActivated->value, 'account_name' => 'BEFORE']);
        $this->activationJob($mine, ActivationStatus::Pending);

        try {
            $this->write($mine, [
                'account_name' => 'AFTER',
                'kit_number' => 'KIT-NEW',
                'service_status' => ServiceStatus::Active,
                'financial_value_amount' => '130.00',
            ]);
            $this->fail('a provider write landed on an account an activation owns');
        } catch (ProviderWriteRefused $refused) {
            $this->assertSame(ProviderWriteRefused::ACTIVATION_IN_PROGRESS, $refused->code());
        }

        $fresh = $mine->fresh();
        $this->assertSame('BEFORE', $fresh->account_name);
        $this->assertNull($fresh->kit_number);
        $this->assertNull($fresh->financial_value_amount);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $fresh->service_status);
    }

    public function test_a_write_the_activation_does_not_own_still_passes(): void
    {
        // The control. The billing allocator commits `billing_account` through
        // this writer, possibly mid-activation; that column is not one the job
        // writes back, so refusing it would break billing for nothing.
        $mine = $this->account('1300', []);
        $this->activationJob($mine, ActivationStatus::Pending);

        $this->write($mine, ['billing_account' => 'bg.14']);

        $this->assertSame('bg.14', $mine->fresh()->billing_account);
    }

    public function test_a_finished_activation_holds_nothing(): void
    {
        // The guard is about a RUNNING job's race, not about LEVANT's status
        // outranking Starlink's: once the job is done, a later sync writes the
        // identity and overwrites the status like any other.
        $mine = $this->account('1300', ['service_status' => ServiceStatus::NotYetActivated->value]);
        $this->activationJob($mine, ActivationStatus::Activated);

        $this->write($mine, ['kit_number' => 'KIT-NEW', 'service_status' => ServiceStatus::Active]);

        $this->assertSame('KIT-NEW', $mine->fresh()->kit_number);
        $this->assertSame(ServiceStatus::Active->value, $mine->fresh()->service_status);
    }

    // ---- helpers -----------------------------------------------------------------

    /** @param array<string,mixed> $fields */
    private function write(StarlinkAccount $account, array $fields): void
    {
        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation($account, $fields, $this->actor);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill(['device_type' => DeviceType::Standard] + $attributes)->saveQuietly();

        return $account->fresh();
    }

    private function activationJob(StarlinkAccount $account, ActivationStatus $status): void
    {
        $party = IntakeParty::firstOrCreate(['name' => 'مدارس']);
        $classificationId = $this->classificationFor($party);

        $submission = IntakeSubmission::create([
            'reference' => 'REQ7'.str_pad((string) $account->id, 4, '0', STR_PAD_LEFT), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA0000000'.$account->id,
            'holder_name' => 'CUSTOMER', 'entity' => 'فرع', 'distribution_place' => 'مكان',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classificationId, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'CUSTOMER',
            'entity' => 'فرع', 'distribution_place' => 'مكان',
            'status' => $status,
        ]);
    }
}
