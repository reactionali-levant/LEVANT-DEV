<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Auth\Controllers\TwoFactorChallengeController;
use App\Platform\Auth\Models\RecoveryCode;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class TwoFactorFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_setup_2fa_when_user_has_no_enrolment(): void
    {
        User::factory()->create([
            'email' => 'fresh@example.test',
            'password' => 'CorrectHorse99',
        ]);

        $this->postJson('/api/platform/login', [
            'email' => 'fresh@example.test',
            'password' => 'CorrectHorse99',
        ])
            ->assertOk()
            ->assertJsonPath('next', 'setup_2fa');
    }

    public function test_full_setup_then_login_then_challenge_flow(): void
    {
        $user = User::factory()->create([
            'email' => 'setup@example.test',
            'password' => 'CorrectHorse99',
        ]);

        // Step 1: log in (no 2FA yet) and start setup.
        $this->postJson('/api/platform/login', [
            'email' => 'setup@example.test', 'password' => 'CorrectHorse99',
        ])->assertOk()->assertJsonPath('next', 'setup_2fa');

        $start = $this->getJson('/api/platform/2fa/setup')->assertOk();
        $secret = $start->json('secret');
        $this->assertNotEmpty($secret);

        // Step 2: confirm with a valid TOTP code.
        $code = (new TotpService('Test'))->verify($secret, '000000') ? '000000' : $this->codeFor($secret);
        $confirm = $this->postJson('/api/platform/2fa/setup', ['code' => $code])->assertOk();
        $recovery = $confirm->json('recovery_codes');
        $this->assertCount(TwoFactorService::RECOVERY_CODE_COUNT, $recovery);

        // After confirmation, /me reports next='dashboard' (verified).
        $this->getJson('/api/platform/me')->assertOk()->assertJsonPath('next', 'dashboard');

        // Verified middleware lets us reach /modules.
        $this->getJson('/api/platform/modules')->assertOk();

        // Step 3: log out and log back in. /me should now ask for challenge.
        $this->postJson('/api/platform/logout')->assertOk();

        $this->postJson('/api/platform/login', [
            'email' => 'setup@example.test', 'password' => 'CorrectHorse99',
        ])->assertOk()->assertJsonPath('next', 'challenge_2fa');

        // Modules is gated until challenge passes.
        $this->getJson('/api/platform/modules')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_required');

        // Pass challenge with the NEXT step's code: confirming setup spent the
        // step its code belonged to, so that code no longer signs anybody in.
        $this->travel(TotpService::PERIOD)->seconds();
        $this->postJson('/api/platform/2fa/challenge', [
            'type' => 'totp',
            'code' => $this->codeFor($secret),
        ])->assertOk()->assertJsonPath('ok', true);

        $this->getJson('/api/platform/modules')->assertOk();
    }

    public function test_recovery_code_works_once(): void
    {
        $user = $this->enrol(out: $secret);

        // Log out then back in to land in challenge state.
        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk()->assertJsonPath('next', 'challenge_2fa');

        // Generate a fresh recovery code via the service so we know the plaintext.
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $codes = $svc->regenerateRecoveryCodes($user);
        $first = $codes[0];

        // Use it.
        $this->postJson('/api/platform/2fa/challenge', [
            'type' => 'recovery', 'code' => $first,
        ])->assertOk()->assertJsonPath('ok', true);

        // Reusing the same code must fail.
        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk();

        $this->postJson('/api/platform/2fa/challenge', [
            'type' => 'recovery', 'code' => $first,
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }

    public function test_invalid_totp_increments_throttle_and_audit(): void
    {
        $user = $this->enrol(out: $secret);

        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/platform/2fa/challenge', [
                'type' => 'totp', 'code' => '000000',
            ])->assertStatus(422);
        }
        $this->postJson('/api/platform/2fa/challenge', [
            'type' => 'totp', 'code' => '000000',
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'module' => 'platform',
            'action' => '2fa.fail',
            'result' => 'denied',
        ]);
    }

    /**
     * A new `X-Forwarded-For` must not buy a fresh guessing budget.
     *
     * The throttle key was `2fa-challenge|<uid>|<ip>`, and `trustProxies(at: '*')`
     * meant `$request->ip()` was read straight off the caller's own
     * `X-Forwarded-For` header. Changing one header therefore produced a new
     * bucket with a full five attempts — an unlimited TOTP oracle for anyone who
     * already had the password, against a six-digit secret.
     *
     * The limiter is now keyed on the user alone. The header is still varied
     * here on purpose: the assertion is that varying it changes nothing.
     */
    public function test_a_spoofed_forwarded_for_does_not_reset_the_challenge_throttle(): void
    {
        $user = $this->enrol(out: $secret);

        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk();

        // Spend the budget,each attempt from a different claimed address.
        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('X-Forwarded-For', "203.0.113.{$i}")
                ->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => '000000'])
                ->assertStatus(422);
        }

        // A sixth, from an address never seen before.
        $this->withHeader('X-Forwarded-For', '198.51.100.77')
            ->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => '000000'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');

        /*
         * And the KEY itself, because the assertions above cannot see it.
         *
         * Now that trusted proxies default to nothing, `X-Forwarded-For` is
         * ignored and every request in this test resolves to 127.0.0.1 — so the
         * five-then-429 sequence above passes against the OLD
         * `2fa-challenge|<uid>|<ip>` key too. It proves the header is inert; it
         * does not prove the key stopped containing an address, and the two are
         * separate defences that must be able to fail separately.
         *
         * Asserting the bucket by name is what pins the change: a key with any
         * IP component would leave this one empty.
         */
        $this->assertSame(5, RateLimiter::attempts('2fa-challenge|'.$user->id),
            'the limiter is not keyed on the user alone');
        $this->assertSame(5, RateLimiter::attempts('2fa-challenge-hard|'.$user->id));
    }

    /**
     * A real second factor still works — the control for the test above.
     *
     * Without this, a limiter that refused everything would read as the rule
     * working.
     */
    public function test_a_correct_code_still_verifies_after_the_throttle_change(): void
    {
        $user = $this->enrol(out: $secret);

        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk();
        // Enrolment spent the current step; a correct code is the next one.
        $this->travel(TotpService::PERIOD)->seconds();

        $this->withHeader('X-Forwarded-For', '203.0.113.9')
            ->postJson('/api/platform/2fa/challenge', [
                'type' => 'totp',
                'code' => $this->codeFor($secret),
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    /**
     * The absolute ceiling: guessing slowly is still guessing.
     *
     * The five-attempt window decays in five minutes, so an attacker willing to
     * wait recovers a fresh budget forever. A second, long-decay counter bounds
     * the total, and because it is keyed on the user it cannot be reset by any
     * header either.
     */
    public function test_a_long_running_attack_is_bounded_by_the_absolute_ceiling(): void
    {
        $user = $this->enrol(out: $secret);

        $this->postJson('/api/platform/logout')->assertOk();
        $this->postJson('/api/platform/login', [
            'email' => $user->email, 'password' => 'CorrectHorse99',
        ])->assertOk();

        // Burn the hard ceiling, clearing the short window each time the way
        // waiting out its decay would.
        for ($i = 0; $i < TwoFactorChallengeController::HARD_ATTEMPTS; $i++) {
            $this->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => '000000']);
            RateLimiter::clear('2fa-challenge|'.$user->id);
        }

        $this->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => '000000'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');
    }

    public function test_secret_is_encrypted_at_rest(): void
    {
        $this->enrol(out: $secret);

        $row = UserTwoFactor::query()->first();
        $this->assertNotNull($row);
        $stored = $row->getAttributes()['secret_encrypted'];
        $this->assertNotSame($secret, $stored, 'secret must NOT be stored as plaintext');
        $this->assertSame($secret, $row->secret, 'decrypted accessor returns plaintext');
    }

    public function test_recovery_codes_are_hashed_at_rest(): void
    {
        $user = $this->enrol(out: $secret);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $codes = $svc->regenerateRecoveryCodes($user);

        $first = $codes[0];
        // Plaintext must not appear anywhere in the row.
        $row = RecoveryCode::query()->first();
        $this->assertNotNull($row);
        $this->assertStringNotContainsStringIgnoringCase($first, $row->code_hash);
        $this->assertSame(64, strlen($row->code_hash)); // sha256 hex
    }

    public function test_fresh_2fa_required_on_recovery_regen(): void
    {
        $user = $this->enrol(out: $secret);

        // Drop the 2fa_verified_at marker to simulate stale verification.
        $this->withSession(['2fa_verified_at' => time() - 60 * 30]);   // 30 min ago

        $this->postJson('/api/platform/2fa/regenerate-recovery')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    /**
     * Helper: create user, enrol them in 2FA, sign them in with verified
     * session, return the user (and yield $secret by reference for tests
     * that need it for code generation).
     */
    private function enrol(?string &$out = null): User
    {
        $user = User::factory()->create([
            'email' => 'enrolled@example.test',
            'password' => 'CorrectHorse99',
        ]);

        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $secret = $payload['secret'];
        $out = $secret;

        $code = $this->codeFor($secret);
        $svc->confirmSetup($user, $code);

        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        return $user;
    }

    private function codeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos($alphabet, $b32[$i]);
            $buf = ($buf << 5) | $idx;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = intdiv(now()->getTimestamp(), 30);
        $bin = pack('N*', 0).pack('N*', $counter);
        $h = hash_hmac('sha1', $bin, $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
