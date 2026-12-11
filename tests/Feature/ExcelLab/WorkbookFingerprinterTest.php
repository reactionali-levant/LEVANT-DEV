<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\WorkbookFingerprinter;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookInspectorContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * The fingerprinter consumes an InspectionReport (already audit-safe)
 * and produces a stable signature. We assert:
 *   - identical structure → identical signature
 *   - changing CELL DATA does NOT change the signature
 *   - changing structural shape (extra sheet / new header) DOES
 */
class WorkbookFingerprinterTest extends TestCase
{
    use RefreshDatabase;

    public function test_identical_structures_produce_identical_signature(): void
    {
        $a = $this->build(function (Spreadsheet $b) {
            $b->getActiveSheet()->setTitle('Data');
            $b->getActiveSheet()->setCellValue('A1', 'Customer ID');
            $b->getActiveSheet()->setCellValue('B1', 'Quantity');
            $b->getActiveSheet()->setCellValue('A2', 'value-1');
            $b->getActiveSheet()->setCellValue('B2', 100);
        });
        $bb = $this->build(function (Spreadsheet $b) {
            $b->getActiveSheet()->setTitle('Data');
            $b->getActiveSheet()->setCellValue('A1', 'Customer ID');
            $b->getActiveSheet()->setCellValue('B1', 'Quantity');
            $b->getActiveSheet()->setCellValue('A2', 'value-2');     // different data
            $b->getActiveSheet()->setCellValue('B2', 999);
        });

        try {
            $rA = app(WorkbookInspectorContract::class)->inspect($a);
            $rB = app(WorkbookInspectorContract::class)->inspect($bb);

            $fA = (new WorkbookFingerprinter())->fromReport($rA);
            $fB = (new WorkbookFingerprinter())->fromReport($rB);

            $this->assertTrue($fA->matches($fB),
                'Cell-data-only differences must NOT change the fingerprint.');
        } finally {
            @unlink($a);
            @unlink($bb);
        }
    }

    public function test_extra_sheet_changes_signature(): void
    {
        $a = $this->build(function (Spreadsheet $b) {
            $b->getActiveSheet()->setTitle('Data');
            $b->getActiveSheet()->setCellValue('A1', 'Customer');
        });
        $bb = $this->build(function (Spreadsheet $b) {
            $b->getActiveSheet()->setTitle('Data');
            $b->getActiveSheet()->setCellValue('A1', 'Customer');
            $b->createSheet()->setTitle('Extra');
        });

        try {
            $fA = (new WorkbookFingerprinter())->fromReport(app(WorkbookInspectorContract::class)->inspect($a));
            $fB = (new WorkbookFingerprinter())->fromReport(app(WorkbookInspectorContract::class)->inspect($bb));

            $this->assertFalse($fA->matches($fB),
                'Adding a sheet must change the structural signature.');
        } finally {
            @unlink($a);
            @unlink($bb);
        }
    }

    public function test_audit_counts_have_no_workbook_contents(): void
    {
        $a = $this->build(function (Spreadsheet $b) {
            $b->getActiveSheet()->setTitle('SecretSheetName');
            $b->getActiveSheet()->setCellValue('A1', 'SensitiveHeader');
        });
        try {
            $report = app(WorkbookInspectorContract::class)->inspect($a);
            $fp = (new WorkbookFingerprinter())->fromReport($report);

            $audit = $fp->toAuditCounts();
            $this->assertSame(['fingerprint_algorithm', 'fingerprint_short'], array_keys($audit));

            $serialised = (string) json_encode($audit);
            $this->assertStringNotContainsString('SecretSheetName',  $serialised);
            $this->assertStringNotContainsString('SensitiveHeader',  $serialised);
        } finally {
            @unlink($a);
        }
    }

    private function build(callable $populate): string
    {
        $spreadsheet = new Spreadsheet();
        $populate($spreadsheet);
        $path = tempnam(sys_get_temp_dir(), 'fingerprint-') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }
}
