<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use App\Modules\StarlinkHelper\Services\PasswordResetMailService;
use App\Modules\StarlinkHelper\Services\ResetLinkRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * Covers POST /api/starlink/fetch-reset-link.
 *
 * The endpoint mirrors the latest-code endpoint's auth/auth model:
 *   - Sanctum bearer with module.starlink.code.request ability
 *   - Per-user rate limit
 *   - User::canAccessAccount gate
 *   - Audit row written into code_request_logs (status prefixed reset_*)
 */
class ResetLinkApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Tighten retries so the test stays fast — one attempt, no delay.
        config()->set('starlink_helper.password_reset.retry_attempts', 1);
        config()->set('starlink_helper.password_reset.retry_delay_ms', 0);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])
            ->assertStatus(401);
    }

    public function test_invalid_input_is_rejected(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'has space'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['alias_or_email']);
    }

    public function test_admin_gets_link_when_mailbox_returns_one(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $expectedUrl = 'https://starlink.com/auth/set-password?code=abc123-DEADBEEF';

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            // Second argument is the freshness anchor, asserted on its own in
            // test_the_freshness_anchor_is_passed_to_the_scan below.
            ->with('foo600@example.test', Mockery::any())
            ->andReturn(new ResetLinkResult(
                status: ResetLinkResult::STATUS_FOUND,
                link: $expectedUrl,
                reason: ResetLinkResult::REASON_FOUND,
            ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status'  => 'found',
                'link'    => $expectedUrl,
            ]);

        // The audit table is the unified code_request_logs; the reset
        // path uses a `reset_link_found` status to distinguish itself
        // from a 2FA fetch.
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email'   => 'foo600@example.test',
            'success' => true,
            'status'  => 'reset_link_found',
        ]);
    }

    public function test_not_found_status_is_returned_when_email_has_not_arrived(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')->once()->andReturn(new ResetLinkResult(
            status: ResetLinkResult::STATUS_NOT_FOUND,
            reason: ResetLinkResult::REASON_EMAIL_NOT_FOUND,
        ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $r = $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])->assertOk();
        $r->assertJsonPath('status', 'not_found')
          ->assertJsonPath('success', false)
          ->assertJsonPath('link', null);

        /*
         * This assertion used to read `reset_not_found`, which was the one
         * archive entry every distinct failure produced — no email, unreadable
         * email, link on a refused host, link on a moved path. That single
         * value is a large part of why the defect survived so long.
         *
         * `reset_request_timeout` is now reserved for the case that genuinely
         * is one: the attempts were spent and no matching email was ever seen.
         * The other causes keep their own names — see the tests below.
         */
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'success' => false,
            'status'  => 'reset_request_timeout',
        ]);
    }

    public function test_a_notification_wrapper_answers_found_instead_of_polling_to_a_timeout(): void
    {
        /*
         * The production failure after the MIME fix: the reset CTA arrives as
         * a first-party notification wrapper, the extractor refused it, and
         * the client retried until it gave up. One scan, one answer now.
         */
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $wrapper = 'https://www.starlink.com/api/notifications/01JQ8ZK4M7X2N9V6C3B5T8W1RD';

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()   // no retry loop — `found` is terminal
            ->andReturn(new ResetLinkResult(
                status: ResetLinkResult::STATUS_FOUND,
                link: $wrapper,
                reason: ResetLinkResult::REASON_FOUND,
                route: ResetLinkRoute::NOTIFICATION_WRAPPER,
            ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJsonPath('status', 'found')
            ->assertJsonPath('success', true)
            ->assertJsonPath('link', $wrapper)
            ->assertJsonPath('route', ResetLinkRoute::NOTIFICATION_WRAPPER);

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'success' => true,
            'status'  => ResetLinkResult::REASON_FOUND,
        ]);
    }

    public function test_the_opaque_wrapper_identifier_never_reaches_the_archive(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $opaque = '01JQ8ZK4M7X2N9V6C3B5T8W1RD';

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')->andReturn(new ResetLinkResult(
            status: ResetLinkResult::STATUS_FOUND,
            link: 'https://www.starlink.com/api/notifications/'.$opaque,
            reason: ResetLinkResult::REASON_FOUND,
            route: ResetLinkRoute::NOTIFICATION_WRAPPER,
        ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])->assertOk();

        // The whole archive row, not just the status column: the link belongs
        // in the operator's clipboard and nowhere else.
        $row = DB::table('code_request_logs')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertStringNotContainsString($opaque, json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('api/notifications', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function test_a_refused_link_is_archived_under_its_own_reason(): void
    {
        // The control for the test above: if everything still collapsed into
        // one status, this and that one could not both hold.
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')->andReturn(new ResetLinkResult(
            status: ResetLinkResult::STATUS_NOT_FOUND,
            reason: ResetLinkResult::REASON_PATH_NOT_ALLOWED,
            candidates: ['www.starlink.com/account/recover-password'],
        ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJsonPath('status', 'not_found')
            ->assertJsonPath('reason', ResetLinkResult::REASON_PATH_NOT_ALLOWED);

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'success' => false,
            'status'  => ResetLinkResult::REASON_PATH_NOT_ALLOWED,
        ]);
    }

    public function test_every_reason_fits_the_archive_column(): void
    {
        // `code_request_logs.status` is varchar(32). A longer reason would be
        // silently truncated on MySQL and throw on stricter modes.
        $reasons = [
            ResetLinkResult::REASON_FOUND,
            ResetLinkResult::REASON_EMAIL_NOT_FOUND,
            ResetLinkResult::REASON_BODY_UNREADABLE,
            ResetLinkResult::REASON_LINK_NOT_FOUND,
            ResetLinkResult::REASON_LINK_INVALID,
            ResetLinkResult::REASON_HOST_NOT_ALLOWED,
            ResetLinkResult::REASON_PATH_NOT_ALLOWED,
            ResetLinkResult::REASON_TIMEOUT,
        ];

        foreach ($reasons as $reason) {
            $this->assertLessThanOrEqual(32, strlen($reason), $reason.' is too long for the archive column');
        }
    }

    public function test_the_freshness_anchor_is_passed_to_the_scan(): void
    {
        /*
         * There was no freshness rule at all, so a reset link from a previous
         * attempt was an ordinary answer to today's click. The anchor is
         * computed once per request and looks backwards, because the user
         * presses Submit on starlink.com before pressing our button.
         */
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        config()->set('starlink_helper.password_reset.freshness_window_seconds', 900);

        $seen = null;
        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')
            ->andReturnUsing(function (string $email, ?int $notBefore = null) use (&$seen): ResetLinkResult {
                $seen = $notBefore;

                return new ResetLinkResult(
                    status: ResetLinkResult::STATUS_NOT_FOUND,
                    reason: ResetLinkResult::REASON_EMAIL_NOT_FOUND,
                );
            });
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])->assertOk();

        $this->assertIsInt($seen);
        $this->assertEqualsWithDelta(time() - 900, $seen, 10.0);
    }

    public function test_non_admin_with_mismatched_allowlist_is_forbidden(): void
    {
        $user = User::factory()->create([
            'is_admin'        => false,
            'allowed_aliases' => ['team-a'],
        ]);
        Sanctum::actingAs($user, ['*']);

        // Mail service must NOT be called when authorization fails.
        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(PasswordResetMailService::class, $mock);

        $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'm600'])
            ->assertStatus(403)
            ->assertJsonPath('status', 'forbidden_account');

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email'   => 'foo600@example.test',
            'success' => false,
            'status'  => 'forbidden_account',
        ]);
    }

    public function test_auth_error_returns_safe_message_without_leak(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($user, ['*']);

        $mock = Mockery::mock(PasswordResetMailService::class);
        $mock->shouldReceive('fetchLatest')->andReturn(new ResetLinkResult(
            status: ResetLinkResult::STATUS_AUTH_ERROR,
            internalError: 'AUTHENTICATIONFAILED something internal',
        ));
        $this->app->instance(PasswordResetMailService::class, $mock);

        $response = $this->postJson('/api/starlink/fetch-reset-link', ['alias_or_email' => 'unknown-account']);

        $response->assertOk()
            ->assertJson([
                'status' => 'auth_error',
                'link'   => null,
            ]);

        // Internal error string must not be leaked.
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('AUTHENTICATIONFAILED', $body);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
