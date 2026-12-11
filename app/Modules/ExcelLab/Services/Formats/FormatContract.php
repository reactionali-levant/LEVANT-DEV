<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Every Excel-Lab tool is a Format implementing this contract.
 *
 * Versioning:
 *   - `key()` is versioned, e.g. "inventory-update-v1".
 *   - v2 is a NEW class with key "inventory-update-v2"; the v1 class is
 *     never mutated. Old jobs stay reproducible against the same code
 *     they were originally run with.
 *
 * Purity / process-boundary:
 *   - parse() takes a string $absolutePath. A future out-of-process
 *     runtime can read the same path without re-implementing transport.
 *   - match() / plan() take an optional WorkbookReaderContract — the
 *     contract is the only way a Format reaches the reference workbook,
 *     so the same Format will run unchanged against an in-process or
 *     out-of-process reader binding.
 *   - All four methods return value objects only (ParseResult,
 *     ValidationReport, WritePlan). They perform NO database writes
 *     and NO filesystem writes outside the sandboxed path supplied.
 */
interface FormatContract
{
    /** Versioned identifier, e.g. "inventory-update-v1". */
    public function key(): string;

    /** Versioned numeric (or string) version aligned with the key. */
    public function version(): string;

    /** Arabic display name for the SPA. */
    public function displayName(): string;

    /** "txt" today; "csv" / "xlsx" added later. */
    public function inputKind(): string;

    /**
     * Input file extensions accepted by this format. Lower-case, no dot.
     *
     * @return array<int, string>
     */
    public function accept(): array;

    /**
     * True if this Format requires a reference XLSX in addition to the
     * primary input. Workbook-rewriting tools (inventory-update-v1,
     * bulk-price-update, …) return true; pure-text tools return false.
     */
    public function needsReferenceWorkbook(): bool;

    /**
     * True if this Format wants the pipeline to stop at
     * `awaiting_confirm` after building the WritePlan, so the user can
     * review the diff before any cell is written. Defaults to false
     * for non-workbook formats; workbook write-tools opt in.
     */
    public function requiresPreview(): bool;

    /**
     * Read a previously-validated, allow-listed absolute path and return
     * a ParseResult. Implementations MUST NOT touch any path other than
     * the one supplied.
     */
    public function parse(string $absolutePath): ParseResult;

    /**
     * Apply per-format matching/validation. For non-workbook formats
     * `$reference` is null and the verdict is purely textual. For
     * workbook formats `$reference` is an opened WorkbookReader pointed
     * at the user's reference XLSX; the format uses it to look up
     * matched rows and check consistency, returning the row numbers via
     * `ValidationReport::$referenceRows`.
     */
    public function match(ParseResult $parsed, ?WorkbookReaderContract $reference): ValidationReport;

    /**
     * Build the WritePlan describing the cell mutations to apply. Pure:
     * does NOT execute the writes. Returns null when there is nothing
     * to write (e.g. NoopFormat, or a job where every record was
     * unmatched/conflicted).
     */
    public function plan(ParseResult $parsed, ValidationReport $matches, ?WorkbookReaderContract $reference): ?WritePlan;
}
