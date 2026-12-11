<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may pair a browser extension, and who may not.
 *
 * A sender was found holding the الأجهزة المقترنة card in production. The card
 * was the visible half; the whole of it was that `GET /extension-tokens`,
 * `POST /pairing` and `DELETE /extension-tokens/{id}` carried authentication —
 * and, for the last two, fresh 2FA — with no authorization decision anywhere.
 * Not in middleware, and not in `ExtensionTokensController` or
 * `PairingController` either.
 *
 * `POST /pairing` mints a future bearer-token grant. Its own route comment says
 * so. A sender could call it.
 *
 * The reason it survived is worth stating in the file that closes it: every
 * assertion in `RouteAuthorizationMatrixTest` is about authentication or session
 * freshness, and none is about authorization. An authenticated, 2FA-fresh,
 * entirely unguarded endpoint was indistinguishable from a correct one, so the
 * suite was green the whole time.
 *
 * These tests therefore exercise the endpoints as each role, rather than reading
 * the route table. Hiding the React card would have satisfied a middleware
 * assertion and left every endpoint open.
 */
final class PairedDeviceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    // -- who is allowed ---------------------------------------------------------

    /**
     * @return list<array{0:string,1:bool}>
     */
    public static function roles(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN, true],
            'employee' => [User::ROLE_EMPLOYEE, true],
            // Billing is an allow-list role: `deniedToBilling()` refuses every
            // key absent from BILLING_ALLOWED before the role table is read, so
            // this case fails unless the key is named in both places.
            'billing' => [User::ROLE_BILLING, true],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR, false],
            'sender' => [User::ROLE_SENDER, false],
            'operator' => ['operator', false],
        ];
    }

    #[DataProvider('roles')]
    public function test_listing_paired_devices_follows_the_permission(string $role, bool $allowed): void
    {
        $this->login($role);

        $response = $this->getJson('/api/platform/extension-tokens');

        $response->assertStatus($allowed ? 200 : 403);
        if (! $allowed) {
            // The key is never named back to a caller who does not hold it.
            $response->assertJsonPath('code', 'permission_denied');
            $this->assertStringNotContainsString(
                PlatformPermissionService::PAIRED_DEVICES_MANAGE,
                (string) $response->getContent(),
            );
        }
    }

    #[DataProvider('roles')]
    public function test_minting_a_pairing_follows_the_permission(string $role, bool $allowed): void
    {
        // The one that matters. A pairing start hands out a future bearer-token
        // grant, and this is the call a sender could make.
        $this->login($role);

        $response = $this->postJson('/api/platform/pairing', ['extension_key' => 'starlink-helper']);

        if ($allowed) {
            $this->assertNotSame(403, $response->status(), 'an authorized role was refused');
        } else {
            $response->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        }
    }

    #[DataProvider('roles')]
    public function test_revoking_a_paired_device_follows_the_permission(string $role, bool $allowed): void
    {
        $user = $this->login($role);
        $token = $user->createToken('extension');
        $id = (int) explode('|', $token->plainTextToken)[0];

        $response = $this->deleteJson('/api/platform/extension-tokens/'.$id);

        if ($allowed) {
            $response->assertOk();
            $this->assertNull(PersonalAccessToken::find($id), 'an authorized revoke did not delete the token');
        } else {
            $response->assertStatus(403)->assertJsonPath('code', 'permission_denied');
            $this->assertNotNull(PersonalAccessToken::find($id), 'a refused revoke still deleted the token');
        }
    }

    // -- ownership, which is a separate question from permission ---------------

    public function test_an_authorized_user_cannot_revoke_another_users_device(): void
    {
        // Holding the permission is not holding the token. The controller scopes
        // every query to the caller, and 404 rather than 403 is deliberate: a
        // distinct code would confirm the id exists.
        $victim = User::factory()->create();
        $victim->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $token = $victim->createToken('extension');
        $id = (int) explode('|', $token->plainTextToken)[0];

        $this->login(User::ROLE_EMPLOYEE, email: 'other@paired.test');

        $this->deleteJson('/api/platform/extension-tokens/'.$id)->assertStatus(404);
        $this->assertNotNull(PersonalAccessToken::find($id), 'another user\'s token was revoked');
    }

    public function test_listing_returns_only_your_own_devices(): void
    {
        $stranger = User::factory()->create();
        $stranger->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $stranger->createToken('stranger-extension');

        $me = $this->login(User::ROLE_EMPLOYEE, email: 'mine@paired.test');
        $me->createToken('my-extension');

        $body = (string) $this->getJson('/api/platform/extension-tokens')->assertOk()->getContent();

        $this->assertStringContainsString('my-extension', $body);
        $this->assertStringNotContainsString('stranger-extension', $body);
    }

    // -- the rest of the security page is untouched ----------------------------

    public function test_a_sender_keeps_password_and_two_factor_access(): void
    {
        // The point of scoping this to paired devices. A sender still administers
        // their own account; what they lost is an extension pairing, not their
        // ability to hold a password and a second factor.
        $this->login(User::ROLE_SENDER);

        $this->getJson('/api/platform/profile/security')->assertOk();

        $this->postJson('/api/platform/profile/password', [
            'current_password' => 'CorrectHorse99',
            'new_password' => 'AnotherHorse123',
            'new_password_confirmation' => 'AnotherHorse123',
        ])->assertOk();
    }

    // -- unauthenticated and disabled ------------------------------------------

    public function test_an_anonymous_caller_is_refused(): void
    {
        $this->getJson('/api/platform/extension-tokens')->assertStatus(401);
        $this->postJson('/api/platform/pairing', ['extension_key' => 'starlink-helper'])->assertStatus(401);
    }

    public function test_a_disabled_user_who_would_otherwise_qualify_is_refused(): void
    {
        // `allows()` refuses a disabled user before it looks at anything else,
        // so this holds without the route knowing about disablement.
        $user = $this->login(User::ROLE_EMPLOYEE);
        $user->forceFill(['disabled_at' => now()])->save();

        // 401, not 403: disablement is caught by authentication before the
        // permission is ever consulted. Asserted as "refused" rather than as a
        // specific code, because which layer refuses first is not the promise —
        // that a disabled employee cannot list paired devices is.
        $this->assertContains(
            $this->getJson('/api/platform/extension-tokens')->status(),
            [401, 403],
            'a disabled user reached the paired-device list',
        );
    }

    // -- the capability the client reads ---------------------------------------

    #[DataProvider('roles')]
    public function test_the_workspace_capability_matches_the_endpoints(string $role, bool $allowed): void
    {
        // The client must never reach a different conclusion from the API. If
        // these two disagree, either a card is hidden from somebody entitled to
        // it or shown to somebody who will be refused — and the second is the
        // one that was in production.
        $user = $this->login($role);

        $workspace = app(WorkspaceService::class)->for($user->fresh());

        $this->assertSame(
            $allowed,
            $workspace['capabilities']['can_manage_paired_devices'] ?? null,
            'the workspace capability disagrees with the endpoint for role '.$role,
        );
    }

    public function test_a_forged_capability_grants_nothing(): void
    {
        // Capabilities are server-computed. A client that posts its own is
        // posting to an endpoint that never reads it.
        $this->login(User::ROLE_SENDER);

        $this->postJson('/api/platform/pairing', [
            'extension_key' => 'starlink-helper',
            'can_manage_paired_devices' => true,
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->assertStatus(403);
    }

    // -- helpers ---------------------------------------------------------------

    private function login(string $role, ?string $email = null): User
    {
        $user = User::factory()->create([
            'email' => $email ?? $role.'@paired.test',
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
        // Fresh, not merely verified: two of the three routes require it, and a
        // stale session would produce the right status code for the wrong reason.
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
