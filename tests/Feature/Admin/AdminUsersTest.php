<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_list_users(): void
    {
        $emp = $this->employee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/users')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_admin_can_list_users(): void
    {
        $admin = $this->admin();
        $other = $this->employee('other@example.test');
        $this->loginVerified($admin);

        $r = $this->getJson('/api/platform/admin/users')->assertOk();
        $emails = collect($r->json('users'))->pluck('email')->all();
        $this->assertContains('admin@example.test', $emails);
        $this->assertContains('other@example.test', $emails);
    }

    public function test_admin_cannot_disable_self(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->postJson('/api/platform/admin/users/' . $admin->id . '/disable')
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_self');
    }

    public function test_admin_can_disable_and_enable_other_user_with_audit(): void
    {
        $admin = $this->admin();
        $other = $this->employee('other@example.test');
        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/users/' . $other->id . '/disable')
            ->assertOk();
        $this->assertTrue($r->json('user.is_disabled'));
        $this->assertNotNull($other->refresh()->disabled_at);

        $r2 = $this->postJson('/api/platform/admin/users/' . $other->id . '/enable')
            ->assertOk();
        $this->assertFalse($r2->json('user.is_disabled'));
        $this->assertNull($other->refresh()->disabled_at);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'user.disabled',
            'result'        => 'success',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'user.enabled',
            'result'        => 'success',
        ]);
    }

    public function test_admin_disable_requires_fresh_2fa(): void
    {
        $admin = $this->admin();
        $other = $this->employee('other@example.test');

        $this->actingAs($admin);
        // Stale verification (older than 15 minutes).
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);

        $this->postJson('/api/platform/admin/users/' . $other->id . '/disable')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_admin_cannot_be_a_disabled_user(): void
    {
        // A disabled admin can't even reach the listing — they're booted
        // back to login by EnsureTwoFactorVerified the moment they touch
        // a 2FA-gated endpoint.
        $admin = $this->admin();
        $admin->forceFill(['disabled_at' => now()])->save();
        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time()]);

        $this->getJson('/api/platform/admin/users')->assertStatus(401);
    }

    private function admin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email'    => $email,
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
