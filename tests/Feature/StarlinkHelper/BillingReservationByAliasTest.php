<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A billing reservation for the account the company login names — no serial
 * required — with the device as validation, never as the key.
 */
final class BillingReservationByAliasTest extends TestCase
{
    use RefreshDatabase;

    private const RESERVE = '/api/starlink/billing-account/reservations';

    private const SERIAL = '4PBA068083778CT';

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
    }

    public function test_an_ahmadsyria_login_reserves_for_the_plain_number_without_any_serial(): void
    {
        $account = $this->account('1300');

        $this->reserve($this->operator(), ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->assertCreated()
            ->assertJsonPath('outcome', BillingAccountAllocator::OUTCOME_RESERVED)
            ->assertJsonPath('billing_account', 'bg.14')
            ->assertJsonPath('billing_email', 'bg-14@shamstar.site');

        $this->assertSame((int) $account->id, (int) BillingAccountReservation::query()->sole()->starlink_account_id);
    }

    public function test_an_ahmadsham_login_reserves_for_the_m_number_and_never_the_plain_one(): void
    {
        $plain = $this->account('271');
        $m = $this->account('M271', ['device_type' => DeviceType::Mini]);

        $this->reserve($this->operator(), ['alias_evidence' => $this->aliases('AhmadSham271@shamstar.site'), 'billing_day' => 14])
            ->assertCreated();

        $held = BillingAccountReservation::query()->sole();
        $this->assertSame((int) $m->id, (int) $held->starlink_account_id);
        $this->assertNotSame((int) $plain->id, (int) $held->starlink_account_id);
    }

    public function test_a_serial_already_on_the_named_account_is_accepted(): void
    {
        $this->account('1300', ['serial_number' => self::SERIAL]);

        $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'),
            'dish_serial_number' => self::SERIAL,
            'billing_day' => 14,
        ])->assertCreated();
    }

    public function test_a_serial_nobody_holds_yet_does_not_block(): void
    {
        $this->account('1300');

        $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'),
            'dish_serial_number' => self::SERIAL,
            'billing_day' => 14,
        ])->assertCreated();
    }

    public function test_a_device_registered_on_another_account_refuses_and_names_nothing(): void
    {
        $this->account('1300');
        $this->account('987654', ['serial_number' => self::SERIAL]);

        $response = $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'),
            'dish_serial_number' => self::SERIAL,
            'billing_day' => 14,
        ])->assertStatus(409)->assertJsonPath('code', 'device_registered_elsewhere');

        $this->assertStringNotContainsString('987654', (string) $response->getContent());
        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_the_device_check_reaches_accounts_outside_the_scope(): void
    {
        // The whole estate: a dish held by an account this employee cannot
        // see must still stop the mailbox landing on a second account.
        $user = $this->scopedOperator();
        $mine = $this->account('1300');
        $this->grantAccount($user, $mine);
        $this->account('987654', ['serial_number' => self::SERIAL]);

        $response = $this->reserve($user, [
            'alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'),
            'dish_serial_number' => self::SERIAL,
            'billing_day' => 14,
        ])->assertStatus(409)->assertJsonPath('code', 'device_registered_elsewhere');

        $this->assertStringNotContainsString('987654', (string) $response->getContent());
    }

    public function test_no_company_login_is_refused_and_never_downgraded_to_the_device(): void
    {
        $this->account('1300', ['serial_number' => self::SERIAL]);

        $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('person@gmail.com'),
            'dish_serial_number' => self::SERIAL,
            'billing_day' => 14,
        ])->assertStatus(422)->assertJsonPath('code', 'alias_missing');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_two_logins_naming_different_numbers_are_refused(): void
    {
        $this->account('271');
        $this->account('M271');

        $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('ahmadsyria271@shamstar.site', 'ahmadsham271@shamstar.site'),
            'billing_day' => 14,
        ])->assertStatus(409)->assertJsonPath('code', 'alias_ambiguous');
    }

    /**
     * The login's account is reserved whatever the operator's website scope.
     *
     * This asserted that an out-of-scope account answered like an absent one.
     * Under the Extension rule (owner, 2026-09-26) `starlink-operations.use`
     * reaches every account through the Extension, so the only refusal left
     * is an account LEVANT does not have.
     */
    public function test_the_logins_account_is_reserved_outside_the_website_scope_and_an_absent_one_is_not_matched(): void
    {
        $user = $this->scopedOperator();
        $account = $this->account('1300');

        $this->reserve($user, ['alias_evidence' => $this->aliases('ahmadsyria4040@shamstar.site'), 'billing_day' => 14])
            ->assertStatus(404)->assertJsonPath('code', 'account_not_matched');
        $this->reserve($user, ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->assertCreated()->assertJsonPath('billing_account', 'bg.14');

        $this->assertSame((int) $account->id, (int) BillingAccountReservation::query()->sole()->starlink_account_id);
    }

    public function test_an_existing_assignment_is_returned_not_reallocated(): void
    {
        $this->account('1300', ['billing_account' => 'bg.14']);

        $this->reserve($this->operator(), ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->assertOk()
            ->assertJsonPath('outcome', BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED)
            ->assertJsonPath('billing_account', 'bg.14');

        $this->assertSame(0, BillingAccountReservation::query()->count());
    }

    public function test_a_full_mailbox_moves_to_the_next_child_at_seventy_five(): void
    {
        for ($i = 1; $i <= BillingAccountAllocator::CAPACITY; $i++) {
            $this->account('9'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), ['billing_account' => 'bg.14']);
        }
        $this->account('1300');

        $this->reserve($this->operator(), ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->assertCreated()
            ->assertJsonPath('billing_account', BillingAccountKey::child(14, 1)->value)
            ->assertJsonPath('billing_email', 'bg-14-01@shamstar.site');
    }

    public function test_billing_days_past_twenty_eight_share_the_twenty_eight_family(): void
    {
        $this->account('1300');

        $this->reserve($this->operator(), ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 30])
            ->assertCreated()
            ->assertJsonPath('billing_account', 'bg.28');
    }

    public function test_a_lost_commit_never_allocates_a_second_mailbox(): void
    {
        $this->account('1300');
        $user = $this->operator();
        $body = ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14];

        $first = $this->reserve($user, $body)->assertCreated();
        // The commit never arrived; the employee presses again.
        $again = $this->reserve($user, $body);

        $this->assertSame($first->json('reservation_id'), $again->json('reservation_id'));
        $this->assertSame(1, BillingAccountReservation::query()->count());

        $this->withToken($this->token($user))->postJson(self::RESERVE.'/'.$first->json('reservation_id').'/commit')->assertOk();
        $this->reserve($user, $body)->assertOk()->assertJsonPath('outcome', BillingAccountAllocator::OUTCOME_ALREADY_ASSIGNED);
    }

    public function test_keeping_starlinks_mailbox_releases_the_reservation_with_that_reason(): void
    {
        $account = $this->account('1300');
        $user = $this->operator();
        $id = $this->reserve($user, ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->json('reservation_id');

        $this->withToken($this->token($user))->deleteJson(self::RESERVE.'/'.$id.'?reason=keep_starlink_mailbox')
            ->assertOk()
            ->assertJsonPath('outcome', 'released');

        $held = BillingAccountReservation::query()->sole();
        $this->assertSame(BillingAccountReservation::STATUS_RELEASED, $held->status);
        $this->assertNull($account->fresh()->billing_account);
        $audit = AuditEvent::query()->where('action', 'billing_account.released')->sole();
        $this->assertSame('keep_starlink_mailbox', $audit->metadata['reason']);
    }

    public function test_a_release_reason_outside_the_list_is_refused(): void
    {
        $this->account('1300');
        $user = $this->operator();
        $id = $this->reserve($user, ['alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'), 'billing_day' => 14])
            ->json('reservation_id');

        $this->withToken($this->token($user))->deleteJson(self::RESERVE.'/'.$id.'?reason=whatever')
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame(BillingAccountReservation::STATUS_ACTIVE, BillingAccountReservation::query()->sole()->status);
    }

    public function test_the_older_device_only_request_still_works(): void
    {
        $account = $this->account('1300', ['serial_number' => self::SERIAL]);

        $this->reserve($this->operator(), ['dish_serial_number' => self::SERIAL, 'billing_day' => 14])->assertCreated();

        $this->assertSame((int) $account->id, (int) BillingAccountReservation::query()->sole()->starlink_account_id);
    }

    public function test_neither_a_login_nor_a_device_is_refused(): void
    {
        $this->reserve($this->operator(), ['billing_day' => 14])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    public function test_the_client_still_cannot_choose_the_mailbox(): void
    {
        $this->account('1300');

        $this->reserve($this->operator(), [
            'alias_evidence' => $this->aliases('ahmadsyria1300@shamstar.site'),
            'billing_day' => 14,
            'billing_account' => 'bg.14.02',
        ])->assertStatus(422)->assertJsonPath('code', 'server_selects_billing_account');
    }

    // ---- helpers ----------------------------------------------------------------

    /** @param array<string,mixed> $body */
    private function reserve(User $user, array $body): TestResponse
    {
        return $this->withToken($this->token($user))->postJson(self::RESERVE, $body);
    }

    private function token(User $user): string
    {
        return $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }

    /** @return list<array{source:string,email:string}> */
    private function aliases(string ...$emails): array
    {
        return array_map(static fn (string $email): array => ['source' => 'auth_user', 'email' => $email], $emails);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill($attributes + [
            'device_type' => str_starts_with($number, 'M') ? DeviceType::Mini : DeviceType::Standard,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function operator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false])->saveQuietly();

        return $user->fresh();
    }

    private function scopedOperator(): User
    {
        $user = $this->operator();
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', PlatformPermissionService::ACCOUNTS_VIEW_ALL)
            ->delete();

        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'classification_id' => Classification::create(['name' => 'شركة أخرى'])->id,
            'granted_at' => now(),
            'granted_by_user_id' => $user->id,
        ])->save();

        return $user->fresh();
    }

    private function grantAccount(User $user, StarlinkAccount $account): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'starlink_account_id' => $account->id,
            'granted_at' => now(),
            'granted_by_user_id' => $user->id,
        ])->save();
    }
}
