<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\PendingClassificationService;
use App\Modules\Accounts\ValueObjects\PendingClassificationName;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\StarlinkIntake\InteractsWithFreshAdmin;
use Tests\TestCase;

final class PendingClassificationTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    /**
     * Restated for V2: mapping answers "which classification" and writes
     * exactly that. The old boundary also pushed complete rows into the
     * allocation queue; the queue is gone, and pool membership is a
     * deliberate `جاهز للتفعيل` status decision made per account afterwards.
     */
    public function test_pending_name_list_and_bulk_mapping_assign_the_classification_only(): void
    {
        $actor = $this->importer();
        $pending = PendingClassificationName::from('جهة معلقة');
        $complete = $this->pendingAccount('701', $pending->value, $pending->hash, 1);
        $incomplete = $this->pendingAccount('702', $pending->value, $pending->hash, null);
        $party = Classification::create(['name' => 'جهة رسمية']);
        $service = app(PendingClassificationService::class);

        $list = $service->list($actor);
        $this->assertSame('جهة معلقة', $list['items'][0]['name']);
        $this->assertSame(2, $list['items'][0]['account_count']);
        $result = $service->map($actor, $pending->hash, $party->id);

        $this->assertSame(['mapped' => 2, 'classification_id' => $party->id], $result);
        // Nothing about allocation moved — for either row.
        $this->assertSame(AllocationStatus::Disabled, $complete->fresh()->allocation_status);
        $this->assertSame(AllocationStatus::Disabled, $incomplete->fresh()->allocation_status);
        $this->assertSame($party->id, $complete->fresh()->classification_id);
        $this->assertSame($party->id, $incomplete->fresh()->classification_id);
        $this->assertNull($complete->fresh()->pending_classification_name);
        $this->assertNull($incomplete->fresh()->pending_classification_hash);
        $this->assertDatabaseHas('audit_events', ['action' => 'accounts.pending_classification_mapped', 'result' => 'success']);
    }

    public function test_mapping_preserves_activated_business_state_with_pending_classification(): void
    {
        $actor = $this->importer();
        $pending = PendingClassificationName::from('جهة معلقة مفعلة');
        $activated = $this->pendingAccount(
            '705', $pending->value, $pending->hash, null,
            AllocationStatus::Activated, 'فعال',
        );
        $party = Classification::create(['name' => 'جهة رسمية']);

        $result = app(PendingClassificationService::class)->map($actor, $pending->hash, $party->id);

        $this->assertSame(1, $result['mapped']);
        $this->assertSame(AllocationStatus::Activated, $activated->fresh()->allocation_status);
        $this->assertSame('فعال', $activated->fresh()->service_status);
        $this->assertSame($party->id, $activated->fresh()->classification_id);
        $this->assertNull($activated->fresh()->pending_classification_hash);
    }

    /**
     * Restated for V2, reversing the old boundary deliberately: allocation
     * orders retired with the queue, so a legacy order collision in the
     * target classification is no longer a reason to refuse the mapping —
     * mapping writes no allocation column that could collide. The stale
     * numbers become inert history the contract phase drops.
     */
    public function test_mapping_ignores_legacy_order_collisions_in_the_target(): void
    {
        $actor = $this->importer();
        $pending = PendingClassificationName::from('جهة معلقة متعارضة');
        $pendingAccount = $this->pendingAccount('706', $pending->value, $pending->hash, 1);
        $party = Classification::create(['name' => 'جهة رسمية']);
        $occupied = StarlinkAccount::createWithNumber(['account_number' => '707', 'service_status' => 'غير فعال']);
        $occupied->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $party->id,
            'allocation_order' => 1,
        ])->save();

        $result = app(PendingClassificationService::class)->map($actor, $pending->hash, $party->id);

        $this->assertSame(['mapped' => 1, 'classification_id' => $party->id], $result);
        $this->assertSame($party->id, $pendingAccount->fresh()->classification_id);
        $this->assertSame(AllocationStatus::Disabled, $pendingAccount->fresh()->allocation_status);
    }

    public function test_mapping_requires_current_explicit_permission_and_current_enabled_actor(): void
    {
        $actor = $this->importer();
        $pending = PendingClassificationName::from('جهة معلقة');
        $this->pendingAccount('703', $pending->value, $pending->hash, 1);
        $party = Classification::create(['name' => 'جهة رسمية']);
        PlatformUserPermission::query()->where('user_id', $actor->id)->delete();

        try {
            app(PendingClassificationService::class)->map($actor, $pending->hash, $party->id);
            $this->fail('Expected explicit permission denial.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('permission_denied', $e->getMessage());
        }
        $this->assertDatabaseHas('starlink_accounts', [
            'account_number' => '703', 'pending_classification_hash' => $pending->hash,
            'allocation_status' => 'disabled',
        ]);

        app(PlatformPermissionService::class)->bootstrapGrant($actor, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $actor->forceFill(['disabled_at' => now()])->save();
        $this->expectException(InvalidArgumentException::class);
        app(PendingClassificationService::class)->map($actor, $pending->hash, $party->id);
    }

    public function test_mapping_http_path_requires_fresh_two_factor_and_maps_through_service(): void
    {
        $actor = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant($actor, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $pending = PendingClassificationName::from('جهة معلقة');
        $this->pendingAccount('704', $pending->value, $pending->hash, 1);
        $party = Classification::create(['name' => 'جهة رسمية']);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/platform/admin/accounts/pending-classifications')
            ->assertOk()->assertJsonPath('items.0.name', 'جهة معلقة')->assertJsonPath('items.0.account_count', 1);
        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts?allocation_status=disabled&pending_classification_key='.$pending->hash)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('items.0.pending_classification_name', 'جهة معلقة');

        $this->withSession(['2fa_verified_at' => now()->subMinutes(16)->timestamp])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->postJson('/api/platform/admin/accounts/pending-classifications/map', [
                'pending_key' => $pending->hash, 'classification_id' => $party->id,
            ])->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');

        $this->withSession(['2fa_verified_at' => now()->timestamp])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->postJson('/api/platform/admin/accounts/pending-classifications/map', [
                'pending_key' => $pending->hash, 'classification_id' => $party->id,
            ])->assertOk()->assertJsonPath('result.mapped', 1);
    }

    private function importer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant($user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);

        return $user;
    }

    private function pendingAccount(
        string $number,
        string $name,
        string $hash,
        ?int $order,
        AllocationStatus $status = AllocationStatus::Disabled,
        string $serviceStatus = 'غير فعال',
    ): StarlinkAccount {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'allocation_status' => $status,
            'service_status' => $serviceStatus,
            'allocation_order' => $order,
            'pending_classification_name' => $name,
            'pending_classification_hash' => $hash,
        ])->save();

        return $account;
    }
}
