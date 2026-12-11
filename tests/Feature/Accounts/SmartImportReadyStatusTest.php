<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * `جاهز للتفعيل` in a workbook cell — the V2 replacement for the retired
 * `محجوز` inventory-intent import behaviour.
 *
 * This file restates the subject matter of `SmartImportReservedIntentTest`,
 * `SmartImportReservedParityTest`, `SmartImportReservedReconciliationTest`,
 * `SmartImportAllocationTest` and `AllocationBlockerReportTest`: what a status
 * cell may do to activation inventory. The queue is gone, so the contract shrank to:
 *
 *  - `جاهز للتفعيل` is an ordinary status write that must pass the pool
 *    rules (no serial, no history, no active job) — refused per row, with the
 *    row's savepoint unwound and the refusal counted per code;
 *  - the old machine column `حالة خدمة المخزون` moves nothing any more;
 *  - aliases canonicalise on write; legacy values still tolerate re-sends;
 *  - Preview predicts every one of these refusals from the same twin the
 *    Apply enforces, so the two cannot disagree.
 */
final class SmartImportReadyStatusTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_a_ready_cell_enters_the_pool_without_touching_allocation(): void
    {
        $account = $this->account('800', 'غير فعال');
        $before = $account->only(['allocation_status', 'allocation_order', 'inventory_service_status']);

        $this->import([['800', 'جاهز للتفعيل']]);

        $fresh = $account->fresh();
        $this->assertSame('جاهز للتفعيل', $fresh->service_status);
        $this->assertSame($before, $fresh->only(['allocation_status', 'allocation_order', 'inventory_service_status']), 'a V1 allocation column moved');
    }

    public function test_a_ready_cell_over_a_serial_bearing_account_refuses_the_row(): void
    {
        $account = $this->account('801', 'غير مفعل بعد', serial: 'M1HT12345678');

        $result = $this->import([['801', 'جاهز للتفعيل']]);

        $this->assertSame(
            1,
            $result['service_status_refused'][ServiceStatusTransitionService::ERR_SERIAL_PRESENT] ?? 0,
            'the refusal must be counted under its own code',
        );
        $fresh = $account->fresh();
        $this->assertSame('غير مفعل بعد', $fresh->service_status, 'the refused row must not half-apply');
        $this->assertSame('M1HT12345678', $fresh->serial_number);
    }

    public function test_an_inserted_row_may_arrive_ready(): void
    {
        $this->import([['802', 'جاهز للتفعيل']]);

        $account = StarlinkAccount::query()->where('account_number', '802')->firstOrFail();
        $this->assertSame('جاهز للتفعيل', $account->service_status);
    }

    public function test_an_inserted_row_cannot_be_ready_and_carry_a_serial(): void
    {
        $this->import([['803', 'جاهز للتفعيل', 'M1HT00000803']], withSerialColumn: true);

        $this->assertNull(
            StarlinkAccount::query()->where('account_number', '803')->first(),
            'a contradictory insert must unwind whole, not land half',
        );
    }

    public function test_an_alias_cell_is_stored_canonically(): void
    {
        $account = $this->account('804', 'فعال');

        $this->import([['804', 'ايقاف مؤقت']]);

        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status);
    }

    public function test_a_legacy_cell_still_writes_as_plain_data(): void
    {
        // The workbook is the estate's operational record; a legacy word it
        // has always carried keeps importing, and only the SPA/new-write path
        // insists on the canonical vocabulary.
        $account = $this->account('805', 'فعال');

        $this->import([['805', 'عطل كهربائي']]);

        $this->assertSame('عطل كهربائي', $account->fresh()->service_status);
    }

    public function test_the_machine_column_no_longer_moves_anything(): void
    {
        $account = $this->account('806', 'غير فعال');
        $before = $account->only(['allocation_status', 'allocation_order', 'inventory_service_status']);

        $body = "رقم الحساب,حالة خدمة المخزون\n806,غير فعال\n";
        $this->importBody($body);

        $this->assertSame(
            $before,
            $account->fresh()->only(['allocation_status', 'allocation_order', 'inventory_service_status']),
            'the retired machine column still moved allocation state',
        );
    }

    public function test_a_held_account_keeps_its_status_out_of_the_files_reach(): void
    {
        $account = $this->account('807', 'غير مفعل بعد', serial: 'M1HT00000807');
        $this->activeJob($account);

        $result = $this->import([['807', 'فعال']]);

        $this->assertSame('غير مفعل بعد', $account->fresh()->service_status, 'an import rewrote a held account mid-activation');
        $this->assertSame(1, $result['withheld']['field_change_skipped_activation_in_progress'] ?? 0);
    }

    public function test_reclaiming_ready_over_an_inconsistent_row_is_refused_not_reconciled(): void
    {
        /*
         * The reconciliation arm, restated from the محجوز era: an account that
         * already SAYS it is pool stock while carrying a serial is lying
         * inventory. A routine sync re-sending the same word must surface the
         * contradiction — visibly, per row — never quietly leave a row the
         * resolver would refuse to select.
         */
        $account = $this->account('809', ServiceStatus::ReadyForActivation->value, serial: 'M1HT00000809');

        $result = $this->import([['809', 'جاهز للتفعيل']]);

        $this->assertSame(
            1,
            $result['service_status_refused'][ServiceStatusTransitionService::ERR_SERIAL_PRESENT] ?? 0,
        );
    }

    public function test_the_preview_predicts_the_ready_refusal_the_apply_makes(): void
    {
        $this->account('808', 'غير مفعل بعد', serial: 'M1HT00000808');

        $batch = $this->preview([['808', 'جاهز للتفعيل']]);

        $rows = $batch->summary;
        $this->assertSame(1, $rows['blocked'], 'the preview promised an update the apply will refuse');
        $this->assertArrayHasKey(
            ServiceStatusTransitionService::ERR_SERIAL_PRESENT,
            $rows['blocked_by'],
        );
    }

    // ---- محجوز للنقل, through the gate that actually validates -------------

    /*
     * WHY EVERY TEST BELOW STARTS FROM `جاهز للتفعيل`.
     *
     * Smart Import does not validate a service status on its own.
     * `AccountRowDiff` runs the cell through `ServiceStatus::canonical()` and
     * falls back to the RAW TEXT when that returns null — deliberately, and
     * `test_a_legacy_cell_still_writes_as_plain_data` in this file asserts it:
     * the estate carries words that predate the vocabulary and a routine sync
     * must not refuse rows it has always carried.
     *
     * So the gate is `ServiceStatusTransitionService`, and a row reaches it only
     * when the change CROSSES THE POOL — `transitionTargetFor()` returns a target
     * when `$wasReady !== $isReady`, and null otherwise. Moving off
     * `جاهز للتفعيل` is therefore the cheapest real exercise of
     * `service_status_not_approved`, and it is the same service the Excel row
     * sync and the account edit form route through.
     *
     * The first draft of these tests started from `غير مفعل بعد`. They passed —
     * and they also passed with `case ReservedForTransfer` DELETED from the enum,
     * because on that path nothing ever asked whether the word was approved.
     * They asserted nothing. Crossing the pool is what makes them real.
     */

    public function test_a_reserved_for_transfer_row_crosses_the_gate_and_leaves_the_pool(): void
    {
        // The operational meaning, in one assertion each: the vocabulary accepts
        // the word, and a device spoken for by a transfer stops being claimable
        // stock the moment the row lands.
        $account = $this->account('850', 'جاهز للتفعيل');

        $result = $this->import([['850', 'محجوز للنقل']]);

        $this->assertSame('محجوز للنقل', $account->fresh()->service_status);
        $this->assertSame(
            0,
            $result['service_status_refused'][ServiceStatusTransitionService::ERR_NOT_APPROVED] ?? 0,
            'the pool gate refused a status the vocabulary now accepts',
        );
        $this->assertSame(
            0,
            StarlinkAccount::query()->where('service_status', 'جاهز للتفعيل')->count(),
            'the device stayed in the ready pool after being reserved for transfer',
        );
    }

    public function test_a_decorated_cell_still_crosses_the_gate_and_stores_canonically(): void
    {
        // A cell pasted out of a workbook carries stray spaces and bidi marks.
        // `approve()` canonicalises before it compares, so the decorated form has
        // to survive the gate — not merely be tolerated as unrecognised text.
        $account = $this->account('851', 'جاهز للتفعيل');

        $this->importBody("رقم الحساب,حالة الخدمة\n851,  محجوز للنقل  \n");

        $this->assertSame('محجوز للنقل', $account->fresh()->service_status);
    }

    public function test_the_same_gate_still_refuses_a_word_outside_the_vocabulary(): void
    {
        /*
         * The control. Without it, a gate that had stopped checking anything and
         * approved EVERYTHING would pass both tests above — which is precisely
         * the regression they exist to catch.
         */
        $account = $this->account('852', 'جاهز للتفعيل');

        $result = $this->import([['852', 'عطل كهربائي']]);

        $this->assertSame(
            'جاهز للتفعيل',
            $account->fresh()->service_status,
            'an unapproved word crossed the pool gate',
        );
        $this->assertSame(
            1,
            $result['service_status_refused'][ServiceStatusTransitionService::ERR_NOT_APPROVED] ?? 0,
        );
    }

    // ---- helpers ----------------------------------------------------------------

    private function account(string $number, ?string $status, ?string $serial = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => $status,
            'serial_number' => $serial,
            'classification_id' => $this->company->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** @param list<list<string>> $rows */
    private function import(array $rows, bool $withSerialColumn = false): array
    {
        $header = $withSerialColumn ? "رقم الحساب,حالة الخدمة,S/N\n" : "رقم الحساب,حالة الخدمة\n";
        $body = $header.implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        return $this->importBody($body);
    }

    private function importBody(string $body): array
    {
        $batch = $this->previewBody($body);

        return app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    /** @param list<list<string>> $rows */
    private function preview(array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,حالة الخدمة\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        return $this->previewBody($body);
    }

    private function previewBody(string $body): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ready-status-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function activeJob(StarlinkAccount $account): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($account->account_number), 0, 5),
            'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => sprintf('4PBA%08d', $account->id),
            'holder_name' => 'عميل', 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $this->company->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'customer_name' => 'عميل', 'entity' => 'الفرع', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            $permissions = app(PlatformPermissionService::class);
            foreach ([
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            ] as $key) {
                $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
            }
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
