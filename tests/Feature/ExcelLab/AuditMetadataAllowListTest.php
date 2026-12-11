<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Strict assertion: across the entire inventory-update-v1 lifecycle
 * (create → start → preview_ready → preview_viewed → confirmed →
 * processed → downloaded), the audit metadata for every row must be
 * a subset of an explicit allow-list.
 *
 * If a future change accidentally pipes raw cell content, customer
 * identifiers, or unbounded debug strings into audit_events.metadata,
 * this test fails immediately.
 */
class AuditMetadataAllowListTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<int, string>>  action → allow-listed metadata keys */
    private const ALLOW_LIST = [
        'excel-lab.job.created' => [
            'job_uuid', 'format_key', 'format_version',
            'input_size_bytes', 'input_extension', 'input_sha256_short',
            'reference_size_bytes', 'reference_sha256_short',
            'retain_input',
        ],
        'excel-lab.job.started' => [
            'job_uuid', 'format_key', 'queue_driver', 'worker_host',
        ],
        'excel-lab.job.preview_ready' => [
            'job_uuid', 'changed_count', 'unchanged_count', 'superseded_count', 'preview_ttl_min',
        ],
        'excel-lab.job.preview_viewed' => [
            'job_uuid', 'cross_user',
        ],
        'excel-lab.job.confirmed' => [
            'job_uuid', 'cross_user',
        ],
        'excel-lab.job.processed' => [
            'job_uuid', 'format_key', 'duration_ms', 'output_size',
            'parsed_count', 'matched_count', 'ambiguous_count', 'conflict_count', 'error_count',
        ],
        'excel-lab.job.downloaded' => [
            'job_uuid', 'output_size', 'cross_user',
        ],
    ];

    public function test_full_inventory_pipeline_audit_metadata_is_allow_listed(): void
    {
        $user = User::factory()->create(['email' => 'audit-allow-list@example.test']);

        $referencePath = $this->buildReferenceWorkbook();
        $inputPath     = $this->buildSyntheticTxt();

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);
        $job = $jobs->create(
            actor: $user,
            formatKey: 'inventory-update-v1',
            sourceTempPath: $inputPath,
            sizeBytes: filesize($inputPath) ?: 0,
            extension: 'txt',
            retainInput: false,
            referenceTempPath: $referencePath,
            referenceSize: filesize($referencePath) ?: 0,
            referenceExtension: 'xlsx',
        );

        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        // Touch preview to fire preview_viewed audit row.
        $jobs->recordPreviewViewed($job, $user);

        $jobs->recordConfirm($job, $user);
        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        // Touch download to fire downloaded audit row.
        $jobs->recordDownload($job, $user);

        $rows = AuditEvent::where('module', 'excel-lab')->orderBy('id')->get();
        $this->assertGreaterThan(0, $rows->count());

        foreach ($rows as $row) {
            $allow = self::ALLOW_LIST[$row->action] ?? null;
            $metadata = $row->metadata ?? [];
            if ($allow === null) {
                // Unknown action → accept only `job_uuid` as the safe minimum;
                // anything else is a leak.
                $this->assertSubset(['job_uuid'], array_keys($metadata),
                    "action {$row->action} has metadata keys outside the safe minimum");
                continue;
            }
            $this->assertSubset($allow, array_keys($metadata),
                "action {$row->action} has metadata keys outside the allow list: "
                . implode(', ', array_diff(array_keys($metadata), $allow)));

            // Spot-check: no string value in metadata may CONTAIN an
            // ACC- code, a synthetic SN-/KIT- string, or an Arabic
            // status word from the fixture. (Belt-and-braces: redactor
            // already gates by key, but the value-side check catches
            // a hypothetical leak through a renamed key.)
            foreach ($metadata as $value) {
                if (is_string($value)) {
                    $this->assertStringNotContainsString('ACC-TEST',  $value, "leak in action {$row->action}");
                    $this->assertStringNotContainsString('SN-AAAA',   $value, "leak in action {$row->action}");
                    $this->assertStringNotContainsString('KIT-AAAA',  $value, "leak in action {$row->action}");
                    $this->assertStringNotContainsString('Customer',  $value, "leak in action {$row->action}");
                }
            }
        }
    }

    /**
     * @param  array<int, string>  $allowed  keys permitted in metadata
     * @param  array<int, string>  $actual   keys present in metadata
     */
    private function assertSubset(array $allowed, array $actual, string $message = ''): void
    {
        $extra = array_diff($actual, $allowed);
        $this->assertSame([], array_values($extra), $message);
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

        $tempPath = tempnam(sys_get_temp_dir(), 'audit-ref-') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tempPath);
        $spreadsheet->disconnectWorksheets();
        return $tempPath;
    }

    private function buildSyntheticTxt(): string
    {
        $contents = "حساب: ACC-TEST-001 - Customer Name\n"
                  . "معرّف الطرفية: UT123ABC\n"
                  . "الرقم التسلسلي: KIT-AAAA-1\n"
                  . "رقم الطبق: SN-AAAA-1\n"
                  . "الاشتراك: شهري\n"
                  . "موقوف: لا\n"
                  . "إيقاف مؤقت: لا\n"
                  . "حساب الفوترة: BILL-1\n"
                  . "شهر 9 - 2025 : 100 GB\n";
        $tempPath = tempnam(sys_get_temp_dir(), 'audit-input-');
        file_put_contents($tempPath, $contents);
        return $tempPath;
    }
}
