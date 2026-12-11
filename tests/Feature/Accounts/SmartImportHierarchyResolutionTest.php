<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolutionService;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Exact, parent-first hierarchy resolution — the security core of Smart Import.
 *
 * Everything else in the subsystem trusts this to answer one question honestly:
 * may THIS actor use THIS hierarchy? So it is tested before anything is built on
 * top of it.
 *
 * Three properties carry the weight:
 *
 *  - Exact only. No fuzzy match, no partial match, no "closest" candidate. Two
 *    records colliding on a normalised name under one parent block the row
 *    rather than being picked between.
 *  - Parent-first. The same entity name under another classification is a
 *    different entity and is never consulted; same for a place under another
 *    entity. This is what stops an import writing into somebody else's branch.
 *  - A public code is a lookup hint, never authority. Resolving by code still
 *    checks the place's parents and the actor's scope afterwards.
 */
final class SmartImportHierarchyResolutionTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $theirs;

    private Entity $myEntity;

    private Entity $sameNameElsewhere;

    private DistributionPlace $myPlace;

    private DistributionPlace $foreignPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->theirs = Classification::create(['name' => 'شركة الفرات']);

        $this->myEntity = $this->entity($this->mine, 'المدير محمد');
        // Deliberately the SAME entity name under the other classification.
        $this->sameNameElsewhere = $this->entity($this->theirs, 'المدير محمد');

        $this->myPlace = $this->place($this->myEntity, 'مدرسة الزهور');
        $this->foreignPlace = $this->place($this->sameNameElsewhere, 'مركز الفرات');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
        $this->foreignPlace = $this->foreignPlace->fresh();
    }

    // -- fully resolved --------------------------------------------------------

    public function test_a_complete_existing_hierarchy_resolves(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
        $this->assertSame($this->mine->id, $r->classificationId);
        $this->assertSame($this->myEntity->id, $r->entityId);
        $this->assertSame($this->myPlace->id, $r->placeId);
    }

    public function test_names_are_matched_through_the_canonical_normalizer(): void
    {
        // Extra whitespace and different Unicode composition must still match,
        // because that is what the hierarchy pages consider the same name.
        $r = $this->resolveRow($this->admin(), [
            'classification' => "  شركة   الشام \n",
            'entity' => ' المدير محمد ',
            'distribution_place' => 'مدرسة  الزهور',
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
        $this->assertSame($this->myPlace->id, $r->placeId);
    }

    public function test_a_row_with_no_place_resolves_without_one(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
        ]);

        $this->assertTrue($r->isFullyResolved());
        $this->assertNull($r->placeId);
    }

    // -- parent-first ----------------------------------------------------------

    public function test_the_same_entity_name_under_another_classification_is_not_a_match(): void
    {
        // Both classifications have an entity called المدير محمد.
        //
        // Asserting only "it found MY entity" is not enough: my fixture happens
        // to have the lower id, so a resolver that ignored the parent entirely
        // and took the first candidate would still pass. The load-bearing
        // assertion is that the entity it returned actually BELONGS to the
        // classification it returned — which is false for any parent-ignoring
        // implementation, whatever the id ordering.
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
        ]);

        $this->assertSame($this->myEntity->id, $r->entityId);
        $this->assertNotSame($this->sameNameElsewhere->id, $r->entityId);
        $this->assertSame(
            $r->classificationId,
            (int) Entity::query()->findOrFail($r->entityId)->classification_id,
            'the resolved entity does not belong to the resolved classification',
        );
    }

    public function test_an_entity_is_resolved_under_each_classification_independently(): void
    {
        // The same name, resolved twice under different parents, must give two
        // different entities. One shared answer means the parent is being
        // ignored — and this catches it regardless of which fixture has the
        // lower id.
        $admin = $this->admin();

        $under = static fn (HierarchyResolution $r): int => (int) $r->entityId;

        $mine = $this->resolveRow($admin, ['classification' => 'شركة الشام', 'entity' => 'المدير محمد']);
        $theirs = $this->resolveRow($admin, ['classification' => 'شركة الفرات', 'entity' => 'المدير محمد']);

        $this->assertNotSame($under($mine), $under($theirs), 'both parents resolved to one entity');
        $this->assertSame($this->myEntity->id, $under($mine));
        $this->assertSame($this->sameNameElsewhere->id, $under($theirs));

        foreach ([$mine, $theirs] as $r) {
            $this->assertSame(
                $r->classificationId,
                (int) Entity::query()->findOrFail($r->entityId)->classification_id,
            );
        }
    }

    public function test_a_place_is_resolved_under_each_entity_independently(): void
    {
        // Same property one level down: the same place name under two entities
        // must not collapse to one record.
        $shared = $this->place($this->myEntity, 'مكان مشترك');
        $other = $this->place($this->sameNameElsewhere, 'مكان مشترك');
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $admin = $this->admin();
        $mine = $this->resolveRow($admin, [
            'classification' => 'شركة الشام', 'entity' => 'المدير محمد', 'distribution_place' => 'مكان مشترك',
        ]);
        $theirs = $this->resolveRow($admin, [
            'classification' => 'شركة الفرات', 'entity' => 'المدير محمد', 'distribution_place' => 'مكان مشترك',
        ]);

        $this->assertSame($shared->id, $mine->placeId);
        $this->assertSame($other->id, $theirs->placeId);
        $this->assertNotSame($mine->placeId, $theirs->placeId);

        foreach ([$mine, $theirs] as $r) {
            $this->assertSame(
                $r->entityId,
                (int) DistributionPlace::query()->findOrFail($r->placeId)->entity_id,
                'the resolved place does not belong to the resolved entity',
            );
        }
    }

    public function test_a_place_under_another_entity_is_not_a_match(): void
    {
        // مركز الفرات exists, but under the other classification's entity.
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مركز الفرات',
        ]);

        $this->assertFalse($r->isFullyResolved());
        // An admin may create, so this is a proposal — crucially NOT a match
        // against the foreign place.
        $this->assertTrue($r->needsCreation());
        $this->assertNull($r->placeId);
    }

    // -- no fuzzy matching -----------------------------------------------------

    public function test_a_partial_name_is_not_a_match(): void
    {
        foreach (['شركة', 'الشام', 'شركة الشام الكبرى', 'شركه الشام'] as $partial) {
            $r = $this->resolveRow($this->admin(), ['classification' => $partial, 'entity' => 'المدير محمد']);

            $this->assertFalse(
                $r->isFullyResolved(),
                "[{$partial}] fuzzy-matched an existing classification",
            );
        }
    }

    public function test_two_records_colliding_on_a_normalized_name_block_the_row(): void
    {
        // Forced past the parent-scoped unique index, the way a restored backup
        // or a FOREIGN_KEY_CHECKS=0 import could produce it. Picking either
        // would be inventing a boundary.
        DB::statement('DROP INDEX IF EXISTS entities_parent_name_unique');
        DB::table('entities')->insert([
            'classification_id' => $this->mine->id,
            'name' => 'المدير محمد',
            'name_normalized' => 'المدير محمد ثانٍ',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('entities')->where('name_normalized', 'المدير محمد ثانٍ')
            ->update(['name_normalized' => 'المدير محمد']);

        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
        ]);

        $this->assertSame(HierarchyResolution::AMBIGUOUS, $r->blockedReason);
    }

    // -- inactive --------------------------------------------------------------

    public function test_an_inactive_classification_blocks_the_row(): void
    {
        $this->mine->forceFill(['is_active' => false])->save();

        $this->assertSame(
            HierarchyResolution::INACTIVE_HIERARCHY,
            $this->resolveRow($this->admin(), [
                'classification' => 'شركة الشام', 'entity' => 'المدير محمد',
            ])->blockedReason,
        );
    }

    public function test_an_inactive_entity_blocks_the_row(): void
    {
        $this->myEntity->forceFill(['is_active' => false])->save();

        $this->assertSame(
            HierarchyResolution::INACTIVE_HIERARCHY,
            $this->resolveRow($this->admin(), [
                'classification' => 'شركة الشام', 'entity' => 'المدير محمد',
            ])->blockedReason,
        );
    }

    public function test_an_inactive_place_blocks_the_row_and_is_never_reactivated(): void
    {
        $this->myPlace->forceFill(['is_active' => false])->save();

        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
        ]);

        $this->assertSame(HierarchyResolution::INACTIVE_HIERARCHY, $r->blockedReason);
        $this->assertFalse((bool) $this->myPlace->fresh()->is_active, 'the place was reactivated');
    }

    // -- public code as a hint, not authority ----------------------------------

    public function test_a_valid_code_resolves_the_right_place(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place_public_code' => $this->myPlace->public_code,
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
        $this->assertSame($this->myPlace->id, $r->placeId);
    }

    public function test_a_code_and_a_name_agreeing_resolves(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
            'distribution_place_public_code' => $this->myPlace->public_code,
        ]);

        $this->assertTrue($r->isFullyResolved());
        $this->assertSame($this->myPlace->id, $r->placeId);
    }

    public function test_a_code_and_a_name_disagreeing_blocks_the_row(): void
    {
        $second = $this->place($this->myEntity, 'مدرسة النور');
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة النور',
            'distribution_place_public_code' => $this->myPlace->public_code,
        ]);

        $this->assertSame(HierarchyResolution::CODE_NAME_CONFLICT, $r->blockedReason);
        // Neither place was rewritten to satisfy the file.
        $this->assertSame('مدرسة الزهور', $this->myPlace->fresh()->name);
        $this->assertSame('مدرسة النور', $second->fresh()->name);
    }

    public function test_a_foreign_entitys_code_is_a_scope_violation_not_a_match(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place_public_code' => $this->foreignPlace->public_code,
        ]);

        $this->assertSame(HierarchyResolution::PLACE_SCOPE, $r->blockedReason);
        // The place was not moved to the entity the file claimed.
        $this->assertSame($this->sameNameElsewhere->id, $this->foreignPlace->fresh()->entity_id);
    }

    public function test_a_malformed_code_is_rejected_as_such(): void
    {
        foreach (['nope', 'ABCDE', 'ABCDE0', '7KM 4QX'] as $bad) {
            $r = $this->resolveRow($this->admin(), [
                'classification' => 'شركة الشام',
                'entity' => 'المدير محمد',
                'distribution_place_public_code' => $bad,
            ]);

            $this->assertSame(HierarchyResolution::INVALID_PUBLIC_CODE, $r->blockedReason, "[{$bad}]");
        }
    }

    public function test_a_well_formed_unassigned_code_with_a_name_proposes_the_name(): void
    {
        // The client's chosen code must never become the new place's code, so
        // this has to become a name-based proposal and nothing else.
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مكان جديد',
            'distribution_place_public_code' => 'B29RHT',
        ]);

        $this->assertTrue($r->needsCreation());
        $this->assertSame('مكان جديد', $r->proposedPlace);
        $this->assertNull($r->placeId);
    }

    public function test_a_well_formed_unassigned_code_with_no_name_blocks(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place_public_code' => 'B29RHT',
        ]);

        $this->assertSame(HierarchyResolution::PLACE_NOT_FOUND, $r->blockedReason);
    }

    public function test_a_stored_lowercase_code_does_not_resolve(): void
    {
        DB::table('distribution_places')->where('id', $this->myPlace->id)
            ->update(['public_code' => 'b29rht']);

        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place_public_code' => 'B29RHT',
        ]);

        $this->assertSame(HierarchyResolution::PLACE_NOT_FOUND, $r->blockedReason);
    }

    // -- spare stock has no destination yet -------------------------------------

    public function test_a_row_with_no_entity_resolves_to_a_classification_alone(): void
    {
        /*
         * The normal case for imported inventory. An account enters the pool
         * belonging to a Classification — which is what the allocation queue is
         * keyed on — and learns its Entity and Place when a request reserves it.
         *
         * Before this, a blank Entity blocked the row, so an operator importing
         * spare stock had to invent a destination the workflow would overwrite
         * minutes later.
         */
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => '',
            'distribution_place' => '',
        ]);

        $this->assertNull($r->blockedReason);
        $this->assertFalse($r->needsCreation());
        $this->assertSame($this->mine->id, $r->classificationId);
        $this->assertNull($r->entityId);
        $this->assertNull($r->placeId);
    }

    /**
     * This used to block, and blocking was the wrong half of a right idea.
     *
     * The idea that survives: a Place is resolved *inside* its Entity — that is
     * what stops a Place shared by two branches from implying either — so with
     * no Entity there is nothing to resolve it against, and nothing here may
     * pick one. What changed is what happens next. Refusing the row threw away
     * the account's name, serial and status along with the Place, and on a real
     * file it did that 823 times for rows that were not wrong about anything.
     *
     * So the Place is dropped, the rest of the row is applied, and the operator
     * is told. The Entity is still never guessed; that is the part that must not
     * move.
     */
    public function test_a_place_without_an_entity_drops_the_place_and_says_so(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => '',
            'distribution_place' => 'مكان ما',
        ]);

        $this->assertNull($r->blockedReason, 'the row was refused instead of reported');
        $this->assertSame($this->mine->id, $r->classificationId);
        $this->assertNull($r->entityId, 'an entity was invented from a place name');
        $this->assertNull($r->placeId);
        $this->assertNull($r->proposedPlace, 'a place was proposed with no entity to create it under');
        $this->assertContains(HierarchyResolution::WARN_PLACE_NEEDS_ENTITY, $r->warnings);
    }

    public function test_a_place_without_an_entity_is_dropped_under_a_new_classification_too(): void
    {
        /*
         * The production failure, reduced.
         *
         * A new Classification returns its proposal before the Entity block is
         * reached, so the Place was proposed with a null parent: `HierarchyPlan`
         * recorded `entity_id` and `entity_name` both null, and the apply then
         * normalised an empty string and failed the entire 5,000-row run with
         * `smart_import_unnormalisable_name` — 409, after a preview that had
         * reported every row as fine, because a creation proposal is not a
         * block.
         *
         * `جديد تماماً` must not exist for this to exercise the path; the
         * assertion below fails if the guard is moved back beside the Entity.
         */
        $r = $this->resolveRow($this->classificationManager(), [
            'classification' => 'جديد تماماً',
            'entity' => '',
            'distribution_place' => 'مكان بلا جهة',
        ]);

        $this->assertNull($r->blockedReason, 'the row was refused instead of reported');
        $this->assertSame('جديد تماماً', $r->proposedClassification);
        $this->assertNull($r->proposedPlace, 'a place was proposed with no entity to create it under');
        $this->assertContains(HierarchyResolution::WARN_PLACE_NEEDS_ENTITY, $r->warnings);
    }

    public function test_a_new_classification_with_no_entity_and_no_place_still_proposes(): void
    {
        // The control. The guard must refuse the ambiguous row above without
        // taking ordinary spare stock under a new classification with it.
        $r = $this->resolveRow($this->classificationManager(), [
            'classification' => 'جديد تماماً',
            'entity' => '',
            'distribution_place' => '',
        ]);

        $this->assertNull($r->blockedReason);
        $this->assertSame('جديد تماماً', $r->proposedClassification);
        $this->assertNull($r->proposedEntity);
        $this->assertNull($r->proposedPlace);
    }

    // -- creation proposals ----------------------------------------------------

    public function test_a_missing_place_is_proposed_under_the_resolved_entity(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مكان جديد',
        ]);

        $this->assertTrue($r->needsCreation());
        $this->assertSame($this->mine->id, $r->classificationId);
        $this->assertSame($this->myEntity->id, $r->entityId);
        $this->assertSame('مكان جديد', $r->proposedPlace);
    }

    public function test_a_missing_entity_is_proposed_under_the_resolved_classification(): void
    {
        $r = $this->resolveRow($this->admin(), [
            'classification' => 'شركة الشام',
            'entity' => 'جهة جديدة',
            'distribution_place' => 'مكان جديد',
        ]);

        $this->assertTrue($r->needsCreation());
        $this->assertSame($this->mine->id, $r->classificationId);
        $this->assertNull($r->entityId);
        $this->assertSame('جهة جديدة', $r->proposedEntity);
        $this->assertSame('مكان جديد', $r->proposedPlace);
    }

    public function test_a_missing_classification_is_proposed_only_with_the_explicit_grant(): void
    {
        // `master-data.classifications.manage` is EXPLICIT_ONLY, so even an
        // admin cannot propose a classification without it being granted. That
        // is the existing permission model and Smart Import does not soften it.
        $withoutGrant = $this->resolveRow($this->admin(), [
            'classification' => 'تصنيف جديد', 'entity' => 'جهة جديدة', 'distribution_place' => 'مكان جديد',
        ]);
        $this->assertSame(HierarchyResolution::REQUIRES_ADMIN, $withoutGrant->blockedReason);
        $this->assertFalse($withoutGrant->needsCreation());

        $r = $this->resolveRow($this->classificationManager(), [
            'classification' => 'تصنيف جديد',
            'entity' => 'جهة جديدة',
            'distribution_place' => 'مكان جديد',
        ]);

        $this->assertTrue($r->needsCreation());
        $this->assertSame('تصنيف جديد', $r->proposedClassification);
    }

    public function test_nothing_is_written_by_resolution(): void
    {
        $before = [
            DB::table('classifications')->count(),
            DB::table('entities')->count(),
            DB::table('distribution_places')->count(),
        ];

        $this->resolveRow($this->admin(), [
            'classification' => 'تصنيف جديد', 'entity' => 'جهة جديدة', 'distribution_place' => 'مكان جديد',
        ]);

        $this->assertSame($before, [
            DB::table('classifications')->count(),
            DB::table('entities')->count(),
            DB::table('distribution_places')->count(),
        ], 'resolution wrote to the database');
    }

    // -- employee: previews, cannot create -------------------------------------

    public function test_an_employee_resolves_existing_hierarchy(): void
    {
        $r = $this->resolveRow($this->employee(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
    }

    public function test_an_employee_cannot_propose_any_creation(): void
    {
        foreach ([
            'missing place' => ['classification' => 'شركة الشام', 'entity' => 'المدير محمد', 'distribution_place' => 'جديد'],
            'missing entity' => ['classification' => 'شركة الشام', 'entity' => 'جديدة', 'distribution_place' => 'جديد'],
            'missing classification' => ['classification' => 'جديد', 'entity' => 'جديدة', 'distribution_place' => 'جديد'],
        ] as $label => $row) {
            $r = $this->resolveRow($this->employee(), $row);

            $this->assertSame(HierarchyResolution::REQUIRES_ADMIN, $r->blockedReason, "[{$label}]");
            $this->assertFalse($r->needsCreation(), "[{$label}] an employee was offered a creation");
        }
    }

    public function test_an_employee_scope_reports_no_creation_capability(): void
    {
        $scope = $this->scopeFor($this->employee());

        $this->assertTrue($scope->canPreview);
        $this->assertFalse($scope->canCreateClassifications);
        $this->assertFalse($scope->canCreateEntities);
        $this->assertFalse($scope->canCreatePlaces);
        $this->assertFalse($scope->canCreateAnyHierarchy());
        $this->assertNull($scope->fixedClassificationId);
    }

    // -- supervisor: fixed classification --------------------------------------

    public function test_a_supervisors_classification_is_fixed_and_server_derived(): void
    {
        $scope = $this->scopeFor($this->supervisor());

        $this->assertSame($this->mine->id, $scope->fixedClassificationId);
        $this->assertFalse($scope->canCreateClassifications, 'a supervisor may not create a classification');
        $this->assertTrue($scope->canCreateEntities);
        $this->assertTrue($scope->canCreatePlaces);
    }

    public function test_a_supervisor_resolves_inside_its_own_classification(): void
    {
        $r = $this->resolveRow($this->supervisor(), [
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
        $this->assertSame($this->mine->id, $r->classificationId);
    }

    public function test_a_supervisor_naming_a_foreign_classification_is_a_scope_violation(): void
    {
        $r = $this->resolveRow($this->supervisor(), [
            'classification' => 'شركة الفرات',
            'entity' => 'المدير محمد',
        ]);

        $this->assertSame(HierarchyResolution::CLASSIFICATION_SCOPE, $r->blockedReason);
    }

    public function test_a_supervisor_naming_its_own_classification_is_accepted(): void
    {
        $r = $this->resolveRow($this->supervisor(), [
            'classification' => 'شركة الشام',
            'entity' => 'المدير محمد',
        ]);

        $this->assertTrue($r->isFullyResolved(), (string) $r->blockedReason);
    }

    public function test_a_supervisor_cannot_reach_a_foreign_entity_even_by_exact_name(): void
    {
        // المدير محمد exists under both classifications. A supervisor bound to
        // شركة الشام must resolve its own, never the other.
        $r = $this->resolveRow($this->supervisor(), ['entity' => 'المدير محمد']);

        $this->assertSame($this->myEntity->id, $r->entityId);
        $this->assertNotSame($this->sameNameElsewhere->id, $r->entityId);
    }

    public function test_a_supervisor_cannot_use_a_foreign_place_code(): void
    {
        $r = $this->resolveRow($this->supervisor(), [
            'entity' => 'المدير محمد',
            'distribution_place_public_code' => $this->foreignPlace->public_code,
        ]);

        $this->assertSame(HierarchyResolution::PLACE_SCOPE, $r->blockedReason);
    }

    public function test_a_supervisor_with_a_broken_assignment_is_denied_entirely(): void
    {
        $supervisor = $this->supervisor();
        UserScopeGrant::query()->where('user_id', $supervisor->id)->delete();

        $scope = $this->scopeFor($supervisor->fresh());

        $this->assertFalse($scope->canPreview);
        $this->assertFalse($scope->canApply);
        $this->assertNull($scope->fixedClassificationId);
    }

    public function test_a_supervisor_with_a_duplicate_assignment_is_denied_entirely(): void
    {
        /*
         * A *second Classification*, not the same one twice.
         *
         * This used to write the identical grant twice, which the database now
         * refuses outright — `user_scope_grant_key_unique` on
         * `(user_id, scope_key)` replaced a four-column index that could never
         * fire, because every row leaves two of those columns NULL and SQL
         * treats NULLs as distinct.
         *
         * The state the test is about is still reachable and still has to fail
         * closed: a supervisor whose grants name two different branches has a
         * contradictory assignment, and taking the first would hand them
         * authority nobody gave them, chosen by insertion order.
         */
        $supervisor = $this->supervisor();
        $other = Classification::create(['name' => 'تصنيف ثانٍ للتناقض']);
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $other->id, 'granted_at' => now(),
        ])->save();

        $this->assertFalse($this->scopeFor($supervisor->fresh())->canPreview);
    }

    // -- sender and billing ----------------------------------------------------

    public function test_a_sender_and_billing_cannot_preview_at_all(): void
    {
        foreach ([User::ROLE_SENDER, User::ROLE_BILLING] as $role) {
            $scope = $this->scopeFor(User::factory()->create(['role' => $role]));

            $this->assertFalse($scope->canPreview, "[{$role}] may preview");
            $this->assertFalse($scope->canApply, "[{$role}] may apply");
            $this->assertFalse($scope->canCreateAnyHierarchy(), "[{$role}] may create hierarchy");
        }
    }

    public function test_a_disabled_actor_is_denied_whatever_their_role(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse($this->scopeFor($admin->fresh())->canPreview);
    }

    // -- query batching --------------------------------------------------------

    public function test_priming_a_chunk_costs_a_bounded_number_of_queries(): void
    {
        // The N+1 guard. 40 rows over three hierarchy levels would be ~160
        // queries per-row; priming must be a small constant instead.
        $rows = [];
        foreach (range(1, 40) as $i) {
            $rows[] = [
                'source_classification' => 'شركة الشام',
                'source_entity' => 'المدير محمد',
                'source_distribution_place' => 'مدرسة الزهور',
                'source_distribution_place_public_code' => $this->myPlace->public_code,
            ];
        }

        $service = new HierarchyResolutionService;
        $scope = $this->scopeFor($this->admin());

        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->prime($rows);
        $primeQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        foreach ($rows as $row) {
            $service->resolve($row, $scope);
        }
        $resolveQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, $primeQueries, "priming issued {$primeQueries} queries");
        $this->assertSame(0, $resolveQueries, 'resolution hit the database per row');
    }

    // -- helpers ---------------------------------------------------------------

    /**
     * Resolves one row, written the way a test reads best.
     *
     * The real rows come from AccountCsvReader, which carries the file's raw
     * hierarchy names under `source_*` keys — prefixed so they can never be
     * mistaken for account columns. Tests spell the short names and this maps
     * them, so a fixture stays readable without drifting from the contract.
     *
     * @param  array<string,mixed>  $row
     */
    private function resolveRow(User $actor, array $row): HierarchyResolution
    {
        $mapped = [];
        foreach ($row as $key => $value) {
            $mapped[in_array($key, [
                'classification', 'entity', 'distribution_place', 'distribution_place_public_code',
            ], true) ? 'source_'.$key : $key] = $value;
        }

        $service = new HierarchyResolutionService;
        $service->prime([$mapped]);

        return $service->resolve($mapped, $this->scopeFor($actor));
    }

    private function scopeFor(User $actor): SmartImportScope
    {
        return SmartImportScope::for(
            $actor,
            app(PlatformPermissionService::class),
            app(UserAssignmentService::class),
        );
    }

    private function admin(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /** An admin additionally holding the explicit classification-manage grant. */
    private function classificationManager(): User
    {
        $user = $this->admin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function employee(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }
}
