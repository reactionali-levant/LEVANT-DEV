<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers the admin profile-edit endpoint (PATCH /admin/users/{id}) and
 * the bulk-token-revoke endpoint, plus a couple of self-action guards
 * that didn't have direct coverage before (cannot demote self,
 * cannot change own email here).
 */
class AdminUserUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_update_user_name_and_email(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('alice@example.test');
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$emp->id}", [
            'name'  => 'Alice Updated',
            'email' => 'alice2@example.test',
        ])->assertOk()
          ->assertJsonPath('user.name',  'Alice Updated')
          ->assertJsonPath('user.email', 'alice2@example.test');

        $this->assertSame('alice2@example.test', $emp->fresh()->email);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.email.changed',
            'result'        => 'success',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.updated',
            'result'        => 'success',
        ]);
    }

    public function test_admin_can_promote_employee_to_admin(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('e@example.test');
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$emp->id}", ['role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('user.is_admin', true);

        $fresh = $emp->fresh();
        $this->assertSame('admin', $fresh->role);
        $this->assertTrue($fresh->is_admin);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.role.changed',
        ]);
    }

    public function test_admin_cannot_change_own_role(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$admin->id}", ['role' => 'employee'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_self');

        $this->assertTrue($admin->fresh()->isAdmin());
    }

    public function test_admin_cannot_change_own_email_via_admin_endpoint(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$admin->id}", [
            'email' => 'someone-else@example.test',
        ])->assertStatus(422)
          ->assertJsonPath('code', 'cannot_self');
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $admin = $this->admin();
        $a     = $this->employee('a@example.test');
        $b     = $this->employee('b@example.test');
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$b->id}", ['email' => 'a@example.test'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame('b@example.test', $b->fresh()->email);
    }

    public function test_invalid_role_is_rejected(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('e@example.test');
        $this->loginVerified($admin);

        $this->patchJson("/api/platform/admin/users/{$emp->id}", ['role' => 'superuser'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
    }

    public function test_update_requires_fresh_2fa(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('e@example.test');

        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);

        $this->patchJson("/api/platform/admin/users/{$emp->id}", ['name' => 'X'])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_employee_cannot_use_admin_update_endpoint(): void
    {
        $emp   = $this->employee('e@example.test');
        $other = $this->employee('o@example.test');
        $this->loginVerified($emp);

        $this->patchJson("/api/platform/admin/users/{$other->id}", ['role' => 'admin'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_admin_can_revoke_all_user_tokens(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('e@example.test');
        $emp->createToken('one', ['extension:request-codes']);
        $emp->createToken('two', ['extension:request-codes']);
        $this->loginVerified($admin);

        $this->postJson("/api/platform/admin/users/{$emp->id}/revoke-all-tokens")
            ->assertOk()
            ->assertJsonPath('revoked', 2);

        $this->assertSame(0, $emp->fresh()->tokens()->count());
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.tokens.revoked_by_admin',
        ]);
    }

    public function test_audit_metadata_does_not_leak_secrets(): void
    {
        // Sanity check: the new admin endpoints must never pass
        // password / token / 2fa-secret material into audit metadata.
        $admin = $this->admin();
        $emp   = $this->employee('e@example.test');
        $this->loginVerified($admin);

        $this->postJson("/api/platform/admin/users/{$emp->id}/reset-password")->assertOk();
        $this->postJson("/api/platform/admin/users/{$emp->id}/reset-2fa")->assertOk();
        $this->patchJson("/api/platform/admin/users/{$emp->id}", ['name' => 'Bob']);
        $this->postJson("/api/platform/admin/users/{$emp->id}/revoke-all-tokens")->assertOk();

        foreach (DB::table('audit_events')->get() as $row) {
            $meta = (string) $row->metadata;
            foreach (['password', 'token', 'secret', 'recovery_code', 'CorrectHorse'] as $needle) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $needle, $meta,
                    "audit row {$row->id} ({$row->action}) leaked '{$needle}'",
                );
            }
        }
    }

    // ---- self-profile -----------------------------------------------------

    public function test_user_can_update_own_name(): void
    {
        $emp = $this->employee('e@example.test');
        $this->loginVerified($emp);

        $this->patchJson('/api/platform/profile', ['name' => 'New Name'])
            ->assertOk()
            ->assertJsonPath('user.name', 'New Name');

        $this->assertSame('New Name', $emp->fresh()->name);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $emp->id,
            'action'        => 'user.profile.updated',
        ]);
    }

    public function test_user_cannot_change_own_role_via_profile_endpoint(): void
    {
        // Profile endpoint silently ignores unknown fields — sending
        // role here MUST NOT escalate.
        $emp = $this->employee('e@example.test');
        $this->loginVerified($emp);

        $this->patchJson('/api/platform/profile', ['name' => 'X', 'role' => 'admin'])
            ->assertOk();

        $this->assertFalse($emp->fresh()->isAdmin());
    }

    // ---- helpers ----------------------------------------------------------

    private function admin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_ADMIN, 'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function employee(string $email): User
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
