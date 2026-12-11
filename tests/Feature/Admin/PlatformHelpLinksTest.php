<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Extensions\PlatformHelpLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins the page-level help links surface.
 *
 *   GET    /api/platform/help-links             — verified employees: list visible links.
 *   GET    /api/platform/admin/help-links       — admin: list with timestamps.
 *   POST   /api/platform/admin/help-links       — admin + 2fa.fresh:15.
 *   PATCH  /api/platform/admin/help-links/{id}  — admin + 2fa.fresh:15.
 *   DELETE /api/platform/admin/help-links/{id}  — admin + 2fa.fresh:15.
 *
 * Replaces the per-extension help_links surface in role: the data is
 * now page-level, not per-extension.
 */
class PlatformHelpLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_list_published_links(): void
    {
        PlatformHelpLink::create(['title' => 'شرح التحديث', 'url' => 'https://youtu.be/abc', 'sort_order' => 1]);
        PlatformHelpLink::create(['title' => 'توثيق داخلي', 'url' => 'https://docs.example.test/x', 'sort_order' => 0]);

        $this->loginVerified($this->employee());

        $response = $this->getJson('/api/platform/help-links')->assertOk();
        $rows = $response->json('data');
        $this->assertCount(2, $rows);
        // Sort order respected — `0` comes before `1`.
        $this->assertSame('توثيق داخلي', $rows[0]['title']);
        $this->assertSame('شرح التحديث', $rows[1]['title']);
    }

    public function test_employee_cannot_admin_create_or_update_or_delete(): void
    {
        $this->loginVerified($this->employee());

        $this->postJson('/api/platform/admin/help-links', [
            'title' => 'x', 'url' => 'https://x.test/y',
        ])->assertStatus(403)->assertJsonPath('code', 'not_admin');

        $row = PlatformHelpLink::create(['title' => 't', 'url' => 'https://x.test/y']);
        $this->patchJson('/api/platform/admin/help-links/' . $row->id, [
            'title' => 'new', 'url' => 'https://x.test/z',
        ])->assertStatus(403);

        $this->deleteJson('/api/platform/admin/help-links/' . $row->id)
            ->assertStatus(403);
    }

    public function test_admin_creates_link_and_audit_logged(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/help-links', [
            'title' => 'شرح التحديث',
            'url'   => 'https://youtu.be/example',
            'sort_order' => 5,
        ])->assertCreated();

        $this->assertSame('شرح التحديث', $r->json('data.title'));
        $this->assertDatabaseHas('platform_help_links', [
            'title' => 'شرح التحديث', 'url' => 'https://youtu.be/example',
        ]);
        // Audit row carries the host (helps admins recognize entries) but
        // never the full URL — the deny-list and the service's safeHost()
        // helper enforce that.
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'help_link.created',
            'result'        => 'success',
        ]);
    }

    public function test_admin_can_update_link(): void
    {
        $row = PlatformHelpLink::create(['title' => 'old', 'url' => 'https://x.test/old']);
        $this->loginVerified($this->admin());

        $this->patchJson('/api/platform/admin/help-links/' . $row->id, [
            'title' => 'new title', 'url' => 'https://x.test/new', 'sort_order' => 9,
        ])->assertOk()->assertJsonPath('data.title', 'new title');

        $this->assertDatabaseHas('platform_help_links', [
            'id' => $row->id, 'title' => 'new title', 'url' => 'https://x.test/new', 'sort_order' => 9,
        ]);
    }

    public function test_admin_can_delete_link(): void
    {
        $row = PlatformHelpLink::create(['title' => 't', 'url' => 'https://x.test/y']);
        $this->loginVerified($this->admin());

        $this->deleteJson('/api/platform/admin/help-links/' . $row->id)->assertOk();
        $this->assertDatabaseMissing('platform_help_links', ['id' => $row->id]);
    }

    public function test_non_https_url_is_rejected(): void
    {
        $this->loginVerified($this->admin());

        foreach (['http://x.test/y', 'javascript:alert(1)', 'ftp://x.test/y', '//x.test/y'] as $bad) {
            $this->postJson('/api/platform/admin/help-links', [
                'title' => 'ok', 'url' => $bad,
            ])->assertStatus(422);
        }
    }

    public function test_writes_require_fresh_2fa(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]); // stale

        $this->postJson('/api/platform/admin/help-links', [
            'title' => 'x', 'url' => 'https://x.test/y',
        ])->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_admin_list_returns_timestamps(): void
    {
        PlatformHelpLink::create(['title' => 't', 'url' => 'https://x.test/y']);
        $this->loginVerified($this->admin());

        $rows = $this->getJson('/api/platform/admin/help-links')->assertOk()->json('data');
        $this->assertNotNull($rows[0]['created_at']);
        $this->assertNotNull($rows[0]['updated_at']);
    }

    private function admin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_ADMIN, 'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function employee(string $email = 'emp@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_EMPLOYEE, 'is_admin' => false,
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
