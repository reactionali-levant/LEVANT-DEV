<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTokensAndAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_see_audit_log(): void
    {
        $emp = $this->employee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/audit')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_admin_can_see_audit_log(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->getJson('/api/platform/admin/audit')->assertOk();
    }

    public function test_admin_can_list_other_users_tokens(): void
    {
        $admin  = $this->admin();
        $target = $this->employee('with-tokens@example.test');
        $target->createToken('paired', [PairingService::TOKEN_ABILITY], expiresAt: now()->addDays(90));

        $this->loginVerified($admin);

        $this->getJson('/api/platform/admin/users/' . $target->id . '/extension-tokens')
            ->assertOk()
            ->assertJsonPath('tokens.0.name', 'paired');
    }

    public function test_admin_can_revoke_other_users_token_with_audit(): void
    {
        $admin  = $this->admin();
        $target = $this->employee('victim@example.test');
        $tokenId = $target->createToken('to-kill', [PairingService::TOKEN_ABILITY])->accessToken->id;

        $this->loginVerified($admin);

        $this->deleteJson('/api/platform/admin/extension-tokens/' . $tokenId)
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'extension.token.revoked.admin',
            'result'        => 'success',
        ]);
    }

    public function test_admin_revoke_requires_fresh_2fa(): void
    {
        $admin  = $this->admin();
        $target = $this->employee('victim@example.test');
        $tokenId = $target->createToken('keep', [PairingService::TOKEN_ABILITY])->accessToken->id;

        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);

        $this->deleteJson('/api/platform/admin/extension-tokens/' . $tokenId)
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
    }

    public function test_employee_cannot_revoke_other_users_token(): void
    {
        $emp    = $this->employee();
        $other  = $this->employee('other@example.test');
        $tokenId = $other->createToken('keep', [PairingService::TOKEN_ABILITY])->accessToken->id;

        $this->loginVerified($emp);

        $this->deleteJson('/api/platform/admin/extension-tokens/' . $tokenId)
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenId]);
    }

    private function admin(): User
    {
        $u = User::factory()->create([
            'email'    => 'admin@example.test',
            'role'     => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function employee(string $email = 'emp@example.test'): User
    {
        $u = User::factory()->create([
            'email'    => $email,
            'role'     => User::ROLE_EMPLOYEE,
            'is_admin' => false,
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
