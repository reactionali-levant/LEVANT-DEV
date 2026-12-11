<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;

/**
 * One account's answer: did its LEVANT record change after its scan, by
 * which path and whom — or is there a change nobody can account for.
 *
 * ## "After the scan"
 *
 * Stored times are whole seconds, so a write in the scan's own second may
 * have come after it. A staff trace in that second counts as after: shown,
 * not hidden. The worker's own trace in that second is the scan's own sync
 * and counts as inside it; the worker's traces are told apart either way, so
 * this can never hide a member of staff's change.
 *
 * ## The verdict, worst first
 *
 *  - `unattributed`: `updated_at` moved after the scan and no trace that
 *    writes the row lies within the tolerance of it, the row is gone with no
 *    trace of its removal, or a field differs between the exports with no
 *    trace between them that could have written it, or with a value the last
 *    such write recorded and the end export contradicts (`InventoryFieldDiff`);
 *  - `changed_after_scan`: a change by anybody but the worker;
 *  - `hermes_only`: changes after the scan, all the worker's;
 *  - `unchanged_after_scan`: none of the above.
 *
 * `certain` is false, and `uncertain_because` says why, while the account is
 * not KNOWN to be as its status says: a global event (one that writes accounts
 * without naming them) followed the scan, or a field moved between the exports
 * whose end value no record proves (`InventoryFieldDiff::UNPROVEN`) — a trace
 * that may have written a column is not evidence of the value standing there.
 */
final class InventoryAccountVerdict
{
    public const UNCHANGED = 'unchanged_after_scan';

    public const HERMES_ONLY = 'hermes_only';

    public const CHANGED = 'changed_after_scan';

    public const UNATTRIBUTED = 'unattributed';

    public const NOT_FOUND = 'not_found';

    public const STATUSES = [self::UNCHANGED, self::HERMES_ONLY, self::CHANGED, self::UNATTRIBUTED, self::NOT_FOUND];

    public const UNCERTAIN_GLOBAL_EVENT = 'global_event_after_scan';

    public const UNCERTAIN_FIELD_VALUE = 'field_value_unproven';

    /**
     * @param  array{account_number:string,scanned_at:CarbonImmutable,sync_operation_ids:list<string>}  $entry
     * @param  object|null  $row  the account as stored now; null when it is gone
     * @param  list<InventoryTrace>  $traces
     * @param  list<array<string,mixed>>  $anomalies
     * @param  list<array<string,mixed>>  $global
     * @param  array{exported_at:CarbonImmutable,rows:array<int,array<string,mixed>>}|null  $begin
     * @param  array{exported_at:CarbonImmutable,rows:array<int,array<string,mixed>>}|null  $end
     * @return array<string,mixed>
     */
    public static function decide(
        array $entry,
        int $accountId,
        ?object $row,
        array $traces,
        array $anomalies,
        array $global,
        ?array $begin,
        ?array $end,
        int $tolerance,
    ): array {
        $floor = $entry['scanned_at']->startOfSecond();
        $after = static fn (InventoryTrace $t): bool => $t->at->gte($t->isHermes ? $floor->addSecond() : $floor);

        $changes = array_values(array_filter($traces, static fn (InventoryTrace $t): bool => $t->isChange && $after($t)));
        $observations = array_values(array_filter($traces, static fn (InventoryTrace $t): bool => ! $t->isChange && $after($t)));

        $gaps = array_values(array_filter($global, static fn (array $event): bool => $event['may_affect_accounts']
            && ! $event['resolved_per_account'] && CarbonImmutable::parse($event['at'])->gte($floor)));

        $unattributed = self::unattributedWrite($row, $floor, $traces, $changes, $tolerance);
        $diff = $begin !== null && $end !== null
            ? InventoryFieldDiff::of($accountId, $floor, $traces, $global, $begin, $end)
            : null;

        // Every anomaly in the window, before the scan too: a ledger that
        // claims somebody else's sync is wrong whenever that sync ran.
        foreach ($traces as $trace) {
            if ($trace->anomaly !== null) {
                $anomalies[] = ['anomaly' => $trace->anomaly, 'source' => $trace->source, 'source_id' => $trace->sourceId];
            }
        }
        if ($end !== null && $end['exported_at']->lt($floor)) {
            $anomalies[] = ['anomaly' => 'end_export_before_scan'];
        }
        if ($begin !== null && $begin['exported_at']->gt($entry['scanned_at'])) {
            $anomalies[] = ['anomaly' => 'begin_export_after_scan'];
        }

        $classes = array_column($diff['fields'] ?? [], 'class');
        $fieldUnattributed = in_array(InventoryFieldDiff::UNATTRIBUTED, $classes, true);
        $uncertain = array_values(array_filter([
            $gaps === [] ? null : self::UNCERTAIN_GLOBAL_EVENT,
            array_intersect($classes, InventoryFieldDiff::UNPROVEN) === [] ? null : self::UNCERTAIN_FIELD_VALUE,
        ]));
        $status = match (true) {
            $unattributed !== null || $fieldUnattributed => self::UNATTRIBUTED,
            array_filter($changes, static fn (InventoryTrace $t): bool => ! $t->isHermes) !== [] => self::CHANGED,
            $changes !== [] => self::HERMES_ONLY,
            default => self::UNCHANGED,
        };

        return [
            'account_number' => $entry['account_number'],
            'account_id' => $accountId,
            'scanned_at' => StoredTime::iso($entry['scanned_at']),
            'status' => $status,
            'certain' => $uncertain === [],
            'uncertain_because' => $uncertain,
            'changes' => array_map(static fn (InventoryTrace $t): array => $t->toArray(), $changes),
            'observations' => array_map(static fn (InventoryTrace $t): array => $t->toArray(), $observations),
            'unattributed_change' => $unattributed,
            'global_gaps' => array_column($gaps, 'audit_event_id'),
            'field_diff' => $diff,
            'anomalies' => $anomalies,
        ];
    }

    /** @return array<string,mixed> a ledger account LEVANT has no record of, now or in either export */
    public static function notFound(array $entry): array
    {
        return [
            'account_number' => $entry['account_number'],
            'account_id' => null,
            'scanned_at' => StoredTime::iso($entry['scanned_at']),
            'status' => self::NOT_FOUND,
            'certain' => false,
            'uncertain_because' => [],
            'changes' => [],
            'observations' => [],
            'unattributed_change' => null,
            'global_gaps' => [],
            'field_diff' => null,
            'anomalies' => [],
        ];
    }

    /**
     * The row was written after the scan and no trace explains that write.
     *
     * Explained means a trace that writes the row lies within the tolerance
     * of `updated_at` — not merely that one followed the scan: an audited
     * edit on day five does not explain an unaudited workbook write on day
     * six. Any trace counts, the scan's own sync included.
     *
     * @param  list<InventoryTrace>  $traces
     * @param  list<InventoryTrace>  $changes
     * @return array<string,mixed>|null
     */
    private static function unattributedWrite(?object $row, CarbonImmutable $floor, array $traces, array $changes, int $tolerance): ?array
    {
        if ($row === null) {
            // Gone. Explained only by a change after the scan that may have
            // removed the whole row.
            foreach ($changes as $change) {
                if ($change->fields === null && $change->writesRow) {
                    return null;
                }
            }

            return ['reason' => 'row_missing'];
        }

        $updated = StoredTime::parseOrNull($row->updated_at);
        if ($updated === null || $updated->lt($floor)) {
            return null;
        }
        $writers = array_filter($traces, static fn (InventoryTrace $t): bool => $t->writesRow);
        foreach ($writers as $trace) {
            if (abs($trace->at->getTimestamp() - $updated->getTimestamp()) <= $tolerance) {
                return null;
            }
        }
        $latest = $writers === [] ? null : max(array_map(static fn (InventoryTrace $t): int => $t->at->getTimestamp(), $writers));

        return [
            'reason' => 'updated_at_unexplained',
            'updated_at' => StoredTime::iso($updated),
            // Who LAST wrote the row, as the row says — a hint, not proof: not
            // every writer stamps it, and some stamp it for somebody else.
            'updated_by_user_id_hint' => $row->updated_by_user_id === null ? null : (int) $row->updated_by_user_id,
            'latest_trace_at' => $latest === null ? null : StoredTime::iso(CarbonImmutable::createFromTimestampUTC($latest)),
        ];
    }
}
