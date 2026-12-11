<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Modules\Accounts\Services\AccountCsvReader;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookRowReader;
use Generator;

/**
 * Reads an import file as a sequence of bounded chunks, never as a list of rows.
 *
 * ## The one place a format is named
 *
 * CSV, TXT and the account workbook produce the same normalised rows, and this
 * is where that stops being a coincidence: the extension picks a reader and
 * nothing downstream ever asks again. The planner, the hierarchy resolver and
 * the writer have no idea which container a row came out of, which is what
 * makes "one importer" true rather than aspirational.
 *
 * Both the preview and the apply need the same thing: walk the file, hold a
 * bounded window, bulk-prime the hierarchy for that window, process it, drop it.
 * Putting the chunking here means there is one definition of where a chunk starts
 * and ends — which matters more than it looks, because the apply resumes by chunk
 * index. Two slightly different chunkers would make a resumed run process a
 * different set of rows than the run it was resuming.
 *
 * Chunks are cut by file row, including rows the reader rejected. That keeps the
 * boundaries a pure function of the file, and the file's hash is verified before
 * apply — so chunk N is the same chunk N on every run.
 */
final class SmartImportRowStream
{
    public function __construct(
        private readonly AccountCsvReader $csv,
        private readonly WorkbookRowReader $workbook,
    ) {}

    /**
     * Every row of the file, in order, whichever container it arrived in.
     *
     * @return Generator<int, array{
     *   row: ?array<string,mixed>,
     *   error: ?array{row:int,code:string,account_number:?string},
     *   invalid: bool,
     *   duplicate: bool,
     *   pending: array<string,mixed>,
     *   has_pending: bool
     * }>
     */
    public function rows(string $path, int $maxRows): Generator
    {
        return WorkbookRowReader::handles(pathinfo($path, PATHINFO_EXTENSION))
            ? $this->workbook->stream($path, $maxRows)
            : $this->csv->stream($path, $maxRows);
    }

    /**
     * @return Generator<int, list<array{
     *   row: ?array<string,mixed>,
     *   error: ?array{row:int,code:string,account_number:?string},
     *   invalid: bool,
     *   duplicate: bool,
     *   pending: array<string,mixed>,
     *   has_pending: bool
     * }>>
     */
    public function chunks(string $path, int $maxRows, int $chunkSize): Generator
    {
        $chunkSize = max(1, $chunkSize);
        $buffer = [];

        foreach ($this->rows($path, $maxRows) as $outcome) {
            $buffer[] = $outcome;

            if (count($buffer) >= $chunkSize) {
                yield $buffer;
                // Dropped rather than reset to keep the peak at one chunk: the
                // caller's reference is gone by the time control returns here.
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield $buffer;
        }
    }
}
