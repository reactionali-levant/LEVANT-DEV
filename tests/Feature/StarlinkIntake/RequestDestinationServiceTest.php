<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Where a request may be filed, and by whom.
 *
 * The scenario the whole change exists for is `test_a_shared_place_does_not_
 * decide_the_entity`: a Place serving two Entities cannot say which one a
 * request was for, so the Entity must be chosen and must stay chosen. Every
 * other case here is a boundary around that one.
 */
final class RequestDestinationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Classification $shams;

    private Classification $nour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->nour = Classification::create(['name' => 'شركة النور']);
    }

    // -- entities ----------------------------------------------------------------

    public function test_a_sender_gets_exactly_their_granted_entities(): void
    {
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');
        // A third Entity in the same classification, granted to nobody. A
        // sender must not inherit their neighbours.
        $this->entity($this->shams, 'جهة ج');

        $sender = $this->sender();
        $this->grantEntity($sender, $a);
        $this->grantEntity($sender, $b);

        $ids = $this->service()->authorizedEntitiesFor($sender)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
    }

    public function test_a_sender_profile_constrains_candidates_to_its_classification(): void
    {
        $inside = $this->entity($this->shams, 'جهة داخل التصنيف');
        $outside = $this->entity($this->nour, 'جهة خارج التصنيف');

        $sender = $this->sender();
        $this->grantEntity($sender, $inside);
        $this->grantEntity($sender, $outside);

        (new IntakeSender)->forceFill([
            'user_id' => $sender->id,
            'telegram_id' => '99110022',
            'label' => 'مرسل متعدد الجهات',
            'classification_id' => $this->shams->id,
            'entity_id' => $inside->id,
            'is_active' => true,
        ])->save();

        $ids = $this->service()->authorizedEntitiesFor($sender)->pluck('id')->all();

        $this->assertSame([$inside->id], $ids);
        $this->assertNotContains($outside->id, $ids);
    }

    public function test_a_supervisor_gets_the_entities_inside_their_classifications(): void
    {
        $mine = $this->entity($this->shams, 'جهة أ');
        $foreign = $this->entity($this->nour, 'جهة خارجية');

        $supervisor = $this->supervisor();
        $this->grantClassification($supervisor, $this->shams);

        $ids = $this->service()->authorizedEntitiesFor($supervisor)->pluck('id')->all();

        $this->assertSame([$mine->id], $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_a_place_grant_confers_no_submission_authority(): void
    {
        // A place-scoped grant is visibility on the accounts screen. Letting it
        // select a destination would mean filing against whichever Entity that
        // place happens to belong to — which is the inference this whole change
        // exists to remove.
        $entity = $this->entity($this->shams, 'جهة أ');
        $place = $this->place($entity, 'مدرسة');

        $sender = $this->sender();
        (new UserScopeGrant)->forceFill([
            'user_id' => $sender->id,
            'distribution_place_id' => $place->id,
            'granted_at' => now(),
        ])->save();

        $this->assertCount(0, $this->service()->authorizedEntitiesFor($sender));
    }

    public function test_an_inactive_entity_or_classification_is_never_offered(): void
    {
        $dead = $this->entity($this->shams, 'جهة موقوفة');
        $dead->forceFill(['is_active' => false])->save();

        $orphaned = $this->entity($this->nour, 'جهة تحت تصنيف موقوف');
        $this->nour->forceFill(['is_active' => false])->save();

        $sender = $this->sender();
        $this->grantEntity($sender, $dead);
        $this->grantEntity($sender, $orphaned);

        $this->assertCount(0, $this->service()->authorizedEntitiesFor($sender));
    }

    public function test_an_admin_may_not_submit_as_a_branch(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $admin = User::factory()->create(['email' => 'admin@x.test']);
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $this->grantEntity($admin, $entity);

        $this->assertCount(0, $this->service()->authorizedEntitiesFor($admin));
    }

    public function test_a_disabled_user_may_not_submit(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $sender = $this->sender();
        $this->grantEntity($sender, $entity);
        $sender->forceFill(['disabled_at' => now()])->save();

        $this->assertCount(0, $this->service()->authorizedEntitiesFor($sender->fresh()));
    }

    // -- places, inside a chosen entity ---------------------------------------------

    public function test_places_come_from_the_assignment_table_not_the_owning_column(): void
    {
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');
        // Created under A, so `distribution_places.entity_id` says A — and then
        // linked to B as well. Reading the column would give one answer and the
        // truth is the other.
        $shared = $this->place($a, 'مستودع مشترك');
        $this->link($b, $shared);

        $sender = $this->sender();
        $this->grantEntity($sender, $b);

        $ids = $this->service()->authorizedPlacesFor($sender, $b)->pluck('id')->all();

        $this->assertSame([$shared->id], $ids, 'the shared place is not reachable from its second entity');
    }

    public function test_an_inactive_relationship_or_place_is_not_selectable(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $liveRelationDeadPlace = $this->place($entity, 'مكان موقوف');
        $liveRelationDeadPlace->forceFill(['is_active' => false])->save();

        $deadRelationLivePlace = $this->place($entity, 'علاقة موقوفة');
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $deadRelationLivePlace->id)
            ->update(['is_active' => false]);

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $this->assertCount(0, $this->service()->authorizedPlacesFor($sender, $entity));
    }

    public function test_places_are_empty_for_an_entity_the_user_may_not_use(): void
    {
        // A caller that forgets to check the Entity first still cannot widen
        // anything.
        $foreign = $this->entity($this->nour, 'جهة خارجية');
        $this->place($foreign, 'مكان');

        $sender = $this->sender();
        $this->grantEntity($sender, $this->entity($this->shams, 'جهتي'));

        $this->assertCount(0, $this->service()->authorizedPlacesFor($sender, $foreign));
    }

    // -- the case the change exists for -------------------------------------------------

    public function test_a_shared_place_does_not_decide_the_entity(): void
    {
        /*
         * Sender S is assigned to Entity A and Entity B.
         * A is linked to Place X and Place Y. B is linked to Place X and Place Z.
         * X is shared.
         *
         * Choosing X must produce (A, X) when A was selected and (B, X) when B
         * was — the same Place, two different and both-valid destinations. Any
         * implementation that derives the Entity from the Place gets one of
         * these wrong, and gets it wrong silently.
         */
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');

        $x = $this->place($a, 'مكان مشترك');
        $y = $this->place($a, 'مكان أ فقط');
        $z = $this->place($b, 'مكان ب فقط');
        $this->link($b, $x);

        $sender = $this->sender();
        $this->grantEntity($sender, $a);
        $this->grantEntity($sender, $b);

        $service = $this->service();

        // Each Entity offers its own two, and neither offers the other's.
        $this->assertEqualsCanonicalizing(
            [$x->id, $y->id],
            $service->authorizedPlacesFor($sender, $a)->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$x->id, $z->id],
            $service->authorizedPlacesFor($sender, $b)->pluck('id')->all(),
        );

        // And the same Place resolves under both, keeping the Entity that was
        // chosen rather than the one the Place was created under.
        $viaA = $service->authorizeFinalDestination($sender, $a, $x);
        $viaB = $service->authorizeFinalDestination($sender, $b, $x);

        $this->assertNotNull($viaA);
        $this->assertNotNull($viaB);
        $this->assertSame($a->id, $viaA->columns()['entity_id']);
        $this->assertSame($b->id, $viaB->columns()['entity_id']);
        $this->assertSame($x->id, $viaA->columns()['distribution_place_id']);
        $this->assertSame($x->id, $viaB->columns()['distribution_place_id']);
    }

    public function test_a_place_belonging_to_another_of_my_entities_is_refused(): void
    {
        // "It is one of mine" is not the question. The selected Entity is the
        // context, and a Place outside it is out of scope even when the same
        // person may reach it another way.
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');
        $onlyB = $this->place($b, 'مكان ب');

        $sender = $this->sender();
        $this->grantEntity($sender, $a);
        $this->grantEntity($sender, $b);

        $this->assertNull($this->service()->authorizeFinalDestination($sender, $a, $onlyB));
    }

    // -- codes -------------------------------------------------------------------------

    public function test_an_unknown_code_and_an_out_of_scope_code_answer_the_same(): void
    {
        // Anything else is an existence oracle: somebody holding a code they
        // are not entitled to would learn from the difference that it belongs
        // to somebody.
        $foreign = $this->entity($this->nour, 'جهة خارجية');
        $code = app(EntityPublicCodeService::class)->assign($foreign);

        $sender = $this->sender();
        $this->grantEntity($sender, $this->entity($this->shams, 'جهتي'));

        $service = $this->service();

        $this->assertNull($service->resolveEntityCodeFor($sender, $code), 'an out-of-scope code resolved');
        $this->assertNull($service->resolveEntityCodeFor($sender, 'ZZZZZZ'), 'an unknown code resolved');
        $this->assertNull($service->resolveEntityCodeFor($sender, 'not-a-code'));
    }

    public function test_an_internal_id_is_not_accepted_where_a_code_is_expected(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        app(EntityPublicCodeService::class)->assign($entity);

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $this->assertNull($this->service()->resolveEntityCodeFor($sender, (string) $entity->id));
    }

    public function test_a_place_code_valid_elsewhere_is_refused_inside_the_wrong_entity(): void
    {
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');
        $this->place($a, 'مكان أ');
        $onlyB = $this->place($b, 'مكان ب');
        $code = app(DistributionPlacePublicCodeService::class)->assign($onlyB);

        $sender = $this->sender();
        $this->grantEntity($sender, $a);
        $this->grantEntity($sender, $b);

        $this->assertNull($this->service()->resolvePlaceCodeFor($sender, $a, $code));
        $this->assertNotNull($this->service()->resolvePlaceCodeFor($sender, $b, $code));
    }

    // -- auto-selection ------------------------------------------------------------------

    public function test_one_entity_and_one_place_resolve_without_asking(): void
    {
        $entity = $this->entity($this->shams, 'جهة وحيدة');
        $place = $this->place($entity, 'مكان وحيد');

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $destination = $this->service()->resolveSingleDestinationWhenUnambiguous($sender);

        $this->assertNotNull($destination);
        $this->assertSame(
            [
                'classification_id' => $this->shams->id,
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
            ],
            $destination->columns(),
        );
    }

    public function test_nothing_is_chosen_when_there_is_a_real_choice(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $this->place($entity, 'مكان ١');
        $this->place($entity, 'مكان ٢');

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $this->assertNull(
            $this->service()->resolveSingleDestinationWhenUnambiguous($sender),
            'a place was chosen on the user\'s behalf while two were available',
        );
    }

    public function test_no_entity_is_chosen_on_the_users_behalf_when_two_are_available(): void
    {
        /*
         * Added because a sabotage found it missing. Relaxing the entity count
         * check from `!== 1` to `< 1` — one character — makes the resolver take
         * the first of several entities and file the request against it, and
         * every other test in this file still passed.
         *
         * This is the case where each entity has exactly ONE place, so the
         * place half is unambiguous and only the entity half can go wrong. It
         * is also the realistic shape: a sender covering two branches that each
         * have a single hand-over point.
         */
        $a = $this->entity($this->shams, 'جهة أ');
        $b = $this->entity($this->shams, 'جهة ب');
        $this->place($a, 'مكان أ');
        $this->place($b, 'مكان ب');

        $sender = $this->sender();
        $this->grantEntity($sender, $a);
        $this->grantEntity($sender, $b);

        $this->assertCount(2, $this->service()->authorizedEntitiesFor($sender));
        $this->assertNull(
            $this->service()->resolveSingleDestinationWhenUnambiguous($sender),
            'an entity was chosen for the user while two were available',
        );
    }

    /**
     * An Entity with no Place is a destination of its own (owner, 2026-10-20).
     *
     * This used to assert null — "nothing to choose" — because a Place was a
     * mandatory level of the destination and a placeless Entity was a dead end.
     * The Entity is now the lowest mandatory level: one Entity with no Place is
     * the one obvious answer, filed with no Place and nothing invented to fill
     * the slot.
     */
    public function test_a_single_entity_with_no_place_is_the_destination_itself(): void
    {
        $entity = $this->entity($this->shams, 'جهة بلا مواقع');
        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $destination = $this->service()->resolveSingleDestinationWhenUnambiguous($sender);

        $this->assertNotNull($destination);
        $this->assertSame([
            'classification_id' => (int) $this->shams->id,
            'entity_id' => (int) $entity->id,
            'distribution_place_id' => null,
        ], $destination->columns());
        $this->assertNull($destination->place);
    }

    public function test_nothing_is_chosen_when_there_is_nothing_to_choose(): void
    {
        $sender = $this->sender();

        $this->assertNull($this->service()->resolveSingleDestinationWhenUnambiguous($sender));
        // And the caller can tell "nothing" from a choice by asking the
        // entity list, which is empty here.
        $this->assertCount(0, $this->service()->authorizedEntitiesFor($sender));
    }

    // -- revocation mid-conversation ------------------------------------------------------

    public function test_a_revoked_grant_invalidates_a_destination_already_chosen(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $place = $this->place($entity, 'مكان');

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);

        $this->assertNotNull($this->service()->authorizeFinalDestination($sender, $entity, $place));

        UserScopeGrant::query()->where('user_id', $sender->id)->delete();

        $this->assertNull(
            $this->service()->authorizeFinalDestination($sender->fresh(), $entity, $place),
            'a destination survived the revocation of the grant it depended on',
        );
    }

    public function test_a_disabled_relationship_invalidates_a_destination_already_chosen(): void
    {
        $entity = $this->entity($this->shams, 'جهة أ');
        $place = $this->place($entity, 'مكان');

        $sender = $this->sender();
        $this->grantEntity($sender, $entity);
        $this->assertNotNull($this->service()->authorizeFinalDestination($sender, $entity, $place));

        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);

        $this->assertNull($this->service()->authorizeFinalDestination($sender, $entity, $place));
    }

    // -- helpers -----------------------------------------------------------------------------

    private function service(): RequestDestinationService
    {
        return app(RequestDestinationService::class);
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    /** Creates a Place under an Entity and links the pair, as the app does. */
    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        $this->link($entity, $place);

        return $place;
    }

    private function link(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $entity->id, 'distribution_place_id' => $place->id],
            ['is_active' => true],
        );
    }

    private function sender(): User
    {
        $user = User::factory()->create(['email' => 'sender@x.test']);
        $user->forceFill(['role' => User::ROLE_SENDER])->save();

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['email' => 'sup@x.test']);
        $user->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();

        return $user->fresh();
    }

    private function grantEntity(User $user, Entity $entity): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();
    }

    private function grantClassification(User $user, Classification $classification): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();
    }
}
