<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 0 ships only one HTTP surface: GET /api/excel-lab/health, gated
 * by `auth + 2fa.verified`. This test pins both gates so a future PR
 * cannot accidentally relax either of them.
 *
 * Subsequent phases will extend this test as they add upload / status /
 * preview / download / admin endpoints.
 */
class AuthTierTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_requires_authentication(): void
    {
        $this->getJson('/api/excel-lab/health')->assertStatus(401);
    }

    public function test_health_requires_2fa_verification_after_login(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        // No `2fa_verified_at` on the session — the middleware must refuse.
        $response = $this->getJson('/api/excel-lab/health');
        $this->assertNotSame(200, $response->status(), 'Pre-2FA users must not reach the module.');
    }

    public function test_health_returns_ok_for_verified_user(): void
    {
        $this->verifiedUser();

        // Sanctum's EnsureFrontendRequestsAreStateful middleware enables
        // the session-bearing pipeline (StartSession + Cookies + CSRF)
        // only when the request's Referer matches a stateful domain.
        // Without the header, session-aware middleware (incl. 2fa.verified)
        // can't read $request->session(). Browsers always send Referer; the
        // test client must mimic it.
        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/health')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'module' => 'excel-lab',
            ]);
    }

    private function verifiedUser(): User
    {
        $u = User::factory()->create([
            'email'    => 'excel-lab-auth@example.test',
            'password' => 'CorrectHorse99',
        ]);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($u);
        $svc->confirmSetup($u, $this->codeFor($payload['secret']));

        $this->actingAs($u->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        return $u;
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
