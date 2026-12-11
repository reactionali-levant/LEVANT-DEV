<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use RuntimeException;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * The one write path for provider-reported fields.
 *
 * `StarlinkAccount` holds two kinds of fact in one row: what the provider says
 * about their account, and what our inventory says about ours. This writer
 * exists so a message from the provider can only ever change the first kind.
 *
 * The interesting case, and the reason the collaborator exists rather than a
 * raw update inside the workflow: the model mirrors a `service_status` of
 * `فعال` or `غير فعال` into `inventory_service_status`, which allocation reads.
 * That shim is correct for the importer and the activation workflow, which own
 * allocation. Here it would turn "the provider's service is off" into "release
 * this account into the available pool".
 *
 * The tests below were written with `غير فعال` — the exact value that would
 * have tripped it. The mirror is retired, and a provider can no longer write
 * that word at all: every provider "not active" is `إيقاف مؤقت` now
 * (`ProviderServiceState`), so the tests use the status a provider write
 * actually produces. A test written with a neutral status would pass whether
 * the protection existed or not.
 */
final class ProviderDetailsWriterTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const BLOCK = <<<'TXT'
        === START ===
        ACCOUNT_ID: ACC-DF-14897372-36983-66
        ACCOUNT_NAME: JAMEEL ALKURDI 1300
        DEVICE_KIT: KIT4059010954MQ
        DEVICE_SN: 4PBA059189104K8
        DEVICE_UT: ut21401101-03128002-9996f08d
        FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR
        STATUS: غير فعال
        DUE_DATE: 28/8/2026
        BILLING: bg.28.03
        KUNYA: ahmadsyria1300
        === END ===
        TXT;

    private StarlinkAccount $account;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            // An activated account, as one is when it reaches this workflow.
            'allocation_status' => AllocationStatus::Activated,
            'availability_status' => AvailabilityStatus::cases()[0],
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
            'allocation_order' => 7,
        ])->save();
        $this->account = $this->account->fresh();

        $this->actor = User::factory()->create(['email' => 'entry@example.test']);
        $this->actor->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $this->actor = $this->actor->fresh();

        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->actor,
            PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $this->actor = $this->actor->fresh();
    }

    // -- 1: the field the provider owns ----------------------------------------

    /**
     * Replaces the version that wrote `غير فعال` straight into the column.
     *
     * That test proved the writer stored whatever status word it was handed,
     * which is how `موقوف` — never approved — became status vocabulary. The
     * boundary now: a provider write carries `فعال` or `إيقاف مؤقت` and
     * nothing else, and the change runs through the transition rules.
     */
    public function test_the_provider_service_status_is_written(): void
    {
        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
            $this->account,
            ['service_status' => ServiceStatus::Suspended, 'kit_number' => 'KIT1'],
            $this->actor,
        );

        $fresh = $this->account->fresh();

        $this->assertSame(ServiceStatus::Suspended->value, $fresh->service_status);
        $this->assertSame('KIT1', $fresh->kit_number);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    // -- 2, 3, 4: the columns it must not touch --------------------------------

    public function test_the_machine_service_column_is_left_byte_for_byte(): void
    {
        /*
         * The whole reason this class exists.
         *
         * A provider's "not active" once arrived as `غير فعال`, one of exactly
         * two values the model's (now retired) shim mirrored into
         * `inventory_service_status`. It arrives as `إيقاف مؤقت` now, and the
         * machine column must not move for that either.
         */
        $before = $this->account->fresh()->inventory_service_status;

        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
            $this->account,
            ['service_status' => ServiceStatus::Suspended],
            $this->actor,
        );

        $this->assertSame($before, $this->account->fresh()->inventory_service_status);
        $this->assertSame(InventoryServiceStatus::ACTIVE, $this->account->fresh()->inventory_service_status);
    }

    public function test_a_normal_save_no_longer_moves_the_machine_column(): void
    {
        /*
         * This control used to prove the opposite — that the booted() mirror
         * was live and the writer's quiet save was therefore load-bearing.
         * The mirror retired with Activation V2, this test announced it
         * exactly as designed, and it now pins the new fact: no save moves
         * the machine column, so the writer's quietness is only about not
         * firing model events on provider-driven writes.
         */
        $machineBefore = $this->account->fresh()->inventory_service_status;
        $this->account->forceFill(['service_status' => InventoryServiceStatus::INACTIVE])->save();

        $this->assertSame(
            $machineBefore,
            $this->account->fresh()->inventory_service_status,
            'the booted() mirror came back — the V2 retirement regressed',
        );
    }

    public function test_allocation_and_availability_are_untouched(): void
    {
        $before = $this->account->fresh();

        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
            $this->account,
            ['service_status' => ServiceStatus::Suspended, 'account_name' => 'X'],
            $this->actor,
        );

        $after = $this->account->fresh();

        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertSame($before->allocation_order, $after->allocation_order);
        $this->assertSame(
            $before->activated_at?->toIso8601String(),
            $after->activated_at?->toIso8601String(),
        );
    }

    public function test_an_allocation_column_cannot_be_written_through_this_path(): void
    {
        // The allow-list, which is what makes the quiet save safe: a caller
        // cannot use "no events" to reach a column the events were protecting.
        foreach (ProviderDetailsWriter::ALLOCATION_OWNED as $column) {
            try {
                app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
                    $this->account,
                    [$column => 'anything'],
                    $this->actor,
                );
                $this->fail("[{$column}] was accepted by a writer that must refuse it");
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith(ProviderDetailsWriter::ERR_FIELD_NOT_WRITABLE, $e->getMessage());
            }
        }
    }

    public function test_nothing_is_written_when_a_field_is_refused(): void
    {
        // Refused before the save, not rolled back after it. This path is also
        // reachable outside a transaction, and a guard that depends on being
        // inside one is a guard with a gap.
        app(ProviderDetailsWriter::class);

        try {
            app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
                $this->account,
                ['kit_number' => 'KIT9', 'allocation_status' => AllocationStatus::Available],
                $this->actor,
            );
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertNull($this->account->fresh()->kit_number);
    }

    // -- 5: attribution --------------------------------------------------------

    public function test_the_actor_and_the_timestamp_are_recorded(): void
    {
        // A quiet save suppresses events, not timestamps — and the attribution
        // column is the one every other writer on this table sets.
        $before = $this->account->fresh()->updated_at;
        $this->travel(2)->seconds();

        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation(
            $this->account,
            ['kit_number' => 'KIT1'],
            $this->actor,
        );

        $after = $this->account->fresh();

        $this->assertSame($this->actor->id, (int) $after->updated_by_user_id);
        $this->assertTrue($after->updated_at->greaterThan($before), 'updated_at did not move');
    }

    // -- the workflow end to end -----------------------------------------------

    public function test_the_whole_message_leaves_allocation_where_it_was(): void
    {
        // Through the real service, because the collaborator being correct is
        // only useful if the workflow actually goes through it.
        $this->queueFor($this->account);
        $before = $this->account->fresh();

        $result = app(ActivationDataEntryService::class)->apply($this->actor, self::BLOCK);

        $after = $this->account->fresh();

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status']);
        // The block says `غير فعال`; a provider's "not active" is stored as
        // `إيقاف مؤقت`, never as the provider's own word.
        $this->assertSame(ServiceStatus::Suspended->value, $after->service_status);
        $this->assertSame($before->inventory_service_status, $after->inventory_service_status);
        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertSame($this->actor->id, (int) $after->updated_by_user_id);
    }

    // -- 6: no partial write ---------------------------------------------------

    public function test_a_failure_after_the_write_rolls_the_whole_message_back(): void
    {
        /*
         * The account and the work item move together or not at all.
         *
         * Forced by making the audit throw, which happens after both writes and
         * inside the same transaction — the one ordering where a missing
         * rollback would leave an account filled in and a task still open, and
         * the next attempt with nothing to tell it which fields were already
         * applied.
         */
        $this->queueFor($this->account);
        $before = $this->account->fresh();

        $audit = Mockery::mock(AuditLogger::class);
        $audit->shouldReceive('success')->andThrow(new RuntimeException('forced rollback'));
        $audit->shouldReceive('denied')->zeroOrMoreTimes();
        $this->app->instance(AuditLogger::class, $audit);

        try {
            app(ActivationDataEntryService::class)->apply($this->actor, self::BLOCK);
            $this->fail('expected the forced failure to propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('forced rollback', $e->getMessage());
        }

        $after = $this->account->fresh();

        $this->assertNull($after->kit_number, 'a field survived a rolled-back message');
        $this->assertSame($before->service_status, $after->service_status);
        $this->assertSame(
            ActivationDataEntryTask::STATUS_PENDING,
            ActivationDataEntryTask::query()->first()->status,
            'the task was closed over a write that did not happen',
        );
    }

    // -- helpers ---------------------------------------------------------------

    private function queueFor(StarlinkAccount $account): void
    {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $classificationId = $this->classificationFor($party);

        $submission = IntakeSubmission::create([
            'reference' => 'REQ60001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'JAMEEL ALKURDI', 'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classificationId, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'done', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'JAMEEL ALKURDI',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Activated,
        ]);

        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'activation_job_id' => $job->id,
            'starlink_account_id' => $account->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();
    }
}
