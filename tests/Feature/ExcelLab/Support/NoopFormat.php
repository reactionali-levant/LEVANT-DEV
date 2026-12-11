<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab\Support;

use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Formats\FormatContract;
use App\Modules\ExcelLab\Services\Formats\ParseResult;
use App\Modules\ExcelLab\Services\Formats\ValidationReport;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Test-only Format used by PipelineSmokeTest. Reads a tiny TXT file where
 * every non-empty line counts as one record. Validation marks every
 * record as `matched`.
 *
 * Lives under tests/ rather than app/ so production cannot accidentally
 * register it.
 */
final class NoopFormat implements FormatContract
{
    public function key(): string
    {
        return 'noop-v1';
    }

    public function version(): string
    {
        return '1';
    }

    public function displayName(): string
    {
        return 'Noop (test)';
    }

    public function inputKind(): string
    {
        return 'txt';
    }

    public function accept(): array
    {
        return ['txt'];
    }

    public function needsReferenceWorkbook(): bool
    {
        return false;
    }

    public function requiresPreview(): bool
    {
        return false;
    }

    public function parse(string $absolutePath): ParseResult
    {
        $lines = file($absolutePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $records = [];
        foreach ($lines as $i => $line) {
            $records[] = ['index' => $i, 'line_length' => strlen($line)];
        }
        return new ParseResult($records, []);
    }

    public function match(ParseResult $parsed, ?WorkbookReaderContract $reference): ValidationReport
    {
        $verdicts = [];
        foreach ($parsed->records as $i => $_record) {
            $verdicts[$i] = ExcelJobOutcome::STATUS_MATCHED;
        }
        return new ValidationReport($verdicts, []);
    }

    public function plan(ParseResult $parsed, ValidationReport $matches, ?WorkbookReaderContract $reference): ?WritePlan
    {
        return null;
    }
}
