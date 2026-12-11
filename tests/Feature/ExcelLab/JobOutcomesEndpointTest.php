<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/excel-lab/jobs/{uuid}/outcomes — per-status breakdown plus
 * a capped sample. Asserts:
 *   - response shape (counts + sample arrays per status)
 *   - sample contains only allow-listed fields (record_index, detail_code)
 *   - non-owner gets 404 (no existence leak)
 */
class JobOutcomesEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_per_status_buckets(): void
    {
        $user = $this->verifiedUser('outcomes-owner@example.test');
        $job = $this->makeJob($user);

        // Seed a few outcomes across statuses.
        $this->seedOutcome($job, 0, ExcelJobOutcome::STATUS_MATCHED);
        $this->seedOutcome($job, 1, ExcelJobOutcome::STATUS_MATCHED);
        $this->seedOutcome($job, 2, ExcelJobOutcome::STATUS_UNMATCHED);
        $this->seedOutcome($job, 3, ExcelJobOutcome::STATUS_CONFLICT, 'acc_mismatch');

        $response = $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson("/api/excel-lab/jobs/{$job->uuid}/outcomes")
            ->assertOk()
            ->json('data');

        $this->assertSame($job->uuid, $response['job_uuid']);
        $this->assertSame(2, $response['buckets']['matched']['count']);
        $this->assertSame(1, $response['buckets']['unmatched']['count']);
        $this->assertSame(1, $response['buckets']['conflict']['count']);
        $this->assertSame(0, $response['buckets']['ambiguous']['count']);
        $this->assertSame(0, $response['buckets']['error']['count']);

        // Sample exposes only record_index and detail_code (no row content).
        $sample = $response['buckets']['conflict']['sample'][0];
        $this->assertEqualsCanonicalizing(['record_index', 'detail_code'], array_keys($sample));
        $this->assertSame('acc_mismatch', $sample['detail_code']);
    }

    public function test_non_owner_gets_404_not_403(): void
    {
        $owner = $this->verifiedUser('outcomes-real-owner@example.test');
        $job = $this->makeJob($owner);

        // Switch identity to a different user.
        $other = $this->verifiedUser('outcomes-snooper@example.test');

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson("/api/excel-lab/jobs/{$job->uuid}/outcomes")
            ->assertStatus(404)
            ->assertJsonPath('code', 'job_not_found');
    }

    private function seedOutcome(ExcelJob $job, int $idx, string $status, ?string $detail = null): void
    {
        ExcelJobOutcome::create([
            'excel_job_id' => $job->getKey(),
            'record_index' => $idx,
            'status'       => $status,
            'detail_code'  => $detail,
        ]);
    }

    private function makeJob(User $user): ExcelJob
    {
        $job = new ExcelJob();
        $job->forceFill([
            'uuid'                => '11111111-1111-1111-1111-1111' . sprintf('%08d', random_int(0, 99999999)),
            'user_id'             => $user->getKey(),
            'format_key'          => 'inventory-update-v1',
            'format_version'      => '1',
            'state'               => ExcelJob::STATE_READY,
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
