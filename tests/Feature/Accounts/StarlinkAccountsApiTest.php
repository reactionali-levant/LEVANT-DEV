<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Feature\StarlinkIntake\InteractsWithFreshAdmin;
use Tests\TestCase;

final class StarlinkAccountsApiTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_requires_authenticated_and_2fa_verified_user(): void
    {
        $this->getJson('/api/accounts/starlink-accounts')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user);
        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts')
            ->assertForbidden();
    }

    public function test_lists_accounts_with_expected_fields_and_pagination(): void
    {
        $this->freshAdmin();
        StarlinkAccount::createWithNumber([
            'account_number' => 'M500',
            'type' => 'Residential',
            'account_name' => 'حساب تجريبي',
            'serial_number' => 'SN-1',
            'kit_number' => 'KIT-1',
            'ut_number' => 'ut12345',
            'acc_number' => 'ACC-1',
            'service_status' => 'فعال',
        ]);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts')
            ->assertOk()
            ->assertJsonPath('items.0.account_number', 'M500')
            ->assertJsonPath('items.0.account_name', 'حساب تجريبي')
            ->assertJsonPath('items.0.service_status', 'فعال')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_search_and_filters_apply_to_account_listing(): void
    {
        $this->freshAdmin();
        StarlinkAccount::createWithNumber(['account_number' => 'M100', 'type' => 'A', 'ut_number' => 'ut-aaa-99999', 'service_status' => 'فعال']);
        StarlinkAccount::createWithNumber(['account_number' => 'M200', 'type' => 'B', 'ut_number' => 'ut-bbb-88888', 'service_status' => 'متوقف']);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts?search=99999&type=A&service_status='.urlencode('فعال'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.account_number', 'M100');
    }

    public function test_incomplete_inventory_filters_are_independent_and_combine_with_disabled_status(): void
    {
        $this->freshAdmin();
        $party = IntakeParty::query()->create(['name' => 'مدارس']);
        foreach ([
            ['account_number' => 'M301', 'device_type' => 'mini', 'classification_id' => null, 'allocation_order' => 1],
            ['account_number' => 'M302', 'device_type' => 'mini', 'classification_id' => $this->classificationFor($party), 'allocation_order' => null],
            ['account_number' => 'M303', 'device_type' => null, 'classification_id' => $this->classificationFor($party), 'allocation_order' => 3],
        ] as $attributes) {
            $account = StarlinkAccount::createWithNumber(['account_number' => $attributes['account_number']]);
            $account->forceFill($attributes + ['allocation_status' => AllocationStatus::Disabled])->save();
        }
        $complete = StarlinkAccount::createWithNumber(['account_number' => 'M304']);
        $complete->forceFill([
            'device_type' => 'mini', 'classification_id' => $this->classificationFor($party),
            'allocation_order' => 4, 'allocation_status' => AllocationStatus::Available,
        ])->save();

        foreach (['missing_classification', 'missing_allocation_order', 'missing_device_type'] as $filter) {
            $this->withHeaders(['Referer' => 'http://localhost/'])
                ->getJson('/api/accounts/starlink-accounts?allocation_status=disabled&'.$filter.'=1')
                ->assertOk()->assertJsonPath('meta.total', 1);
        }
    }

    public function test_import_capability_uses_current_explicit_grant_not_admin_status(): void
    {
        $admin = $this->freshAdmin();
        $permissions = app(PlatformPermissionService::class);

        $this->withHeaders(['Referer' => 'http://localhost/'])->getJson('/api/accounts/starlink-accounts/filters')->assertOk()
            ->assertJsonPath('capabilities.can_import', false);
        $permissions->bootstrapGrant($admin, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $this->withHeaders(['Referer' => 'http://localhost/'])->getJson('/api/accounts/starlink-accounts/filters')->assertOk()
            ->assertJsonPath('capabilities.can_import', true);

        PlatformUserPermission::query()->where('user_id', $admin->id)->delete();
        $this->withHeaders(['Referer' => 'http://localhost/'])->getJson('/api/accounts/starlink-accounts/filters')->assertOk()
            ->assertJsonPath('capabilities.can_import', false);

        $permissions->bootstrapGrant($admin, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $admin->forceFill(['disabled_at' => now()])->save();
        $this->assertFalse($permissions->hasExplicitPermission($admin->fresh(), PlatformPermissionService::ACCOUNTS_IMPORT));
    }

    public function test_filter_options_return_distinct_values(): void
    {
        $this->freshAdmin();
        StarlinkAccount::createWithNumber(['account_number' => 'M100', 'type' => 'A', 'service_status' => 'فعال']);
        StarlinkAccount::createWithNumber(['account_number' => 'M200', 'type' => 'A', 'service_status' => 'متوقف']);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts/filters')
            ->assertOk()
            ->assertJsonPath('types.0', 'A')
            ->assertJsonPath('service_statuses.0', 'فعال')
            ->assertJsonPath('service_statuses.1', 'متوقف');
    }
}
