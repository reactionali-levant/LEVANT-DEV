<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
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
 * A retired Distribution Place is not a candidate for anything.
 *
 * The estate's duplicate Places were consolidated: one canonical row per name
 * kept active and linked to every branch that used it, the rest soft-retired
 * with `is_active = 0` and their assignments deactivated. The Preview should
 * have got dramatically better. It got worse — ambiguity rose from 1,629 to
 * 2,301 on the same workbook.
 *
 * The reason is that the resolver counted the retired rows. Activity was
 * checked **after** ambiguity had already been decided, as a guard on the
 * single winner, so a name with one canonical row and four retired ones still
 * looked like five candidates. Consolidation then made it worse rather than
 * better: before it, a branch reached only its own row and narrowing resolved
 * cleanly; afterwards a branch reached the canonical row *and* its own retired
 * row, so exactly the rows the cleanup was meant to fix became ambiguous.
 *
 * The contract this suite holds: an inactive Place is never a candidate, at any
 * stage, through any route — name matching, Classification scoping, Entity
 * narrowing, or the legacy origin fallback. Nothing is resurrected or inferred
 * from a retired record.
 */
final class SmartImportInactivePlaceTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Entity $first;

    private Entity $second;

    private Entity $third;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->first = $this->entity('الفرع الأول');
        $this->second = $this->entity('الفرع الثاني');
        $this->third = $this->entity('الفرع الثالث');
    }

    /**
     * a — the production shape, after consolidation.
     *
     * One canonical Place linked to all three branches; the two per-branch
     * originals retired. A row naming the depot under the second branch must
     * resolve the canonical row.
     */
    public function test_a_a_consolidated_estate_resolves_the_canonical_place(): void
    {
        $canonical = $this->place($this->first, 'المركزية');
        $retiredSecond = $this->place($this->second, 'المركزية');
        $retiredThird = $this->place($this->third, 'المركزية');

        // What the consolidation did: link every branch to the survivor…
        $this->link($this->second, $canonical);
        $this->link($this->third, $canonical);
        // …and retire the duplicates.
        $this->retire($retiredSecond);
        $this->retire($retiredThird);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(
            0,
            $batch->summary['blocked'],
            'retired duplicates were counted as candidates: '.json_encode($batch->summary['blocked_by'], JSON_UNESCAPED_UNICODE),
        );

        $this->apply($batch);

        $this->assertSame($canonical->id, $account->refresh()->distribution_place_id);

        // The retired rows are untouched — this importer never resurrects or
        // deletes master data.
        $this->assertFalse((bool) DistributionPlace::query()->find($retiredSecond->id)->is_active);
        $this->assertSame(3, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    /** b — two genuinely ACTIVE candidates the branch reaches: still ambiguous. */
    public function test_b_two_active_reachable_places_remain_ambiguous(): void
    {
        $one = $this->place($this->first, 'المركزية');
        $two = $this->place($this->second, 'المركزية');
        $this->link($this->second, $one);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(HierarchyResolution::AMBIGUOUS, $batch->summary['blocked_by']);

        $this->apply($batch);
        $this->assertNull($account->refresh()->distribution_place_id, 'a candidate was guessed');
        $this->assertNotNull(DistributionPlace::query()->find($two->id));
    }

    /** c — an inactive assignment creates no reachability. */
    public function test_c_an_inactive_assignment_does_not_reach_a_place(): void
    {
        $reachable = $this->place($this->first, 'المركزية');
        $this->link($this->second, $reachable);

        // Active Place, but the only link to the row's branch is switched off.
        $unreachable = $this->place($this->third, 'المركزية');
        $this->link($this->second, $unreachable);
        $this->deactivateLink($this->second, $unreachable);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(
            0,
            $batch->summary['blocked'],
            'an inactive assignment made a second candidate reachable',
        );

        $this->apply($batch);
        $this->assertSame($reachable->id, $account->refresh()->distribution_place_id);
    }

    /** d — the legacy origin fallback only counts while the Place is active. */
    public function test_d_a_legacy_origin_does_not_revive_an_inactive_place(): void
    {
        $active = $this->place($this->first, 'المركزية');
        // Origin IS the row's branch — the strongest legacy claim there is —
        // but the row is retired, so it must not be selected.
        $retired = $this->place($this->second, 'المركزية');
        $this->retire($retired);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $resolved = $account->refresh()->distribution_place_id;
        $this->assertNotSame($retired->id, $resolved, 'a retired Place was resolved through its legacy origin');
        $this->assertSame($active->id, $resolved);
    }

    /**
     * The other route a retired row can enter the maps.
     *
     * Places are loaded by name, by public code, **and by the ids the matched
     * accounts point at**. That last limb is context rather than candidacy, so
     * a retired Place an account still references must not become a candidate
     * just because its name matches the file.
     */
    public function test_a_retired_place_an_account_still_points_at_is_not_a_candidate(): void
    {
        $canonical = $this->place($this->first, 'المركزية');
        $retired = $this->place($this->second, 'المركزية');
        $this->link($this->second, $canonical);
        $this->retire($retired);

        // An account the consolidation did not repoint.
        $account = $this->account('700');
        $account->forceFill([
            'classification_id' => $this->company->id,
            'entity_id' => $this->second->id,
            'distribution_place_id' => $retired->id,
        ])->saveQuietly();

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $this->assertSame($canonical->id, $account->refresh()->distribution_place_id);
    }

    /**
     * A name whose every match is retired is reported, not re-created.
     *
     * The distinction the map keeps retired rows for. "Retired" and "unknown"
     * need different answers: `places_parent_name_unique (entity_id,
     * name_normalized)` counts retired rows, so proposing to create this name
     * under the same branch would be an insert the database refuses — the row
     * would fail at apply time having previewed as a clean creation.
     */
    public function test_a_name_whose_only_match_is_retired_blocks_rather_than_proposing(): void
    {
        $retired = $this->place($this->second, 'المركزية');
        $this->retire($retired);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::INACTIVE_HIERARCHY,
            $batch->summary['blocked_by'],
        );
        $this->assertSame([], $batch->summary['hierarchy_plan']['distribution_places'], 'a colliding Place was planned');

        $this->apply($batch);

        $this->assertNull($account->refresh()->distribution_place_id);
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertFalse((bool) DistributionPlace::query()->find($retired->id)->is_active, 'the place was reactivated');
    }

    /** e — Preview and Apply agree on every shape above. */
    public function test_e_preview_and_apply_agree_on_every_shape(): void
    {
        $shapes = [
            'consolidated' => false,
            'two active reachable' => true,
        ];

        foreach ($shapes as $label => $expectBlocked) {
            StarlinkAccount::query()->forceDelete();
            EntityDistributionPlaceAssignment::query()->forceDelete();
            DistributionPlace::query()->forceDelete();

            $canonical = $this->place($this->first, 'المركزية');
            $other = $this->place($this->second, 'المركزية');
            $this->link($this->second, $canonical);

            if ($label === 'consolidated') {
                $this->retire($other);
            }

            $this->account('700');

            $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
            $previewBlocked = $batch->summary['blocked'] === 1;

            $result = app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
            $applyBlocked = $result['accounts']['blocked'] === 1;

            $this->assertSame($expectBlocked, $previewBlocked, "[{$label}] preview verdict");
            $this->assertSame($previewBlocked, $applyBlocked, "[{$label}] preview and apply disagree");
        }
    }

    // ---- helpers -----------------------------------------------------------

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->company->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function link(Entity $entity, DistributionPlace $place): void
    {
        $assignment = EntityDistributionPlaceAssignment::query()->firstOrNew([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);
        $assignment->forceFill(['is_active' => true])->save();
    }

    private function deactivateLink(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);
    }

    /** Exactly what the consolidation did: soft-retire the row and its links. */
    private function retire(DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);

        $place->forceFill(['is_active' => false])->save();
    }

    private function account(string $number): StarlinkAccount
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

        $path = (string) tempnam(sys_get_temp_dir(), 'inactive-place-');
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
