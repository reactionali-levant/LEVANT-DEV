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
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * One Distribution Place, many branches.
 *
 * ## The model this defends
 *
 * `distribution_places.entity_id` is where a Place was first created. It is not
 * ownership. The live relationship is `entity_distribution_place_assignments`,
 * which is what `HierarchyValidator` reads on every manual write and what the
 * intake router reads on every request.
 *
 * The importer used to resolve a Place *inside one Entity*, so a workbook naming
 * المركزية for fifty branches of one company planned fifty Places. Fifty
 * identical-looking records, fifty public codes, and afterwards no way to say
 * which one the requests were filed against — a data problem that no later
 * cleanup can undo, because the accounts are already spread across them.
 *
 * The rule now is: a Place is identified by **(Classification, normalised name)**,
 * created once, and shared by links. These tests hold both halves — one company's
 * fifty branches share one record, and two companies with the same Place name
 * keep two.
 */
final class SmartImportSharedPlaceTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
    }

    // ---- the fifty-branch case ------------------------------------------------

    public function test_one_place_named_by_fifty_branches_is_created_once_and_linked_fifty_times(): void
    {
        $actor = $this->manager();
        foreach (range(1, 50) as $index) {
            $this->entity('جهة '.$index);
        }

        $rows = [];
        foreach (range(1, 50) as $index) {
            $rows[] = [(string) (1000 + $index), 'شركة الشام', 'جهة '.$index, 'المركزية'];
        }

        $batch = $this->preview($actor, $rows);

        // The preview says it too: one Place, fifty links — not fifty Places.
        $places = $batch->summary['hierarchy_plan']['distribution_places'];
        $this->assertCount(1, $places);
        $this->assertSame(50, $places[0]['entity_count']);

        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertSame(50, EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', DistributionPlace::query()->where('name', 'المركزية')->value('id'))
            ->where('is_active', true)
            ->count());

        // And every account points at the one record.
        $placeId = (int) DistributionPlace::query()->where('name', 'المركزية')->value('id');
        $this->assertSame(50, StarlinkAccount::query()->where('distribution_place_id', $placeId)->count());
    }

    public function test_two_classifications_keep_two_places_with_the_same_name(): void
    {
        // The control for the test above. Collapsing on name alone would put one
        // company's accounts in another company's location, which is the failure
        // the per-Classification key exists to prevent.
        $actor = $this->manager();
        $other = Classification::create(['name' => 'شركة الفرات']);
        $this->entity('جهة الشام');
        $this->entity('جهة الفرات', $other);

        $batch = $this->preview($actor, [
            ['1001', 'شركة الشام', 'جهة الشام', 'المركزية'],
            ['1002', 'شركة الفرات', 'جهة الفرات', 'المركزية'],
        ]);
        $this->apply($actor, $batch);

        $this->assertSame(2, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    // ---- reuse rather than duplication ----------------------------------------

    public function test_an_existing_place_is_reused_and_the_new_branch_is_linked(): void
    {
        $actor = $this->manager();
        $first = $this->entity('الجهة الأولى');
        $second = $this->entity('الجهة الثانية');
        $place = $this->place('المركزية', $first);
        $this->link($first, $place);

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الثانية', 'المركزية']]);
        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertTrue($this->linked($second, $place), 'the second branch was not linked to the shared place');
        $this->assertSame(
            (int) $place->id,
            (int) StarlinkAccount::query()->where('account_number', '1001')->value('distribution_place_id'),
        );
    }

    public function test_a_link_that_already_exists_is_left_alone(): void
    {
        $actor = $this->manager();
        $entity = $this->entity('الجهة الأولى');
        $place = $this->place('المركزية', $entity);
        $this->link($entity, $place);

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الأولى', 'المركزية']]);

        // Nothing to create and nothing to link: the plan is empty.
        $this->assertSame(0, $batch->summary['hierarchy_plan']['assignments']);
        $this->assertCount(0, $batch->summary['hierarchy_plan']['distribution_places']);

        $this->apply($actor, $batch);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()->count());
    }

    public function test_ownership_comes_from_the_assignment_and_not_from_the_origin_column(): void
    {
        /*
         * The sabotage target.
         *
         * The Place was created under `الجهة الأولى` and is *only* linked to
         * `الجهة الثانية`. An implementation reading `distribution_places.entity_id`
         * as ownership sees a Place belonging to a branch the row never mentions,
         * concludes there is nothing to reuse, and creates a second copy.
         */
        $actor = $this->manager();
        $origin = $this->entity('الجهة الأولى');
        $user = $this->entity('الجهة الثانية');
        $place = $this->place('المركزية', $origin);
        $this->link($user, $place);
        // The origin branch stopped using it. The column still says the Place
        // is theirs; the assignments say otherwise, and the assignments are
        // what the estate actually routes on.
        $this->unlink($origin, $place);

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الثانية', 'المركزية']]);
        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertSame(
            (int) $place->id,
            (int) StarlinkAccount::query()->where('account_number', '1001')->value('distribution_place_id'),
        );
    }

    public function test_a_place_shared_from_another_classification_is_reached_through_its_link(): void
    {
        /*
         * The sabotage target, and the one the previous version of this test
         * could not see.
         *
         * The depot was created under a branch of شركة الفرات and is linked to
         * a branch of شركة الشام — two companies handing over at one location,
         * which a global place manager may record. Its `entity_id` therefore
         * points at a Classification the row never mentions.
         *
         * An implementation reading that column as ownership cannot reach the
         * Place from شركة الشام at all, concludes there is nothing to reuse,
         * and creates a second depot with the same name.
         */
        $actor = $this->manager();
        $other = Classification::create(['name' => 'شركة الفرات']);
        $origin = $this->entity('جهة الفرات', $other);
        $user = $this->entity('الجهة الأولى');
        $place = $this->place('المركزية', $origin);
        $this->link($user, $place);

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الأولى', 'المركزية']]);

        // Nothing to create: it is already reachable here.
        $this->assertCount(0, $batch->summary['hierarchy_plan']['distribution_places']);

        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertSame(
            (int) $place->id,
            (int) StarlinkAccount::query()->where('account_number', '1001')->value('distribution_place_id'),
        );
    }

    public function test_a_place_in_another_classification_with_no_link_here_is_not_borrowed(): void
    {
        // The control. Reachability is the *link*, not the name: another
        // company's depot that nothing here is linked to must not be adopted
        // by an import, or one file would silently route accounts into a
        // location its company does not use.
        $actor = $this->manager();
        $other = Classification::create(['name' => 'شركة الفرات']);
        $origin = $this->entity('جهة الفرات', $other);
        $theirs = $this->place('المركزية', $origin);
        $this->entity('الجهة الأولى');

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الأولى', 'المركزية']]);
        $this->apply($actor, $batch);

        $this->assertSame(2, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertNotSame(
            (int) $theirs->id,
            (int) StarlinkAccount::query()->where('account_number', '1001')->value('distribution_place_id'),
        );
    }

    public function test_an_account_can_move_between_branches_and_keep_the_shared_place(): void
    {
        $actor = $this->manager();
        $from = $this->entity('الجهة الأولى');
        $to = $this->entity('الجهة الثانية');
        $place = $this->place('المركزية', $from);
        $this->link($from, $place);

        $account = StarlinkAccount::createWithNumber(['account_number' => '1001']);
        $account->forceFill([
            'classification_id' => $this->company->id,
            'entity_id' => $from->id,
            'distribution_place_id' => $place->id,
            'device_type' => 'standard',
        ])->save();
        $id = (int) $account->id;

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الثانية', 'المركزية']]);
        $this->apply($actor, $batch);

        $account = $account->fresh();
        $this->assertSame($id, (int) $account->id, 'the account was recreated rather than moved');
        $this->assertSame((int) $to->id, (int) $account->entity_id);
        $this->assertSame((int) $place->id, (int) $account->distribution_place_id);
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    public function test_a_place_created_between_preview_and_apply_is_reused_not_duplicated(): void
    {
        /*
         * The apply re-resolves; it does not replay the plan.
         *
         * The preview said "create المركزية" because nothing here had one. By the
         * time the worker runs, somebody else has created it — under a branch of
         * another company, and shared it with this one, which is the arrangement
         * a global place manager may record. Its `entity_id` therefore points at
         * a Classification this row never mentions.
         *
         * Replaying the plan, or re-resolving through that column alone, creates
         * a second depot with the same name. This is the only path that reaches
         * `placeInClassification()`, so without this test that method's
         * assignment branch is never exercised.
         */
        $actor = $this->manager();
        $mine = $this->entity('الجهة الأولى');

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الأولى', 'المركزية']]);
        $this->assertCount(1, $batch->summary['hierarchy_plan']['distribution_places'], 'the plan should have proposed it');

        // Somebody else gets there first.
        $other = Classification::create(['name' => 'شركة الفرات']);
        $theirs = $this->entity('جهة الفرات', $other);
        $place = $this->place('المركزية', $theirs);
        $this->link($mine, $place);

        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertSame(
            (int) $place->id,
            (int) StarlinkAccount::query()->where('account_number', '1001')->value('distribution_place_id'),
        );
    }

    public function test_a_legacy_owned_place_named_by_three_branches_gains_links_not_copies(): void
    {
        /*
         * The production incident, replayed at its exact shape.
         *
         * B200's depot predates the sharing model: `entity_id` points at B200
         * and there are NO assignment rows at all — not even the backfilled
         * one to its own branch. The workbook then maps B200, B201 and B202
         * to that same depot name. The per-Entity importer this file's header
         * describes created one copy per branch — ~47 of them in production.
         *
         * `entity_id` is origin, never ownership: the estate must end with
         * ONE place and three links, and the preview must already say so.
         */
        $actor = $this->manager();
        $b200 = $this->entity('B200');
        $b201 = $this->entity('B201');
        $b202 = $this->entity('B202');
        $place = $this->rawLegacyPlace('ابو محمد ساجد', $b200);

        $batch = $this->preview($actor, [
            ['1001', 'شركة الشام', 'B200', 'ابو محمد ساجد'],
            ['1002', 'شركة الشام', 'B201', 'ابو محمد ساجد'],
            ['1003', 'شركة الشام', 'B202', 'ابو محمد ساجد'],
        ]);

        // No place is proposed — only the three missing links (B200's own
        // link counts too, because the raw legacy row never had one).
        $this->assertCount(0, $batch->summary['hierarchy_plan']['distribution_places']);
        $this->assertSame(3, $batch->summary['hierarchy_plan']['assignments']);

        $this->apply($actor, $batch);

        $this->assertSame(1, DistributionPlace::query()->where('name', 'ابو محمد ساجد')->count());
        foreach ([$b200, $b201, $b202] as $entity) {
            $this->assertTrue($this->linked($entity, $place), $entity->name.' was not linked to the legacy place');
        }
        foreach (['1001', '1002', '1003'] as $number) {
            $this->assertSame(
                (int) $place->id,
                (int) StarlinkAccount::query()->where('account_number', $number)->value('distribution_place_id'),
            );
        }
    }

    public function test_rerunning_the_same_workbook_creates_nothing_the_second_time(): void
    {
        // The clean re-import guarantee: once the estate matches the workbook,
        // running the same workbook again is a no-op at every level — no new
        // place, no new link, and a plan that already says "nothing to do".
        $actor = $this->manager();
        foreach (['B200', 'B201', 'B202'] as $name) {
            $this->entity($name);
        }
        $rows = [
            ['1001', 'شركة الشام', 'B200', 'ابو محمد ساجد'],
            ['1002', 'شركة الشام', 'B201', 'ابو محمد ساجد'],
            ['1003', 'شركة الشام', 'B202', 'ابو محمد ساجد'],
        ];

        $this->apply($actor, $this->preview($actor, $rows));

        $this->assertSame(1, DistributionPlace::query()->where('name', 'ابو محمد ساجد')->count());
        $placeCount = DistributionPlace::query()->count();
        $linkCount = EntityDistributionPlaceAssignment::query()->count();

        $second = $this->preview($actor, $rows);
        $this->assertCount(0, $second->summary['hierarchy_plan']['distribution_places']);
        $this->assertSame(0, $second->summary['hierarchy_plan']['assignments']);

        $this->apply($actor, $second);

        $this->assertSame($placeCount, DistributionPlace::query()->count());
        $this->assertSame($linkCount, EntityDistributionPlaceAssignment::query()->count());
        $this->assertSame(1, DistributionPlace::query()->where('name', 'ابو محمد ساجد')->count());
    }

    public function test_a_retired_link_is_brought_back_rather_than_duplicated(): void
    {
        // The pair is unique, and a relationship returning is the same
        // relationship. A second row would let one be active and the other not,
        // with no reader able to say which is true.
        $actor = $this->manager();
        $entity = $this->entity('الجهة الأولى');
        $place = $this->place('المركزية', $entity);
        $assignment = $this->link($entity, $place);
        $assignment->forceFill(['is_active' => false])->save();

        $batch = $this->preview($actor, [['1001', 'شركة الشام', 'الجهة الأولى', 'المركزية']]);
        $this->apply($actor, $batch);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()->count());
        $this->assertTrue($this->linked($entity, $place));
    }

    // ---- helpers ---------------------------------------------------------------

    private function entity(string $name, ?Classification $classification = null): Entity
    {
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => ($classification ?? $this->company)->id,
            'name' => $name,
        ])->save();

        return $entity->fresh();
    }

    private function place(string $name, Entity $origin): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $origin->id, 'name' => $name])->save();

        return $place->fresh();
    }

    /**
     * A row from before the sharing model existed: `entity_id` set, zero
     * assignment rows. `booted()` backfills a link on create, so the true
     * pre-sharing shape has to be restored by hand.
     */
    private function rawLegacyPlace(string $name, Entity $origin): DistributionPlace
    {
        $place = $this->place($name, $origin);
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $place->id)
            ->delete();

        return $place;
    }

    /**
     * Link, or reactivate the link `DistributionPlace::booted()` already made.
     *
     * Creating a Place gives it an active link to the Entity it was created
     * under, so a second insert for the same pair hits the unique index. Same
     * rule the importer and the admin service both apply.
     */
    private function link(Entity $entity, DistributionPlace $place): EntityDistributionPlaceAssignment
    {
        $assignment = EntityDistributionPlaceAssignment::query()->firstOrNew([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);
        $assignment->forceFill(['is_active' => true])->save();

        return $assignment->fresh();
    }

    private function unlink(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);
    }

    private function linked(Entity $entity, DistributionPlace $place): bool
    {
        return EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->where('is_active', true)
            ->exists();
    }

    /** @param list<list<string>> $rows */
    private function preview(User $actor, array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'shared-place-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /** @return array<string,mixed> */
    private function apply(User $actor, AccountImportBatch $batch): array
    {
        return app(SmartImportApplyService::class)->apply($actor, $batch->reference);
    }

    /** Somebody who may import and may create the hierarchy an import needs. */
    private function manager(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $permissions = app(PlatformPermissionService::class);
        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $key) {
            $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
        }

        return $user->fresh();
    }
}
