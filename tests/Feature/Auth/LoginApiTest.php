<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_me_returns_401(): void
    {
        $this->getJson('/api/platform/me')->assertStatus(401);
    }

    public function test_login_with_valid_credentials_succeeds_and_audit_logs(): void
    {
        $user = User::factory()->create([
            'email'    => 'admin@example.test',
            'password' => 'CorrectHorse99',
            'role'     => User::ROLE_ADMIN,
            'is_admin' => true,
        ]);

        $this->postJson('/api/platform/login', [
                'email'    => 'admin@example.test',
                'password' => 'CorrectHorse99',
            ])
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@example.test')
            ->assertJsonPath('user.is_admin', true);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'module'        => 'platform',
            'action'        => 'login.success',
            'result'        => AuditEvent::RESULT_SUCCESS,
        ]);
    }

    public function test_login_with_wrong_password_records_failure_and_returns_422(): void
    {
        User::factory()->create([
            'email'    => 'foo@example.test',
            'password' => 'CorrectHorse99',
        ]);

        $this->postJson('/api/platform/login', [
                'email'    => 'foo@example.test',
                'password' => 'wrong',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials');

        $this->assertDatabaseHas('audit_events', [
            'module' => 'platform',
            'action' => 'login.fail',
            'result' => AuditEvent::RESULT_DENIED,
        ]);
    }

    public function test_unknown_email_returns_same_generic_message(): void
    {
        $this->postJson('/api/platform/login', [
                'email'    => 'unknown@example.test',
                'password' => 'whatever',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_disabled_account_cannot_log_in(): void
    {
        User::factory()->create([
            'email'      => 'gone@example.test',
            'password'   => 'CorrectHorse99',
            'disabled_at' => now(),
        ]);

        $this->postJson('/api/platform/login', [
                'email'    => 'gone@example.test',
                'password' => 'CorrectHorse99',
            ])
            ->assertStatus(422);
    }

    public function test_login_throttle_after_too_many_failures(): void
    {
        // 5 failed attempts on the same email triggers the per-email throttle.
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/platform/login', [
                'email'    => 'spam@example.test',
                'password' => 'no',
            ]);
        }

        $this->postJson('/api/platform/login', [
                'email'    => 'spam@example.test',
                'password' => 'no',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');
    }

    public function test_logout_invalidates_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/api/platform/logout')
            ->assertOk();

        $this->getJson('/api/platform/me')->assertStatus(401);
    }

    public function test_modules_endpoint_requires_2fa(): void
    {
        // A user with no 2FA enrolment is blocked by EnsureTwoFactorVerified.
        $user = User::factory()->create();
        $this->actingAs($user)
            ->getJson('/api/platform/modules')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_setup_required');
    }
}
