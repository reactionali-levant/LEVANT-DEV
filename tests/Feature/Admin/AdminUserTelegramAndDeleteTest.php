<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Covers the new Telegram-link and user-deletion admin endpoints.
 */
class AdminUserTelegramAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    // -- Telegram link / unlink ---------------------------------------------

    public function test_admin_can_link_telegram_chat_id_to_user(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('emp@example.test');
        $this->loginVerified($admin);

        $r = $this->postJson("/api/platform/admin/users/{$emp->id}/telegram", ['telegram_chat_id' => '12345']);
        $r->assertOk()->assertJsonPath('user.telegram_chat_id', '12345');

        $this->assertSame('12345', $emp->fresh()->telegram_chat_id);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.telegram.linked',
            'result'        => 'success',
        ]);
    }

    public function test_admin_can_unlink_telegram_chat_id(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('emp@example.test');
        $emp->forceFill(['telegram_chat_id' => '777', 'telegram_linked_at' => now()])->save();
        $this->loginVerified($admin);

        $this->deleteJson("/api/platform/admin/users/{$emp->id}/telegram")
            ->assertOk()
            ->assertJsonPath('user.telegram_chat_id', null);

        $this->assertNull($emp->fresh()->telegram_chat_id);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.telegram.unlinked',
            'result'        => 'success',
        ]);
    }

    public function test_duplicate_telegram_chat_id_is_rejected(): void
    {
        $admin = $this->admin();
        $first  = $this->employee('a@example.test');
        $second = $this->employee('b@example.test');
        $first->forceFill(['telegram_chat_id' => '999', 'telegram_linked_at' => now()])->save();

        $this->loginVerified($admin);

        $this->postJson("/api/platform/admin/users/{$second->id}/telegram", ['telegram_chat_id' => '999'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'telegram_id_taken');

        $this->assertNull($second->fresh()->telegram_chat_id);
    }

    public function test_invalid_telegram_chat_id_is_rejected(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('emp@example.test');
        $this->loginVerified($admin);

        $this->postJson("/api/platform/admin/users/{$emp->id}/telegram", ['telegram_chat_id' => 'not-a-number'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_telegram_id');
    }

    public function test_link_telegram_requires_fresh_2fa(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('emp@example.test');

        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]); // stale

        $this->postJson("/api/platform/admin/users/{$emp->id}/telegram", ['telegram_chat_id' => '111'])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    // -- User deletion ------------------------------------------------------

    public function test_admin_cannot_delete_self(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->deleteJson("/api/platform/admin/users/{$admin->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_self');
    }

    public function test_admin_cannot_delete_active_user(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('still-active@example.test');
        $this->loginVerified($admin);

        $this->deleteJson("/api/platform/admin/users/{$emp->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'must_disable_first');

        $this->assertNotNull(User::find($emp->id));
    }

    public function test_admin_can_delete_disabled_user_and_clean_up(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('test-soak@example.test');
        $emp->forceFill([
            'disabled_at'      => now(),
            'telegram_chat_id' => '888',
        ])->save();

        // give them a token + a starlink grant; both must be gone afterwards
        $emp->createToken('legacy', ['extension:request-codes']);
        UserStarlinkAccount::create([
            'user_id'    => $emp->id,
            'pattern'    => 'foo@example.test',
            'pattern_lc' => 'foo@example.test',
            'is_wildcard'=> false,
        ]);

        $this->loginVerified($admin);

        $this->deleteJson("/api/platform/admin/users/{$emp->id}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        // The row is kept as a tombstone so the history that names them still
        // does (UserDeletionService); it used to be removed outright. What
        // made it a person who can act is gone, which is what this asserts.
        $tombstone = User::find($emp->id);
        $this->assertNotNull($tombstone->deleted_at);
        $this->assertNull($tombstone->telegram_chat_id);
        $this->assertNotSame('test-soak@example.test', $tombstone->email);
        $this->getJson("/api/platform/admin/users/{$emp->id}")->assertNotFound();
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $emp->id)->count());
        $this->assertSame(0, UserStarlinkAccount::where('user_id', $emp->id)->count());

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'user.deleted',
            'result'        => 'success',
        ]);
        // The deletion audit row must record the previous Telegram chat ID.
        $row = \DB::table('audit_events')
            ->where('actor_user_id', $admin->id)
            ->where('action', 'user.deleted')
            ->latest('id')
            ->first();
        $this->assertStringContainsString('888', (string) $row->metadata);
    }

    public function test_delete_requires_fresh_2fa(): void
    {
        $admin = $this->admin();
        $emp   = $this->employee('emp@example.test');
        $emp->forceFill(['disabled_at' => now()])->save();

        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]); // stale

        $this->deleteJson("/api/platform/admin/users/{$emp->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    // -- Helpers ------------------------------------------------------------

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

    private function employee(string $email): User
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
