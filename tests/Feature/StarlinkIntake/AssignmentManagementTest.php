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
use App\Modules\Accounts\Services\EntityPlaceAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Managing the two assignments an administrator now has to be able to make.
 *
 * The engineer's rule for both: the feature is incomplete if an administrator
 * cannot express it without touching the database. So these go through the
 * services the application uses, and each one asserts the *effect* on what the
 * bot would offer — not merely that a row moved.
 */
final class AssignmentManagementTest extends TestCase
{
    use RefreshDatabase;

    private Classification $shams;

    private User $admin;

    private User $senderUser;

    private IntakeSender $sender;

    private Entity $first;

    private Entity $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->first = $this->entity('جهة أولى');
        $this->second = $this->entity('جهة ثانية');
        $this->place($this->first, 'موقع أول');
        $this->place($this->second, 'موقع ثانٍ');

        $this->admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $this->admin = $this->admin->fresh();

        $this->senderUser = User::factory()->create(['email' => 'sender@example.test']);
        $this->senderUser->forceFill(['role' => User::ROLE_SENDER])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $this->first->id, 'granted_at' => now(),
        ])->save();

        $this->sender = new IntakeSender;
        $this->sender->forceFill([
            'telegram_id' => '700100',
            'label' => 'مرسل',
            'classification_id' => $this->shams->id,
            'entity_id' => $this->first->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }

    // -- sender to entities ---------------------------------------------------------

    public function test_adding_a_second_entity_keeps_the_first(): void
    {
        /*
         * The behaviour `assignEntity()` could not provide. It deletes every
         * grant and writes one, so using it to add a second branch silently
         * removes the first — and the only symptom is a sender who can no
         * longer file for somewhere they filed yesterday.
         */
        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);

        $ids = $this->authorizedEntityIds();

        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $ids);
    }

    public function test_adding_the_same_entity_twice_changes_nothing(): void
    {
        $granted = UserScopeGrant::query()
            ->where('user_id', $this->senderUser->id)->where('scope_key', 'e:'.$this->first->id)
            ->firstOrFail();

        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->first->id);

        $this->assertSame(1, UserScopeGrant::where('user_id', $this->senderUser->id)->count());
        // The original grant, not a replacement: its id and date are what any
        // audit reading refers to.
        $this->assertSame($granted->id, UserScopeGrant::where('user_id', $this->senderUser->id)->firstOrFail()->id);
    }

    public function test_removing_an_assignment_removes_the_authority_immediately(): void
    {
        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->senders()->removeEntityAssignment($this->admin, $this->sender->id, $this->first->id);

        $this->assertSame([$this->second->id], $this->authorizedEntityIds());
    }

    public function test_removing_the_named_entity_repoints_the_compatibility_row(): void
    {
        // The readiness verifier requires `intake_senders.entity_id` to name
        // one of the sender's own branches. Leaving it pointing at a revoked
        // one would report the sender as misconfigured for something an
        // administrator did on purpose.
        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->senders()->removeEntityAssignment($this->admin, $this->sender->id, $this->first->id);

        $this->assertSame($this->second->id, (int) $this->sender->fresh()->entity_id);
    }

    public function test_removing_an_assignment_nobody_holds_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->senders()->removeEntityAssignment($this->admin, $this->sender->id, $this->second->id);
    }

    public function test_an_unlinked_sender_cannot_be_granted_anything(): void
    {
        // An allow-list line with no platform user behind it. There is nobody
        // to grant to, and inventing one would be inventing an authorisation.
        $unlinked = new IntakeSender;
        $unlinked->forceFill([
            'telegram_id' => '700999', 'label' => 'قائمة', 'classification_id' => $this->shams->id,
            'is_active' => true,
        ])->save();

        $this->expectExceptionMessage('sender_not_linked');

        $this->senders()->addEntityAssignment($this->admin, $unlinked->id, $this->first->id);
    }

    public function test_changing_an_assignment_needs_the_senders_permission(): void
    {
        /*
         * `senders.manage`, not the admin role — and the test says so because
         * the first version of it asserted the opposite and was wrong.
         *
         * An employee holds that permission deliberately: managing senders is
         * their job, and `assignEntity()` has always been open to them. Adding
         * a second branch additively is the same authority, not a new one, so
         * gating it harder here would have made the safe operation the
         * awkward one and left the destructive one where it was.
         *
         * What must be refused is somebody without the permission at all.
         */
        $outsider = User::factory()->create(['email' => 'outsider@example.test']);
        $outsider->forceFill(['role' => User::ROLE_SENDER])->save();

        $this->expectExceptionMessage('permission_denied');

        $this->senders()->addEntityAssignment($outsider->fresh(), $this->sender->id, $this->second->id);
    }

    public function test_an_employee_holding_the_permission_may_change_one(): void
    {
        // The other half. Asserting only the refusal would leave the rule
        // looking stricter than it is, and the next person would "fix" the
        // employee case back in without knowing it was deliberate.
        $employee = User::factory()->create(['email' => 'emp@example.test']);
        $employee->forceFill(['role' => User::ROLE_EMPLOYEE])->save();

        $this->senders()->addEntityAssignment($employee->fresh(), $this->sender->id, $this->second->id);

        $this->assertEqualsCanonicalizing(
            [$this->first->id, $this->second->id],
            $this->authorizedEntityIds(),
        );
    }

    // -- entity to places ------------------------------------------------------------

    public function test_a_place_can_serve_a_second_entity(): void
    {
        $shared = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();

        // The sender has to hold the second branch before "what may they file
        // against there" is a question with an answer. Without this the
        // assertion would be reading an empty set and passing on nothing.
        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->places()->link($this->admin, $this->second->id, $shared->id);

        $ids = app(RequestDestinationService::class)
            ->authorizedPlacesFor($this->senderUser->fresh(), $this->second)
            ->pluck('id')->all();

        $this->assertContains($shared->id, $ids);
    }

    public function test_linking_the_same_pair_twice_is_refused(): void
    {
        $place = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();

        $this->expectExceptionMessage(EntityPlaceAssignmentService::ERR_ALREADY_LINKED);

        $this->places()->link($this->admin, $this->first->id, $place->id);
    }

    public function test_a_retired_relationship_is_reactivated_rather_than_duplicated(): void
    {
        // Same relationship coming back, not a second row. Two rows describing
        // one fact leave no reader able to say which is true.
        $place = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();

        $this->places()->deactivate($this->admin, $this->first->id, $place->id);
        $this->places()->link($this->admin, $this->first->id, $place->id);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->first->id)
            ->where('distribution_place_id', $place->id)
            ->count());
    }

    public function test_retiring_a_relationship_does_not_delete_the_place(): void
    {
        $shared = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();
        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->places()->link($this->admin, $this->second->id, $shared->id);

        $this->places()->deactivate($this->admin, $this->first->id, $shared->id);

        // The Place survives, and so does the other Entity's use of it. An
        // administrator ending one branch's use of a shared depot must not
        // remove the depot.
        $this->assertNotNull($shared->fresh());
        $this->assertTrue((bool) $shared->fresh()->is_active);
        $this->assertContains(
            $shared->id,
            app(RequestDestinationService::class)
                ->authorizedPlacesFor($this->senderUser->fresh(), $this->second)
                ->pluck('id')->all(),
        );
    }

    public function test_a_global_manager_may_share_a_place_across_classifications(): void
    {
        /*
         * Crossing a Classification is a permission, not a prohibition.
         *
         * It was refused outright at first, on the reasoning that a Place
         * shared between companies would let one company's sender route to
         * another's location. That describes a *scoped* manager, who has no
         * standing to decide anything outside their branch. It does not
         * describe the global place manager, whose job is the estate — and two
         * companies handing over at one depot is a real arrangement somebody
         * has to be able to record.
         */
        $elsewhere = Classification::create(['name' => 'شركة الفرات']);
        $foreign = new Entity;
        $foreign->forceFill(['classification_id' => $elsewhere->id, 'name' => 'جهة خارجية'])->save();

        $mine = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();

        $assignment = $this->places()->link($this->admin, $foreign->id, $mine->id);

        $this->assertTrue((bool) $assignment->is_active);
        $this->assertSame($foreign->id, (int) $assignment->entity_id);
    }

    public function test_a_scoped_manager_may_not_share_across_classifications(): void
    {
        // The other half, and the one the original reasoning was actually
        // about. A supervisor administers one branch; a Place belonging to
        // another company is not theirs to lend or borrow.
        $elsewhere = Classification::create(['name' => 'شركة الفرات']);
        $theirEntity = new Entity;
        $theirEntity->forceFill(['classification_id' => $elsewhere->id, 'name' => 'جهة خارجية'])->save();
        $theirPlace = $this->place($theirEntity->fresh(), 'موقع خارجي');

        $supervisor = User::factory()->create(['email' => 'sup@example.test']);
        $supervisor->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $this->shams->id, 'granted_at' => now(),
        ])->save();

        $this->expectExceptionMessage(EntityPlaceAssignmentService::ERR_CROSS_CLASSIFICATION);

        // Their own Entity, somebody else's Place: the Entity check passes and
        // the Place check is what refuses.
        $this->places()->link($supervisor->fresh(), $this->first->id, $theirPlace->id);
    }

    public function test_a_retired_place_cannot_be_shared(): void
    {
        // A link to an inactive Place is filtered out by the routing service
        // anyway, so allowing it would report success and change nothing.
        $place = DistributionPlace::query()->where('name', 'موقع ثانٍ')->firstOrFail();
        $place->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage(EntityPlaceAssignmentService::ERR_PLACE_NOT_FOUND);

        $this->places()->link($this->admin, $this->first->id, $place->id);
    }

    public function test_every_change_is_recorded(): void
    {
        // Without a trail, "who gave this person that branch" has no answer,
        // and an authorisation change nobody can attribute is one nobody can
        // review.
        $place = DistributionPlace::query()->where('name', 'موقع أول')->firstOrFail();

        $this->senders()->addEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->senders()->removeEntityAssignment($this->admin, $this->sender->id, $this->second->id);
        $this->places()->deactivate($this->admin, $this->first->id, $place->id);

        foreach (['sender.entity.added', 'sender.entity.removed', 'entity_place.retired'] as $action) {
            $this->assertSame(
                1,
                DB::table('audit_events')->where('action', $action)->where('actor_user_id', $this->admin->id)->count(),
                "[{$action}] was not recorded against the administrator who did it",
            );
        }
    }

    // -- helpers -------------------------------------------------------------------------

    /** @return list<int> */
    private function authorizedEntityIds(): array
    {
        return app(RequestDestinationService::class)
            ->authorizedEntitiesFor($this->senderUser->fresh())
            ->pluck('id')->all();
    }

    private function senders(): SenderIdentityService
    {
        return app(SenderIdentityService::class);
    }

    private function places(): EntityPlaceAssignmentService
    {
        return app(EntityPlaceAssignmentService::class);
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->shams->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        app(DistributionPlacePublicCodeService::class)->assign($place);

        return $place->fresh();
    }
}
