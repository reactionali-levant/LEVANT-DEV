<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The one authority for what an Intake Operator may reach.
 *
 * Before this class there were five separate answers to "is this user an active
 * operator, and which classifications do they hold" — in
 * RequestDestinationService, SenderIdentityResolver, SmartImportScope,
 * RequestCenterService and SubmissionStatusService — and they disagreed on
 * every axis that matters: whether the Telegram binding is required, whether
 * the classification has to be active, whether a disabled user is refused.
 *
 * Each disagreement is a place where the same person is authorised on one
 * surface and refused on another, which is how an authorisation model stops
 * being a model.
 */
final class OperatorHierarchyScopeResolverTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '990100';

    private OperatorHierarchyScopeResolver $resolver;

    private User $user;

    private IntakeOperator $operator;

    private Classification $alpha;

    private Classification $beta;

    private Classification $gamma;

    private Entity $alphaEntity;

    private Entity $betaEntity;

    private Entity $gammaEntity;

    private DistributionPlace $alphaPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = app(OperatorHierarchyScopeResolver::class);

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $this->beta = Classification::create(['name' => 'بيتا']);
        $this->gamma = Classification::create(['name' => 'غاما']);

        $this->alphaEntity = $this->entity($this->alpha, 'جهة ألفا');
        $this->betaEntity = $this->entity($this->beta, 'جهة بيتا');
        $this->gammaEntity = $this->entity($this->gamma, 'جهة غاما');

        $this->alphaPlace = $this->place($this->alphaEntity, 'موقع ألفا');

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();

        $this->operator = IntakeOperator::create([
            'user_id' => $this->user->id,
            'telegram_id' => self::CHAT,
            'is_active' => true,
        ]);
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

        // The authoritative link is the assignment table, never the origin
        // column — the same rule the rest of the platform applies. insertOrIgnore
        // because the model already writes the origin entity's own row.
        DB::table('entity_distribution_place_assignments')->insertOrIgnore([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $place;
    }

    // -----------------------------------------------------------------------
    // Multi-classification
    // -----------------------------------------------------------------------

    public function test_an_operator_holds_every_classification_assigned_to_them(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $held = $this->resolver->classificationIdsFor($this->user);

        $this->assertSame([$this->alpha->id, $this->beta->id], $held);
        $this->assertTrue($this->resolver->canAccessClassification($this->user, $this->alpha->id));
        $this->assertTrue($this->resolver->canAccessClassification($this->user, $this->beta->id));
    }

    public function test_a_classification_the_operator_does_not_hold_is_refused(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->assertFalse($this->resolver->canAccessClassification($this->user, $this->gamma->id));
        $this->assertNotContains($this->gamma->id, $this->resolver->classificationIdsFor($this->user));
    }

    public function test_revoking_one_classification_removes_it_and_leaves_the_other(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertFalse($this->resolver->canAccessClassification($this->user, $this->alpha->id));
        $this->assertTrue($this->resolver->canAccessClassification($this->user, $this->beta->id));
        $this->assertSame([$this->beta->id], $this->resolver->classificationIdsFor($this->user));
    }

    public function test_an_operator_with_no_classifications_reaches_nothing(): void
    {
        $this->assertSame([], $this->resolver->classificationIdsFor($this->user));
        $this->assertTrue($this->resolver->entitiesFor($this->user)->isEmpty());
        $this->assertFalse($this->resolver->canAccessClassification($this->user, $this->alpha->id));
    }

    public function test_a_deactivated_classification_is_not_reachable(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
        $this->alpha->forceFill(['is_active' => false])->save();

        $this->assertSame([$this->beta->id], $this->resolver->classificationIdsFor($this->user));
        $this->assertFalse($this->resolver->canAccessClassification($this->user, $this->alpha->id));
    }

    // -----------------------------------------------------------------------
    // Entities — the intersection with the selected classification
    // -----------------------------------------------------------------------

    public function test_entities_span_every_held_classification(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $ids = $this->resolver->entitiesFor($this->user)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->alphaEntity->id, $this->betaEntity->id], $ids);
        $this->assertNotContains($this->gammaEntity->id, $ids);
    }

    public function test_narrowing_to_one_classification_hides_the_other_classifications_entities(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $alphaOnly = $this->resolver->entitiesFor($this->user, $this->alpha->id)->pluck('id')->all();
        $betaOnly = $this->resolver->entitiesFor($this->user, $this->beta->id)->pluck('id')->all();

        $this->assertSame([$this->alphaEntity->id], $alphaOnly);
        $this->assertSame([$this->betaEntity->id], $betaOnly);
    }

    public function test_narrowing_to_a_classification_the_operator_does_not_hold_returns_nothing(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        // A forged classification id must not widen the entity set to "all of
        // mine" by being ignored, and must not reach into gamma either.
        $this->assertTrue($this->resolver->entitiesFor($this->user, $this->gamma->id)->isEmpty());
    }

    public function test_a_stale_entity_becomes_unreachable_when_its_parent_classification_is_revoked(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
        $this->assertTrue($this->resolver->canAccessEntity($this->user, $this->alphaEntity->id));

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertFalse($this->resolver->canAccessEntity($this->user, $this->alphaEntity->id));
        $this->assertTrue($this->resolver->canAccessEntity($this->user, $this->betaEntity->id));
    }

    public function test_a_deactivated_entity_is_not_reachable(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->alphaEntity->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->resolver->canAccessEntity($this->user, $this->alphaEntity->id));
        $this->assertTrue($this->resolver->entitiesFor($this->user)->isEmpty());
    }

    // -----------------------------------------------------------------------
    // Places — through the existing Entity/Place M2M
    // -----------------------------------------------------------------------

    public function test_places_come_from_the_active_entity_place_assignment(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $ids = $this->resolver->distributionPlacesFor($this->user, $this->alphaEntity)->pluck('id')->all();

        $this->assertSame([$this->alphaPlace->id], $ids);
        $this->assertTrue($this->resolver->canAccessDistributionPlace($this->user, $this->alphaEntity->id, $this->alphaPlace->id));
    }

    public function test_a_place_is_unreachable_once_its_parent_classification_is_revoked(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->assertTrue($this->resolver->canAccessDistributionPlace($this->user, $this->alphaEntity->id, $this->alphaPlace->id));

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertFalse($this->resolver->canAccessDistributionPlace($this->user, $this->alphaEntity->id, $this->alphaPlace->id));
        $this->assertTrue($this->resolver->distributionPlacesFor($this->user, $this->alphaEntity)->isEmpty());
    }

    public function test_a_retired_entity_place_relationship_is_not_reachable(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        DB::table('entity_distribution_place_assignments')
            ->where('entity_id', $this->alphaEntity->id)
            ->where('distribution_place_id', $this->alphaPlace->id)
            ->update(['is_active' => false]);

        $this->assertFalse($this->resolver->canAccessDistributionPlace($this->user, $this->alphaEntity->id, $this->alphaPlace->id));
    }

    public function test_a_place_belonging_to_another_entity_is_refused_against_this_entity(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
        $betaPlace = $this->place($this->betaEntity, 'موقع بيتا');

        // Both entities are legitimately the operator's; the pair still has to
        // be real. "It is one of mine" is not the question being asked.
        $this->assertFalse($this->resolver->canAccessDistributionPlace($this->user, $this->alphaEntity->id, $betaPlace->id));
        $this->assertTrue($this->resolver->canAccessDistributionPlace($this->user, $this->betaEntity->id, $betaPlace->id));
    }

    // -----------------------------------------------------------------------
    // Who counts as an operator at all
    // -----------------------------------------------------------------------

    public function test_a_disabled_user_is_not_an_operator_on_either_surface(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->user->forceFill(['disabled_at' => now()])->save();

        $this->assertNull($this->resolver->operatorFor($this->user->refresh()));
        $this->assertNull($this->resolver->chatBoundOperatorFor($this->user));
        $this->assertSame([], $this->resolver->classificationIdsFor($this->user));
    }

    public function test_a_deactivated_operator_row_reaches_nothing(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->operator->forceFill(['is_active' => false])->save();

        $this->assertNull($this->resolver->operatorFor($this->user));
        $this->assertSame([], $this->resolver->classificationIdsFor($this->user));
    }

    public function test_the_telegram_surface_additionally_requires_the_chat_binding(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        // The web surface authenticates the person directly, so the chat
        // binding is not evidence it needs. Telegram identifies them BY the
        // chat id, so there the binding is the whole identification.
        $this->user->forceFill(['telegram_chat_id' => '990999'])->save();

        $this->assertNotNull($this->resolver->operatorFor($this->user->refresh()));
        $this->assertNull($this->resolver->chatBoundOperatorFor($this->user));
    }

    public function test_a_user_with_no_operator_row_is_not_an_operator(): void
    {
        $other = User::factory()->create();

        $this->assertNull($this->resolver->operatorFor($other));
        $this->assertSame([], $this->resolver->classificationIdsFor($other));
    }

    // -----------------------------------------------------------------------
    // Holding an assignment vs. being able to act inside it
    // -----------------------------------------------------------------------

    public function test_holding_an_assignment_survives_the_classification_being_deactivated(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->alpha->forceFill(['is_active' => false])->save();

        // Deactivating a classification must not strand its in-flight work with
        // nobody able to close it. Filing INTO it is refused; finishing what is
        // already there is not.
        $this->assertTrue($this->resolver->holdsClassification($this->user, $this->alpha->id));
        $this->assertFalse($this->resolver->canAccessClassification($this->user, $this->alpha->id));
    }

    public function test_holding_an_assignment_does_not_survive_revocation(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertFalse($this->resolver->holdsClassification($this->user, $this->alpha->id));
    }

    // -----------------------------------------------------------------------
    // Progressive selection
    // -----------------------------------------------------------------------

    public function test_one_classification_auto_selects_and_several_do_not(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->assertSame($this->alpha->id, $this->resolver->autoSelectedClassificationFor($this->user)?->id);
        $this->assertFalse($this->resolver->requiresClassificationChoice($this->user));

        $this->operator->assignedClassifications()->attach($this->beta->id);
        $this->assertNull($this->resolver->autoSelectedClassificationFor($this->user));
        $this->assertTrue($this->resolver->requiresClassificationChoice($this->user));
    }

    public function test_zero_classifications_neither_auto_selects_nor_asks(): void
    {
        // Fail closed: there is nothing to choose and nothing to choose from.
        // "Asks" would render an empty picker, which reads as a broken screen.
        $this->assertNull($this->resolver->autoSelectedClassificationFor($this->user));
        $this->assertFalse($this->resolver->requiresClassificationChoice($this->user));
    }
}
