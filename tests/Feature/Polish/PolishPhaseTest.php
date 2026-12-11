<?php

declare(strict_types=1);

namespace Tests\Feature\Polish;

use App\Models\User;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PolishPhaseTest extends TestCase
{
    use RefreshDatabase;

    // -- /admin/users/{id} (show) --------------------------------------------

    public function test_admin_can_load_user_detail(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['email' => 'detail@example.test']);
        $this->loginVerified($admin);

        $r = $this->getJson('/api/platform/admin/users/' . $emp->id)->assertOk();
        $this->assertSame('detail@example.test', $r->json('user.email'));
    }

    public function test_employee_cannot_load_user_detail(): void
    {
        $emp = $this->verifiedEmployee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/users/999')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    // -- /admin/users/{id}/reset-password ------------------------------------

    public function test_admin_reset_password_returns_temp_password_and_revokes_tokens(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['email' => 'reset@example.test', 'password' => 'OldOnePass99']);
        $emp->createToken('paired', [PairingService::TOKEN_ABILITY])->plainTextToken;

        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/users/' . $emp->id . '/reset-password')->assertOk();

        $tempPwd = $r->json('temporary_password');
        $this->assertIsString($tempPwd);
        $this->assertGreaterThanOrEqual(20, strlen($tempPwd));

        // Token revocation: every token of the target is gone.
        $this->assertSame(0, $emp->fresh()->tokens()->count());

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'user.password.reset_by_admin',
            'result'        => 'success',
        ]);
    }

    public function test_admin_reset_password_requires_fresh_2fa(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create();
        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);   // stale

        $this->postJson('/api/platform/admin/users/' . $emp->id . '/reset-password')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    // -- /admin/users/{id}/reset-2fa -----------------------------------------

    public function test_admin_reset_2fa_disables_target_2fa_and_audits(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = $this->verifiedEmployee();
        $this->loginVerified($admin);

        $this->assertTrue($emp->fresh()->hasTwoFactorEnrolled());

        $this->postJson('/api/platform/admin/users/' . $emp->id . '/reset-2fa')
            ->assertOk()
            ->assertJsonPath('user.has_two_factor', false);

        $this->assertFalse($emp->fresh()->hasTwoFactorEnrolled());
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.2fa.reset_by_admin',
            'result'        => 'success',
        ]);
    }

    public function test_admin_cannot_reset_own_2fa(): void
    {
        $admin = $this->verifiedAdmin();
        $this->loginVerified($admin);

        $this->postJson('/api/platform/admin/users/' . $admin->id . '/reset-2fa')
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_self');
    }

    // -- /admin/users/invite -------------------------------------------------

    public function test_admin_can_create_invite_and_response_carries_url(): void
    {
        $admin = $this->verifiedAdmin();
        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'newbie@example.test',
            'name'  => 'New Body',
            'role'  => 'employee',
        ])->assertCreated();

        $url = $r->json('invite.url');
        $this->assertIsString($url);
        $this->assertStringContainsString('/invite?t=', $url);

        $this->assertDatabaseHas('user_invites', ['email' => 'newbie@example.test', 'role' => 'employee']);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.invited',
            'result'        => 'success',
        ]);
    }

    public function test_employee_cannot_invite(): void
    {
        $emp = $this->verifiedEmployee();
        $this->loginVerified($emp);

        $this->postJson('/api/platform/admin/users/invite', [
                'email' => 'x@example.test', 'role' => 'employee',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_invite_token_is_hashed_in_db(): void
    {
        $admin = $this->verifiedAdmin();
        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'hashy@example.test', 'role' => 'employee',
        ])->assertCreated();

        $url   = (string) $r->json('invite.url');
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);
        $token = (string) ($q['t'] ?? '');

        $this->assertNotEmpty($token);

        $row = UserInvite::where('email', 'hashy@example.test')->first();
        $this->assertNotNull($row);
        // The DB stores only the SHA-256 hash, never the plaintext.
        $this->assertNotSame($token, $row->token_hash);
        $this->assertSame(64, strlen($row->token_hash));
    }

    // -- /profile/security --------------------------------------------------

    public function test_user_can_load_own_security_page(): void
    {
        $user = $this->verifiedEmployee();
        $this->loginVerified($user);

        $this->getJson('/api/platform/profile/security')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('two_factor.enrolled', true);
    }

    public function test_user_can_change_own_password(): void
    {
        $user = $this->verifiedEmployee();
        $user->forceFill(['password' => 'OldPass123'])->save();
        $this->loginVerified($user);

        $this->postJson('/api/platform/profile/password', [
                'current_password'              => 'OldPass123',
                'new_password'                  => 'NewStrongPass99',
                'new_password_confirmation'     => 'NewStrongPass99',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertTrue(\Hash::check('NewStrongPass99', $user->fresh()->password));
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'action'        => 'user.password.changed',
            'result'        => 'success',
        ]);
    }

    public function test_change_password_rejects_wrong_current(): void
    {
        $user = $this->verifiedEmployee();
        $user->forceFill(['password' => 'OldPass123'])->save();
        $this->loginVerified($user);

        $this->postJson('/api/platform/profile/password', [
                'current_password'              => 'WRONG',
                'new_password'                  => 'NewStrongPass99',
                'new_password_confirmation'     => 'NewStrongPass99',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'action'        => 'profile.password.change.fail',
            'result'        => 'denied',
        ]);
    }

    public function test_change_password_requires_fresh_2fa(): void
    {
        $user = $this->verifiedEmployee();
        $user->forceFill(['password' => 'OldPass123'])->save();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);   // stale

        $this->postJson('/api/platform/profile/password', [
                'current_password'              => 'OldPass123',
                'new_password'                  => 'NewStrongPass99',
                'new_password_confirmation'     => 'NewStrongPass99',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    // -- helpers --------------------------------------------------------------

    private function verifiedAdmin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_ADMIN, 'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function verifiedEmployee(string $email = 'emp@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_EMPLOYEE, 'is_admin' => false,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function enrol(User $user): void
    {
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));
    }

    private function loginVerified(User $user): void
    {
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function codeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = ''; $buf = 0; $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos($alphabet, $b32[$i]);
            $buf = ($buf << 5) | $idx;
            $bits += 5;
            if ($bits >= 8) { $bits -= 8; $out .= chr(($buf >> $bits) & 0xFF); }
        }
        $counter = (int) floor(time() / 30);
        $bin = pack('N*', 0) . pack('N*', $counter);
        $h = hash_hmac('sha1', $bin, $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
