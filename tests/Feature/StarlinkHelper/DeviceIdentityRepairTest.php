<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * The owner's M1696 regression, end to end on the server: LEVANT's KIT made
 * stale on purpose, the page still naming the account by its serial and UT.
 *
 * The panel's answer says the KIT differs; «مزامنة LEVANT» — the existing
 * Provider Sync, no new writer — repairs it from Starlink's evidence, and the
 * next read says synced. A sync that cannot repair (a conflict) leaves the
 * difference standing.
 */
final class DeviceIdentityRepairTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RateLimiter::clear('starlink-ops:1');
        $this->admin = User::factory()->admin()->create();
        $this->bindFakeSyncAccess();
    }

    public function test_a_sync_repairs_the_stale_kit_and_the_next_read_is_synced(): void
    {
        $account = $this->account('1300', ['serial_number' => self::SERIAL, 'kit_number' => 'KIT-OLD-STALE', 'ut_number' => 'ut'.self::UT]);

        $this->context()->assertOk()
            ->assertJsonPath('account.account_number', '1300')
            ->assertJsonPath('account.details.device_comparison.state', 'mismatch')
            ->assertJsonPath('account.details.device_comparison.fields.kit.stored', 'KIT-OLD-STALE')
            ->assertJsonPath('account.details.device_comparison.fields.kit.provider', self::KIT);

        $result = $this->sync($this->admin, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame(self::KIT, $account->fresh()->kit_number, 'Provider Sync, the one writer, repaired it');
        $this->context()->assertOk()->assertJsonPath('account.details.device_comparison.state', 'synced');
    }

    public function test_a_sync_that_cannot_repair_leaves_the_difference_standing(): void
    {
        $account = $this->account('1300', ['serial_number' => self::SERIAL, 'kit_number' => 'KIT-OLD-STALE']);
        // Starlink's KIT is held by another account: a conflict, never repaired.
        $this->account('1301', ['kit_number' => self::KIT]);

        $result = $this->sync($this->admin, $this->snapshot());

        $this->assertNotSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame('KIT-OLD-STALE', $account->fresh()->kit_number);
        $this->context(['dish_serial_number' => self::SERIAL])->assertOk()
            ->assertJsonPath('account.details.device_comparison.fields.serial.state', 'same');
        $this->context()->assertStatus(409)->assertJsonPath('code', 'device_registered_elsewhere');
    }

    /**
     * Another dish under the same login: the panel calls it `different_device`
     * because that is exactly what a sync refuses — the two rules are one rule,
     * and the panel never asks for a sync that cannot repair.
     */
    public function test_a_different_device_is_what_a_sync_refuses_and_nothing_is_written(): void
    {
        $account = $this->account('1300', ['serial_number' => '4PBA099999999XX', 'kit_number' => 'KIT-ANOTHER-DISH', 'ut_number' => null]);

        $this->context()->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'different_device')
            ->assertJsonPath('account.details.device_comparison.physical_match', false);

        $result = $this->sync($this->admin, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $result->outcome);
        $this->assertSame('KIT-ANOTHER-DISH', $account->fresh()->kit_number, 'a sync replaced a known device');
        $this->context()->assertOk()->assertJsonPath('account.details.device_comparison.state', 'different_device');
    }

    /** @param array<string,string>|null $device the page's live evidence; Starlink's three by default */
    private function context(?array $device = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->admin->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson('/api/starlink/operations/account-context', [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1300@shamstar.site']],
        ] + ($device ?? ['dish_serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'user_terminal_id' => self::UT]));
    }
}
