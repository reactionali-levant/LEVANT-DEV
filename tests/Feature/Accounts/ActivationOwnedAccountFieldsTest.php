<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\ActivationOwnedAccountFields;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An import and an activation cannot both own the same column.
 *
 * The rule went through three versions and the middle one is why this file has a
 * long comment. First: skip the whole row — safe, and it meant a payment date
 * stopped being recorded for exactly the accounts that were busiest. Then:
 * update everything except the allocation — which is wrong for a reason only
 * visible from the activation side, because the job does not merely read the
 * account, it writes back to it on success. So: per column.
 *
 * `serial_number` is the entry that makes the point. It looks like inert
 * descriptive data. `ActivationWorkflowService` writes the identifier it
 * activated into `serial_number` or `ut_number` depending on the job's
 * identifier type, so an import editing either mid-activation is racing a write
 * it cannot see.
 *
 * The other half of the rule is that none of this is silent. A row that had
 * columns withheld is not reported as a clean success — the reason is counted
 * and appears in the batch result.
 */
final class ActivationOwnedAccountFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private ?User $importer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // -- which accounts the workflow holds -------------------------------------------

    /**
     * Replaces `test_the_states_the_workflow_owns`, which asserted that the V1
     * `reserved` and `activated` allocation statuses withheld fields.
     *
     * They no longer do, and nothing writes that column any more: under
     * Activation V2 the open job row IS the reservation. A stale `reserved`
     * left behind by the cutover is not a live claim on anything, and treating
     * it as one froze accounts nobody was activating.
     *
     * @return array<string,array{0:AllocationStatus}>
     */
    public static function states(): array
    {
        return [
            'reserved — a V1 leftover, not a live claim' => [AllocationStatus::Reserved],
            'activated — a V1 leftover, not a live claim' => [AllocationStatus::Activated],
            'available — in the queue, unclaimed' => [AllocationStatus::Available],
            'disabled — out of the queue' => [AllocationStatus::Disabled],
        ];
    }

    #[DataProvider('states')]
    public function test_no_legacy_allocation_status_withholds_anything(AllocationStatus $state): void
    {
        $this->assertFalse(ActivationOwnedAccountFields::inFlight($this->accountIn($state)));
    }

    /**
     * Replaces `test_a_v2_activated_account_is_held_by_its_history`, which
     * asserted the opposite of this.
     *
     * That rule was permanent: once a device had been activated, an import
     * could never again correct its identity, hierarchy, service status or
     * serial. On the real 5,000-row workbook it withheld fields from 81
     * accounts whose only disqualification was having a history — while the
     * owner's position is that the workbook is authoritative.
     *
     * The harm the old rule guarded is still guarded, just not here: a file
     * saying `غير فعال` cannot return a live device to the pool, because
     * `ServiceStatusTransitionService::poolBlockers()` refuses
     * `جاهز للتفعيل` with `service_status_blocked_activated` whenever
     * `activated_at` is set, whatever wrote the row.
     */
    public function test_a_finished_activation_leaves_history_not_a_claim(): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => '77001']);
        $account->forceFill(['activated_at' => now()->subDay()])->saveQuietly();

        $this->assertFalse(ActivationOwnedAccountFields::inFlight($account->fresh()));
    }

    public function test_an_open_job_is_what_withholds(): void
    {
        // The control for the two above: relax this and they stop meaning
        // anything, because "nothing is ever held" would satisfy them both.
        $this->assertTrue(ActivationOwnedAccountFields::inFlight($this->heldAccount()));
    }

    public function test_an_account_with_no_row_is_not_held(): void
    {
        // An insert. Nothing to protect and nothing to report.
        $this->assertFalse(ActivationOwnedAccountFields::inFlight(null));
    }

    // -- what is withheld, and what is not ---------------------------------------------

    public function test_the_columns_the_running_job_writes_are_withheld(): void
    {
        $account = $this->heldAccount();

        $result = ActivationOwnedAccountFields::strip([
            'account_name' => 'جديد',
            'serial_number' => 'SER-NEW',
            'ut_number' => 'UT-NEW',
            'service_status' => 'معلق',
            'device_type' => 'standard',
            'classification_id' => 99,
            'allocation_status' => AllocationStatus::Available->value,
        ], $account);

        $this->assertSame([], $result['fields'], 'every column here is the workflow&apos;s');
        $this->assertContains(ActivationOwnedAccountFields::REASON_ALLOCATION, $result['reasons']);
        $this->assertContains(ActivationOwnedAccountFields::REASON_FIELDS, $result['reasons']);
    }

    public function test_the_hierarchy_ids_are_withheld_too(): void
    {
        // The correction that came back from review. These were allowed at first
        // because the workflow neither reads nor writes them, so there is no
        // lost update on them in the literal sense.
        //
        // The hazard is quieter. An account allocated out of one branch and
        // moved into another mid-activation is filed, when the job completes,
        // under a branch the activation never saw — and the job&apos;s own
        // `entity` and `distribution_place` snapshots then disagree with the
        // account&apos;s ids, invisibly, because nothing compares them.
        $account = $this->heldAccount();

        $result = ActivationOwnedAccountFields::strip([
            'classification_id' => 99,
            'entity_id' => 99,
            'distribution_place_id' => 99,
        ], $account);

        $this->assertSame([], $result['fields'],
            'a hierarchy edit waits for the activation to finish');
        $this->assertContains(ActivationOwnedAccountFields::REASON_FIELDS, $result['reasons']);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function activationOwnedColumns(): array
    {
        // Every column ActivationWorkflowService reads or writes, transcribed
        // from it by hand. Transcribed rather than generated on purpose: a test
        // that derived the list from the same place the code does would agree
        // with it by construction and prove nothing.
        return [
            // written back on success
            'allocation_status' => ['allocation_status'],
            'inventory_service_status' => ['inventory_service_status'],
            'service_status' => ['service_status'],
            'account_name' => ['account_name'],
            'entity snapshot' => ['entity'],
            'distribution_place snapshot' => ['distribution_place'],
            'package' => ['package'],
            'serial_number' => ['serial_number'],
            'ut_number' => ['ut_number'],
            // read while running
            'device_type' => ['device_type'],
            'classification_id' => ['classification_id'],
            // filed under, and must not move mid-flight
            'entity_id' => ['entity_id'],
            'distribution_place_id' => ['distribution_place_id'],
        ];
    }

    #[DataProvider('activationOwnedColumns')]
    public function test_every_column_the_workflow_touches_is_withheld(string $column): void
    {
        $account = $this->heldAccount();

        $result = ActivationOwnedAccountFields::strip([$column => 'x'], $account);

        $this->assertSame([], $result['fields'],
            "`{$column}` is read or written by ActivationWorkflowService and must not be imported mid-flight");
        $this->assertNotSame([], $result['reasons'], 'and the withholding must be reported');
    }

    public function test_the_administrative_columns_are_still_written(): void
    {
        // The reason this is per-column rather than per-row. None of these has
        // anything to do with an activation in flight.
        $account = $this->heldAccount();

        $result = ActivationOwnedAccountFields::strip([
            'payment_due_date' => '2026-03-01',
            'billing_account' => 'ACC-9',
            'financial_status' => 'مدفوع',
            'ownership_type' => 'ملك',
            'kit_number' => 'KIT-1',
            'acc_number' => 'ACC-1',
        ], $account);

        $this->assertCount(6, $result['fields']);
        $this->assertSame([], $result['reasons'], 'nothing was withheld, so nothing is reported');
    }

    public function test_an_unheld_account_keeps_every_column(): void
    {
        $account = $this->accountIn(AllocationStatus::Available);

        $result = ActivationOwnedAccountFields::strip(
            ['account_name' => 'جديد', 'serial_number' => 'SER-NEW'],
            $account,
        );

        $this->assertCount(2, $result['fields']);
        $this->assertSame([], $result['reasons']);
    }

    // -- end to end, and reported ---------------------------------------------------------

    public function test_an_import_updates_the_safe_columns_and_withholds_the_rest(): void
    {
        $account = $this->imported('700');
        $account->forceFill([
            'account_name' => 'اسم محمي',
            'serial_number' => 'SER-OLD',
        ])->save();
        $this->openJobFor($account);

        $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال,حساب الفوترة\n"
            ."700,اسم من الملف,شركة الشام,المدير محمد,مدرسة الزهور,SER-FILE,BILL-9\n",
        );

        $fresh = $account->fresh();
        $this->assertSame('اسم محمي', $fresh->account_name, 'the job owns the account name');
        $this->assertSame('SER-OLD', $fresh->serial_number, 'and the identifier it will write back');
        $this->assertSame('BILL-9', $fresh->billing_account, 'but the billing account is the estate&apos;s');
    }

    public function test_a_historically_activated_account_is_updated_by_the_workbook(): void
    {
        /*
         * The production case, end to end.
         *
         * A 5,000-row preview withheld fields from 83 accounts. Eighty-one of
         * them had no live activation at all — only an `activated_at` from one
         * that finished, sometimes long ago. The workbook is the authoritative
         * record of the estate, so it has to be able to correct those rows;
         * a completed activation is history, not a standing claim.
         */
        $account = $this->imported('700');
        $account->forceFill([
            'account_name' => 'اسم قديم',
            'serial_number' => '4PBA00000001',
            'activated_at' => now()->subYear(),
        ])->save();

        $reference = $this->import(
            'رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال,حساب الفوترة
'
            .'700,اسم من الملف,شركة الشام,المدير محمد,مدرسة الزهور,4PBA00000002,BILL-9
',
        );

        $fresh = $account->fresh();
        $this->assertSame('اسم من الملف', $fresh->account_name, 'the workbook could not correct the name');
        $this->assertSame('4PBA00000002', $fresh->serial_number, 'nor the serial');
        $this->assertSame('BILL-9', $fresh->billing_account);

        // Releasing the columns must not cost the record of what was activated.
        $this->assertNotNull($fresh->activated_at, 'the activation history was destroyed');

        $result = AccountImportBatch::query()->firstWhere('reference', $reference)?->result_summary;
        $this->assertArrayNotHasKey(
            ActivationOwnedAccountFields::REASON_FIELDS,
            $result['withheld'] ?? [],
            'a finished activation still withheld fields',
        );
    }

    public function test_a_historical_activation_does_not_freeze_status_or_hierarchy(): void
    {
        /*
         * The full shape of the production case.
         *
         * The earlier test proves the name, serial and billing account are
         * correctable. These four are the ones that actually matter to the
         * estate: an account filed under the wrong branch, or carrying a status
         * that no longer describes it, is wrong on every screen and every
         * report until the workbook can fix it — and a finished activation was
         * making that permanent.
         *
         * The new status is `إيقاف مؤقت` rather than `جاهز للتفعيل`
         * deliberately. The pool has its own guard for an activated account
         * (`poolBlockers()` -> `service_status_blocked_activated`), which is
         * legitimate and untouched; using it here would test that guard instead
         * of this one, and would pass for the wrong reason.
         */
        $second = Classification::create(['name' => 'شركة الجنوب']);
        $secondEntity = new Entity;
        $secondEntity->forceFill(['classification_id' => $second->id, 'name' => 'المدير خالد'])->save();
        $secondPlace = new DistributionPlace;
        $secondPlace->forceFill(['entity_id' => $secondEntity->id, 'name' => 'مدرسة النور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $account = $this->imported('700');
        $activatedAt = now()->subYear();
        $account->forceFill([
            'account_name' => 'اسم قديم',
            'service_status' => 'فعال',
            'serial_number' => '4PBA00000001',
            'activated_at' => $activatedAt,
        ])->save();

        $reference = $this->import(
            "رقم الحساب,اسم الحساب,حالة الخدمة,السيريال,التصنيف,الجهة,مكان التوزيع\n"
            .'700,اسم من الملف,إيقاف مؤقت,4PBA00000002,شركة الجنوب,المدير خالد,مدرسة النور'."\n",
        );

        $fresh = $account->fresh();

        $this->assertSame('اسم من الملف', $fresh->account_name, 'the name stayed frozen');
        $this->assertSame('إيقاف مؤقت', $fresh->service_status, 'the status stayed frozen');
        $this->assertSame('4PBA00000002', $fresh->serial_number, 'the serial stayed frozen');

        $this->assertSame((int) $second->id, (int) $fresh->classification_id, 'the classification stayed frozen');
        $this->assertSame((int) $secondEntity->id, (int) $fresh->entity_id, 'the entity stayed frozen');
        $this->assertSame((int) $secondPlace->id, (int) $fresh->distribution_place_id, 'the place stayed frozen');

        // The history is the point of the record and is not the import's to
        // edit — releasing the columns must not cost it.
        $this->assertNotNull($fresh->activated_at, 'the activation history was destroyed');
        $this->assertEquals($activatedAt->toDateTimeString(), $fresh->activated_at->toDateTimeString());

        $result = AccountImportBatch::query()->firstWhere('reference', $reference)?->result_summary;
        $this->assertArrayNotHasKey(
            ActivationOwnedAccountFields::REASON_FIELDS,
            $result['withheld'] ?? [],
            'a finished activation still withheld fields',
        );
    }

    public function test_a_live_job_still_freezes_status_and_hierarchy(): void
    {
        /*
         * The control for the test above, and the half of the rule that did not
         * change. Together they state it: history is writable, a job running
         * RIGHT NOW is not.
         *
         * Without this, "withhold nothing, ever" would satisfy the test above
         * completely — and that is precisely the mistake worth guarding, since
         * a running job writes these columns back when it completes.
         */
        $second = Classification::create(['name' => 'شركة الجنوب']);
        $secondEntity = new Entity;
        $secondEntity->forceFill(['classification_id' => $second->id, 'name' => 'المدير خالد'])->save();
        $secondPlace = new DistributionPlace;
        $secondPlace->forceFill(['entity_id' => $secondEntity->id, 'name' => 'مدرسة النور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $account = $this->imported('700');
        $account->forceFill([
            'account_name' => 'اسم محمي',
            'service_status' => 'فعال',
            'serial_number' => '4PBA00000001',
        ])->save();
        $this->openJobFor($account);

        $before = $account->fresh();

        $reference = $this->import(
            "رقم الحساب,اسم الحساب,حالة الخدمة,السيريال,التصنيف,الجهة,مكان التوزيع,حساب الفوترة\n"
            .'700,اسم من الملف,إيقاف مؤقت,4PBA00000002,شركة الجنوب,المدير خالد,مدرسة النور,BILL-9'."\n",
        );

        $fresh = $account->fresh();

        $this->assertSame('اسم محمي', $fresh->account_name, 'a running job lost the account name');
        $this->assertSame('فعال', $fresh->service_status, 'a running job lost the service status');
        $this->assertSame('4PBA00000001', $fresh->serial_number, 'a running job lost the identifier it will write back');

        $this->assertSame((int) $before->classification_id, (int) $fresh->classification_id);
        $this->assertSame((int) $before->entity_id, (int) $fresh->entity_id);
        $this->assertSame((int) $before->distribution_place_id, (int) $fresh->distribution_place_id);

        // Withholding is narrow, not a row-level refusal: the columns the job
        // has nothing to do with still land.
        $this->assertSame('BILL-9', $fresh->billing_account, 'the billing account is not the activation\'s');

        // And the operator is told, rather than left believing the file applied.
        $result = AccountImportBatch::query()->firstWhere('reference', $reference)?->result_summary;
        $this->assertArrayHasKey(
            ActivationOwnedAccountFields::REASON_FIELDS,
            $result['withheld'] ?? [],
            'the withholding was silent',
        );
    }

    public function test_a_withheld_row_is_not_reported_as_a_clean_success(): void
    {
        // The other half of the decision. Protecting a column silently would
        // leave the operator believing their file applied in full.
        $account = $this->imported('700');
        $this->openJobFor($account);

        $reference = $this->import(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,حساب الفوترة\n"
            ."700,اسم من الملف,شركة الشام,المدير محمد,مدرسة الزهور,BILL-9\n",
        );

        $result = AccountImportBatch::query()->firstWhere('reference', $reference)?->result_summary;

        $this->assertArrayHasKey('withheld', $result ?? [], 'the result must say something was withheld');
        $this->assertArrayHasKey(
            ActivationOwnedAccountFields::REASON_FIELDS,
            $result['withheld'],
            'and name the reason',
        );
    }

    public function test_a_clean_import_reports_nothing_withheld(): void
    {
        // Guards the guard: a key that is always present says nothing.
        $reference = $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $result = AccountImportBatch::query()->firstWhere('reference', $reference)?->result_summary;

        $this->assertArrayNotHasKey('withheld', $result ?? []);
    }

    // -- the machine status contract ------------------------------------------------------

    public function test_a_written_but_unrecognised_machine_status_rejects_the_row(): void
    {
        // Silence must not carry a destructive intent — an absent column and an
        // empty cell change nothing. But an error somebody typed must not pass
        // as though it never happened.
        $batch = $this->preview(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,حالة خدمة المخزون\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور,فعالة\n",
        );

        $this->assertSame(0, (int) ($batch->summary['valid'] ?? -1), 'the row must not be importable');
    }

    public function test_an_empty_machine_status_cell_is_not_an_error(): void
    {
        $batch = $this->preview(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,حالة خدمة المخزون\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور,\n",
        );

        $this->assertSame(1, (int) ($batch->summary['valid'] ?? 0));
    }

    public function test_a_recognised_machine_status_is_not_an_error(): void
    {
        $batch = $this->preview(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,حالة خدمة المخزون\n"
            .'800,شركة الشام,المدير محمد,مدرسة الزهور,'.InventoryServiceStatus::INACTIVE."\n",
        );

        $this->assertSame(1, (int) ($batch->summary['valid'] ?? 0));
    }

    public function test_free_text_in_the_operational_column_is_never_an_error(): void
    {
        // The distinction the reader has to draw. `service_status` is free text
        // for the whole estate — rejecting معلق would reject most of it.
        $batch = $this->preview(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,حالة الخدمة\n"
            ."800,شركة الشام,المدير محمد,مدرسة الزهور,عطل كهربائي\n",
        );

        $this->assertSame(1, (int) ($batch->summary['valid'] ?? 0));
    }

    // -- helpers -----------------------------------------------------------------------------

    private function import(string $body): string
    {
        $actor = $this->actor();
        $batch = $this->preview($body, $actor);
        app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        return (string) $batch->reference;
    }

    private function preview(string $body, ?User $actor = null): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'wof-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $actor ?? $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function imported(string $number): StarlinkAccount
    {
        $this->import(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            .$number.",شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        $account = StarlinkAccount::query()->where('account_number', 'like', '%'.$number)->first();
        $this->assertNotNull($account, "fixture {$number} was not created");

        return $account;
    }

    /**
     * An account an activation is running on RIGHT NOW.
     *
     * `active_slot` is derived from `ActivationStatus::isActive()` on save, so a
     * pending job is what `activeActivationJob` finds — the same definition the
     * workflow uses, rather than a second one written down here.
     */
    private function heldAccount(): StarlinkAccount
    {
        $account = $this->accountIn(AllocationStatus::Available);
        $this->openJobFor($account);

        return $account->fresh();
    }

    /** Open an activation on an existing account, the way the workflow does. */
    private function openJobFor(StarlinkAccount $account): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5((string) $account->id), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'holder_name' => 'عميل',
            'device_type' => 'standard',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id,
            'status' => 'pending',
            'approval_status' => 'approved',
            'package' => '100gb',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_id' => $this->classification->id,
            'classification_name_snapshot' => 'شركة الشام',
            'device_type' => 'standard',
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'customer_name' => 'عميل',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);
    }

    private function accountIn(AllocationStatus $state): StarlinkAccount
    {
        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => 'ST-'.uniqid(),
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'allocation_status' => AllocationStatus::Disabled->value,
            'allocation_order' => 1,
            'availability_status' => 'available',
            'is_active' => true,
            'origin' => 'test',
        ])->save();

        // Set after insert: `available` is only legal once the row carries the
        // classification, device type and order the CHECK constraint insists on.
        $account->forceFill(['allocation_status' => $state->value])->save();

        return $account->fresh();
    }

    private function actor(): User
    {
        if ($this->importer !== null) {
            return $this->importer->fresh();
        }

        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, $permission, new GrantExplicitPermissionCommand,
            );
        }

        return $this->importer = $user->fresh();
    }
}
