<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Boundary-integration pin: a corrupted plan.json on disk must cause
 * FinalizeExcelJob to mark the job preview_corrupt BEFORE the writer
 * runs. No output file may be produced; no PhpSpreadsheet work is
 * wasted; no unverified file is left behind.
 *
 * Threat model: a worker that crashed mid-write of plan.json, or
 * tampering with the private storage path. Both are rare, but the
 * boundary check is the single trust gate at finalize time.
 */
class FinalizeInvalidPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_finalize_rejects_corrupt_plan_json_with_preview_corrupt(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state);

        // Overwrite plan.json with an entry the validator must reject.
        // 'frobnicate' is not a registered mode; assertWellFormed throws
        // unknown_mode:0; FinalizeExcelJob catches and marks preview_corrupt.
        $storage = app(ExcelStorage::class);
        $previewAbs = $storage->resolveExisting((string) $job->preview_path, ExcelStorage::KIND_PREVIEW);
        $this->assertNotNull($previewAbs);
        $corrupt = [
            'version'        => 1,
            'format_key'     => 'inventory-update-v1',
            'format_version' => '1',
            'write_plan'     => [
                'sheet'   => 'Inventory',
                'entries' => [[
                    'sheet'  => 'Inventory',
                    'column' => 'C',
                    'row'    => 4,
                    'value'  => 'whatever',
                    'mode'   => 'frobnicate',
                ]],
            ],
            'diff_plan' => ['sheet' => 'Inventory', 'entries' => [], 'changed_count' => 0, 'unchanged_count' => 0],
        ];
        file_put_contents($previewAbs, json_encode($corrupt));

        app(ExcelJobService::class)->recordConfirm($job, $job->user);
        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('preview_corrupt', $job->failure_code);
        $this->assertNull($job->output_path, 'Writer must not have run; no output file recorded.');
        $this->assertNull($job->unverified_output_path, 'No unverified output should be produced for a plan rejected before write.');
    }

    public function test_finalize_rejects_numeric_value_that_is_not_numeric(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        // valueType=numeric + value='abc' is the production-significant
        // case: the writer would have silently cast to 0.0. Validator
        // rejects loudly.
        $storage = app(ExcelStorage::class);
        $previewAbs = $storage->resolveExisting((string) $job->preview_path, ExcelStorage::KIND_PREVIEW);
        $corrupt = [
            'version'        => 1,
            'format_key'     => 'inventory-update-v1',
            'format_version' => '1',
            'write_plan'     => [
                'sheet'   => 'Inventory',
                'entries' => [[
                    'sheet'     => 'Inventory',
                    'column'    => 'C',
                    'row'       => 4,
                    'value'     => 'abc',
                    'mode'      => 'overwrite',
                    'valueType' => 'numeric',
                ]],
            ],
            'diff_plan' => ['sheet' => 'Inventory', 'entries' => [], 'changed_count' => 0, 'unchanged_count' => 0],
        ];
        file_put_contents($previewAbs, json_encode($corrupt));

        app(ExcelJobService::class)->recordConfirm($job, $job->user);
        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('preview_corrupt', $job->failure_code);
        $this->assertNull($job->output_path);
    }

    private function makeJob(): ExcelJob
    {
        $user = User::factory()->create([
            'email' => 'finalize-invalid-' . uniqid('', true) . '@example.test',
        ]);
        $reference = $this->buildReferenceWorkbook();
        $input = $this->buildSyntheticTxt();

        return app(ExcelJobService::class)->create(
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
        $path = tempnam(sys_get_temp_dir(), 'excellab-ref-') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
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
        $path = tempnam(sys_get_temp_dir(), 'excellab-input-');
        file_put_contents($path, $contents);
        return $path;
    }
}
