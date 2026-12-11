<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * The workbook is the source of truth, so a blank cell clears.
 *
 * This replaces the rule the importer shipped with, and the replacement is the
 * whole point rather than a detail: a blank hierarchy cell used to preserve
 * whatever the account already had. On the owner's real file that was 3,854
 * rows silently keeping a branch the sheet no longer named, which made the
 * estate and the workbook disagree in the one direction nobody can see.
 *
 * ## The distinction that makes clearing safe
 *
 * **Column present, cell blank** → an instruction. Clear.
 * **Column absent from the file** → an omission. Leave alone.
 *
 * Both look like null at the resolver, so the readers report which columns the
 * file actually had. Without that, a CSV of payment dates with no `التصنيف`
 * column would wipe the hierarchy off every account it touched.
 *
 * ## Cascades are consequences, not rules
 *
 * An Entity belongs to one Classification; a Place is reached through one
 * Entity. So clearing a parent leaves its descendants unreachable, and they are
 * cleared with it — not by a rule that says so, but because there is nothing
 * left to resolve them against. No placeholder is ever invented to keep a child
 * alive.
 */
final class SmartImportHierarchyClearTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Classification $other;

    private Entity $branch;

    private DistributionPlace $depot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->other = Classification::create(['name' => 'شركة الفرات']);

        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الأول'])->save();

        $this->depot = new DistributionPlace;
        $this->depot->forceFill(['entity_id' => $this->branch->id, 'name' => 'المركزية'])->save();
    }

    // ---- 1..3  each level, cleared by its own blank -------------------------

    public function test_1_a_blank_classification_clears_it_and_everything_beneath_it(): void
    {
        $account = $this->placedAccount('700');

        $this->import([['700', '', '', '']]);

        $account->refresh();
        $this->assertNull($account->classification_id);
        $this->assertNull($account->entity_id, 'the Entity outlived its Classification');
        $this->assertNull($account->distribution_place_id, 'the Place outlived its Entity');
    }

    public function test_2_a_blank_entity_clears_it_and_the_place_beneath_it(): void
    {
        $account = $this->placedAccount('700');

        $this->import([['700', 'شركة الشام', '', '']]);

        $account->refresh();
        $this->assertSame($this->company->id, $account->classification_id, 'the Classification was named and should stand');
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id, 'the Place outlived its Entity');
    }

    public function test_3_a_blank_place_clears_only_the_place(): void
    {
        $account = $this->placedAccount('700');

        $this->import([['700', 'شركة الشام', 'الفرع الأول', '']]);

        $account->refresh();
        $this->assertSame($this->company->id, $account->classification_id);
        $this->assertSame($this->branch->id, $account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    // ---- 4..5  moves, and explicit values ----------------------------------

    public function test_4_moving_the_classification_with_blank_children_leaves_nothing_stale(): void
    {
        $account = $this->placedAccount('700');

        $this->import([['700', 'شركة الفرات', '', '']]);

        $account->refresh();
        $this->assertSame($this->other->id, $account->classification_id);
        $this->assertNull($account->entity_id, 'the old branch followed the account into another company');
        $this->assertNull($account->distribution_place_id);
    }

    public function test_5_explicit_values_are_applied_rather_than_cleared(): void
    {
        $account = $this->bareAccount('700');

        $this->import([['700', 'شركة الشام', 'الفرع الأول', 'المركزية']]);

        $account->refresh();
        $this->assertSame($this->company->id, $account->classification_id);
        $this->assertSame($this->branch->id, $account->entity_id);
        $this->assertSame($this->depot->id, $account->distribution_place_id);
    }

    // ---- 6  nothing is invented --------------------------------------------

    public function test_6_no_placeholder_hierarchy_is_invented_for_a_blank(): void
    {
        $this->placedAccount('700');

        $this->import([['700', '', '', '']]);

        // Nothing named غير معلوم / لم يحدد, and no new rows at all.
        $this->assertSame(2, Classification::count(), 'a placeholder Classification was created');
        $this->assertSame(1, Entity::count(), 'a placeholder Entity was created');
        $this->assertSame(1, DistributionPlace::count(), 'a placeholder Place was created');
    }

    // ---- 7..8  what a clear must NOT touch ---------------------------------

    public function test_7_the_account_keeps_its_database_id(): void
    {
        $account = $this->placedAccount('700');
        $id = $account->id;

        $this->import([['700', '', '', '']]);

        $this->assertSame($id, StarlinkAccount::where('account_number', '700')->firstOrFail()->id);
    }

    public function test_8_server_owned_workflow_state_survives_a_hierarchy_clear(): void
    {
        $account = $this->placedAccount('700');
        $account->forceFill([
            'allocation_status' => 'available',
            'allocation_order' => 7,
            'inventory_service_status' => 'غير فعال',
            'reserved_at' => now(),
        ])->saveQuietly();

        $this->import([['700', '', '', '']]);

        $account->refresh();
        $this->assertSame('available', $account->allocation_status->value, 'allocation_status was rewritten');
        $this->assertSame(7, $account->allocation_order, 'the queue position moved');
        $this->assertSame('غير فعال', $account->inventory_service_status);
        $this->assertNotNull($account->reserved_at, 'a reservation timestamp was cleared');
    }

    // ---- 9..10  the other blank-clears still work --------------------------

    public function test_9_a_blank_notes_cell_still_clears_the_note(): void
    {
        $account = $this->placedAccount('700');
        $account->forceFill(['notes' => 'ملاحظة قديمة'])->saveQuietly();

        $this->importWith(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,ملاحظات\n700,شركة الشام,الفرع الأول,المركزية,\n",
        );

        $this->assertNull($account->refresh()->notes);
    }

    public function test_10_a_blank_financial_cell_still_clears_the_value(): void
    {
        $account = $this->placedAccount('700');
        $account->forceFill([
            'financial_value_amount' => '130.00',
        ])->saveQuietly();

        $this->importWith(
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع,القيمة المالية\n700,شركة الشام,الفرع الأول,المركزية,\n",
        );

        $account->refresh();
        $this->assertNull($account->financial_value_amount);
    }

    // ---- 11  absence is not deletion ---------------------------------------

    public function test_11_an_account_missing_from_the_file_is_left_entirely_alone(): void
    {
        $absent = $this->placedAccount('999');

        $this->import([['700', 'شركة الشام', 'الفرع الأول', 'المركزية']]);

        $absent->refresh();
        $this->assertNotNull($absent->id, 'an account absent from the file was deleted');
        $this->assertSame($this->company->id, $absent->classification_id, 'an absent account was cleared');
        $this->assertSame($this->branch->id, $absent->entity_id);
        $this->assertSame($this->depot->id, $absent->distribution_place_id);
    }

    // ---- the guard that keeps clearing safe --------------------------------

    /**
     * A file with no hierarchy columns clears nothing.
     *
     * The control for this whole suite. Every assertion above says a blank
     * clears; without this one, "clear the hierarchy whenever it is not named"
     * would pass all of them — and would wipe the estate on the first CSV of
     * payment dates somebody uploads.
     */
    public function test_a_file_without_hierarchy_columns_leaves_the_hierarchy_alone(): void
    {
        $account = $this->placedAccount('700');

        $this->importWith("رقم الحساب,اسم الحساب\n700,حساب محدث\n");

        $account->refresh();
        $this->assertSame('حساب محدث', $account->account_name, 'the file did not apply at all');
        $this->assertSame($this->company->id, $account->classification_id);
        $this->assertSame($this->branch->id, $account->entity_id);
        $this->assertSame($this->depot->id, $account->distribution_place_id);
    }

    // ---- helpers -----------------------------------------------------------

    private function placedAccount(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->depot->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function bareAccount(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => 'standard'])->saveQuietly();

        return $account->fresh();
    }

    /** @param list<list<string>> $rows */
    private function import(array $rows): void
    {
        $this->importWith("رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        )));
    }

    private function importWith(string $body): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'clear-');
        file_put_contents($path, $body);

        $batch = app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];

        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            $permissions = app(PlatformPermissionService::class);
            foreach ([
                PlatformPermissionService::ACCOUNTS_IMPORT,
                // Notes are deliberately absent: `starlink-accounts.notes.update`
                // is role-granted to admins rather than EXPLICIT_ONLY, so
                // bootstrapping it here would refuse.
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            ] as $key) {
                $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
            }
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
