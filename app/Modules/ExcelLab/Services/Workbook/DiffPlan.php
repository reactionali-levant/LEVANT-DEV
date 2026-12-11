<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

/**
 * Per-cell summary of "what is there vs. what we plan to write".
 *
 * Built by DiffPlanComputer from a (WritePlan, reference workbook) pair
 * and shown to the user in the awaiting_confirm screen so they can read
 * the change before authorising it. The DiffPlan never executes writes
 * — it only describes them.
 *
 * Each entry mirrors WritePlan with two extra fields:
 *   `existing`  — the current cell value, normalised to a string ("" if null)
 *   `will_change` — bool: would the cell value differ after the write?
 *                  (overwrite: existing != planned; merge: planned line
 *                  is not already present in existing)
 *
 * The aggregate counters are precomputed so the SPA can render summary
 * lines without re-scanning the entries.
 */
final class DiffPlan
{
    /**
     * @param  array<int, array{sheet:string, column:string, row:int, existing:string, planned:string, mode:string, will_change:bool}>  $entries
     */
    public function __construct(
        public readonly string $sheetName,
        public readonly array $entries,
        public readonly int $changedCount,
        public readonly int $unchangedCount,
    ) {}

    public function totalEntries(): int
    {
        return $this->changedCount + $this->unchangedCount;
    }
}
