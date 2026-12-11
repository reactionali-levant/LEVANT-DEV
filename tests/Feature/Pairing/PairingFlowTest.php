<?php

declare(strict_types=1);

namespace Tests\Feature\Pairing;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Models\PairingCode;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PairingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_requires_authentication(): void
    {
        $this->postJson('/api/platform/pairing')->assertStatus(401);
    }

    public function test_start_requires_fresh_2fa_when_session_is_stale(): void
    {
        [$user] = $this->enrolUser();

        // Stale session: signed in, but 2fa_verified_at is missing (or old).
        $this->actingAs($user);

        $this->postJson('/api/platform/pairing')
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_required');
    }

    public function test_start_returns_a_code_for_fresh_2fa_session(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        $r = $this->postJson('/api/platform/pairing', ['label' => 'work-laptop'])->assertOk();

        $code = $r->json('code');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code);
        $this->assertSame(PairingService::TTL_SECONDS, $r->json('expires_in_secs'));

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'module'        => 'platform',
            'action'        => 'pairing.started',
            'result'        => 'success',
        ]);
        // Code is hashed, never stored as plaintext.
        $row = PairingCode::query()->first();
        $this->assertNotNull($row);
        $this->assertSame(64, strlen($row->code_hash));
        $this->assertNotSame($code, $row->code_hash);
    }

    public function test_starting_again_invalidates_previous_unconsumed_code(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        $first  = $this->postJson('/api/platform/pairing')->json('code');
        $second = $this->postJson('/api/platform/pairing')->json('code');

        // First code is now consumed (invalidated). Exchanging it must fail.
        $this->postJson('/api/platform/pairing/exchange', ['code' => $first])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pairing_code');

        // Second code still works.
        $this->postJson('/api/platform/pairing/exchange', ['code' => $second])->assertOk();
    }

    public function test_exchange_with_unknown_code_returns_invalid(): void
    {
        $this->postJson('/api/platform/pairing/exchange', ['code' => 'AAAA-BBBB'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pairing_code');

        $this->assertDatabaseHas('audit_events', [
            'module' => 'platform',
            'action' => 'pairing.failed',
            'result' => 'denied',
        ]);
    }

    public function test_exchange_consumes_code_and_mints_scoped_token(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        $code = $this->postJson('/api/platform/pairing')->json('code');

        // Exchange from an "unauthenticated" client (extension).
        // Use a fresh test instance (no session) by hitting the route directly.
        $r = $this->postJson('/api/platform/pairing/exchange', [
            'code' => $code,
            'name' => 'chrome-test',
        ])->assertOk();

        $token = $r->json('token');
        $this->assertIsString($token);
        $this->assertContains(PairingService::TOKEN_ABILITY, $r->json('abilities'));
        $this->assertSame($user->id, $r->json('user.id'));

        // Code is consumed.
        $this->assertNotNull(PairingCode::query()->first()->consumed_at);

        // Re-using the same code fails.
        $this->postJson('/api/platform/pairing/exchange', ['code' => $code])
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'module'        => 'platform',
            'action'        => 'pairing.completed',
            'result'        => 'success',
        ]);
    }

    public function test_dashboard_label_is_the_device_name_and_wins_over_extension_ua(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        // User names the device on the dashboard (Arabic name).
        $code = $this->postJson('/api/platform/pairing', ['label' => 'لابتوب المكتب'])->json('code');

        // Extension still reports something about itself — must NOT clobber the label.
        $tokenId = $this->postJson('/api/platform/pairing/exchange', [
            'code' => $code,
            'name' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        ])->json('token_id');

        $name = PersonalAccessToken::find($tokenId)->name;

        // Arabic label survives the sanitiser, wins over the extension name,
        // and carries no appended timestamp.
        $this->assertSame('لابتوب المكتب', $name);
    }

    public function test_extension_name_is_used_only_when_no_dashboard_label(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        $code = $this->postJson('/api/platform/pairing')->json('code');

        $tokenId = $this->postJson('/api/platform/pairing/exchange', [
            'code' => $code,
            'name' => 'Chrome على Windows',
        ])->json('token_id');

        $name = PersonalAccessToken::find($tokenId)->name;

        $this->assertSame('Chrome على Windows', $name);
    }

    public function test_token_minted_via_pairing_can_call_starlink_api(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);
        $code = $this->postJson('/api/platform/pairing')->json('code');
        $token = $this->postJson('/api/platform/pairing/exchange', ['code' => $code])->json('token');

        // Drop the cookie session to simulate the extension (token-only auth).
        $this->flushSession();

        $mock = \Mockery::mock(\App\Modules\StarlinkHelper\Services\MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->andReturn(new \App\Modules\StarlinkHelper\Services\DTO\CodeResult(
                status: \App\Modules\StarlinkHelper\Services\DTO\CodeResult::STATUS_FOUND,
                code: '654321',
            ));
        $this->app->instance(\App\Modules\StarlinkHelper\Services\MailCodeService::class, $mock);

        // Make the user an admin so the canAccessAccount check passes; the
        // ability lives on the token, the access-control still uses the user.
        $user->forceFill(['is_admin' => true])->save();

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJsonPath('code', '654321');

        \Mockery::close();
    }

    public function test_expired_code_cannot_be_exchanged(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);
        $code = $this->postJson('/api/platform/pairing')->json('code');

        // Force expiry.
        PairingCode::query()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/platform/pairing/exchange', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pairing_code');
    }

    public function test_exchange_throttle_locks_after_repeated_misses(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/platform/pairing/exchange', ['code' => 'XXXX-' . sprintf('%04d', $i)])
                ->assertStatus(422);
        }
        $this->postJson('/api/platform/pairing/exchange', ['code' => 'XXXX-0011'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'throttled');
    }

    public function test_user_can_list_and_revoke_own_tokens(): void
    {
        [$user] = $this->enrolUser();
        $this->loginVerified($user);

        $code = $this->postJson('/api/platform/pairing')->json('code');
        $tokenId = $this->postJson('/api/platform/pairing/exchange', ['code' => $code])->json('token_id');

        $this->getJson('/api/platform/extension-tokens')
            ->assertOk()
            ->assertJsonPath('tokens.0.id', $tokenId);

        $this->deleteJson("/api/platform/extension-tokens/{$tokenId}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNull(PersonalAccessToken::find($tokenId));

        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $user->id,
            'module'        => 'platform',
            'action'        => 'extension.token.revoked',
        ]);
    }

    public function test_user_cannot_revoke_another_users_token(): void
    {
        [$alice] = $this->enrolUser('alice@example.test');
        $this->loginVerified($alice);
        $aliceCode = $this->postJson('/api/platform/pairing')->json('code');
        $aliceTokenId = $this->postJson('/api/platform/pairing/exchange', ['code' => $aliceCode])->json('token_id');

        $this->postJson('/api/platform/logout');
        $this->flushSession();

        [$bob] = $this->enrolUser('bob@example.test');
        $this->loginVerified($bob);

        $this->deleteJson("/api/platform/extension-tokens/{$aliceTokenId}")
            ->assertStatus(404)
            ->assertJsonPath('code', 'token_not_found');

        $this->assertNotNull(PersonalAccessToken::find($aliceTokenId));
    }

    // -- helpers --------------------------------------------------------------

    /**
     * @return array{0: User, 1: string}
     */
    private function enrolUser(string $email = 'pair@example.test'): array
    {
        $user = User::factory()->create([
            'email'    => $email,
            'password' => 'CorrectHorse99',
        ]);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));
        return [$user->fresh(), $payload['secret']];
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
