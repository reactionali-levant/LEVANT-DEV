<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * Row visibility is fail-closed and inherits downward. The same resolver serves
 * the web list, exports and the Telegram bot, so these cases are the whole
 * authorization contract for account data.
 */
final class AccountScopeResolverTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Classification $classificationA;

    private Entity $entityA1;

    private Entity $entityA2;

    private DistributionPlace $placeA1a;

    private DistributionPlace $placeA1b;

    private Classification $classificationB;

    private Entity $entityB1;

    private DistributionPlace $placeB1a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classificationA = Classification::create(['name' => 'تصنيف أ']);
        $this->entityA1 = $this->entity($this->classificationA, 'جهة أ١');
        $this->entityA2 = $this->entity($this->classificationA, 'جهة أ٢');
        $this->placeA1a = $this->place($this->entityA1, 'مكان أ١أ');
        $this->placeA1b = $this->place($this->entityA1, 'مكان أ١ب');

        $this->classificationB = Classification::create(['name' => 'تصنيف ب']);
        $this->entityB1 = $this->entity($this->classificationB, 'جهة ب١');
        $this->placeB1a = $this->place($this->entityB1, 'مكان ب١أ');

        $this->account('100', $this->placeA1a);
        $this->account('101', $this->placeA1b);
        $this->account('200', $this->place($this->entityA2, 'مكان أ٢أ'));
        $this->account('300', $this->placeB1a);
    }

    public function test_a_viewer_without_global_visibility_and_without_grants_sees_nothing(): void
    {
        // An employee sees everything by role now, so "no grants" only means
        // "no rows" once global visibility is withdrawn. Without that this
        // would be asserting the opposite of what it reads.
        $user = User::factory()->create();
        $this->withdrawGlobalAccountVisibility($user);

        $this->assertSame(0, $this->visibleCount($user));
    }

    public function test_an_employee_sees_every_account_without_any_grant(): void
    {
        // The role foundation's headline change: an internal operator no
        // longer needs a hand-issued grant per branch.
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->assertGreaterThan(0, $this->visibleCount($user));
        $this->assertTrue(app(AccountScopeResolver::class)->resolve($user)->seesEverything);
    }

    public function test_billing_sees_nothing_even_holding_a_grant(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($user, 'classification_id', $this->classificationA->id);

        $this->assertSame(0, $this->visibleCount($user));
    }

    public function test_disabled_user_sees_nothing_even_with_grants(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'classification_id', $this->classificationA->id);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertSame(0, $this->visibleCount($user->fresh()));
    }

    public function test_classification_grant_inherits_every_entity_and_place_beneath_it(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'classification_id', $this->classificationA->id);

        $this->assertSame(['100', '101', '200'], $this->visibleNumbers($user));
    }

    public function test_entity_grant_inherits_its_places_only(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'entity_id', $this->entityA1->id);

        $this->assertSame(['100', '101'], $this->visibleNumbers($user));
    }

    public function test_place_grant_covers_that_place_only(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'distribution_place_id', $this->placeA1a->id);

        $this->assertSame(['100'], $this->visibleNumbers($user));
    }

    public function test_multiple_grants_are_unioned_across_levels(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'distribution_place_id', $this->placeA1a->id);
        $this->grant($user, 'entity_id', $this->entityB1->id);

        $this->assertSame(['100', '300'], $this->visibleNumbers($user));
    }

    public function test_view_all_permission_bypasses_grants_entirely(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->assertSame(['100', '101', '200', '300'], $this->visibleNumbers($user));
    }

    public function test_assignable_ids_follow_the_same_inheritance(): void
    {
        $user = User::factory()->create();
        $this->grant($user, 'entity_id', $this->entityA1->id);
        $resolver = app(AccountScopeResolver::class);

        $this->assertSame([$this->classificationA->id], $resolver->assignableClassificationIds($user));
        $this->assertSame([$this->entityA1->id], $resolver->assignableEntityIds($user));
        $this->assertEqualsCanonicalizing(
            [$this->placeA1a->id, $this->placeA1b->id],
            $resolver->assignablePlaceIds($user),
        );
    }

    public function test_view_all_reports_no_assignment_restriction(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $resolver = app(AccountScopeResolver::class);

        $this->assertNull($resolver->assignableClassificationIds($user));
        $this->assertNull($resolver->assignableEntityIds($user));
        $this->assertNull($resolver->assignablePlaceIds($user));
    }

    /** @return list<string> */
    private function visibleNumbers(User $user): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user)
            ->orderBy('account_number')
            ->pluck('account_number')
            ->all();
    }

    private function visibleCount(User $user): int
    {
        return app(AccountScopeResolver::class)->apply(StarlinkAccount::query(), $user)->count();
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

    private function account(string $number, DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
    }

    private function grant(User $user, string $column, int $id): void
    {
        // Granting an explicit scope means this user is scope-limited, so the
        // role's global visibility goes first. See the trait for why.
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            $column => $id,
            'granted_at' => now(),
        ])->save();
    }
}
