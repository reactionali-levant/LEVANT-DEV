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
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The last check before the write — and now the only one on this path.
 *
 * `submit()` used to look a Place up through a method that also pre-filtered on
 * `distribution_places.entity_id`, then authorise the pair. The pre-filter has
 * since been removed rather than fixed, for two reasons that are worth keeping
 * together.
 *
 * It was the wrong question. That column records where a Place came from. Once
 * a Place may serve several Entities it stops answering "may this pair be
 * used", and the two come apart in exactly one place: a shared Place whose
 * relationship to *this* Entity has been switched off while its relationship to
 * the other is still live.
 *
 * And it covered the right question. A sabotage found the pair check was not
 * load-bearing — deleting it entirely left 108 tests green, because everything
 * it would have refused had already been refused upstream. A check nothing
 * exercises is a check the next person simplifying the method will remove, and
 * they will be right to, because nothing told them otherwise.
 *
 * Which branch a request is for is now an argument. It is not trusted: it is
 * re-authorised here against live grants, so a forged one is refused.
 */
final class SubmissionDestinationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $mine;

    private Entity $other;

    private DistributionPlace $shared;

    private User $senderUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);

        $this->mine = $this->entity('جهة أ');
        $this->other = $this->entity('جهة ب');

        // Created under `mine`, so `distribution_places.entity_id` names it —
        // and also linked to `other`. That is the shape the old check reads
        // correctly and the new one reads differently.
        $this->shared = new DistributionPlace;
        $this->shared->forceFill(['entity_id' => $this->mine->id, 'name' => 'مستودع مشترك'])->save();
        $this->link($this->other, $this->shared);
        app(DistributionPlacePublicCodeService::class)->assign($this->shared);

        /*
         * A second Place for each Entity, and it is not decoration.
         *
         * Without it, switching the shared pair off leaves `mine` with no
         * selectable Place at all — which the readiness verifier reports, and
         * `submit()` refuses on the estate gate before it ever reaches the
         * destination check. The test would have passed for the wrong reason,
         * and a sabotage proved exactly that: deleting the guard changed
         * nothing.
         *
         * With a spare Place the estate stays healthy, and the only thing
         * standing between the request and the database is the pair check.
         */
        foreach ([$this->mine, $this->other] as $entity) {
            $spare = new DistributionPlace;
            $spare->forceFill(['entity_id' => $entity->id, 'name' => 'موقع احتياطي '.$entity->id])->save();
            app(DistributionPlacePublicCodeService::class)->assign($spare);
        }

        $this->senderUser = User::factory()->create([
            'email' => 'sender@example.test',
            'telegram_chat_id' => '700100',
        ]);
        $this->senderUser->forceFill(['role' => User::ROLE_SENDER])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        (new IntakeSender)->forceFill([
            'telegram_id' => '700100',
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->mine->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }

    public function test_a_request_against_a_live_pair_is_accepted(): void
    {
        // The control. Without it every assertion below could be passing on a
        // submission path that is broken for some entirely different reason.
        $result = $this->submit();

        $this->assertNull($result['error']);
        $this->assertInstanceOf(IntakeSubmission::class, $result['submission']);
        $this->assertSame($this->mine->id, (int) $result['submission']->entity_id);
        $this->assertSame($this->shared->id, (int) $result['submission']->distribution_place_id);
        $this->assertSame($this->classification->id, (int) $result['submission']->classification_id);
    }

    public function test_a_shared_place_is_refused_once_this_entitys_relationship_is_off(): void
    {
        /*
         * The Place stays active. The *other* Entity's relationship to it stays
         * active. Only this Entity's is switched off — which is exactly what an
         * administrator does when a branch stops using a shared depot.
         *
         * `distribution_places.entity_id` still says `mine`, so the older check
         * is satisfied and would file the request. Only the pair check refuses.
         */
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->mine->id)
            ->where('distribution_place_id', $this->shared->id)
            ->update(['is_active' => false]);

        $result = $this->submit();

        $this->assertNotNull($result['error'], 'a request was filed against a retired entity-place pair');
        $this->assertNull($result['submission']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_the_other_entitys_relationship_is_unaffected(): void
    {
        // The half that proves the refusal above is about the pair and not
        // about the Place: the same Place is still perfectly usable by the
        // Entity that still has a live relationship to it.
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->mine->id)
            ->where('distribution_place_id', $this->shared->id)
            ->update(['is_active' => false]);

        $stillLive = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->other->id)
            ->where('distribution_place_id', $this->shared->id)
            ->where('is_active', true)
            ->exists();

        $this->assertTrue($stillLive);
        $this->assertTrue((bool) $this->shared->fresh()->is_active);
    }

    public function test_a_revoked_assignment_refuses_at_the_write(): void
    {
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)->delete();

        $result = $this->submit();

        $this->assertNotNull($result['error']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    // -- the branch is named, not inferred ----------------------------------------

    public function test_a_named_branch_decides_where_a_shared_place_files(): void
    {
        /*
         * The same Place, the same code, a different branch — and the row that
         * comes out names the branch that was asked for.
         *
         * `distribution_places.entity_id` says `mine`. Without the argument the
         * fallback would say `mine` as well, since it is the sender's first
         * grant in id order. Only the caller knows this request is `other`'s.
         */
        $this->grant($this->other);

        $result = $this->submit($this->other->id);

        $this->assertNull($result['error']);
        $this->assertSame($this->other->id, (int) $result['submission']->entity_id);
        $this->assertSame($this->shared->id, (int) $result['submission']->distribution_place_id);
    }

    public function test_a_branch_the_sender_does_not_hold_is_refused(): void
    {
        // The argument is a claim, and claims are checked. The sender holds
        // `mine` only; naming `other` is a forged id and buys nothing.
        $result = $this->submit($this->other->id);

        $this->assertNotNull($result['error'], 'a request was filed against an unheld branch');
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_branch_that_does_not_serve_the_place_is_refused(): void
    {
        // Held, and still wrong: this branch has no live relationship to the
        // Place, so the pair is not a destination even though both halves of it
        // are things the sender may otherwise use.
        $this->grant($this->other);
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->other->id)
            ->where('distribution_place_id', $this->shared->id)
            ->update(['is_active' => false]);

        $result = $this->submit($this->other->id);

        $this->assertNotNull($result['error']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_branch_id_that_does_not_exist_is_refused(): void
    {
        $result = $this->submit(999999);

        $this->assertNotNull($result['error']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    // -- helpers ------------------------------------------------------------------

    private function grant(Entity $entity): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();
    }

    /** @return array{submission:?IntakeSubmission,error:?string} */
    private function submit(?int $entityId = null): array
    {
        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat('700100');
        $identity = $resolved['identity'];

        if ($identity === null) {
            return ['submission' => null, 'error' => $resolved['reason']];
        }

        return app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'new_activation',
            [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'holder_name' => 'عميل',
            ],
            $this->shared->fresh()->public_code,
            null,
            'test',
            entityId: $entityId,
        );
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function link(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $entity->id, 'distribution_place_id' => $place->id],
            ['is_active' => true],
        );
    }
}
