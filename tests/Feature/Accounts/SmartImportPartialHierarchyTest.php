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
 * An absent column is silence. A blank cell is an instruction.
 *
 * This suite used to assert that a blank parent cell meant "the file did not
 * repeat what the estate already knows", so a row naming only an Entity
 * resolved it under the account's existing Classification. That reading is
 * gone: the workbook is the source of truth for the columns it carries, so a
 * present-and-blank cell says the value is empty.
 *
 * What survives — and is what this file is now about — is the other half of
 * that rule. A file with **no column** for a level says nothing about it, and
 * silence must not clear an estate. A CSV of payment dates that never mentions
 * التصنيف is not asserting that five thousand accounts have no company.
 *
 * ## Where the refusals live
 *
 * A blank parent cell under a NAMED child is a contradiction and blocks the
 * row; `SmartImportHierarchyContradictionTest` holds all of those shapes. One
 * assertion is kept here to mark the boundary between the two files.
 *
 * ## What did NOT change
 *
 * A parent is still **never inferred from a child's name**. That rule was
 * load-bearing before and is load-bearing now: an invented Entity is an
 * access-control boundary nobody decided. It is asserted below against files
 * that omit the parent column, which is the only shape that still reaches it.
 */
final class SmartImportPartialHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $depot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الأول'])->save();
        $this->depot = new DistributionPlace;
        $this->depot->forceFill(['entity_id' => $this->branch->id, 'name' => 'المركزية'])->save();
    }

    // ---- a blank parent cell under a named child is a contradiction ---------

    /**
     * The four shapes this file used to hold are now refusals, and they are
     * proven in `SmartImportHierarchyContradictionTest` rather than here.
     *
     * They were: a named Entity under a blank Classification, the same when the
     * Entity did not exist yet, a named Place under a blank Entity, and a shared
     * Place named by two rows that both left the Entity blank. All four ended
     * with the child silently dropped, which is what changed — the workbook
     * states the child explicitly, so discarding it is discarding an
     * instruction. They block now.
     *
     * One assertion is kept here to hold the boundary between the two files: the
     * shapes above are refusals, and everything below this line is about the
     * case that is NOT one — a file with no column for that level at all.
     */
    public function test_a_named_child_under_an_emptied_parent_cell_is_refused_here_too(): void
    {
        $account = $this->account('700');

        $batch = $this->preview([['700', '', 'الفرع الأول', '']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::CONTRADICTORY_HIERARCHY,
            $batch->summary['blocked_by'],
        );

        $this->apply($batch);

        // Untouched, which is the half that matters: a refusal is not a clear.
        $account = $account->fresh();
        $this->assertSame((int) $this->company->id, (int) $account->classification_id);
        $this->assertSame((int) $this->branch->id, (int) $account->entity_id);
    }

    // ---- an ABSENT column is silence, and silence preserves -----------------

    /**
     * WAS: a blank Classification cell let the named Entity resolve under the
     * account's own Classification.
     * NOW: only an absent Classification COLUMN does. The blank cell is an
     * instruction and contradicts the Entity; the missing column is silence.
     */
    public function test_a_named_entity_resolves_under_the_accounts_classification_when_the_column_is_absent(): void
    {
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الثاني'])->save();
        $account = $this->account('700');

        $batch = $this->previewWithout(['رقم الحساب,الجهة', '700,الفرع الثاني']);

        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame((int) $this->company->id, (int) $account->classification_id);
        $this->assertSame((int) $other->id, (int) $account->entity_id);
    }

    /** The same for a Place: no Place column, so the account keeps the one it has. */
    public function test_an_absent_place_column_leaves_the_place_alone(): void
    {
        $account = $this->account('700');

        $batch = $this->previewWithout(['رقم الحساب,اسم الحساب', '700,اسم محدث']);

        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame('اسم محدث', $account->account_name);
        $this->assertSame((int) $this->depot->id, (int) $account->distribution_place_id);
    }

    /**
     * WAS: every blank preserved the hierarchy the account had.
     * NOW: every blank clears it. The headline reversal.
     */
    public function test_every_blank_clears_the_hierarchy_the_account_has(): void
    {
        $account = $this->account('700');

        $batch = $this->preview([['700', '', '', '']]);
        $this->assertArrayHasKey(
            HierarchyResolution::WARN_CLEARED_BY_BLANK,
            $batch->summary['warned_by'],
            'the clear was not reported to the operator',
        );

        $this->apply($batch);

        $account = $account->fresh();
        $this->assertNull($account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    // ---- the optional Place keeps the absent/blank distinction (2026-11) ----
    //
    // Making the Place optional on the account forms changed nothing here, and
    // these hold that on purpose (team lead, 2026-11-13): an absent column
    // keeps, a present blank cell clears, clearing a parent clears what hangs
    // under it, and a named child under an explicitly blank parent is refused.

    /** A blank Place cell clears the Place only; the account stays filed at its Entity. */
    public function test_a_blank_place_cell_clears_only_the_place_and_keeps_the_entity(): void
    {
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الأول', '']]);
        $this->assertSame(0, $batch->summary['blocked']);
        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame((int) $this->company->id, (int) $account->classification_id);
        $this->assertSame((int) $this->branch->id, (int) $account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    /**
     * A blank Entity cell clears the Place under it — even when the file has
     * no Place column at all. "Absent keeps" never revives a child whose
     * parent the file just cleared.
     */
    public function test_a_blank_entity_cell_clears_the_place_under_it(): void
    {
        $account = $this->account('700');

        $this->apply($this->previewWithout(['رقم الحساب,التصنيف,الجهة', '700,شركة الشام,']));

        $account = $account->fresh();
        $this->assertSame((int) $this->company->id, (int) $account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    /** A named Place under an explicitly blank Entity is refused, and refusing is not clearing. */
    public function test_a_named_place_under_an_explicitly_blank_entity_is_refused(): void
    {
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', '', 'المركزية']]);
        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(HierarchyResolution::CONTRADICTORY_HIERARCHY, $batch->summary['blocked_by']);
        $this->apply($batch);

        $this->assertSame((int) $this->depot->id, (int) $account->fresh()->distribution_place_id);
    }

    public function test_explicit_values_win_and_move_the_account(): void
    {
        $elsewhere = Classification::create(['name' => 'شركة الفرات']);
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الفرات', 'فرع الفرات', 'مركز الفرات']]);
        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame((int) $elsewhere->id, (int) $account->classification_id);
        $this->assertSame('فرع الفرات', Entity::query()->find($account->entity_id)?->name);
        $this->assertSame('مركز الفرات', DistributionPlace::query()->find($account->distribution_place_id)?->name);
    }

    // ---- but a parent is never invented ----------------------------------------

    /**
     * A file with no Entity column names a Place, and no Entity is invented.
     *
     * The row shape that used to reach this was a blank Entity CELL; that is a
     * contradiction now and blocks. What still reaches it is a file with no
     * Entity column at all — silence about the level, with a Place named under
     * it. The Place is reported and not written, because the same Place name may
     * serve several branches and guessing one would file the account into a
     * branch nobody chose.
     */
    public function test_a_parent_is_never_inferred_from_a_child_name(): void
    {
        $account = $this->bareAccount('700');

        $batch = $this->previewWithout(['رقم الحساب,مكان التوزيع', '700,مكان بلا جهة']);

        $this->assertSame(0, $batch->summary['blocked'], 'an ordinary row was refused');
        $this->assertArrayHasKey(
            HierarchyResolution::WARN_PLACE_NEEDS_ENTITY,
            $batch->summary['warned_by'],
        );

        $this->apply($batch);

        $account = $account->fresh();
        $this->assertNull($account->entity_id, 'an entity was invented from a place name');
        $this->assertNull($account->distribution_place_id);
        $this->assertSame(0, DistributionPlace::query()->where('name', 'مكان بلا جهة')->count());
    }

    public function test_an_entity_with_no_classification_anywhere_is_reported_not_invented(): void
    {
        $account = $this->bareAccount('700');

        $batch = $this->previewWithout(['رقم الحساب,الجهة', '700,جهة بلا تصنيف']);

        $this->assertSame(0, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::WARN_ENTITY_NEEDS_CLASSIFICATION,
            $batch->summary['warned_by'],
        );

        $this->apply($batch);

        $this->assertNull($account->fresh()->entity_id);
        $this->assertSame(0, Entity::query()->where('name', 'جهة بلا تصنيف')->count());
    }

    /**
     * Incompleteness is still not a refusal — only contradiction is.
     *
     * The control over everything above. An account with a Classification and no
     * Entity, or with none of the three, is a real thing the schema permits and
     * the importer must keep writing. Without this, "block the contradictory
     * shapes" could quietly become "block anything that is not a full
     * hierarchy", which is the wall of errors the consolidation removed.
     */
    public function test_an_incomplete_hierarchy_never_blocks_a_row_on_completeness(): void
    {
        $this->bareAccount('700');
        $this->account('800');

        $batch = $this->preview([
            ['700', 'شركة الشام', '', ''],
            ['800', '', '', ''],
            ['900', 'شركة الشام', 'الفرع الأول', ''],
        ]);

        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));
        $this->assertSame(3, $batch->summary['valid']);

        $this->apply($batch);

        $this->assertNotNull(StarlinkAccount::query()->where('account_number', '900')->first());
    }

    // ---- helpers ---------------------------------------------------------------

    private function account(string $number, ?Entity $entity = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->company->id,
            'entity_id' => ($entity ?? $this->branch)->id,
            'distribution_place_id' => $entity === null ? $this->depot->id : null,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** An account with no hierarchy at all — spare stock nobody has placed. */
    private function bareAccount(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => 'standard'])->saveQuietly();

        return $account->fresh();
    }

    /** @param list<list<string>> $rows */
    private function preview(array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        $path = (string) tempnam(sys_get_temp_dir(), 'partial-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /**
     * A file whose header names only some of the hierarchy columns.
     *
     * The point of the suite: the reader reports which columns existed, and a
     * level with no column is left alone rather than cleared.
     */
    /** @param  list<string>  $lines  header first, then one line per row */
    private function previewWithout(array $lines): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'absent-');
        file_put_contents($path, implode('
', $lines).'
');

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
