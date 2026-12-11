<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/excel-lab/jobs — paginated list of caller's own jobs.
 * Critically must NOT leak rows owned by other users (the cross-user
 * surface lives at /admin/jobs and is admin-gated).
 */
class MyJobsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_only_callers_own_jobs(): void
    {
        $owner   = $this->verifiedUser('mylist-owner@example.test');
        $stranger = User::factory()->create(['email' => 'mylist-stranger@example.test']);

        $this->makeJob($owner,    ExcelJob::STATE_READY,  '0001');
        $this->makeJob($owner,    ExcelJob::STATE_FAILED, '0002');
        $this->makeJob($stranger, ExcelJob::STATE_READY,  '0003');

        $body = $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/jobs')
            ->assertOk()
            ->json();

        $this->assertSame(2, $body['meta']['total']);
        $this->assertCount(2, $body['data']);
        foreach ($body['data'] as $row) {
            $this->assertNotSame('44444444-4444-4444-4444-444400000003', $row['uuid']);
        }
    }

    public function test_paginated_envelope_shape(): void
    {
        $owner = $this->verifiedUser('mylist-pages@example.test');
        for ($i = 0; $i < 30; $i++) {
            $this->makeJob($owner, ExcelJob::STATE_READY, sprintf('%04d', $i));
        }

        $body = $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/excel-lab/jobs?per_page=10')
            ->assertOk()
            ->json();

        $this->assertSame(30, $body['meta']['total']);
        $this->assertSame(10, $body['meta']['per_page']);
        $this->assertSame(1,  $body['meta']['current_page']);
        $this->assertSame(3,  $body['meta']['last_page']);
        $this->assertCount(10, $body['data']);
    }

    public function test_unauth_returns_401(): void
    {
        $this->getJson('/api/excel-lab/jobs')->assertStatus(401);
    }

    private function makeJob(User $user, string $state, string $suffix): ExcelJob
    {
        $job = new ExcelJob();
        $job->forceFill([
            'uuid'                => '44444444-4444-4444-4444-4444' . $suffix . '0000',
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

    private function verifiedUser(string $email): User
    {
        $u = User::factory()->create(['email' => $email, 'password' => 'CorrectHorse99']);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($u);
        $svc->confirmSetup($u, $this->codeFor($payload['secret']));
        $this->actingAs($u->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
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
