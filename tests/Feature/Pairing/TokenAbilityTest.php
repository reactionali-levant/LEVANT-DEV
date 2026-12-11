<?php

declare(strict_types=1);

namespace Tests\Feature\Pairing;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class TokenAbilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_without_token_returns_token_missing(): void
    {
        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'token_missing');
    }

    public function test_legacy_token_without_required_ability_is_rejected(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        // Old-style token: ability "code:read" only.
        $legacy = $user->createToken('legacy-cli', ['code:read'])->plainTextToken;

        $this->withHeaders(['Authorization' => "Bearer $legacy"])
            ->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'token_legacy');
    }

    public function test_expired_token_returns_token_expired(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $token = $user->createToken('expired', [PairingService::TOKEN_ABILITY], expiresAt: now()->subHour());

        $this->withHeaders(['Authorization' => 'Bearer ' . $token->plainTextToken])
            ->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'token_expired');
    }

    public function test_token_with_required_ability_passes(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $token = $user->createToken('paired', [PairingService::TOKEN_ABILITY])->plainTextToken;

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '424242'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJsonPath('code', '424242');

        Mockery::close();
    }

    public function test_wildcard_ability_token_passes(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $token = $user->createToken('admin-cli', ['*'])->plainTextToken;

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '111222'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertOk();

        Mockery::close();
    }
}
