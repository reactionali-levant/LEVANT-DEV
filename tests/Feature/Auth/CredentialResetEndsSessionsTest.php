<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * A credential reset ends the person's browser sessions, not only their tokens.
 *
 * Reset-password, reset-2FA and a person's own password change revoked the
 * extension's bearer tokens and left every browser session signed in and
 * 2FA-verified. A stolen session survived the act meant to recover the account
 * — after a 2FA reset it could even enrol an authenticator of its own. These
 * tests drive real logins, real challenges and real cookies over the
 * `database` session driver production uses.
 *
 * Each simulated login answers its challenge in a NEW thirty-second step: a
 * TOTP step is accepted once (and enrolment spends its own), so two browsers
 * cannot both sign in with one code — the fixture moves the clock as two real
 * logins would be apart.
 */
final class CredentialResetEndsSessionsTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const PASSWORD = 'Victim-Pass-123';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        $this->freezeTime();
    }

    public function test_an_admin_password_reset_ends_the_persons_sessions(): void
    {
        $victim = $this->victim();
        $sid = $this->sessionFor($victim);
        $this->as($sid)->getJson('/api/platform/workspace')->assertOk();

        $this->adminPosts("/api/platform/admin/users/{$victim->id}/reset-password");

        // The stolen session's row is gone, so its cookie authenticates nobody.
        $this->assertFalse(DB::table('sessions')->where('id', $sid)->exists());
        $this->as($sid)->getJson('/api/platform/workspace')->assertStatus(401);
    }

    public function test_an_admin_2fa_reset_ends_the_sessions_so_none_can_enrol_its_own_authenticator(): void
    {
        $victim = $this->victim();
        $sid = $this->sessionFor($victim);

        $this->adminPosts("/api/platform/admin/users/{$victim->id}/reset-2fa");

        // The old session used to be sent to 2FA setup and could finish it.
        $this->as($sid)->getJson('/api/platform/workspace')->assertStatus(401);
        $this->as($sid)->getJson('/api/platform/2fa/setup')->assertStatus(401);
    }

    public function test_changing_ones_own_password_ends_the_other_sessions_and_keeps_this_one(): void
    {
        $victim = $this->victim();
        $other = $this->sessionFor($victim);
        $current = $this->sessionFor($victim);
        $this->assertNotSame($other, $current);

        $this->as($current)->postJson('/api/platform/profile/password', [
            'current_password' => self::PASSWORD,
            'new_password' => 'Brand-New-Pass-456',
            'new_password_confirmation' => 'Brand-New-Pass-456',
        ])->assertOk();

        $this->as($other)->getJson('/api/platform/workspace')->assertStatus(401);
        // The control: the session that made the change is still signed in, so
        // a blanket "log everybody out" would fail here.
        $this->as($current)->getJson('/api/platform/workspace')->assertOk();
    }

    public function test_a_reset_ends_only_the_target_persons_sessions(): void
    {
        $victim = $this->victim();
        $victimSession = $this->sessionFor($victim);

        $bystander = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        DB::table('sessions')->insert([
            'id' => 'bystander-session', 'user_id' => $bystander->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);

        $this->adminPosts("/api/platform/admin/users/{$victim->id}/reset-password");

        $this->as($victimSession)->getJson('/api/platform/workspace')->assertStatus(401);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $bystander->id)->count());
    }

    /**
     * An administrator's own 2FA, through the admin page: refused, and nothing
     * changes. The admin route is for somebody else's account.
     */
    public function test_an_administrator_cannot_reset_their_own_2fa_through_the_admin_route(): void
    {
        $admin = $this->victim(User::ROLE_ADMIN);
        $sid = $this->sessionFor($admin);

        $this->as($sid)->postJson("/api/platform/admin/users/{$admin->id}/reset-2fa")
            ->assertStatus(422)
            ->assertJsonPath('code', 'cannot_self');

        $this->assertTrue(app(TwoFactorService::class)->isEnrolled($admin));
        $this->as($sid)->getJson('/api/platform/workspace')->assertOk();
    }

    /**
     * An administrator resetting their OWN 2FA — the self-service route, the
     * one that completes. The session that did it used to stay signed in and be
     * sent to setup, where it enrolled a replacement authenticator without the
     * password: a stolen session with a fresh challenge was a takeover. Now
     * every session ends, this one included, and enrolling again starts with a
     * password login.
     */
    public function test_an_administrator_resetting_their_own_2fa_must_authenticate_again_before_enrolling(): void
    {
        $admin = $this->victim(User::ROLE_ADMIN);
        $other = $this->sessionFor($admin);
        $current = $this->sessionFor($admin);

        $disabled = $this->as($current)->postJson('/api/platform/2fa/disable')->assertOk();
        // The cookie the response hands back is the session this browser goes
        // on with. It is a fresh, anonymous one.
        $handedBack = $disabled->getCookie(config('session.cookie'))->getValue();

        $this->assertFalse(app(TwoFactorService::class)->isEnrolled($admin));
        $this->assertFalse(DB::table('sessions')->whereIn('id', [$current, $other])->exists());
        $this->assertNotSame($current, $handedBack);
        foreach (['this session' => $current, 'another session' => $other, 'the session handed back' => $handedBack] as $label => $sid) {
            $this->as($sid)->getJson('/api/platform/workspace')->assertStatus(401);
            $this->as($sid)->getJson('/api/platform/2fa/setup')->assertStatus(401);
            $this->as($sid)->postJson('/api/platform/2fa/setup', ['code' => '123456'])->assertStatus(401);
            $this->assertFalse(app(TwoFactorService::class)->isEnrolled($admin), "{$label} enrolled nothing");
        }
        $metadata = json_decode((string) DB::table('audit_events')
            ->where('action', '2fa.disabled')->latest('id')->value('metadata'), true);
        $this->assertSame(2, $metadata['sessions_ended'] ?? null);

        // The control: the password still signs in, and that login is sent to
        // enrolment — the way back exists, it just starts with the password.
        $this->forgetClientState();
        $this->postJson('/api/platform/login', ['email' => $admin->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('next', 'setup_2fa');
    }

    public function test_the_audit_row_records_how_many_sessions_ended(): void
    {
        $victim = $this->victim();
        $this->sessionFor($victim);
        $this->sessionFor($victim);

        $this->adminPosts("/api/platform/admin/users/{$victim->id}/reset-2fa");

        $metadata = json_decode((string) DB::table('audit_events')
            ->where('action', 'user.2fa.reset_by_admin')->latest('id')->value('metadata'), true);
        $this->assertSame(2, $metadata['sessions_ended'] ?? null);
    }

    private function victim(string $role = User::ROLE_EMPLOYEE): User
    {
        $victim = User::factory()->create([
            'email' => 'victim@example.test', 'role' => $role, 'password' => self::PASSWORD,
        ]);
        $victim->forceFill(['password_set_at' => now(), 'is_admin' => $role === User::ROLE_ADMIN])->save();

        $twoFactor = app(TwoFactorService::class);
        $this->secret = $twoFactor->beginSetup($victim)['secret'];
        $twoFactor->confirmSetup($victim, $this->totpCodeFor($this->secret));

        return $victim->fresh();
    }

    /** A real login and a real 2FA challenge; returns the session id. */
    private function sessionFor(User $victim): string
    {
        $this->forgetClientState();
        $login = $this->postJson('/api/platform/login', ['email' => $victim->email, 'password' => self::PASSWORD]);
        $login->assertOk();
        $sid = $login->getCookie(config('session.cookie'))->getValue();

        $this->travel(TotpService::PERIOD)->seconds();
        $this->as($sid)->postJson('/api/platform/2fa/challenge', [
            'type' => 'totp', 'code' => $this->totpCodeFor($this->secret),
        ])->assertOk();

        return $sid;
    }

    private function as(string $sid): static
    {
        $this->forgetClientState();

        return $this->withCredentials()->withCookie(config('session.cookie'), $sid);
    }

    private function adminPosts(string $uri): void
    {
        $this->forgetClientState();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->signInVerified($admin);
        $this->withSession(['2fa_verified_at' => time(), '2fa_last_verified_at' => time()]);
        $this->postJson($uri)->assertOk();
    }

    /** Each simulated browser starts with no cookies, no guard and no session. */
    private function forgetClientState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->defaultCookies = [];
        $this->defaultHeaders = ['Referer' => 'http://localhost/'];
    }
}
