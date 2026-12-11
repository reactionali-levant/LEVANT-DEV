<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Shared fixtures for the roles / permissions / scope tests.
 *
 * Two branches with two accounts each, so every scope assertion has a row it
 * must see AND a row it must not — an assertion that only ever finds the
 * expected rows cannot tell "scoped correctly" from "sees everything".
 */
abstract class AccessControlTestCase extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    protected Classification $north;

    protected Classification $south;

    protected Entity $northEntity;

    protected Entity $northSecondEntity;

    protected Entity $southEntity;

    protected DistributionPlace $northPlace;

    protected DistributionPlace $northSecondPlace;

    protected DistributionPlace $southPlace;

    /** north / first entity / first place */
    protected StarlinkAccount $n1;

    /** north / second entity / second place */
    protected StarlinkAccount $n2;

    /** south */
    protected StarlinkAccount $s1;

    /** south */
    protected StarlinkAccount $s2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->north = Classification::create(['name' => 'شركة الشمال']);
        $this->south = Classification::create(['name' => 'شركة الجنوب']);
        $this->northEntity = $this->entity($this->north, 'فرع الشمال الأول');
        $this->northSecondEntity = $this->entity($this->north, 'فرع الشمال الثاني');
        $this->southEntity = $this->entity($this->south, 'فرع الجنوب');
        $this->northPlace = $this->place($this->northEntity, 'مستودع الشمال');
        $this->northSecondPlace = $this->place($this->northSecondEntity, 'مستودع الشمال الثاني');
        $this->southPlace = $this->place($this->southEntity, 'مستودع الجنوب');

        $this->n1 = $this->account('101', $this->northPlace);
        $this->n2 = $this->account('102', $this->northSecondPlace);
        $this->s1 = $this->account('201', $this->southPlace);
        $this->s2 = $this->account('202', $this->southPlace);
    }

    protected function user(string $role, ?string $email = null): User
    {
        $user = User::factory()->create([
            'email' => $email ?? $role.'-'.uniqid().'@access.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    /** An administrator holding `platform.permissions.manage` and scope management by name. */
    protected function manager(): User
    {
        $manager = $this->user(User::ROLE_ADMIN, 'manager-'.uniqid().'@access.test');
        $this->grantNamed($manager, PlatformPermissionService::PERMISSIONS_MANAGE);
        $this->grantNamed($manager, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        return $manager->fresh();
    }

    protected function grantNamed(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant($user, $permission, new GrantExplicitPermissionCommand);
    }

    protected function login(User $user): User
    {
        $this->signInVerified($user);

        return $user->fresh();
    }

    /**
     * A custom role written straight to the tables, for tests that are about
     * EVALUATION rather than about the role editor.
     *
     * @param  list<string>  $permissions
     */
    protected function customRole(string $key, array $permissions, bool $scopeAll = false): PlatformRole
    {
        $role = new PlatformRole;
        $role->forceFill([
            'key' => $key,
            'name' => 'دور '.$key,
            'is_system' => false,
            'is_active' => true,
            'lock_version' => 1,
        ])->save();

        $keys = $scopeAll ? [...$permissions, PlatformPermissionService::SCOPE_DEFAULT_KEY] : $permissions;
        foreach ($keys as $key2) {
            DB::table('platform_permissions')->insertOrIgnore(['key' => $key2, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('platform_role_permissions')->insertOrIgnore([
                'role' => $key,
                'permission_id' => DB::table('platform_permissions')->where('key', $key2)->value('id'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $role->fresh();
    }

    protected function rowOverride(User $user, string $permission, string $effect): void
    {
        DB::table('platform_permissions')->insertOrIgnore(['key' => $permission, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => DB::table('platform_permissions')->where('key', $permission)->value('id')],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    protected function allows(User $user, string $permission): bool
    {
        return app(PlatformPermissionService::class)->allows($user->fresh(), $permission);
    }

    /** @return list<string> */
    protected function visibleNumbers(User $user): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user->fresh())
            ->orderBy('account_number')
            ->pluck('account_number')
            ->map(fn ($number): string => (string) $number)
            ->all();
    }

    protected function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    protected function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    protected function account(string $number, DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
        ])->save();

        return $account->fresh();
    }
}
