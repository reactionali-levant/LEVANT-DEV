<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

use App\Modules\ExcelLab\Services\Formats\FormatContract;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use RuntimeException;

/**
 * inventory-update-v1: port of `D:\Data entry script\update_inventory.py`.
 *
 * Inputs:  TXT (records delimited by `حساب:` lines) + reference XLSX.
 * Output:  a NEW XLSX whose J..AL columns are filled for every matched
 *          row. Columns A..I are never touched.
 *
 * Boundaries:
 *   - parse(): pure TXT → records, no workbook access.
 *   - match(): scans the reference workbook, validates ACC/UT.
 *   - plan():  builds the WritePlan; the actual cell writes happen in
 *              WorkbookWriter, the post-save check in WorkbookVerifier.
 *
 * Versioning: any future change to the TXT shape, label set, or column
 * geometry ships as a NEW class (inventory-update-v2) — this class is
 * frozen to keep historical jobs reproducible.
 */
final class InventoryUpdateV1Format implements FormatContract
{
    private const KEY     = 'inventory-update-v1';
    private const VERSION = '1';

    public function __construct(private readonly Matcher $matcher = new Matcher(), private readonly Planner $planner = new Planner()) {}

    public function key(): string         { return self::KEY; }
    public function version(): string     { return self::VERSION; }
    public function displayName(): string { return 'تحديث الجرد (إصدار 1)'; }
    public function inputKind(): string   { return 'txt'; }
    public function accept(): array       { return ['txt']; }
    public function needsReferenceWorkbook(): bool { return true; }
    public function requiresPreview(): bool         { return true; }

    public function parse(string $absolutePath): ParseResult
    {
        $contents = @file_get_contents($absolutePath);
        if ($contents === false) {
            throw new RuntimeException('input_unreadable');
        }

        $blocks = Parser::split($contents);
        $records = [];
        $warnings = [];

        foreach ($blocks as $i => $block) {
            try {
                $records[] = Parser::parseRecord($block);
            } catch (\Throwable) {
                // Per-record parse exceptions become warnings — the
                // pipeline records an `error` outcome later.
                $records[] = [
                    'acc'          => '',
                    'ut'           => '',
                    'kit'          => '',
                    'sn'           => '',
                    'subscription' => '',
                    'suspended'    => '',
                    'paused'       => '',
                    'billing_acc'  => '',
                    'monthly'      => [],
                    'invoices'     => [],
                    '_parse_error' => true,
                ];
                $warnings[] = 'record_parse_error_' . $i;
            }
        }

        return new ParseResult($records, $warnings);
    }

    public function match(ParseResult $parsed, ?WorkbookReaderContract $reference): ValidationReport
    {
        if ($reference === null) {
            throw new RuntimeException('reference_required');
        }
        return $this->matcher->match($parsed, $reference);
    }

    public function plan(ParseResult $parsed, ValidationReport $matches, ?WorkbookReaderContract $reference): ?WritePlan
    {
        if ($reference === null) {
            throw new RuntimeException('reference_required');
        }
        return $this->planner->plan($parsed, $matches, $reference->activeSheetName());
    }
}
