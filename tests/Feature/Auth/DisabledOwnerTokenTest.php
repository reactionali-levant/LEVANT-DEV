<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Feature\StarlinkIntake\InteractsWithFreshAdmin;
use Tests\TestCase;

/**
 * A bearer token speaks for a live person, or for nobody.
 *
 * Disabling a user from the users page deletes their tokens; deactivating a
 * Sender or Supervisor identity disables the user and did not. The token
 * middleware never asked whether its owner was disabled, so the token went on
 * fetching verification codes — and a token whose owner no longer existed was
 * worse, reaching the code path with no user, where the access check was
 * skipped.
 */
final class DisabledOwnerTokenTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '654321'));
        $this->app->instance(MailCodeService::class, $mail);
    }

    public function test_a_supervisor_disabled_on_their_page_cannot_use_a_surviving_token(): void
    {
        [$user, $record, $plain] = $this->supervisorWithToken();

        // The control first: the token works while its owner is active, so the
        // refusal below is about the owner, not a broken fixture.
        $this->bearer($plain)->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertOk()->assertJsonPath('code', '654321');

        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/active", ['is_active' => false])
            ->assertOk();
        $this->assertNotNull($user->fresh()->disabled_at);

        $this->bearer($plain)->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertStatus(401)->assertJsonPath('code', 'account_disabled');
        // Only the control's fetch was ever served.
        $this->assertSame(1, DB::table('code_request_logs')->where('user_id', $user->id)->where('status', 'found')->count());
    }

    public function test_a_disabled_owner_is_refused_on_the_reset_link_path_too(): void
    {
        [$user, , $plain] = $this->supervisorWithToken();
        $user->forceFill(['disabled_at' => now()])->save();

        $this->bearer($plain)->postJson('/api/starlink/fetch-reset-link', ['alias' => 'm600'])
            ->assertStatus(401)->assertJsonPath('code', 'account_disabled');
    }

    public function test_a_token_whose_owner_is_gone_authorises_nothing(): void
    {
        [$user, , $plain] = $this->supervisorWithToken();
        // The row vanishes without its tokens (a raw delete — the shape a
        // missed cascade leaves).
        DB::table('users')->where('id', $user->id)->delete();

        $this->bearer($plain)->postJson('/api/starlink/latest-code', ['alias' => 'm600'])
            ->assertStatus(401)->assertJsonPath('code', 'token_missing');
    }

    public function test_a_disabled_person_reaches_no_mailbox_even_with_a_grant(): void
    {
        $user = User::factory()->create(['allowed_aliases' => ['foo600']]);
        $this->assertTrue($user->canAccessAccount('foo600@example.test'), 'control: the grant works');

        $user->forceFill(['disabled_at' => now()])->save();
        $this->assertFalse($user->fresh()->canAccessAccount('foo600@example.test'));
    }

    /** @return array{0:User,1:IntakePartySupervisor,2:string} */
    private function supervisorWithToken(): array
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $user = User::factory()->create(['email' => 'sup@example.test', 'allowed_aliases' => ['foo600']]);
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => '810200',
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'classification_id' => $classification->id, 'user_id' => $user->id, 'granted_at' => now(),
        ])->save();
        $record = IntakePartySupervisor::create([
            'classification_id' => $classification->id, 'name' => 'S', 'telegram_id' => '810200', 'is_active' => true,
        ]);
        $record->forceFill(['user_id' => $user->id])->save();
        $plain = $user->createToken('ext', [PairingService::TOKEN_ABILITY], now()->addDays(90))->plainTextToken;

        return [$user, $record, $plain];
    }

    private function bearer(string $plain): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeader('Authorization', 'Bearer '.$plain);
    }
}
