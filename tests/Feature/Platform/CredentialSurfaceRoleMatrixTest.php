<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The credential-minting surface, exercised as every actor.
 *
 * These endpoints do not read data — they create accounts, reset passwords,
 * clear somebody's second factor, revoke their sessions and hand out
 * permissions. Reaching any of them is equivalent to becoming another user, so
 * this is the first surface in the audit's risk order.
 *
 * ## Why behavioural, not structural
 *
 * `RouteAuthorizationClassificationTest` proves every route declares a decision.
 * It cannot prove the decision works. `EnsureAdmin` is one line of middleware
 * standing between a sender and `POST /users/invite`, and nothing in the suite
 * had ever sent that request as a sender to find out.
 *
 * So every case here is a real request from a real session. The matrix is
 * deliberately exhaustive rather than representative: eleven routes against
 * eight actors, because "an employee cannot invite users" and "a supervisor
 * cannot invite users" are different claims and only testing one of them leaves
 * the other to a code reviewer's memory.
 *
 * ## The two actors that are not roles
 *
 * `disabled` and `anonymous` are included because they fail at a different layer
 * — authentication, not authorization — and a guard that only ever refuses on
 * role can pass while the layer beneath it is broken. Both are asserted as
 * refused rather than as a specific status, since which layer says no first is
 * not the promise being made.
 */
final class CredentialSurfaceRoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every route on this surface, with a body that would succeed if allowed.
     *
     * The bodies matter. A request that 422s tells you nothing about
     * authorization, so each one is shaped well enough to reach the guard and,
     * for an admin, to get past it.
     *
     * @return array<string,array{0:string,1:string,2:array<string,mixed>}>
     */
    public static function routes(): array
    {
        return [
            'invite a user' => ['POST', '/api/platform/admin/users/invite', [
                'email' => 'invited@matrix.test', 'name' => 'Invited', 'role' => User::ROLE_EMPLOYEE,
            ]],
            'disable a user' => ['POST', '/api/platform/admin/users/{id}/disable', []],
            'reset a password' => ['POST', '/api/platform/admin/users/{id}/reset-password', []],
            'reset a second factor' => ['POST', '/api/platform/admin/users/{id}/reset-2fa', []],
            'revoke every session' => ['POST', '/api/platform/admin/users/{id}/revoke-all-tokens', []],
            'read account access' => ['GET', '/api/platform/admin/starlink/users/{id}/accounts', []],
            'grant account access' => ['POST', '/api/platform/admin/starlink/users/{id}/accounts', [
                'starlink_account_id' => 1,
            ]],
            'delete a user' => ['DELETE', '/api/platform/admin/users/{id}', []],
        ];
    }

    /**
     * @return array<string,array{0:string,1:bool}>
     */
    public static function actors(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN, true],
            'employee' => [User::ROLE_EMPLOYEE, false],
            'billing' => [User::ROLE_BILLING, false],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR, false],
            'sender' => [User::ROLE_SENDER, false],
            'operator' => ['operator', false],
        ];
    }

    /**
     * @return array<string,array{0:string,1:string,2:array<string,mixed>,3:string,4:bool}>
     */
    public static function matrix(): array
    {
        $cases = [];
        foreach (self::routes() as $routeName => [$method, $uri, $body]) {
            foreach (self::actors() as $actorName => [$role, $allowed]) {
                $cases[$actorName.' — '.$routeName] = [$method, $uri, $body, $role, $allowed];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string,mixed>  $body
     */
    #[DataProvider('matrix')]
    public function test_only_an_administrator_reaches_the_credential_surface(
        string $method,
        string $uri,
        array $body,
        string $role,
        bool $allowed,
    ): void {
        $victim = User::factory()->create(['email' => 'victim@matrix.test']);
        $victim->forceFill(['role' => User::ROLE_EMPLOYEE])->save();

        $this->login($role);

        $response = $this->json($method, str_replace('{id}', (string) $victim->id, $uri), $body);

        if ($allowed) {
            // Not asserting success — several of these legitimately answer 404 or
            // 422 on a fixture this thin. What matters is that the guard let them
            // through, so a green row means "reached the controller".
            $this->assertNotSame(403, $response->status(), 'an administrator was refused');
        } else {
            $response->assertStatus(403);
            // The refusal must not describe what was being protected.
            $this->assertStringNotContainsString('victim@matrix.test', (string) $response->getContent());
        }
    }

    /**
     * @param  array<string,mixed>  $body
     */
    #[DataProvider('routes')]
    public function test_an_anonymous_caller_reaches_nothing_on_this_surface(string $method, string $uri, array $body): void
    {
        $victim = User::factory()->create();

        $status = $this->json($method, str_replace('{id}', (string) $victim->id, $uri), $body)->status();

        $this->assertContains($status, [401, 403, 419], 'an unauthenticated caller was not refused');
    }

    /**
     * @param  array<string,mixed>  $body
     */
    #[DataProvider('routes')]
    public function test_a_disabled_administrator_reaches_nothing_on_this_surface(string $method, string $uri, array $body): void
    {
        // The case a role check alone would miss. This actor holds the role that
        // is allowed; what they no longer hold is an account.
        $victim = User::factory()->create();

        $admin = $this->login(User::ROLE_ADMIN);
        $admin->forceFill(['disabled_at' => now()])->save();

        $status = $this->json($method, str_replace('{id}', (string) $victim->id, $uri), $body)->status();

        $this->assertContains($status, [401, 403], 'a disabled administrator reached the credential surface');
    }

    // -- forged input -----------------------------------------------------------

    public function test_a_sender_cannot_invite_themselves_into_a_higher_role(): void
    {
        // The shape of the attempt worth testing: not "can a sender call this",
        // which is covered above, but whether anything in the body is read before
        // the guard runs. Nothing here should ever be parsed.
        $this->login(User::ROLE_SENDER);

        $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'escalated@matrix.test',
            'name' => 'Escalated',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->assertStatus(403);

        $this->assertDatabaseMissing('user_invites', ['email' => 'escalated@matrix.test']);
        $this->assertDatabaseMissing('users', ['email' => 'escalated@matrix.test']);
    }

    public function test_a_forged_admin_flag_in_the_session_user_grants_nothing(): void
    {
        // `is_admin` is a column, and a sender holding it would be an admin. The
        // guard must read the persisted user, not anything the request supplied.
        $this->login(User::ROLE_SENDER);

        $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'forged@matrix.test',
            'name' => 'Forged',
            'role' => User::ROLE_EMPLOYEE,
            'is_admin' => 1,
            'role_override' => User::ROLE_ADMIN,
        ])->assertStatus(403);

        $this->assertDatabaseMissing('user_invites', ['email' => 'forged@matrix.test']);
        $this->assertDatabaseMissing('users', ['email' => 'forged@matrix.test']);
    }

    public function test_an_administrator_can_actually_invite(): void
    {
        // The positive control. Without it every assertion above would still pass
        // against a surface that refuses everybody, which is a working lock on a
        // door nobody can open.
        $this->login(User::ROLE_ADMIN);

        $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'genuine@matrix.test',
            'name' => 'Genuine',
            'role' => User::ROLE_EMPLOYEE,
        ])->assertSuccessful();

        // An invitation, not a user. The account is created when the invitation
        // is accepted, which is why the escalation cases above assert on
        // `user_invites` too — a refused invite must not leave one behind.
        $this->assertDatabaseHas('user_invites', ['email' => 'genuine@matrix.test']);
        $this->assertDatabaseMissing('users', ['email' => 'genuine@matrix.test']);
    }

    // -- a tier above admin -----------------------------------------------------

    /**
     * @return array<string,array{0:string,1:string,2:array<string,mixed>}>
     */
    public static function permissionRoutes(): array
    {
        return [
            'read' => ['GET', '/api/platform/admin/users/{id}/explicit-permissions', []],
            'grant' => ['POST', '/api/platform/admin/users/{id}/explicit-permissions', [
                'permission' => 'starlink-accounts.export',
            ]],
            'revoke' => ['DELETE', '/api/platform/admin/users/{id}/explicit-permissions', [
                'permission' => 'starlink-accounts.export',
            ]],
        ];
    }

    /**
     * Handing out permissions needs more than being an administrator.
     *
     * These three sit behind `hasExplicitPermission(PERMISSIONS_MANAGE)`, which
     * is granted per person and never by a role — so a plain admin is refused.
     * I had them in the matrix above expecting admin to pass, and they failed;
     * the guarantee is stronger than I assumed, and it is worth asserting on
     * purpose rather than discovering again.
     *
     * The property: the one capability that can hand out every other capability
     * is not reachable by holding a role.
     *
     * @param  array<string,mixed>  $body
     */
    #[DataProvider('permissionRoutes')]
    public function test_managing_permissions_is_refused_to_a_plain_administrator(string $method, string $uri, array $body): void
    {
        $victim = User::factory()->create();

        $this->login(User::ROLE_ADMIN);

        $this->json($method, str_replace('{id}', (string) $victim->id, $uri), $body)->assertStatus(403);
    }

    /**
     * @param  array<string,mixed>  $body
     */
    #[DataProvider('permissionRoutes')]
    public function test_an_administrator_holding_the_explicit_grant_reaches_them(string $method, string $uri, array $body): void
    {
        // The positive control for the tier. Without it the three assertions
        // above would pass against an endpoint that refuses everybody.
        $victim = User::factory()->create();

        $admin = $this->login(User::ROLE_ADMIN);

        // Seeded directly rather than through grantExplicitPermission(), which
        // itself requires the granter to hold PERMISSIONS_MANAGE — there is no
        // first holder to bootstrap from inside the API, which is the point of
        // the tier and not a gap.
        $this->grantExplicitly($admin, PlatformPermissionService::PERMISSIONS_MANAGE);

        $response = $this->json($method, str_replace('{id}', (string) $victim->id, $uri), $body);

        $this->assertNotSame(403, $response->status(), 'the explicit grant did not open the route');
    }

    // -- helpers ---------------------------------------------------------------

    private function grantExplicitly(User $user, string $permission): void
    {
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id');
        if ($id === null) {
            $id = DB::table('platform_permissions')->insertGetId([
                'key' => $permission, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // insert(), not insertOrIgnore(): `granted_at` is NOT NULL and my first
        // version omitted it, so the row was silently dropped and the test
        // reported the route as closed when the grant had never been made. A
        // helper that can fail quietly is a helper that lies about the fixture.
        DB::table('platform_user_permissions')->insert([
            'user_id' => $user->id, 'permission_id' => $id,
            'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'@matrix.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
