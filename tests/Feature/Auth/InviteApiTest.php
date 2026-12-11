<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Auth\Models\UserInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InviteApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_returns_invite_preview_for_valid_token(): void
    {
        [$token, $invite] = $this->makeInvite();

        $this->getJson('/api/platform/invite?t=' . $token)
            ->assertOk()
            ->assertJsonPath('invite.email', $invite->email)
            ->assertJsonPath('invite.name', $invite->name);
    }

    public function test_show_returns_410_for_unknown_token(): void
    {
        $this->getJson('/api/platform/invite?t=does-not-exist')
            ->assertStatus(410)
            ->assertJsonPath('code', 'invite_invalid');
    }

    public function test_show_returns_410_for_expired_token(): void
    {
        [$token] = $this->makeInvite(expiresAt: now()->subHour());
        $this->getJson('/api/platform/invite?t=' . $token)->assertStatus(410);
    }

    public function test_accept_creates_user_and_consumes_invite(): void
    {
        [$token, $invite] = $this->makeInvite();

        $response = $this->postJson('/api/platform/invite/accept', [
            'token'                 => $token,
            'password'              => 'StrongPass99',
            'password_confirmation' => 'StrongPass99',
        ]);

        $response->assertOk()->assertJsonPath('user.email', $invite->email);

        $this->assertDatabaseHas('users', ['email' => $invite->email]);
        $this->assertNotNull($invite->fresh()->accepted_at);
    }

    public function test_accept_rejects_weak_password(): void
    {
        [$token] = $this->makeInvite();
        $this->postJson('/api/platform/invite/accept', [
            'token'                 => $token,
            'password'              => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422);
    }

    public function test_accept_consumes_invite_so_token_cannot_be_reused(): void
    {
        [$token] = $this->makeInvite();

        $this->postJson('/api/platform/invite/accept', [
            'token'                 => $token,
            'password'              => 'StrongPass99',
            'password_confirmation' => 'StrongPass99',
        ])->assertOk();

        $this->postJson('/api/platform/invite/accept', [
            'token'                 => $token,
            'password'              => 'StrongPass99',
            'password_confirmation' => 'StrongPass99',
        ])->assertStatus(410);
    }

    /**
     * @return array{0: string, 1: UserInvite}
     */
    private function makeInvite(?\Carbon\CarbonInterface $expiresAt = null): array
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $token = bin2hex(random_bytes(24));

        $invite = UserInvite::create([
            'email'              => 'newbie@example.test',
            'name'               => 'New Body',
            'role'               => User::ROLE_EMPLOYEE,
            'token_hash'         => UserInvite::hashToken($token),
            'invited_by_user_id' => $admin->id,
            'expires_at'         => $expiresAt ?? now()->addHours(24),
        ]);

        return [$token, $invite];
    }
}
