<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Multi-classification is an OPERATOR rule and stops there.
 *
 * `intake_operator_party` exists, and the fact that a table exists is the
 * cheapest possible argument for widening a business rule. Sender and
 * Classification Supervisor stay bound to exactly one classification:
 *
 *  - a **Sender** is Classification-bound through `intake_senders`, and holds
 *    `entity_id` grants inside it. Multi-ENTITY is theirs and already shipped;
 *    multi-classification is not.
 *  - a **Supervisor** holds exactly one `classification_id` grant, and MORE
 *    THAN ONE fails closed rather than being read as a union — a supervisor
 *    whose assignment contradicts itself gets nothing, not both branches.
 *
 * The specific regression this file exists to catch is a person who is a sender
 * or a supervisor being handed operator classifications through the pivot,
 * whether by an admin mistake or by a resolver that stopped asking about roles.
 */
final class SenderAndSupervisorStaySingleClassificationTest extends TestCase
{
    use RefreshDatabase;

    private Classification $alpha;

    private Classification $beta;

    private Entity $alphaEntity;

    private Entity $betaEntity;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $this->beta = Classification::create(['name' => 'بيتا']);

        $this->alphaEntity = $this->entity($this->alpha, 'جهة ألفا');
        $this->betaEntity = $this->entity($this->beta, 'جهة بيتا');
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name.' — موقع'])->save();

        return $entity;
    }

    private function senderRecord(User $user, string $chatId): IntakeSender
    {
        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $chatId,
            'label' => 'مرسل',
            'classification_id' => $this->alpha->id,
            'is_active' => true,
            'user_id' => $user->id,
        ])->save();

        return $sender;
    }

    private function grant(User $user, string $column, int $id): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now(), 'granted_by_user_id' => $user->id])->save();
    }

    // -----------------------------------------------------------------------
    // Sender
    // -----------------------------------------------------------------------

    public function test_a_sender_is_bound_to_the_classification_of_their_sender_record(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '550100'])->save();

        $this->senderRecord($user, '550100');
        // Granted an Entity in BOTH classifications — an administrative mistake
        // the Telegram profile must not act on.
        $this->grant($user, 'entity_id', $this->alphaEntity->id);
        $this->grant($user, 'entity_id', $this->betaEntity->id);

        $entities = app(RequestDestinationService::class)->authorizedEntitiesFor($user->refresh());

        $this->assertSame([$this->alphaEntity->id], $entities->pluck('id')->all());
    }

    public function test_a_sender_gains_nothing_from_the_operator_pivot(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '550200'])->save();

        $this->senderRecord($user, '550200');
        $this->grant($user, 'entity_id', $this->alphaEntity->id);

        // Somebody attaches this sender's user to an operator pivot row. There
        // is no operator record, so the pivot names nothing about them — and if
        // one were created, the role check below is what refuses it.
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id, 'telegram_id' => '550299', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $entities = app(RequestDestinationService::class)->authorizedEntitiesFor($user->refresh());

        $this->assertSame([$this->alphaEntity->id], $entities->pluck('id')->all());
        $this->assertSame([], app(OperatorHierarchyScopeResolver::class)->classificationIdsFor($user));
    }

    public function test_a_sender_who_also_has_an_operator_row_is_still_resolved_as_a_sender(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '550300'])->save();

        $this->senderRecord($user, '550300');
        $this->grant($user, 'entity_id', $this->alphaEntity->id);

        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => '550300', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        // The role decides which identity a person files under. Holding an
        // operator row must not silently promote a sender into the operator's
        // wider, multi-classification scope.
        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat('550300')['identity'];

        $this->assertNotNull($identity);
        $this->assertSame('sender', $identity->initiatorType);
        $this->assertSame(
            [$this->alphaEntity->id],
            app(RequestDestinationService::class)->authorizedEntitiesFor($user->refresh())->pluck('id')->all(),
        );
    }

    // -----------------------------------------------------------------------
    // Classification supervisor
    // -----------------------------------------------------------------------

    public function test_a_supervisor_with_one_classification_gets_its_entities(): void
    {
        $user = $this->supervisor('551100', [$this->alpha->id]);

        $entities = app(RequestDestinationService::class)->authorizedEntitiesFor($user);

        $this->assertSame([$this->alphaEntity->id], $entities->pluck('id')->all());
    }

    public function test_a_supervisor_with_two_classification_grants_fails_closed(): void
    {
        $user = $this->supervisor('551200', [$this->alpha->id, $this->beta->id]);

        // Not a union. A contradictory assignment gets nothing — the opposite
        // of the operator rule, on purpose.
        $this->assertTrue(app(RequestDestinationService::class)->authorizedEntitiesFor($user)->isEmpty());
    }

    public function test_a_supervisor_gains_nothing_from_the_operator_pivot(): void
    {
        $user = $this->supervisor('551300', [$this->alpha->id]);

        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => '551300', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $entities = app(RequestDestinationService::class)->authorizedEntitiesFor($user->refresh());

        $this->assertSame([$this->alphaEntity->id], $entities->pluck('id')->all());
        $this->assertNotContains($this->betaEntity->id, $entities->pluck('id')->all());
    }

    public function test_a_supervisor_resolves_as_a_supervisor_not_an_operator(): void
    {
        $user = $this->supervisor('551400', [$this->alpha->id]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => '551400', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat('551400')['identity'];

        $this->assertNotNull($identity);
        $this->assertSame('classification_supervisor', $identity->initiatorType);
        $this->assertSame($this->alpha->id, $identity->classification?->id);
    }

    // -----------------------------------------------------------------------
    // The pivot itself
    // -----------------------------------------------------------------------

    public function test_the_pivot_refuses_a_duplicate_operator_classification_pair(): void
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id, 'telegram_id' => '552000', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($this->alpha->id);

        $this->expectException(QueryException::class);

        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'classification_id' => $this->alpha->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_operator_may_hold_two_classifications_that_have_no_legacy_party_row(): void
    {
        // The pivot still carries the retired `intake_party_id` and its old
        // UNIQUE (operator, party) index. Both classifications here have no
        // party row, so both assignments write a NULL party — and the legacy
        // index must not read those two NULLs as a duplicate.
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id, 'telegram_id' => '552100', 'is_active' => true,
        ]);

        $operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->assertSame(2, DB::table('intake_operator_party')
            ->where('intake_operator_id', $operator->id)->count());
    }

    /** @param  list<int>  $classificationIds */
    private function supervisor(string $chatId, array $classificationIds): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => $chatId,
        ])->save();

        foreach ($classificationIds as $id) {
            $this->grant($user, 'classification_id', $id);
        }

        // `user_id` is deliberately not fillable on either identity model —
        // it is the platform link, set by the provisioning services.
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill([
            'user_id' => $user->id,
            'name' => 'مشرف',
            'telegram_id' => $chatId,
            'classification_id' => $classificationIds[0],
            'is_active' => true,
        ])->save();

        return $user->refresh();
    }
}
