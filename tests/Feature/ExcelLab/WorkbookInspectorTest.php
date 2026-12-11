<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookInspectorContract;
use App\Modules\ExcelLab\Services\Workbook\InspectionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * PhpSpreadsheetInspector behaviour pinned against synthetic XLSX
 * fixtures. The implementation is read-only — no mutation, no writes.
 */
class WorkbookInspectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_basic_workbook_summarises_sheets_and_counts(): void
    {
        $path = $this->buildWorkbook(function (Spreadsheet $book): void {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Data');
            $sheet->setCellValue('A1', 'Account');
            $sheet->setCellValue('B1', 'Serial');
            $sheet->setCellValue('C1', 'Quantity');
            $sheet->setCellValue('A2', 'ACC-1');
            $sheet->setCellValue('B2', 'SN-1');
            $sheet->setCellValue('C2', 100);
            $sheet->setCellValue('A3', 'ACC-2');
            $sheet->setCellValue('B3', 'SN-2');
            $sheet->setCellValue('C3', 200);
        });

        try {
            $report = $this->inspector()->inspect($path);

            $this->assertSame(1, $report->totalSheets);
            $this->assertSame(0, $report->hiddenSheets);
            $this->assertSame('xlsx', $report->originalExtension);
            $this->assertFalse($report->hasMacros);
            $this->assertFalse($report->hasExternalLinks);

            $sheet = $report->sheets[0];
            $this->assertSame('Data', $sheet['name']);
            $this->assertFalse($sheet['hidden']);
            $this->assertSame(3, $sheet['max_row']);
            $this->assertSame(3, $sheet['max_column']);
            $this->assertSame(0, $sheet['merged_count']);
            $this->assertSame(0, $sheet['formula_count']);

            // Header row guess should land on row 1 with the three labels.
            $this->assertSame(1, $sheet['header_row_guess']);
            $headerValues = array_column($sheet['header_values'], 'value');
            $this->assertContains('Account', $headerValues);
            $this->assertContains('Serial', $headerValues);
            $this->assertContains('Quantity', $headerValues);
        } finally {
            @unlink($path);
        }
    }

    public function test_hidden_sheets_and_formulas_are_counted(): void
    {
        $path = $this->buildWorkbook(function (Spreadsheet $book): void {
            $book->getActiveSheet()->setTitle('Visible');
            $book->getActiveSheet()->setCellValue('A1', 'Name');
            $book->getActiveSheet()->setCellValue('A2', '=B1+1');
            $book->getActiveSheet()->setCellValue('B1', 5);

            $hidden = $book->createSheet();
            $hidden->setTitle('Secret');
            $hidden->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);
            $hidden->setCellValue('A1', 'k');
        });

        try {
            $report = $this->inspector()->inspect($path);

            $this->assertSame(2, $report->totalSheets);
            $this->assertSame(1, $report->hiddenSheets);
            $this->assertSame(1, $report->totalFormulas);

            $secret = collect($report->sheets)->firstWhere('name', 'Secret');
            $this->assertNotNull($secret);
            $this->assertTrue($secret['hidden']);
        } finally {
            @unlink($path);
        }
    }

    public function test_named_range_starting_with_formula_char_raises_high_severity_flag(): void
    {
        $path = $this->buildWorkbook(function (Spreadsheet $book): void {
            $book->getActiveSheet()->setTitle('Data');
            $book->getActiveSheet()->setCellValue('A1', 'x');
            // Most XLSX viewers refuse this name, but the file *can*
            // technically carry it. We surface it as a risk.
            $book->addNamedRange(new \PhpOffice\PhpSpreadsheet\NamedRange(
                '=evil', $book->getActiveSheet(), '$A$1',
            ));
        });

        try {
            $report = $this->inspector()->inspect($path);
            $codes = array_column($report->riskFlags, 'code');
            $this->assertContains('suspicious_named_range', $codes);

            $flag = collect($report->riskFlags)->firstWhere('code', 'suspicious_named_range');
            $this->assertSame(InspectionReport::SEVERITY_HIGH, $flag['severity']);
        } finally {
            @unlink($path);
        }
    }

    public function test_clean_workbook_has_no_risk_flags(): void
    {
        $path = $this->buildWorkbook(function (Spreadsheet $book): void {
            $book->getActiveSheet()->setTitle('Plain');
            $book->getActiveSheet()->setCellValue('A1', 'hello');
        });

        try {
            $report = $this->inspector()->inspect($path);
            $this->assertSame([], $report->riskFlags);
            $this->assertFalse($report->hasMacros);
            $this->assertFalse($report->hasExternalLinks);
        } finally {
            @unlink($path);
        }
    }

    public function test_audit_counts_have_only_aggregate_keys(): void
    {
        $path = $this->buildWorkbook(function (Spreadsheet $book): void {
            $book->getActiveSheet()->setTitle('SensitiveTitle');
            $book->getActiveSheet()->setCellValue('A1', 'Account');
        });
        try {
            $counts = $this->inspector()->inspect($path)->auditCounts();
            // None of these contain sheet names, header values, etc.
            $allowedKeys = [
                'total_sheets', 'hidden_sheets', 'total_cells', 'total_formulas',
                'total_merged_ranges', 'named_range_count', 'external_link_count',
                'risk_flag_count', 'has_macros', 'has_external_links',
            ];
            $this->assertSame([], array_values(array_diff(array_keys($counts), $allowedKeys)));
            $serialised = json_encode($counts);
            $this->assertStringNotContainsString('SensitiveTitle', (string) $serialised);
            $this->assertStringNotContainsString('Account',        (string) $serialised);
        } finally {
            @unlink($path);
        }
    }

    public function test_inspector_throws_on_non_zip_input(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'not-a-zip-');
        file_put_contents($path, 'plain text, definitely not a zip archive');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('inspect_not_a_zip');
            $this->inspector()->inspect($path);
        } finally {
            @unlink($path);
        }
    }

    private function inspector(): WorkbookInspectorContract
    {
        return app(WorkbookInspectorContract::class);
    }

    private function buildWorkbook(callable $populate): string
    {
        $spreadsheet = new Spreadsheet();
        $populate($spreadsheet);
        $path = tempnam(sys_get_temp_dir(), 'inspector-') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }
}
