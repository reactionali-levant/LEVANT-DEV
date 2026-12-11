<?php

declare(strict_types=1);

namespace Tests\Feature\Pairing;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Models\PairingCode;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Locks in the contract that /api/platform/pairing/exchange:
 *   - is on the api middleware group (no session, no CSRF token required)
 *   - still validates the pairing code (hash lookup + expiry + one-time use)
 *   - still rate limits per IP
 *   - still returns the generic invalid_pairing_code response on misses
 *
 * The chrome-extension://<id> caller has no Laravel session and no XSRF
 * cookie, so this test simulates that by hitting the route as a pure JSON
 * POST with no prior /sanctum/csrf-cookie call. Laravel's default test
 * harness disables CSRF middleware via the StartSession test config, so
 * to genuinely exercise the route's middleware stack we re-enable it
 * explicitly inside the test.
 */
class PairingExchangeNoCsrfTest extends TestCase
{
    use RefreshDatabase;

    public function test_exchange_works_without_session_or_csrf(): void
    {
        // Re-enable middleware so PreventRequestForgery actually runs
        // (it would otherwise block any POST without an XSRF cookie if
        // exchange were on the web stack).
        $this->withMiddleware();

        // Mint a pairing code via the service directly (the start endpoint
        // is web/auth-gated; we don't need to go through it for this test).
        $user = $this->enroled();
        /** @var PairingService $svc */
        $svc = app(PairingService::class);
        ['code' => $plain] = $svc->start($user);

        // Pure cross-origin shape: no session cookie, no XSRF token,
        // explicit chrome-extension Origin header.
        $response = $this->postJson('/api/platform/pairing/exchange', [
            'code' => $plain,
            'name' => 'chrome-test',
        ], [
            'Origin' => 'chrome-extension://abcdefghijklmnopabcdefghijklmnop',
        ]);

        $response->assertOk();
        $this->assertIsString($response->json('token'));
        $this->assertNotNull(PairingCode::query()->first()->consumed_at);
    }

    public function test_invalid_code_still_returns_422_without_csrf(): void
    {
        $this->withMiddleware();

        $this->postJson('/api/platform/pairing/exchange', [
                'code' => 'AAAA-BBBB',
            ], [
                'Origin' => 'chrome-extension://abcdefghijklmnopabcdefghijklmnop',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pairing_code');
    }

    public function test_exchange_is_rate_limited_per_ip_without_csrf(): void
    {
        $this->withMiddleware();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/platform/pairing/exchange', [
                'code' => 'XXXX-' . sprintf('%04d', $i),
            ])->assertStatus(422);
        }
        $this->postJson('/api/platform/pairing/exchange', [
                'code' => 'XXXX-9999',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');
    }

    public function test_consumed_code_cannot_be_replayed(): void
    {
        $this->withMiddleware();

        $user = $this->enroled();
        ['code' => $plain] = app(PairingService::class)->start($user);

        $this->postJson('/api/platform/pairing/exchange', ['code' => $plain])->assertOk();
        $this->postJson('/api/platform/pairing/exchange', ['code' => $plain])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pairing_code');
    }

    private function enroled(): User
    {
        $user = User::factory()->create([
            'email'    => 'extension@example.test',
            'password' => 'CorrectHorse99',
        ]);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));
        return $user->fresh();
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
