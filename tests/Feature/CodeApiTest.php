<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class CodeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertStatus(401);
    }

    public function test_invalid_alias_is_rejected_by_form_request(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/starlink/latest-code', ['alias' => 'm600 OR 1=1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['alias']);
    }

    public function test_admin_gets_code_when_mailbox_returns_one(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '123456'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status'  => 'found',
                'code'    => '123456',
            ]);

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email'   => 'foo600@example.test',
            'source'  => 'api',
            'success' => true,
            'status'  => 'found',
        ]);
    }

    public function test_non_admin_with_mismatched_allowlist_is_forbidden(): void
    {
        $user = User::factory()->create([
            'is_admin'        => false,
            'allowed_aliases' => ['team-a'],
        ]);
        Sanctum::actingAs($user, ['*']);

        // MailCodeService must NOT be hit when authorization fails.
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertStatus(403)
            ->assertJsonStructure(['status', 'message']);

        // Status renamed: 'forbidden' → 'forbidden_account' (Phase: account
        // access management). The new name is unambiguous — won't be
        // confused with an IMAP credential failure.
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email'   => 'foo600@example.test',
            'success' => false,
            'status'  => 'forbidden_account',
        ]);
    }

    public function test_auth_error_returns_safe_message(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')->andReturn(new CodeResult(
            status: CodeResult::STATUS_AUTH_ERROR,
            internalError: 'AUTHENTICATIONFAILED something internal',
        ));
        $this->app->instance(MailCodeService::class, $mock);

        $response = $this->postJson('/api/starlink/latest-code', ['alias' => 'unknown-account']);

        $response->assertOk()
            ->assertJson([
                'status' => 'auth_error',
                'code'   => null,
            ]);

        // Internal error string must not be leaked.
        $body = $response->getContent();
        $this->assertStringNotContainsString('AUTHENTICATIONFAILED', (string) $body);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
