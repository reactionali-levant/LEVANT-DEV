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

/**
 * Verifies the API accepts the field name the Chrome extension sends
 * (`alias_or_email`) in addition to the legacy `alias` / `email` names.
 */
class CodeApiAliasOrEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_alias_or_email_field_is_accepted(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '654321'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', [
            'alias_or_email' => 'm600',
            'source'         => 'extension',
        ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status'  => 'found',
                'code'    => '654321',
            ]);

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'source'  => 'extension',
        ]);
    }

    public function test_email_field_still_accepted_for_legacy_clients(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->with('alice@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '111111'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['email' => 'alice@example.test'])
            ->assertOk()
            ->assertJson(['success' => true, 'code' => '111111']);
    }

    public function test_missing_all_fields_returns_validation_error(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/starlink/latest-code', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['alias']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
