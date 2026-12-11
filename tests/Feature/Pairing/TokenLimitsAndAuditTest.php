<?php

declare(strict_types=1);

namespace Tests\Feature\Pairing;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenLimitsAndAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_max_paired_tokens_per_user_enforced(): void
    {
        $user = $this->enroled();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        // Pre-fill the user with MAX paired tokens.
        for ($i = 0; $i < PairingService::MAX_TOKENS_PER_USER; $i++) {
            $user->createToken("dev-{$i}", [PairingService::TOKEN_ABILITY], expiresAt: now()->addDays(90));
        }

        $code = $this->postJson('/api/platform/pairing')->json('code');

        $this->postJson('/api/platform/pairing/exchange', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('code', 'too_many_tokens')
            ->assertJsonPath('limit', PairingService::MAX_TOKENS_PER_USER);

        $this->assertDatabaseHas('audit_events', [
            'module' => 'platform',
            'action' => 'pairing.failed',
            'result' => 'denied',
        ]);
    }

    public function test_pairing_audit_metadata_includes_ip_and_ua(): void
    {
        $user = $this->enroled();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        $this->withHeaders([
                'User-Agent'      => 'TestAgent/1.0 (HQ laptop)',
                'X-Forwarded-For' => '203.0.113.7',
            ])
            ->postJson('/api/platform/pairing')
            ->assertOk();

        $row = \DB::table('audit_events')
            ->where('action', 'pairing.started')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($row);
        $meta = json_decode($row->metadata, true);
        $this->assertArrayHasKey('ip', $meta);
        $this->assertArrayHasKey('ua', $meta);
        $this->assertSame('TestAgent/1.0 (HQ laptop)', $meta['ua']);
    }

    public function test_pruning_command_removes_old_unconsumed_codes(): void
    {
        $user = $this->enroled();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        $this->postJson('/api/platform/pairing')->assertOk();

        \DB::table('pairing_codes')->update([
            'expires_at' => now()->subHours(2),
        ]);

        $this->artisan('platform:prune-pairing-codes')
            ->expectsOutputToContain('Pruned 1 expired pairing code(s).')
            ->assertSuccessful();

        $this->assertSame(0, \DB::table('pairing_codes')->count());
    }

    public function test_extension_tokens_listing_flags_legacy_and_expired(): void
    {
        $user = $this->enroled();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        $user->createToken('legacy', ['code:read']);
        $user->createToken('expired', [PairingService::TOKEN_ABILITY], expiresAt: now()->subHour());
        $user->createToken('paired', [PairingService::TOKEN_ABILITY], expiresAt: now()->addDays(90));

        $r = $this->getJson('/api/platform/extension-tokens')->assertOk();
        $tokens = collect($r->json('tokens'));

        $this->assertSame(3, $tokens->count());
        $this->assertTrue($tokens->firstWhere('name', 'legacy')['is_legacy']);
        $this->assertTrue($tokens->firstWhere('name', 'expired')['is_expired']);
        $this->assertFalse($tokens->firstWhere('name', 'paired')['is_legacy']);
        $this->assertFalse($tokens->firstWhere('name', 'paired')['is_expired']);
        $this->assertSame(PairingService::MAX_TOKENS_PER_USER, $r->json('limit'));
    }

    private function enroled(): User
    {
        $user = User::factory()->create(['email' => 'tester@example.test', 'password' => 'CorrectHorse99']);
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
