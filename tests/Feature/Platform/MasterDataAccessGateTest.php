<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\MasterDataAccessGate;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One decision about the hierarchy, asked by everything that guards it.
 *
 * Master data was reachable three ways, each deciding for itself. `/hierarchy`
 * was gated by `RequireWorkspaceEntry`, which checks whether the menu contains
 * the entry — so the menu *was* the authorization, and adding the item to the
 * admin menu would have been what granted the admin the page. A menu describes
 * what somebody can do; it is never the reason they can do it.
 *
 * `MasterDataAccessGate` is that reason now, and the navigation asks it rather
 * than the other way round.
 *
 * The rule, in permissions rather than role names: a global master-data
 * permission means the whole estate, a scoped one means the assigned
 * classification and nothing without a usable assignment. Which resolves to
 * admin everything, classification supervisor its own branch, everybody else
 * nothing — but stays true when a role is added, which a deny-list would not.
 */
final class MasterDataAccessGateTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    /**
     * @return array<string,array{0:string,1:bool}>
     */
    public static function roles(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN, true],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR, true],
            'employee' => [User::ROLE_EMPLOYEE, false],
            'billing' => [User::ROLE_BILLING, false],
            'sender' => [User::ROLE_SENDER, false],
            'operator' => ['operator', false],
        ];
    }

    #[DataProvider('roles')]
    public function test_the_gate_admits_only_the_roles_that_administer_the_hierarchy(string $role, bool $allowed): void
    {
        $user = $this->user($role, assigned: true);

        $this->assertSame($allowed, app(MasterDataAccessGate::class)->allows($user));
    }

    #[DataProvider('roles')]
    public function test_the_menu_offers_the_entry_exactly_when_the_gate_allows_it(string $role, bool $allowed): void
    {
        // The property that makes the menu a description again. If these two ever
        // disagree, either somebody is shown a page they will be refused, or
        // denied one they are entitled to — and the first is what the old
        // arrangement produced.
        $user = $this->user($role, assigned: true);

        $keys = array_column(app(WorkspaceService::class)->for($user)['navigation'], 'key');

        $this->assertSame(
            app(MasterDataAccessGate::class)->allows($user),
            in_array('hierarchy', $keys, true),
            "the {$role} menu disagrees with the gate",
        );
    }

    // -- the assignment states, for the scoped role ------------------------------

    public function test_a_supervisor_without_an_assignment_is_refused(): void
    {
        // A scoped permission with nothing to scope to. Resolving it to the whole
        // estate would be the fail-open version of this bug.
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, assigned: false);

        $this->assertFalse(app(MasterDataAccessGate::class)->allows($user));
    }

    public function test_a_supervisor_assigned_at_the_wrong_level_is_refused(): void
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, assigned: false);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة'])->save();
        $this->grant($user, ['entity_id' => $entity->id]);

        $this->assertFalse(app(MasterDataAccessGate::class)->allows($user->fresh()));
    }

    public function test_two_assignments_refuse_rather_than_widen(): void
    {
        $other = Classification::create(['name' => 'شركة أخرى']);
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, assigned: true);
        $this->grant($user, ['classification_id' => $other->id]);

        $this->assertFalse(app(MasterDataAccessGate::class)->allows($user->fresh()));
    }

    // -- scope --------------------------------------------------------------------

    public function test_an_administrator_is_confined_to_nothing(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, assigned: false);

        $this->assertNull(app(MasterDataAccessGate::class)->classificationIdFor($admin));
    }

    public function test_a_supervisor_is_confined_to_its_own_classification(): void
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, assigned: true);

        $this->assertSame(
            (int) $this->classification->id,
            app(MasterDataAccessGate::class)->classificationIdFor($user),
        );
    }

    // -- disabled and anonymous ---------------------------------------------------

    #[DataProvider('roles')]
    public function test_a_disabled_user_is_refused_whatever_the_role(string $role, bool $allowedWhenEnabled): void
    {
        $user = $this->user($role, assigned: true);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse(app(MasterDataAccessGate::class)->allows($user->fresh()));

        // Stated so the case cannot quietly become vacuous: for the two roles
        // that would otherwise be admitted, this is a real refusal rather than
        // a role that was never allowed in the first place.
        if ($allowedWhenEnabled) {
            $this->assertTrue(app(MasterDataAccessGate::class)->allows($this->user($role, assigned: true)));
        }
    }

    public function test_an_anonymous_caller_is_refused(): void
    {
        // Null rather than a user object. The gate is called from places that may
        // not have resolved one, and `?->` on a missing actor must not read as
        // permission.
        $this->assertFalse(app(MasterDataAccessGate::class)->allows(null));
    }

    // -- helpers ---------------------------------------------------------------

    private function user(string $role, bool $assigned): User
    {
        $user = User::factory()->create(['email' => $role.'-'.uniqid().'@gate.test']);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        if ($assigned) {
            $target = $role === User::ROLE_SENDER
                ? ['entity_id' => $this->entityId()]
                : ['classification_id' => $this->classification->id];
            $this->grant($user, $target);
        }

        return $user->fresh();
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + [
            'user_id' => $user->id, 'granted_at' => now(),
        ])->save();
    }

    private function entityId(): int
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة-'.uniqid()])->save();

        return (int) $entity->id;
    }
}
