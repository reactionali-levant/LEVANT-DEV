<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Pins the JobConfirmController contract for "state moved past
 * awaiting_confirm" — the production failure mode the SPA was hitting
 * when a fast double-click fired two POSTs and the second saw the
 * job already finalized.
 *
 * Two distinct branches must produce two distinct codes:
 *   - state == FAILED with failure_code == 'preview_expired' →
 *     410 + `preview_expired` (recoverable: re-upload).
 *   - state == anything else (READY/WRITING/FAILED-other) →
 *     409 + `preview_not_available` with the actual `state` echoed
 *     back so the SPA can branch (e.g. `state=ready` means the
 *     previous click already saved everything).
 *
 * Mirrors the reference style of InventoryPreviewFlowTest — a real
 * inventory-update-v1 job advanced through ProcessExcelJob, then the
 * controller is exercised via the HTTP client.
 */
class ConfirmStateConflictTest extends TestCase
{
    use RefreshDatabase;

    private const REFERER = 'http://localhost/';

    public function test_confirm_returns_409_state_conflict_when_state_is_ready(): void
    {
        $job = $this->makeAwaitingConfirmJob();

        // Force-flip to ready (simulates "previous click already finalized").
        $job->forceFill([
            'state'        => ExcelJob::STATE_READY,
            'completed_at' => Carbon::now(),
        ])->save();

        $this->actingAsOwner($job->user);

        $response = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson("/api/excel-lab/jobs/{$job->uuid}/confirm");

        $response->assertStatus(409);
        $response->assertJsonPath('code', 'preview_not_available');
        // The state echo lets the SPA recover gracefully — if the
        // user's data is already saved (state=ready), the SPA refreshes
        // into the success view instead of nagging with an error.
        $response->assertJsonPath('state', ExcelJob::STATE_READY);
    }

    public function test_confirm_returns_410_preview_expired_when_pruner_already_flipped_state(): void
    {
        $job = $this->makeAwaitingConfirmJob();

        $job->forceFill([
            'state'        => ExcelJob::STATE_FAILED,
            'failure_code' => 'preview_expired',
            'completed_at' => Carbon::now(),
        ])->save();

        $this->actingAsOwner($job->user);

        $response = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson("/api/excel-lab/jobs/{$job->uuid}/confirm");

        $response->assertStatus(410);
        $response->assertJsonPath('code', 'preview_expired');
        $response->assertJsonPath('state', ExcelJob::STATE_FAILED);
        $response->assertJsonPath('failure_code', 'preview_expired');
    }

    public function test_confirm_returns_410_when_state_awaits_but_preview_window_elapsed(): void
    {
        $job = $this->makeAwaitingConfirmJob();

        // Backdate the preview window — same situation just before the
        // pruner has had a chance to mark the job failed.
        $job->forceFill(['preview_expires_at' => Carbon::now()->subMinutes(5)])->save();

        $this->actingAsOwner($job->user);

        $response = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson("/api/excel-lab/jobs/{$job->uuid}/confirm");

        $response->assertStatus(410);
        $response->assertJsonPath('code', 'preview_expired');
    }

    public function test_confirm_returns_409_with_failure_code_for_other_failed_states(): void
    {
        // Failed for a non-expiry reason — e.g. user clicked Cancel.
        $job = $this->makeAwaitingConfirmJob();
        $job->forceFill([
            'state'        => ExcelJob::STATE_FAILED,
            'failure_code' => 'cancelled',
        ])->save();

        $this->actingAsOwner($job->user);

        $response = $this->withHeaders(['Referer' => self::REFERER])
            ->postJson("/api/excel-lab/jobs/{$job->uuid}/confirm");

        $response->assertStatus(409);
        $response->assertJsonPath('code', 'preview_not_available');
        $response->assertJsonPath('state', ExcelJob::STATE_FAILED);
        $response->assertJsonPath('failure_code', 'cancelled');
    }

    private function makeAwaitingConfirmJob(): ExcelJob
    {
        $user = User::factory()->create([
            'email' => 'confirm-conflict-' . uniqid('', true) . '@example.test',
        ]);
        $reference = $this->buildReferenceWorkbook();
        $input     = $this->buildSyntheticTxt();

        $job = app(ExcelJobService::class)->create(
            actor: $user,
            formatKey: 'inventory-update-v1',
            sourceTempPath: $input,
            sizeBytes: filesize($input) ?: 0,
            extension: 'txt',
            retainInput: false,
            referenceTempPath: $reference,
            referenceSize: filesize($reference) ?: 0,
            referenceExtension: 'xlsx',
        );

        ProcessExcelJob::dispatchSync($job->uuid);

        $fresh = $job->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $fresh->state);
        return $fresh;
    }

    private function actingAsOwner(User $user): void
    {
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function buildReferenceWorkbook(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventory');

        $sheet->setCellValue('A' . ColumnMap::HEADER_ROW, 'label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . ColumnMap::HEADER_ROW, 'SN');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . ColumnMap::HEADER_ROW, 'KIT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . ColumnMap::HEADER_ROW, 'UT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . ColumnMap::HEADER_ROW, 'ACC');

        $sheet->setCellValue('A4', 'row-4-label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . '4', 'SN-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . '4', 'KIT-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . '4', 'UT123ABC');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . '4', 'ACC-TEST-001');

        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-ref-') . '.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tempPath);
        $spreadsheet->disconnectWorksheets();
        return $tempPath;
    }

    private function buildSyntheticTxt(): string
    {
        $contents = "حساب: ACC-TEST-001 - Customer One\n"
                  . "معرّف الطرفية: UT123ABC\n"
                  . "الرقم التسلسلي: KIT-AAAA-1\n"
                  . "رقم الطبق: SN-AAAA-1\n"
                  . "الاشتراك: شهري\n"
                  . "موقوف: لا\n"
                  . "إيقاف مؤقت: لا\n"
                  . "حساب الفوترة: BILL-1\n"
                  . "شهر 9 - 2025 : 100 GB\n";
        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-input-');
        file_put_contents($tempPath, $contents);
        return $tempPath;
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
