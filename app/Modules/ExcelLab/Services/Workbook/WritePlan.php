<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

/**
 * Pure value object describing planned cell mutations for a single
 * workbook write. A WritePlan is what the writer renders and what the
 * verifier subsequently compares against.
 *
 * Each entry is (sheet, columnLetter, rowNumber, value, mode). `mode` is
 * "overwrite" or "merge_append_dedupe" — the merge mode preserves the
 * existing cell content, appends the new value on a fresh line, then
 * deduplicates the resulting line set.
 *
 * The plan is intentionally serializable. A future out-of-process worker
 * can receive a plan over the wire, render it, and hand back the saved
 * path for in-process verification.
 */
final class WritePlan
{
    public const MODE_OVERWRITE          = 'overwrite';
    public const MODE_MERGE_APPEND_DEDUPE = 'merge_append_dedupe';

    /**
     * Per-entry value type. Drives both how the writer stores the cell
     * AND how the verifier compares the round-tripped result.
     *
     *   'string'  — default. Writer uses setValue() (PhpSpreadsheet's
     *               value binder). Verifier compares stringified actual
     *               vs stringified expected with strict equality. Right
     *               for MIME-decoded text, JSON arrays, multi-line
     *               invoice strings, and anything where the exact
     *               character sequence matters.
     *   'numeric' — Writer uses setValueExplicit(float, TYPE_NUMERIC) so
     *               PhpSpreadsheet stores a numeric, not a value-bound
     *               guess. Verifier compares via |a - b| < 1e-9 so a
     *               planned `15.00` round-tripping back as Excel-stored
     *               `15` is still considered a successful write. A truly
     *               different number (15.00 vs 15.01) still fails. Empty
     *               actual against non-empty expected also still fails.
     */
    public const TYPE_STRING  = 'string';
    public const TYPE_NUMERIC = 'numeric';

    /**
     * @param  array<int, array{sheet:string, column:string, row:int, value:string, mode:string, valueType?:string}>  $entries
     * @param  int  $supersededCount  number of overwrite entries dropped because
     *                                a later entry targeted the same cell. Tracked
     *                                so the SPA can surface "silent last-write-wins"
     *                                to the user instead of hiding it.
     */
    public function __construct(
        public readonly string $sheetName,
        public readonly array $entries,
        public readonly int $supersededCount = 0,
    ) {}

    public function entryCount(): int
    {
        return count($this->entries);
    }

    /**
     * Structural validity check fired at trust boundaries (currently:
     * after rehydrating from disk JSON in FinalizeExcelJob). Catches
     * malformed entries before the writer or verifier touches them.
     *
     * Stays writer-safety only — no business rules, no authorization,
     * no duplicate-detection (formats own those upstream).
     *
     * Throws WritePlanInvalidException carrying a stable machine code.
     */
    public static function assertWellFormed(self $plan): void
    {
        if ($plan->sheetName === '') {
            throw new WritePlanInvalidException('bad_sheet_name');
        }
        if (mb_strlen($plan->sheetName) > 31) {
            throw new WritePlanInvalidException('bad_sheet_name');
        }
        if ($plan->supersededCount < 0) {
            throw new WritePlanInvalidException('bad_superseded_count');
        }
        if (!array_is_list($plan->entries)) {
            throw new WritePlanInvalidException('entries_not_list');
        }

        foreach ($plan->entries as $i => $entry) {
            if (!is_array($entry)) {
                throw new WritePlanInvalidException('entry_not_array:' . $i);
            }
            foreach (['sheet', 'column', 'row', 'value', 'mode'] as $required) {
                if (!array_key_exists($required, $entry)) {
                    throw new WritePlanInvalidException('missing_key:' . $required . ':' . $i);
                }
            }
            if (!is_string($entry['sheet']) || $entry['sheet'] === '' || mb_strlen($entry['sheet']) > 31) {
                throw new WritePlanInvalidException('bad_sheet_in_entry:' . $i);
            }
            if (!is_string($entry['column']) || preg_match('/^[A-Z]{1,3}$/', $entry['column']) !== 1) {
                throw new WritePlanInvalidException('bad_column_letter:' . $i);
            }
            if (!is_int($entry['row']) || $entry['row'] < 1) {
                throw new WritePlanInvalidException('bad_row:' . $i);
            }
            if (!is_string($entry['value'])) {
                throw new WritePlanInvalidException('bad_value:' . $i);
            }
            if ($entry['mode'] !== self::MODE_OVERWRITE && $entry['mode'] !== self::MODE_MERGE_APPEND_DEDUPE) {
                throw new WritePlanInvalidException('unknown_mode:' . $i);
            }
            if (array_key_exists('valueType', $entry)) {
                if ($entry['valueType'] !== self::TYPE_STRING && $entry['valueType'] !== self::TYPE_NUMERIC) {
                    throw new WritePlanInvalidException('unknown_value_type:' . $i);
                }
                if ($entry['valueType'] === self::TYPE_NUMERIC && !is_numeric($entry['value'])) {
                    throw new WritePlanInvalidException('numeric_value_not_numeric:' . $i);
                }
            }
        }
    }
}
