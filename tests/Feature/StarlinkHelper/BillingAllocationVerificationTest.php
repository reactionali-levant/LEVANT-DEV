<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\StarlinkHelper\Services\Operations\BillingAllocationVerifier;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class BillingAllocationVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/starlink/billing-account/verify';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function operator(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false])->saveQuietly();

        return $u->fresh();
    }

    private function account(string $number = '1300', string $billing = 'bg.14.01'): StarlinkAccount
    {
        $a = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $a->forceFill(['billing_account' => $billing])->saveQuietly();

        return $a->fresh();
    }

    private function payload(array $changes = []): array
    {
        return $changes + [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1300@shamstar.site']],
            'billing_day' => 14,
            'expected_billing_email' => 'bg-14-01@shamstar.site',
            'expected_outcome' => 'already_assigned',
        ];
    }

    private function verify(User $user, array $changes = [], ?array $abilities = null): TestResponse
    {
        $token = $user->createToken('verify', $abilities ?? [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson(self::URL, $this->payload($changes));
    }

    public function test_assigned_comparison_returns_only_the_expected_target_and_does_not_write(): void
    {
        $account = $this->account();
        $user = $this->operator();
        $queries = [];
        DB::listen(function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });
        $result = app(BillingAllocationVerifier::class)->verify($user, $account, $this->payload());
        $this->assertTrue($result['verified']);
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql))));
        $this->verify($user)->assertOk()->assertExactJson([
            'verified' => true, 'outcome' => 'already_assigned', 'billing_email' => 'bg-14-01@shamstar.site',
            'reservation_id' => null, 'reservation_state' => null, 'expires_at' => null,
        ]);
        $this->assertDatabaseCount('billing_allocation_locks', 0);
        $this->assertDatabaseCount('billing_account_reservations', 0);
    }

    public function test_changed_target_wrong_day_or_domain_refuses_without_disclosing_the_real_target(): void
    {
        $this->account();
        $user = $this->operator();
        foreach ([['expected_billing_email' => 'bg-14-02@shamstar.site'], ['billing_day' => 15], ['expected_billing_email' => 'bg-14-01@evil.test']] as $change) {
            $r = $this->verify($user, $change)->assertStatus(409)->assertJsonPath('code', 'allocation_verification_failed');
            $this->assertStringNotContainsString('bg-14-01', $r->getContent());
        }
    }

    public function test_reserved_requires_active_personal_handle_and_unchanged_baseline(): void
    {
        $a = $this->account('1300', '');
        $u = $this->operator();
        $held = app(BillingAccountAllocator::class)->reserve($u, $a, 14)->reservation;
        $data = ['expected_outcome' => 'reserved', 'reservation_id' => $held->public_id, 'expected_billing_email' => 'bg-14@shamstar.site'];
        $this->verify($u, $data)->assertOk()->assertJsonPath('reservation_state', 'active');
        $this->verify($this->operator(), $data)->assertStatus(404)->assertJsonPath('code', 'reservation_not_found');
        $this->account('1301');
        $this->verify($u, $data + ['alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1301@shamstar.site']]])->assertStatus(404);
        $a->forceFill(['billing_account' => 'bg.14.03'])->saveQuietly();
        $this->verify($u, $data)->assertStatus(409);
    }

    public function test_expired_active_and_released_reservations_refuse_without_lazy_settlement(): void
    {
        $a = $this->account('1300', '');
        $u = $this->operator();
        $held = app(BillingAccountAllocator::class)->reserve($u, $a, 14)->reservation;
        $data = ['expected_outcome' => 'reserved', 'reservation_id' => $held->public_id, 'expected_billing_email' => 'bg-14@shamstar.site'];
        $held->forceFill(['expires_at' => now()->subSecond()])->saveQuietly();
        $this->verify($u, $data)->assertStatus(409);
        $this->assertSame('active', $held->fresh()->status);
        $this->assertSame(1, $held->fresh()->active_slot);
        $held->forceFill(['status' => 'released', 'active_slot' => null, 'expires_at' => now()->addMinute()])->saveQuietly();
        $this->verify($u, $data)->assertStatus(409);
    }

    public function test_committed_handle_is_readable_after_expiry_only_when_assignment_still_matches(): void
    {
        $a = $this->account('1300', '');
        $u = $this->operator();
        $allocator = app(BillingAccountAllocator::class);
        $held = $allocator->reserve($u, $a, 14)->reservation;
        $allocator->commit($u, $held, $a);
        $held->refresh()->forceFill(['expires_at' => now()->subHour()])->saveQuietly();
        $data = ['expected_outcome' => 'reserved', 'reservation_id' => $held->public_id, 'expected_billing_email' => 'bg-14@shamstar.site'];
        $this->verify($u, $data)->assertOk()->assertJsonPath('reservation_state', 'committed');
        $a->refresh()->forceFill(['billing_account' => 'bg.14.03'])->saveQuietly();
        $this->verify($u, $data)->assertStatus(409);
    }

    public function test_assigned_refuses_any_unsettled_hold_even_when_expired(): void
    {
        $a = $this->account('1300', '');
        $u = $this->operator();
        $held = app(BillingAccountAllocator::class)->reserve($u, $a, 14)->reservation;
        $a->forceFill(['billing_account' => 'bg.14.01'])->saveQuietly();
        $held->forceFill(['expires_at' => now()->subMinute()])->saveQuietly();
        $this->verify($u)->assertStatus(409);
        $this->assertSame('active', $held->fresh()->status);
    }

    public function test_person_and_token_gates_are_not_widened(): void
    {
        $this->account();
        $u = $this->operator();
        $this->postJson(self::URL, $this->payload())->assertUnauthorized();
        $this->verify($u, [], ['module.starlink.code.request'])->assertForbidden();
        $u->forceFill(['disabled_at' => now()])->saveQuietly();
        $this->verify($u)->assertUnauthorized();
        $this->expectException(\InvalidArgumentException::class);
        app(BillingAllocationVerifier::class)->verify($u->fresh(), $this->account('1301'), $this->payload());
    }

    public function test_cookie_session_and_a_person_without_operations_permission_are_refused(): void
    {
        $this->account();
        $user = $this->operator();
        $this->actingAs($user)->postJson(self::URL, $this->payload())->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $user->forceFill(['role' => User::ROLE_SENDER])->saveQuietly();
        $this->verify($user->fresh())->assertForbidden();
    }

    public function test_day_30_uses_28_and_expiry_boundary_is_not_active(): void
    {
        $account = $this->account('1300', 'bg.28.01');
        $user = $this->operator();
        $this->verify($user, ['billing_day' => 30, 'expected_billing_email' => 'bg-28-01@shamstar.site'])->assertOk();
        $account->forceFill(['billing_account' => ''])->saveQuietly();
        $held = app(BillingAccountAllocator::class)->reserve($user, $account, 30)->reservation;
        $this->freezeTime();
        $held->forceFill(['expires_at' => now()])->saveQuietly();
        $this->verify($user, ['billing_day' => 30, 'expected_outcome' => 'reserved', 'reservation_id' => $held->public_id, 'expected_billing_email' => 'bg-28@shamstar.site'])->assertStatus(409);
    }

    public function test_validation_and_identity_contradictions_do_not_fall_back_to_other_accounts(): void
    {
        $a = $this->account();
        $u = $this->operator();
        $this->verify($u, ['billing_account' => 'bg.14.99'])->assertStatus(422);
        $this->verify($u, ['expected_outcome' => 'reserved'])->assertStatus(422);
        $this->verify($u, ['reservation_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(422);
        $this->verify($u, ['alias_evidence' => [['source' => 'auth_user', 'email' => 'unknown@example.test']]])->assertStatus(422);
        $this->account('1301')->forceFill(['serial_number' => '4PBA068083778CT'])->saveQuietly();
        $this->verify($u, ['dish_serial_number' => '4PBA068083778CT'])->assertStatus(409)->assertJsonPath('code', 'device_registered_elsewhere');
        $this->assertSame('bg.14.01', $a->fresh()->billing_account);
    }
}
