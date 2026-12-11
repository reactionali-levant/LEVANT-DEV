<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\ExcelLab\Support\NoopFormat;
use Tests\TestCase;

/**
 * Pins the auth model for the polling pattern the SPA uses:
 *
 *   POST /api/excel-lab/jobs            → 2xx (creates the job)
 *   GET  /api/excel-lab/jobs/{uuid}     → 200 (polls status, repeatedly)
 *
 * The same authenticated + 2FA-verified user must be able to do both
 * back-to-back without auth dropping. A regression here is the
 * production symptom that motivated the SPA's session-expired banner:
 * 401 on every poll right after a successful upload.
 *
 * What this test CAN cover:
 *   - POST + immediate GET succeed for the owner (routes + middleware
 *     are wired correctly in principle).
 *   - Multiple consecutive polls don't trigger session-rotation
 *     side effects that would kill auth between requests.
 *   - Unauthenticated GET returns 401, not 200.
 *
 * What it CANNOT cover (deliberately):
 *   - The "no Referer / no Origin" production failure mode. Laravel's
 *     `$this->actingAs($user)` short-circuits Sanctum's stateful
 *     pipeline by setting the user directly on the guard, so the test
 *     environment cannot reproduce a Sanctum stateful-miss. The
 *     production failure is therefore environment-only (nginx
 *     `Referrer-Policy: no-referrer`, browser referrer-policy meta
 *     overrides, etc.). The fix lives in the SPA shell + nginx config,
 *     not in the route definitions — see `app.blade.php`.
 *
 * Sanctum/Referer mechanic for reference: `EnsureFrontendRequestsAreStateful`
 * (Sanctum 4.3) consults `Referer` first, falls back to `Origin`. POST
 * always carries Origin; same-origin GET typically does not, so the
 * GET relies on Referer. See `tests/Feature/ExcelLab/AuthTierTest.php`
 * for the canonical comment block.
 */
class PollingAfterUploadAuthTest extends TestCase
{
    use RefreshDatabase;

    private const REFERER = 'http://localhost/';

    protected function setUp(): void
    {
        parent::setUp();
        /** @var FormatRegistry $registry */
        $registry = app(FormatRegistry::class);
        $registry->register(new NoopFormat());
        app(ExcelStorage::class)->ensureRoot();
    }

    public function test_owner_can_post_then_immediately_get_status(): void
    {
        $this->verifiedUser('poll-owner@example.test');

        $upload = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson('/api/excel-lab/jobs', [
                'format_key'   => 'noop-v1',
                'input'        => UploadedFile::fake()->createWithContent('input.txt', "line\n"),
                'retain_input' => '0',
            ]);

        $upload->assertSuccessful();
        $uuid = $upload->json('data.uuid');
        $this->assertNotEmpty($uuid);

        // The exact pattern the SPA uses: GET right after the POST.
        $status = $this->withHeaders(['Referer' => self::REFERER])
            ->getJson("/api/excel-lab/jobs/{$uuid}");

        $status->assertOk();
        $status->assertJsonPath('data.uuid', $uuid);
    }

    public function test_owner_can_poll_repeatedly_without_auth_dropping(): void
    {
        $this->verifiedUser('poll-loop@example.test');
        $uuid = $this->createJobViaApi();

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders(['Referer' => self::REFERER])
                ->getJson("/api/excel-lab/jobs/{$uuid}")
                ->assertOk();
        }
    }

    public function test_unauthenticated_get_returns_401(): void
    {
        $this->withHeaders(['Referer' => self::REFERER])
            ->getJson('/api/excel-lab/jobs/00000000-0000-0000-0000-000000000000')
            ->assertStatus(401);
    }

    public function test_status_returns_json_envelope_not_html_redirect(): void
    {
        // Reinforces the bootstrap/app.php contract: /api/* always returns
        // JSON, never an HTML redirect to /login. Pairs with the auth-fix
        // commit 7d32ef4. If a guest hits the polling endpoint, they must
        // get the 401 envelope so the SPA can detect it cleanly.
        $response = $this->getJson('/api/excel-lab/jobs/00000000-0000-0000-0000-000000000000');
        $response->assertStatus(401);
        $response->assertHeader('content-type', 'application/json');
    }

    private function verifiedUser(string $email): User
    {
        $u = User::factory()->create([
            'email'    => $email,
            'password' => 'CorrectHorse99',
        ]);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($u);
        $svc->confirmSetup($u, $this->codeFor($payload['secret']));

        $this->actingAs($u->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        return $u->fresh();
    }

    private function createJobViaApi(): string
    {
        $r = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson('/api/excel-lab/jobs', [
                'format_key'   => 'noop-v1',
                'input'        => UploadedFile::fake()->createWithContent('input.txt', "x\n"),
                'retain_input' => '0',
            ]);
        $r->assertSuccessful();
        return (string) $r->json('data.uuid');
    }

    private function codeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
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
