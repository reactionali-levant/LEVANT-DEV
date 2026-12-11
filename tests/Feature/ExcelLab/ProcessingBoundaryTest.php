<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use Tests\TestCase;

/**
 * Future-runtime swap defence.
 *
 * The architectural promise (per the Phase 0 plan, section 2): a future
 * out-of-process processing runtime can be introduced as a binding swap
 * at ModuleServiceProvider, NOT a rewrite of ProcessExcelJob or any
 * Format. That promise is only honoured if `PhpOffice\PhpSpreadsheet`
 * stays imported exclusively from the concrete adapter directory.
 *
 * This test grep-asserts the boundary across every PHP file in the
 * module. If a later PR adds `use PhpOffice\PhpSpreadsheet\…` from
 * ProcessExcelJob, a Format, or any other module file, this test fails
 * loudly — and the reviewer can choose between adding the file to the
 * allow-listed adapter directory or refactoring through the contract.
 */
class ProcessingBoundaryTest extends TestCase
{
    public function test_phpspreadsheet_is_imported_only_from_adapter_directory(): void
    {
        $moduleRoot = realpath(base_path('app/Modules/ExcelLab'));
        $this->assertNotFalse($moduleRoot, 'Excel Lab module directory must exist.');

        $allowedRoot = $moduleRoot . DIRECTORY_SEPARATOR
            . 'Services' . DIRECTORY_SEPARATOR
            . 'Workbook' . DIRECTORY_SEPARATOR
            . 'PhpSpreadsheet';

        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($moduleRoot, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $absolute = (string) $file->getRealPath();
            $contents = (string) file_get_contents($absolute);
            if (!preg_match('/^use\s+PhpOffice\\\\PhpSpreadsheet/m', $contents)) {
                continue;
            }
            if (str_starts_with($absolute, $allowedRoot . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $offenders[] = substr($absolute, strlen($moduleRoot) + 1);
        }

        $this->assertSame(
            [],
            $offenders,
            'PhpOffice\\PhpSpreadsheet must be imported only inside Services/Workbook/PhpSpreadsheet/. '
            . 'Files violating this boundary: ' . implode(', ', $offenders),
        );
    }

    public function test_three_concrete_adapters_exist(): void
    {
        // The contract layer only buys us the runtime swap if the three
        // concrete adapters are actually present — otherwise the binding
        // in ModuleServiceProvider would fail at boot.
        $allowedRoot = base_path('app/Modules/ExcelLab/Services/Workbook/PhpSpreadsheet');
        foreach (['PhpSpreadsheetReader.php', 'PhpSpreadsheetWriter.php', 'PhpSpreadsheetVerifier.php'] as $f) {
            $this->assertFileExists($allowedRoot . DIRECTORY_SEPARATOR . $f);
        }
    }
}
