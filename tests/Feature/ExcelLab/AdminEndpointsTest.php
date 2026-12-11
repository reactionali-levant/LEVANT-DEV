<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_jobs_index_requires_admin_role(): void
    {
        $this->verifiedUser('admin-test-employee@example.test', admin: false);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/admin/jobs')
            ->assertStatus(403);
    }

    public function test_admin_jobs_index_returns_paginated_envelope(): void
    {
        $employee = User::factory()->create(['email' => 'admin-test-empoyee2@example.test']);
        $this->makeJob($employee, ExcelJob::STATE_READY);
        $this->makeJob($employee, ExcelJob::STATE_FAILED);

        $this->verifiedUser('admin-test-admin@example.test', admin: true);

        $body = $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/admin/jobs')
            ->assertOk()
            ->json();

        $this->assertArrayHasKey('data', $body);
        $this->assertArrayHasKey('meta', $body);
        $this->assertSame(2, $body['meta']['total']);
        $this->assertGreaterThanOrEqual(2, count($body['data']));
    }

    public function test_admin_jobs_index_filters_by_state(): void
    {
        $employee = User::factory()->create(['email' => 'admin-test-empoyee3@example.test']);
        $this->makeJob($employee, ExcelJob::STATE_READY);
        $this->makeJob($employee, ExcelJob::STATE_FAILED);

        $this->verifiedUser('admin-test-admin2@example.test', admin: true);

        $body = $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/admin/jobs?state=failed')
            ->assertOk()
            ->json();

        $this->assertSame(1, $body['meta']['total']);
        $this->assertSame('failed', $body['data'][0]['state']);
    }

    public function test_unverified_download_404_when_job_was_not_verify_failed(): void
    {
        $employee = User::factory()->create(['email' => 'admin-test-empoyee4@example.test']);
        $job = $this->makeJob($employee, ExcelJob::STATE_READY); // not verify_failed

        $this->verifiedUser('admin-test-admin3@example.test', admin: true, fresh: true);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson("/api/excel-lab/admin/jobs/{$job->uuid}/unverified-download")
            ->assertStatus(409)
            ->assertJsonPath('code', 'unverified_output_unavailable');
    }

    private function makeJob(User $user, string $state): ExcelJob
    {
        $job = new ExcelJob();
        $job->forceFill([
            'uuid'                => '22222222-2222-2222-2222-2222' . sprintf('%08d', random_int(0, 99999999)),
            'user_id'             => $user->getKey(),
            'format_key'          => 'inventory-update-v1',
            'format_version'      => '1',
            'state'               => $state,
            'input_filename_hash' => str_repeat('a', 64),
            'input_size_bytes'    => 0,
            'input_extension'     => 'txt',
        ])->save();
        return $job->fresh() ?? $job;
    }

    private function verifiedUser(string $email, bool $admin = false, bool $fresh = false): User
    {
        $u = User::factory()->create(['email' => $email, 'password' => 'CorrectHorse99']);
        if ($admin) {
            $u->forceFill(['is_admin' => true])->save();
        }
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($u);
        $svc->confirmSetup($u, $this->codeFor($payload['secret']));
        $this->actingAs($u->fresh());
        $session = ['2fa_verified_at' => time()];
        if ($fresh) {
            $session['2fa_fresh_at'] = time();
        }
        $this->withSession($session);
        return $u;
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
