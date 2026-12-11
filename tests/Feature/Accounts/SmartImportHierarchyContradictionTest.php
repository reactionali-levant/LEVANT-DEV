<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A row that says two incompatible things is refused, not reconciled.
 *
 * The workbook is the source of truth, and a source of truth is allowed to be
 * wrong. `Classification = blank, Entity = "الفرع الثاني"` states both "this
 * account has no company" and "this account is in that branch", and no database
 * row can be both. There are three ways to handle that and only one is honest:
 *
 *  * infer the Classification from the Entity — forbidden, and has been since
 *    the beginning: a parent guessed from a child's name is an access-control
 *    boundary nobody decided;
 *  * clear the Classification and silently drop the Entity — what this importer
 *    did until now, and the reason it is being changed: it discards an explicit
 *    instruction without telling anybody;
 *  * refuse the row and say so.
 *
 * The third. A blocked row is visible, costs one cell to fix, and leaves the
 * account exactly as it was.
 *
 * ## Blocking is not the same as being incomplete
 *
 * An incomplete hierarchy is still fine — an account with a Classification and
 * no Entity is a real thing the schema permits, and `SmartImportHierarchyClearTest`
 * holds that. What is refused here is specifically a **contradiction**: an
 * explicit blank parent underneath an explicit named child.
 */
final class SmartImportHierarchyContradictionTest extends TestCase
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

    // ---- E: blank Classification under a named Entity -----------------------

    public function test_case_e_a_blank_classification_under_a_named_entity_blocks_the_row(): void
    {
        $account = $this->placedAccount('700');

        $batch = $this->preview([['700', '', 'الفرع الأول', '']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::CONTRADICTORY_HIERARCHY,
            $batch->summary['blocked_by'],
        );

        $this->apply($batch);

        // Untouched. A refusal must not be a partial write.
        $account->refresh();
        $this->assertSame($this->company->id, $account->classification_id);
        $this->assertSame($this->branch->id, $account->entity_id);
        $this->assertSame($this->depot->id, $account->distribution_place_id);
    }

    public function test_case_e_holds_even_when_the_entity_does_not_exist_yet(): void
    {
        $this->placedAccount('700');

        $batch = $this->preview([['700', '', 'فرع جديد', '']]);

        $this->assertSame(1, $batch->summary['blocked']);

        $this->apply($batch);

        $this->assertSame(0, Entity::query()->where('name', 'فرع جديد')->count(), 'an Entity was created for a blocked row');
    }

    // ---- F: blank Entity under a named Place --------------------------------

    public function test_case_f_a_blank_entity_under_a_named_place_blocks_the_row(): void
    {
        $account = $this->placedAccount('700');

        $batch = $this->preview([['700', 'شركة الشام', '', 'مركز جديد']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::CONTRADICTORY_HIERARCHY,
            $batch->summary['blocked_by'],
        );

        $this->apply($batch);

        $account->refresh();
        $this->assertSame($this->branch->id, $account->entity_id);
        $this->assertSame(0, DistributionPlace::query()->where('name', 'مركز جديد')->count());
    }

    /**
     * A shared Place does not soften the rule.
     *
     * A Place may serve many Entities, which is exactly why a Place cannot say
     * which Entity a row means. Sharing makes the inference less safe, not more.
     */
    public function test_case_f_holds_for_a_shared_place(): void
    {
        $second = new Entity;
        $second->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الثاني'])->save();
        $this->placedAccount('700');
        $this->placedAccount('800');

        $batch = $this->preview([
            ['700', 'شركة الشام', '', 'مشترك'],
            ['800', 'شركة الشام', '', 'مشترك'],
        ]);

        $this->assertSame(2, $batch->summary['blocked']);

        $this->apply($batch);

        $this->assertSame(0, DistributionPlace::query()->where('name', 'مشترك')->count());
    }

    // ---- D: two explicit values that CAN both be true ----------------------

    /**
     * A repeated Entity name in another Classification is a move, not a clash.
     *
     * Worth pinning next to the contradictions, because it looks like one and
     * is not. `الفرع الأول` exists under شركة الشام; naming it under شركة الفرات
     * asks for a branch of that name in the other company. Entity names are
     * unique per Classification, not globally, so both can exist and the row is
     * an ordinary explicit move.
     *
     * The genuinely incompatible explicit pairs — an ambiguous name, a Place
     * whose public code belongs to another Entity, a name outside the actor's
     * scope — were already refused before this change and stay refused;
     * `SmartImportHierarchyResolutionTest` holds AMBIGUOUS, CODE_NAME_CONFLICT,
     * PLACE_SCOPE and CLASSIFICATION_SCOPE.
     */
    public function test_an_entity_name_reused_in_another_classification_is_a_move_not_a_contradiction(): void
    {
        $account = $this->placedAccount('700');

        $batch = $this->preview([['700', 'شركة الفرات', 'الفرع الأول', '']]);

        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $account->refresh();
        $this->assertSame($this->other->id, $account->classification_id);

        // A NEW Entity under شركة الفرات — the original is untouched.
        $moved = Entity::query()->find($account->entity_id);
        $this->assertNotNull($moved);
        $this->assertSame($this->other->id, (int) $moved->classification_id);
        $this->assertNotSame($this->branch->id, $account->entity_id, 'the account was filed under another company\'s branch');

        // The Place could not come along and was cleared, not carried.
        $this->assertNull($account->distribution_place_id);
    }

    // ---- the blocking must be row-scoped ------------------------------------

    public function test_a_contradictory_row_does_not_stop_its_neighbours(): void
    {
        $bad = $this->placedAccount('700');
        $good = $this->placedAccount('800');

        $batch = $this->preview([
            ['700', '', 'الفرع الأول', ''],
            ['800', 'شركة الشام', 'الفرع الأول', 'المركزية'],
            ['900', 'شركة الشام', 'الفرع الأول', 'المركزية'],
        ]);

        $this->assertSame(1, $batch->summary['blocked']);

        $this->apply($batch);

        // The contradictory row is untouched…
        $this->assertSame($this->company->id, $bad->refresh()->classification_id);

        // …its valid neighbour still applied…
        $this->assertSame($this->depot->id, $good->refresh()->distribution_place_id);

        // …and the new account in the same file was still created.
        $this->assertNotNull(StarlinkAccount::query()->where('account_number', '900')->first());
    }

    // ---- the control: absence is still not a contradiction ------------------

    /**
     * A file with no Classification column names an Entity and is NOT blocked.
     *
     * The control for this whole suite, and the reason the presence signal
     * exists. A CSV that never mentions التصنيف is not asserting the account has
     * none — it is silent, so the Entity resolves under whatever the account
     * already has. Without this, "blank parent + named child blocks" would
     * become "any file that omits a column blocks", and the narrower formats
     * would stop importing entirely.
     */
    public function test_an_absent_classification_column_is_not_a_contradiction(): void
    {
        $second = new Entity;
        $second->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الثاني'])->save();
        $account = $this->placedAccount('700');

        $path = (string) tempnam(sys_get_temp_dir(), 'absent-');
        file_put_contents($path, "رقم الحساب,الجهة\n700,الفرع الثاني\n");

        $batch = app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];

        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);

        $account->refresh();
        $this->assertSame($this->company->id, $account->classification_id, 'a silent column cleared the Classification');
        $this->assertSame($second->id, $account->entity_id, 'the named Entity did not apply');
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

    /** @param list<list<string>> $rows */
    private function preview(array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        $path = (string) tempnam(sys_get_temp_dir(), 'contradiction-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function apply(AccountImportBatch $batch): void
    {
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
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            ] as $key) {
                $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
            }
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
