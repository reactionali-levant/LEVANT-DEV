<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts\InventoryDrift;

use App\Models\User;
use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\AccountImportBatchService;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\Plans\LegacyCommercialPlanBackfill;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\RunsInventoryDrift;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * One test per write path: the account exists, it is scanned at 12:30
 * Damascus time (09:30 UTC), the REAL service for the path runs ten minutes
 * later, and the drift report must name that path and that person.
 *
 * The first test carries the control the rest lean on: the same write made
 * before the scan is not reported at all.
 */
final class InventoryDriftPathsTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;
    use RunsInventoryDrift;

    private CarbonImmutable $scan;

    private User $admin;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));
        $this->scan = CarbonImmutable::parse('2026-11-20 09:30:00', 'UTC');
        $this->fakeIntakeTelegram();
        $this->admin = User::factory()->admin()->create();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الأول'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->branch->id, 'name' => 'المستودع'])->save();
    }

    public function test_a_web_edit_names_the_edit_and_its_editor_and_an_earlier_one_is_not_reported(): void
    {
        $early = $this->account('1300');
        $late = $this->account('1301');

        $this->travelTo($this->scan->subMinutes(10));
        app(UnifiedAccountService::class)->update($this->admin, $early, ['account_name' => 'BEFORE THE SCAN']);
        $this->afterScan();
        app(UnifiedAccountService::class)->update($this->admin, $late, ['account_name' => 'AFTER THE SCAN']);

        $report = $this->driftFor(['1300', '1301']);

        $this->assertSame('unchanged_after_scan', $this->accountIn($report, '1300')['status']);
        $this->assertSame([], $this->accountIn($report, '1300')['changes']);
        $this->assertNamed($this->accountIn($report, '1301'), 'web_edit', 'account.updated', $this->admin->id);
        $this->assertSame(['account_name'], collect($this->accountIn($report, '1301')['changes'])->firstWhere('path', 'web_edit')['fields']);
    }

    public function test_a_service_status_change(): void
    {
        $account = $this->account('1300');
        $this->afterScan();
        app(UnifiedAccountService::class)->setServiceStatus($this->admin, $account, ServiceStatus::Suspended->value);

        $this->assertNamed($this->accountIn($this->driftFor(['1300']), '1300'), 'service_status', 'account.service_status_transitioned', $this->admin->id);
    }

    public function test_a_bulk_edit_names_the_rows_it_changed_and_not_the_ones_it_only_selected(): void
    {
        $changed = $this->account('1300');
        $selected = $this->account('1301', ['service_status' => ServiceStatus::Suspended->value]);
        $this->afterScan();

        $result = app(AccountBulkEditService::class)->apply(
            $this->admin, [$changed->id, $selected->id], AccountBulkOperation::from('service_status', ServiceStatus::Suspended->value),
        );
        $this->assertSame(1, $result['changed']);

        $report = $this->driftFor(['1300', '1301']);
        $this->assertNamed($this->accountIn($report, '1300'), 'bulk_edit', 'account.service_status_transitioned', $this->admin->id);
        $unchanged = $this->accountIn($report, '1301');
        $this->assertSame('unchanged_after_scan', $unchanged['status'], 'a row the bulk edit only selected was reported changed');
        $this->assertContains('account.bulk_edited', array_column($unchanged['observations'], 'action'));
    }

    public function test_the_billing_allocator_commit(): void
    {
        $account = $this->account('1300');
        $this->afterScan();
        $allocator = app(BillingAccountAllocator::class);
        $allocation = $allocator->reserve($this->admin, $account, 2);
        $allocator->commit($this->admin, $allocation->reservation, $account->fresh());

        $result = $this->accountIn($this->driftFor(['1300']), '1300');
        $this->assertNamed($result, 'billing_allocator', 'reservation.committed', $this->admin->id);
        $this->assertNamed($result, 'billing_allocator', 'billing_account.committed', $this->admin->id);
    }

    public function test_a_plan_change_from_the_edit_form_and_its_history_period(): void
    {
        [$from, $fromPrice] = $this->plan('legacy-100gb', 6500);
        [$to, $toPrice] = $this->plan('legacy-unlimited', 13000);
        $account = $this->account('1300', ['commercial_plan_id' => $from->id, 'commercial_plan_price_id' => $fromPrice->id]);
        app(PlatformPermissionService::class)->bootstrapGrant($this->admin, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        $this->afterScan();

        app(AccountCommercialPlanChange::class)->apply($this->admin->fresh(), $account->id, $to->id, $toPrice->id, [
            'commercial_plan_id' => $from->id, 'commercial_plan_price_id' => $fromPrice->id, 'commercial_price_quote_id' => null,
        ]);

        $result = $this->accountIn($this->driftFor(['1300']), '1300');
        $this->assertNamed($result, 'plan_edit', 'account.commercial_plan_set_from_edit', $this->admin->id);
        $this->assertNamed($result, 'plan_history', 'period.account_edit', $this->admin->id);
    }

    public function test_data_entry(): void
    {
        $account = $this->account('1300');
        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'starlink_account_id' => $account->id,
            'operation' => ActivationDataEntryTask::OPERATION_NEW_ACTIVATION,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();
        $entry = User::factory()->create();
        $entry->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '940'])->save();
        app(PlatformPermissionService::class)->bootstrapGrant($entry->fresh(), PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE, new GrantExplicitPermissionCommand);
        $this->afterScan();

        $result = app(ActivationDataEntryService::class)->apply($entry->fresh(), implode("\n", [
            '=== START ===',
            'ACCOUNT_ID: ACC-DF-14897372-36983-66',
            'ACCOUNT_NAME: JAMEEL ALKURDI 1300',
            'DEVICE_KIT: KIT4059010954MQ',
            'DEVICE_SN: 4PBA059189104K8',
            'DEVICE_UT: ut21401101-03128002-9996f08d',
            'FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR',
            'STATUS: فعال',
            'DUE_DATE: 28/8/2026',
            'BILLING: bg.28.03',
            'KUNYA: ahmadsyria1300',
            '=== END ===',
        ]));
        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status'], (string) ($result['error'] ?? ''));

        $this->assertNamed($this->accountIn($this->driftFor(['1300']), '1300'), 'data_entry', 'activation.data_entry.completed', $entry->id);
    }

    public function test_a_new_activation_completed_by_billing(): void
    {
        IntakeBotSetting::query()->forceCreate([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => 20,
        ]);
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $stock = $this->account('700', ['service_status' => ServiceStatus::ReadyForActivation->value]);
        $job = $this->boundJob($stock, '4PBA05918910');
        $billing = User::factory()->create();
        $billing->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();
        $this->afterScan();

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activateForUser($billing->fresh(), $job->id)->status);

        $this->assertNamed($this->accountIn($this->driftFor(['700']), '700'), 'activation_completed', 'intake.activation.completed', $billing->id);
    }

    public function test_a_request_completed_by_its_operator(): void
    {
        $account = $this->account('700');
        $owner = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $operator = IntakeOperator::create(['user_id' => $owner->id, 'telegram_id' => '7700001', 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->company->id]);
        $submission = IntakeSubmission::create([
            'reference' => 'DRIFT001', 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '700',
            'sender_telegram_id' => '5500123', 'sender_label' => 'المرسل',
            'status' => IntakeSubmission::STATUS_PENDING, 'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'owner_operator_id' => $operator->id, 'classification_id' => $this->company->id,
        ]);
        $this->afterScan();

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $submission->fresh()));
        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);

        $result = $this->accountIn($this->driftFor(['700']), '700');
        $this->assertNamed($result, 'request_completion', 'intake.request.completed', $owner->id);
        $this->assertContains('service_status', collect($result['changes'])->firstWhere('path', 'request_completion')['fields']);
    }

    public function test_an_operation_on_the_starlink_line_by_a_member_of_staff(): void
    {
        $account = $this->account('1300');
        $staff = User::factory()->create();
        $this->afterScan();

        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), StarlinkOperationEvent::OP_SERVICE_PAUSE, StarlinkOperationEvent::SOURCE_EXTENSION,
            StarlinkOperationEvent::RESULT_SUCCESS, $account, $staff,
        );

        $result = $this->accountIn($this->driftFor(['1300']), '1300');
        $this->assertNamed($result, 'starlink_operation', StarlinkOperationEvent::OP_SERVICE_PAUSE, $staff->id);
        $this->assertSame([], collect($result['changes'])->firstWhere('path', 'starlink_operation')['fields'], 'a line operation writes no LEVANT column');
    }

    public function test_a_change_on_the_line_nobody_explained_is_nobodys_even_when_the_worker_observed_it(): void
    {
        $account = $this->account('1300');
        $worker = User::factory()->create();
        $this->afterScan();

        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), StarlinkOperationEvent::OP_EXTERNAL_SERVICE_STATE, StarlinkOperationEvent::SOURCE_PROVIDER_SYNC,
            StarlinkOperationEvent::RESULT_OBSERVED, $account, null, $worker,
        );

        $result = $this->accountIn($this->driftFor(['1300'], ['--hermes-user' => (string) $worker->id]), '1300');
        $this->assertSame('changed_after_scan', $result['status']);
        $event = collect($result['changes'])->firstWhere('path', 'starlink_operation');
        $this->assertNull($event['actor_user_id']);
        $this->assertFalse($event['is_hermes']);
        $this->assertSame($worker->id, $event['observed_by_user_id']);
    }

    public function test_a_stop_the_workers_sync_only_read_is_an_observation_not_a_change(): void
    {
        $account = $this->account('1300');
        $worker = User::factory()->create();
        $this->afterScan();

        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED, StarlinkOperationEvent::SOURCE_PROVIDER_SYNC,
            StarlinkOperationEvent::RESULT_OBSERVED, $account, null, $worker,
        );

        $result = $this->accountIn($this->driftFor(['1300'], ['--hermes-user' => (string) $worker->id]), '1300');
        $this->assertSame('unchanged_after_scan', $result['status']);
        $this->assertContains(StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED, array_column($result['observations'], 'action'));
    }

    public function test_a_smart_import_and_its_rollback_are_named_through_the_journal(): void
    {
        Storage::fake('account_imports');
        $this->account('700');
        $other = new DistributionPlace;
        $other->forceFill(['entity_id' => $this->branch->id, 'name' => 'مكان آخر'])->save();
        $importer = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant($importer, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $importer = $importer->fresh();
        $this->afterScan();

        $path = (string) tempnam(sys_get_temp_dir(), 'drift-import-');
        file_put_contents($path, "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n700,شركة الشام,الفرع الأول,مكان آخر\n");
        $batch = app(SmartImportPreviewService::class)->create(
            $importer, new UploadedFile($path, 'accounts.csv', 'text/csv', null, true), AccountImportBatch::MODE_UPSERT,
        )['batch'];
        $applied = app(SmartImportApplyService::class)->apply($importer, $batch->reference);
        $this->assertSame(1, $applied['accounts']['updated']);
        $this->assertSame($other->id, (int) StarlinkAccount::query()->where('account_number', '700')->value('distribution_place_id'));

        $report = $this->driftFor(['700']);
        $result = $this->accountIn($report, '700');
        $this->assertNamed($result, 'smart_import', 'journal.updated', $importer->id);
        $this->assertContains('distribution_place_id', collect($result['changes'])->firstWhere('path', 'smart_import')['fields']);
        // The batch's own audit rows are listed, and named per account by the journal.
        $completed = collect($report['global_events'])->firstWhere('action', 'smart_import.completed');
        $this->assertTrue($completed['resolved_per_account']);
        $this->assertTrue($result['certain']);

        $this->travel(5)->minutes();
        app(AccountImportBatchService::class)->rollback($importer, $batch->reference);
        $this->assertNamed($this->accountIn($this->driftFor(['700']), '700'), 'import_rollback', 'batch.rolled_back', $importer->id);
    }

    public function test_the_legacy_plan_backfill_names_its_accounts_through_the_audit_target(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        $prices = [];
        foreach (['100gb', 'unlimited'] as $package) {
            $prices[$package] = CommercialPlan::where('key', 'legacy-'.$package)->firstOrFail()->prices()->firstOrFail()->id;
        }
        $this->account('1300', ['financial_value_amount' => '65', 'package' => '100gb']);
        $this->afterScan();

        $backfill = app(LegacyCommercialPlanBackfill::class);
        $this->assertSame(1, $backfill->run($prices, true, $backfill->run($prices)['digest'])['written']);

        // The audit row names the account only as its target (`starlink_account`).
        $this->assertNamed($this->accountIn($this->driftFor(['1300']), '1300'), 'legacy_plan_backfill', 'account.legacy_commercial_plan_linked', null);
    }

    public function test_an_audit_action_nobody_classified_is_reported_as_a_change_not_ignored(): void
    {
        $this->account('1300');
        $this->afterScan();
        app(AuditLogger::class)->success('accounts', 'account.something_new', $this->admin, ['account_id' => StarlinkAccount::query()->value('id')]);

        $this->assertNamed($this->accountIn($this->driftFor(['1300']), '1300'), 'unclassified_audit_action', 'account.something_new', $this->admin->id);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill($attributes + [
            'device_type' => DeviceType::Standard,
            'service_status' => ServiceStatus::Active->value,
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function afterScan(): void
    {
        $this->travelTo($this->scan->addMinutes(10));
    }

    /**
     * @param  list<string>  $numbers
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function driftFor(array $numbers, array $options = []): array
    {
        return $this->drift($this->writeLedger(
            array_map(fn (string $n): array => [$n, self::damascus($this->scan), []], $numbers),
            null, 'ledger-'.bin2hex(random_bytes(3)).'.json',
        ), $options);
    }

    /** @param array<string,mixed> $result */
    private function assertNamed(array $result, string $path, string $action, ?int $actor): void
    {
        $this->assertSame('changed_after_scan', $result['status'], json_encode($result['changes']) ?: '');
        $matches = array_filter($result['changes'], static fn (array $c): bool => $c['path'] === $path && $c['action'] === $action);
        $this->assertNotSame([], $matches, "no {$path} / {$action} change; got ".implode(', ', array_map(
            static fn (array $c): string => $c['path'].'/'.$c['action'], $result['changes'],
        )));
        foreach ($matches as $match) {
            $this->assertSame($actor, $match['actor_user_id'], "{$path} names the wrong person");
            $this->assertFalse($match['is_hermes']);
        }
        $this->assertNull($result['unattributed_change'], 'the write was traced and still left updated_at unexplained');
    }

    /** @return array{0:CommercialPlan,1:CommercialPlanPrice} */
    private function plan(string $key, int $sell): array
    {
        $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'supplier_price_minor' => 5000, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);

        return [$plan, $price];
    }

    private function boundJob(StarlinkAccount $account, string $serial): IntakeActivationJob
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQDRIFT1', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $serial,
            'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع الأول', 'distribution_place' => 'المستودع',
            'device_type' => 'standard', 'sender_telegram_id' => '500', 'classification_id' => $this->company->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => $this->company->name, 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $serial,
            'customer_name' => 'Ahmad Ali', 'entity' => 'الفرع الأول', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
        $job->forceFill(['entity_id' => $this->branch->id, 'distribution_place_id' => $this->place->id])->save();
        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        return $job;
    }
}
