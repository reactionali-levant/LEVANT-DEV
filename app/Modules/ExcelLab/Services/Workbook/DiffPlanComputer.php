<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;

/**
 * Builds a DiffPlan from a WritePlan against an opened reference
 * workbook. Pure: reads cells, returns a value object, performs no
 * writes.
 *
 * Merge-mode entries: an entry "will_change" only when the planned line
 * is not already present in the existing cell content (after the same
 * normalisation MergeRules applies during the actual write). This keeps
 * the diff faithful — a re-run that would produce identical output
 * shows zero changes, not a wall of "merge" entries.
 */
final class DiffPlanComputer
{
    public function compute(WritePlan $plan, WorkbookReaderContract $reader): DiffPlan
    {
        $entries = [];
        $changed = 0;
        $unchanged = 0;

        foreach ($plan->entries as $entry) {
            $existingRaw = $reader->readCell($entry['sheet'], $entry['column'], $entry['row']);
            $existing = $existingRaw === null ? '' : (string) $existingRaw;
            $planned  = (string) $entry['value'];

            $willChange = match ($entry['mode']) {
                WritePlan::MODE_MERGE_APPEND_DEDUPE => !$this->mergeWouldBeNoop($existing, $planned),
                default                              => $existing !== $planned,
            };

            $entries[] = [
                'sheet'       => $entry['sheet'],
                'column'      => $entry['column'],
                'row'         => $entry['row'],
                'existing'    => $existing,
                'planned'     => $planned,
                'mode'        => $entry['mode'],
                'will_change' => $willChange,
            ];

            $willChange ? $changed++ : $unchanged++;
        }

        return new DiffPlan($plan->sheetName, $entries, $changed, $unchanged);
    }

    /**
     * Inline copy of MergeRules::append's dedup logic — returns true
     * when appending `$planned` to `$existing` would yield a value
     * indistinguishable from `$existing` (i.e. the planned line is
     * already present after normalisation).
     */
    private function mergeWouldBeNoop(string $existing, string $planned): bool
    {
        $planned = trim($planned);
        if ($planned === '') {
            return true;
        }
        $lines = preg_split('/\r\n|\r|\n/', $existing) ?: [];
        foreach ($lines as $line) {
            if (trim($line) === $planned) {
                return true;
            }
        }
        return false;
    }
}
