<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers GET /api/platform/admin/code-requests — the full archive of
 * code_request_logs with filters + pagination.
 */
class CodeRequestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_access_archive(): void
    {
        $emp = $this->employee();
        $this->loginVerified($emp);

        $this->getJson('/api/platform/admin/code-requests')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/platform/admin/code-requests')->assertStatus(401);
    }

    public function test_admin_sees_all_rows_paired_with_user_info(): void
    {
        $admin = $this->admin();
        $alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.test']);
        $bob   = User::factory()->create(['name' => 'Bob',   'email' => 'bob@example.test']);

        $this->plant($alice, 'mailbox-a@example.test', 'telegram',  true,  'found');
        $this->plant($bob,   'mailbox-b@example.test', 'extension', false, 'not_found');

        $this->loginVerified($admin);

        $r = $this->getJson('/api/platform/admin/code-requests')->assertOk();
        $items = $r->json('items');

        $this->assertIsArray($items);
        $this->assertCount(2, $items);
        // Newest first.
        $this->assertSame('Bob',                     $items[0]['user_name']);
        $this->assertSame('mailbox-b@example.test', $items[0]['email']);
        $this->assertSame('bob@example.test',        $items[0]['user_email']);
        $this->assertFalse($items[0]['success']);

        $this->assertSame('Alice',                   $items[1]['user_name']);
        $this->assertTrue($items[1]['success']);
    }

    public function test_filters_narrow_results(): void
    {
        $admin = $this->admin();
        $alice = User::factory()->create(['email' => 'alice@example.test']);
        $bob   = User::factory()->create(['email' => 'bob@example.test']);

        $this->plant($alice, 'm1@example.test', 'telegram',  true,  'found');
        $this->plant($alice, 'm2@example.test', 'telegram',  false, 'not_found');
        $this->plant($bob,   'm3@example.test', 'extension', true,  'found');

        $this->loginVerified($admin);

        // q-search by email substring.
        $r = $this->getJson('/api/platform/admin/code-requests?q=m2');
        $r->assertOk();
        $items = $r->json('items');
        $this->assertCount(1, $items);
        $this->assertSame('m2@example.test', $items[0]['email']);

        // success=0 → only the failure.
        $r = $this->getJson('/api/platform/admin/code-requests?success=0');
        $items = $r->json('items');
        $this->assertCount(1, $items);
        $this->assertSame('not_found', $items[0]['status']);

        // source=extension → only Bob's row.
        $r = $this->getJson('/api/platform/admin/code-requests?source=extension');
        $items = $r->json('items');
        $this->assertCount(1, $items);
        $this->assertSame($bob->id, $items[0]['user_id']);

        // user_id filter narrows further.
        $r = $this->getJson("/api/platform/admin/code-requests?user_id={$alice->id}");
        $items = $r->json('items');
        $this->assertCount(2, $items);
    }

    public function test_response_paginates(): void
    {
        $admin = $this->admin();
        $alice = User::factory()->create();

        // Plant 75 rows; default page size is 50.
        for ($i = 0; $i < 75; $i++) {
            $this->plant($alice, "m{$i}@example.test", 'telegram', true, 'found');
        }

        $this->loginVerified($admin);

        $r = $this->getJson('/api/platform/admin/code-requests')->assertOk();
        $this->assertCount(50, $r->json('items'));
        $this->assertSame(75, $r->json('meta.total'));
        $this->assertSame(2, $r->json('meta.last_page'));

        $r2 = $this->getJson('/api/platform/admin/code-requests?page=2')->assertOk();
        $this->assertCount(25, $r2->json('items'));
    }

    public function test_invalid_source_is_rejected(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->getJson('/api/platform/admin/code-requests?source=hax')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['source']);
    }

    // -- helpers ------------------------------------------------------------

    private function plant(User $u, string $email, string $source, bool $success, string $status): void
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
