<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Platform\Admin\AnalyticsService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_access_analytics(): void
    {
        $emp = $this->employee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/analytics')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/platform/admin/analytics')->assertStatus(401);
    }

    public function test_admin_sees_correct_aggregate_metrics(): void
    {
        $admin = $this->admin();
        $alice = User::factory()->create(['email' => 'alice@example.test']);
        $bob   = User::factory()->create(['email' => 'bob@example.test']);

        // 5 requests for alice (3 success, 2 fail), 1 success for bob.
        $this->plantCodeLog($alice, 'm1@example.test', source: 'telegram', success: true);
        $this->plantCodeLog($alice, 'm1@example.test', source: 'telegram', success: true);
        $this->plantCodeLog($alice, 'm1@example.test', source: 'telegram', success: true);
        $this->plantCodeLog($alice, 'm1@example.test', source: 'extension', success: false, status: 'not_found');
        $this->plantCodeLog($alice, 'm1@example.test', source: 'extension', success: false, status: 'auth_error');
        $this->plantCodeLog($bob,   'm2@example.test', source: 'extension', success: true);

        // 2 pairing.started, 1 pairing.completed, 1 pairing.failed.
        $this->plantAudit('pairing.started',   AuditEvent::RESULT_SUCCESS, $admin);
        $this->plantAudit('pairing.started',   AuditEvent::RESULT_SUCCESS, $admin);
        $this->plantAudit('pairing.completed', AuditEvent::RESULT_SUCCESS, $admin);
        $this->plantAudit('pairing.failed',    AuditEvent::RESULT_DENIED,  null);

        // Two active extension tokens for alice (one expired — should NOT count).
        $alice->createToken('paired-1', [PairingService::TOKEN_ABILITY], expiresAt: now()->addDays(30));
        $alice->createToken('paired-2', [PairingService::TOKEN_ABILITY]);
        $alice->createToken('expired',  [PairingService::TOKEN_ABILITY], expiresAt: now()->subDay());

        $this->loginVerified($admin);

        $r = $this->getJson('/api/platform/admin/analytics')->assertOk();

        $r->assertJsonPath('codes.last_30d', 6);
        $r->assertJsonPath('codes.success_30d', 4);
        $r->assertJsonPath('codes.failed_30d',  2);
        $r->assertJsonPath('sources_30d.telegram',  3);
        $r->assertJsonPath('sources_30d.extension', 3);
        $r->assertJsonPath('sources_30d.api',  0);
        $r->assertJsonPath('sources_30d.web',  0);
        $r->assertJsonPath('pairing.started_30d',   2);
        $r->assertJsonPath('pairing.completed_30d', 1);
        $r->assertJsonPath('pairing.failed_30d',    1);
        $r->assertJsonPath('active_extension_tokens', 2);

        // Top users — alice first (5), bob second (1).
        $top = $r->json('top_users_30d');
        $this->assertSame(5, $top[0]['count']);
        $this->assertSame($alice->id, $top[0]['user_id']);
        $this->assertSame(1, $top[1]['count']);
        $this->assertSame($bob->id, $top[1]['user_id']);

        // Top emails — alice's mailbox first (5). Plaintext is returned
        // because every endpoint reading this is admin-gated.
        $emails = $r->json('top_emails_30d');
        $this->assertSame(5, $emails[0]['count']);
        $this->assertSame('m1@example.test', $emails[0]['email']);
    }

    public function test_response_does_not_expose_codes_tokens_or_secrets(): void
    {
        $admin = $this->admin();
        $alice = User::factory()->create(['email' => 'leaky@example.test']);
        $this->plantCodeLog($alice, 'mailbox@example.test', source: 'telegram', success: false, status: 'not_found');

        $this->loginVerified($admin);
        $body = $this->getJson('/api/platform/admin/analytics')->getContent();

        // None of these substrings should ever appear: 6-digit code, raw
        // token strings, raw secret literals.
        $this->assertDoesNotMatchRegularExpression('/\b\d{6}\b/', $body, 'response leaked something that looks like a TOTP/OTP code');

        // No "secret" key in the JSON, no tokens, no passwords.
        $lower = strtolower($body);
        $this->assertStringNotContainsString('password', $lower);
        $this->assertStringNotContainsString('secret_token', $lower);
        $this->assertStringNotContainsString('access_token', $lower);
    }

    public function test_admin_analytics_returns_plaintext_emails(): void
    {
        // The masking that used to live here was removed in May 2026 —
        // every endpoint reading the analytics service is admin-gated
        // (auth + 2fa.verified + admin), so the audience is allowed to
        // see plaintext. The "no codes / no tokens / no secrets" test
        // (above) is the surviving leak guard.
        $admin = $this->admin();
        $alice = User::factory()->create(['email' => 'longish-name@example.test']);
        $this->plantCodeLog($alice, 'longish-name@example.test', source: 'telegram', success: true);

        $this->loginVerified($admin);
        $r = $this->getJson('/api/platform/admin/analytics')->assertOk();

        $this->assertSame('longish-name@example.test', $r->json('top_emails_30d.0.email'));
        $this->assertSame('longish-name@example.test', $r->json('top_users_30d.0.email'));
    }

    public function test_recent_requests_pairs_user_with_target_email(): void
    {
        // The Recent Requests panel answers "this mailbox was requested
        // by this person". The response must carry both sides masked.
        $admin = $this->admin();
        $alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.test']);
        $bob   = User::factory()->create(['name' => 'Bob',   'email' => 'bob@example.test']);

        $this->plantCodeLog($alice, 'mailbox-a@example.test', source: 'telegram', success: true);
        $this->plantCodeLog($bob,   'mailbox-b@example.test', source: 'extension', success: false, status: 'not_found');

        $this->loginVerified($admin);
        $r = $this->getJson('/api/platform/admin/analytics')->assertOk();

        $rows = $r->json('recent_requests');
        $this->assertIsArray($rows);
        $this->assertCount(2, $rows);

        // Newest first (Bob's failure was logged second).
        $this->assertSame('Bob',          $rows[0]['user_name']);
        $this->assertSame($bob->id,       $rows[0]['user_id']);
        $this->assertSame(false,          $rows[0]['success']);
        $this->assertSame('not_found',    $rows[0]['status']);
        $this->assertSame('mailbox-b@example.test', $rows[0]['email']);
        $this->assertSame('bob@example.test',       $rows[0]['user_email']);

        $this->assertSame('Alice',        $rows[1]['user_name']);
        $this->assertSame($alice->id,     $rows[1]['user_id']);
        $this->assertSame(true,           $rows[1]['success']);
        $this->assertSame('mailbox-a@example.test', $rows[1]['email']);
    }

    public function test_mask_email_helper_handles_edge_cases(): void
    {
        $this->assertNull(AnalyticsService::maskEmail(null));
        $this->assertNull(AnalyticsService::maskEmail(''));
        $this->assertSame('a@b.test', AnalyticsService::maskEmail('a@b.test'));   // 1-char local
        $this->assertSame('ab@b.test', AnalyticsService::maskEmail('ab@b.test')); // 2-char local
        $this->assertSame('a*c@b.test', AnalyticsService::maskEmail('abc@b.test'));
        $this->assertSame('a****e@d.test', AnalyticsService::maskEmail('alicee@d.test'));
    }

    // -- helpers --------------------------------------------------------------

    private function plantCodeLog(User $u, string $email, string $source, bool $success, string $status = 'found'): void
    {
        CodeRequestLog::create([
            'user_id'     => $u->id,
            'email'       => $email,
            'alias_input' => $email,
            'source'      => $source,
            'success'     => $success,
            'status'      => $status,
        ]);
    }

    private function plantAudit(string $action, string $result, ?User $actor): void
    {
        AuditEvent::create([
            'occurred_at'   => now(),
            'actor_user_id' => $actor?->id,
            'module'        => 'platform',
            'action'        => $action,
            'result'        => $result,
        ]);
    }

    private function admin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email'    => $email,
            'role'     => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function employee(string $email = 'emp@example.test'): User
    {
        $u = User::factory()->create([
            'email'    => $email,
            'role'     => User::ROLE_EMPLOYEE,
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
}
