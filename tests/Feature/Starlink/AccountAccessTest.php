<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\StarlinkAccountAccessService;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    // -- Authorization behaviour ---------------------------------------------

    public function test_admin_is_allowed_for_any_email(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin, ['*']);

        $this->mockMailServiceFor('foo@example.test', '111111');

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo@example.test'])
            ->assertOk()
            ->assertJsonPath('code', '111111');
    }

    public function test_employee_without_grant_gets_forbidden_account_no_imap_call(): void
    {
        $emp = User::factory()->create(['is_admin' => false]);
        Sanctum::actingAs($emp, ['*']);

        // Mail service must NOT be called when access is forbidden.
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('status', 'forbidden_account')
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $emp->id,
            'email'   => 'foo@example.test',
            'status'  => 'forbidden_account',
            'success' => false,
        ]);
    }

    public function test_employee_with_exact_grant_is_allowed(): void
    {
        $emp = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        app(StarlinkAccountAccessService::class)->grant($admin, $emp, 'foo600@example.test');

        Sanctum::actingAs($emp, ['*']);
        $this->mockMailServiceFor('foo600@example.test', '424242');

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo600@example.test'])
            ->assertOk()
            ->assertJsonPath('code', '424242');
    }

    public function test_employee_with_wildcard_grant_is_allowed(): void
    {
        $emp   = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        app(StarlinkAccountAccessService::class)->grant($admin, $emp, 'foo*@example.test');

        Sanctum::actingAs($emp, ['*']);
        $this->mockMailServiceFor('foo123@example.test', '987654');

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo123@example.test'])
            ->assertOk()
            ->assertJsonPath('code', '987654');
    }

    public function test_telegram_respects_account_access(): void
    {
        $emp = User::factory()->create([
            'is_admin'         => false,
            'email'            => 't@example.test',
            'telegram_chat_id' => '777',
        ]);

        // No grant — request is forbidden_account.
        $client = Mockery::mock(TelegramClient::class);
        // Bot sends: scanning prompt + the forbidden message.
        $client->shouldReceive('sendMessage')->atLeast()->once()
            ->withArgs(function ($chatId, $text) {
                if ((string) $chatId !== '777') return false;
                return str_contains($text, 'هذا الحساب غير مضاف ضمن صلاحياتك')
                    || str_contains($text, 'جاري فحص');
            })
            ->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldNotReceive('fetchLatest');   // never logs into IMAP
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->tgPayload(777, 'm600'))
            ->assertOk();

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $emp->id,
            'source'  => 'telegram',
            'status'  => 'forbidden_account',
        ]);
    }

    // -- Admin CRUD endpoints -------------------------------------------------

    public function test_employee_cannot_access_admin_endpoints(): void
    {
        $emp = $this->verifiedEmployee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/starlink/users/999/accounts')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');

        $this->postJson('/api/platform/admin/starlink/users/999/accounts', ['pattern' => 'foo@x.test'])
            ->assertStatus(403);

        $this->deleteJson('/api/platform/admin/starlink/users/999/accounts/1')
            ->assertStatus(403);
    }

    public function test_admin_can_grant_and_revoke_with_audit(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['is_admin' => false]);
        $this->loginVerified($admin);

        $r = $this->postJson("/api/platform/admin/starlink/users/{$emp->id}/accounts", [
            'pattern' => 'foo@example.test',
        ])->assertCreated();

        $accessId = $r->json('access.id');

        $this->assertDatabaseHas('user_starlink_accounts', [
            'user_id'     => $emp->id,
            'pattern_lc'  => 'foo@example.test',
            'is_wildcard' => false,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'starlink',
            'action'        => 'starlink.account_access.granted',
            'result'        => 'success',
        ]);

        $this->deleteJson("/api/platform/admin/starlink/users/{$emp->id}/accounts/{$accessId}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('user_starlink_accounts', ['id' => $accessId]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'starlink.account_access.revoked',
            'result'        => 'success',
        ]);
    }

    public function test_invalid_patterns_are_rejected(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['is_admin' => false]);
        $this->loginVerified($admin);

        $url = "/api/platform/admin/starlink/users/{$emp->id}/accounts";

        // Plain text that isn't an email or a recognised pattern.
        $this->postJson($url, ['pattern' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pattern');

        // Star not at end of local-part.
        $this->postJson($url, ['pattern' => 'fo*o@example.test'])
            ->assertStatus(422);

        // Multiple stars.
        $this->postJson($url, ['pattern' => 'fo**@example.test'])
            ->assertStatus(422);

        // Bare star (too broad — service rejects locally <2 chars).
        $this->postJson($url, ['pattern' => 'f*@example.test'])
            ->assertStatus(422);

        // *@domain is intentionally rejected; admins must use @domain
        // explicitly for domain-wide grants.
        $this->postJson($url, ['pattern' => '*@example.test'])
            ->assertStatus(422);

        // Malformed domains in the @-only form.
        foreach (['@', '@example', '@.test', '@example.', '@-example.test'] as $bad) {
            $this->postJson($url, ['pattern' => $bad])
                ->assertStatus(422);
        }
    }

    // -- Domain-wide grants ---------------------------------------------------

    public function test_admin_can_grant_domain_wide_access_with_audit(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['is_admin' => false]);
        $this->loginVerified($admin);

        $r = $this->postJson("/api/platform/admin/starlink/users/{$emp->id}/accounts", [
                'pattern' => '@example.test',
            ])
            ->assertCreated();
        $this->assertSame('domain', $r->json('access.type'));

        $this->assertDatabaseHas('user_starlink_accounts', [
            'user_id'     => $emp->id,
            'pattern_lc'  => '@example.test',
            'is_wildcard' => true,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'starlink',
            'action'        => 'starlink.account_access.granted',
            'result'        => 'success',
        ]);

        // Audit metadata captures the type so reviewers can scan for
        // domain grants without inspecting the pattern shape.
        $row = \DB::table('audit_events')
            ->where('action', 'starlink.account_access.granted')
            ->orderByDesc('id')->first();
        $meta = json_decode($row->metadata, true);
        $this->assertSame('domain', $meta['type']);
    }

    public function test_employee_with_domain_wide_can_request_any_mailbox_in_domain(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $emp   = User::factory()->create(['is_admin' => false]);
        app(StarlinkAccountAccessService::class)->grant($admin, $emp, '@example.test');

        Sanctum::actingAs($emp, ['*']);

        $this->mockMailServiceFor('anything@example.test', '111222');
        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'anything@example.test'])
            ->assertOk()
            ->assertJsonPath('code', '111222');
    }

    public function test_domain_wide_does_not_match_other_domains(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $emp   = User::factory()->create(['is_admin' => false]);
        app(StarlinkAccountAccessService::class)->grant($admin, $emp, '@example.test');

        Sanctum::actingAs($emp, ['*']);

        // No IMAP login attempt for forbidden requests.
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo@evil.test'])
            ->assertStatus(403)
            ->assertJsonPath('status', 'forbidden_account');
    }

    public function test_wildcard_grant_does_not_match_other_domains(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $emp   = User::factory()->create(['is_admin' => false]);
        app(StarlinkAccountAccessService::class)->grant($admin, $emp, 'foo*@example.test');

        Sanctum::actingAs($emp, ['*']);

        // Same prefix but DIFFERENT domain → still forbidden.
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'foo123@evil.test'])
            ->assertStatus(403)
            ->assertJsonPath('status', 'forbidden_account');
    }

    public function test_admin_listing_returns_user_and_accounts(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['is_admin' => false, 'email' => 'list-me@example.test']);
        app(StarlinkAccountAccessService::class)->grant($admin, $emp, 'foo@example.test');
        $this->loginVerified($admin);

        $r = $this->getJson("/api/platform/admin/starlink/users/{$emp->id}/accounts")->assertOk();
        $r->assertJsonPath('user.id', $emp->id);
        $r->assertJsonPath('user.email', 'list-me@example.test');
        $this->assertSame('foo@example.test', $r->json('accounts.0.pattern'));
    }

    public function test_writes_require_fresh_2fa(): void
    {
        $admin = $this->verifiedAdmin();
        $emp   = User::factory()->create(['is_admin' => false]);

        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);   // stale

        $this->postJson("/api/platform/admin/starlink/users/{$emp->id}/accounts", [
                'pattern' => 'foo@example.test',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    // -- helpers --------------------------------------------------------------

    private function mockMailServiceFor(string $email, string $code): void
    {
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')->once()->with($email, null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: $code));
        $this->app->instance(MailCodeService::class, $mock);
    }

    /** @return array<string, mixed> */
    private function tgPayload(int $chatId, string $text): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'date'       => time(),
                'chat'       => ['id' => $chatId, 'type' => 'private'],
                'from'       => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'T'],
                'text'       => $text,
            ],
        ];
    }

    private function verifiedAdmin(): User
    {
        $u = User::factory()->create([
            'email' => 'admin@example.test',
            'role'  => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function verifiedEmployee(): User
    {
        $u = User::factory()->create([
            'email' => 'emp@example.test',
            'role'  => User::ROLE_EMPLOYEE,
            'is_admin' => false,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function enrol(User $user): void
    {
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));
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

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
