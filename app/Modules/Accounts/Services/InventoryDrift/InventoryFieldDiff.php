<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use App\Modules\Accounts\Models\StarlinkAccount;
use Carbon\CarbonImmutable;

/**
 * Each column that differs between the batch's two exports, and what is
 * known about the value standing at the end.
 *
 * ## Evidence, not opportunity
 *
 * A trace says a path MAY have written a column. That is not proof that the
 * value in the end export is the one it wrote: a write that keeps `updated_at`
 * still and is audited nowhere (direct SQL, a console, a migration) can follow
 * it and leave no mark but the difference itself. So only traces between the
 * two exports count — one after the end export explains nothing in it — and
 * they are read as ACTS (one sync's run, audit row, plan binding and period
 * are one act; `InventoryTrace::$act`). The LATEST act touching the column is
 * what the end value is checked against:
 *
 *  - it recorded the value it wrote, that value is the end value, and the
 *    value it replaced is the one before it: the chain is proven, and the
 *    class names whose act it was (`hermes_sync`, `changed_before_scan`);
 *  - it recorded a value and the end export holds another: somebody wrote the
 *    column after it, untraced — `unattributed`;
 *  - it recorded nothing about the value (most records name columns only —
 *    a sync's run and audit row never carry values): `hermes_sync_unproven` /
 *    `changed_before_scan_unproven`. Kept apart from `unattributed`, so a
 *    reviewer can tell "the worker's sync touched it" from "nothing did", and
 *    the account is never called certain while one stands.
 *
 * A column a member of staff touched after the scan is `changed_after_scan`
 * without a value proof: the account is already reported changed, so the
 * difference stays in front of a reviewer either way — unless the latest act
 * recorded a value the end export contradicts, which is `unattributed`.
 *
 * What no diff can see: a change undone before the end export, and a column
 * that is not exported (`InventorySnapshot::COLUMNS`).
 */
final class InventoryFieldDiff
{
    public const AFTER_SCAN = 'changed_after_scan';

    public const HERMES = 'hermes_sync';

    public const HERMES_UNPROVEN = 'hermes_sync_unproven';

    public const BEFORE_SCAN = 'changed_before_scan';

    public const BEFORE_SCAN_UNPROVEN = 'changed_before_scan_unproven';

    public const UNATTRIBUTED = 'unattributed';

    public const UNPROVEN = [self::HERMES_UNPROVEN, self::BEFORE_SCAN_UNPROVEN];

    /**
     * Values withheld from the report and kept in the export files, the one
     * artifact meant to carry them: the financial columns, and the notes —
     * written only under `starlink-accounts.notes.update`, imported only with
     * it, and read on the lookup bot only with its own permission.
     */
    public const WITHHELD_EXTRA = ['notes'];

    /**
     * @param  list<InventoryTrace>  $traces
     * @param  list<array<string,mixed>>  $global
     * @param  array{exported_at:CarbonImmutable,rows:array<int,array<string,mixed>>}  $begin
     * @param  array{exported_at:CarbonImmutable,rows:array<int,array<string,mixed>>}  $end
     * @return array<string,mixed>
     */
    public static function of(int $accountId, CarbonImmutable $floor, array $traces, array $global, array $begin, array $end): array
    {
        $before = $begin['rows'][$accountId] ?? null;
        $after = $end['rows'][$accountId] ?? null;
        if ($before === null || $after === null) {
            return ['presence' => match (true) {
                $before === null && $after === null => 'in_neither_export',
                $before === null => 'end_export_only',
                default => 'begin_export_only',
            }, 'fields' => []];
        }

        $from = $begin['exported_at']->startOfSecond();
        $until = $end['exported_at']->startOfSecond();
        // Whole seconds both: a write in the end export's own second may be
        // in it, so it is counted — and still has to prove its value.
        $between = array_values(array_filter($traces, static fn (InventoryTrace $t): bool => $t->isChange
            && $t->at->gte($from) && $t->at->lte($until)));
        $withheld = [...StarlinkAccount::sensitiveColumns(), ...self::WITHHELD_EXTRA];

        $fields = [];
        foreach (InventorySnapshot::comparedColumns() as $column) {
            $was = $before[$column] ?? null;
            $is = $after[$column] ?? null;
            if ($was === $is) {
                continue;
            }
            $touching = array_values(array_filter($between, static fn (InventoryTrace $t): bool => $t->mayTouch($column)));
            [$class, $by, $reason, $since] = self::classify($column, $was, $is, $touching, $floor, $from);

            $field = [
                'field' => $column,
                'class' => $class,
                'by' => array_values(array_map(static fn (InventoryTrace $t): array => [
                    'source' => $t->source, 'source_id' => $t->sourceId, 'path' => $t->path,
                    'actor_user_id' => $t->actorUserId, 'is_hermes' => $t->isHermes,
                ], $by)),
            ];
            if ($reason !== null) {
                $field['reason'] = $reason;
            }
            $field += in_array($column, $withheld, true)
                ? ['values_withheld' => true]
                : ['before' => $was, 'after' => $is];
            if ($class === self::UNATTRIBUTED || in_array($class, self::UNPROVEN, true)) {
                $field['possible_global_events'] = array_values(array_column(array_filter($global,
                    static fn (array $event): bool => $event['may_affect_accounts'] && ! $event['resolved_per_account']
                        && CarbonImmutable::parse($event['at'])->gte($since) && CarbonImmutable::parse($event['at'])->lte($until)
                        && ($event['fields'] === null || in_array($column, $event['fields'], true))), 'audit_event_id'));
            }
            $fields[] = $field;
        }

        return ['presence' => 'both_exports', 'fields' => $fields];
    }

    /**
     * @param  list<InventoryTrace>  $touching  change traces between the exports that may write the column
     * @return array{0:string,1:list<InventoryTrace>,2:?string,3:CarbonImmutable} class, the traces it rests on, why it is not proven, where its candidates start
     */
    private static function classify(string $column, mixed $was, mixed $is, array $touching, CarbonImmutable $floor, CarbonImmutable $from): array
    {
        if ($touching === []) {
            return [self::UNATTRIBUTED, [], 'no_trace_between_exports', $from];
        }

        $acts = self::acts($column, $touching);
        $latestAt = max(array_column($acts, 'at'));
        $latest = array_values(array_filter($acts, static fn (array $act): bool => $act['at'] === $latestAt));
        $earlier = array_values(array_filter($acts, static fn (array $act): bool => $act['at'] < $latestAt));
        $lastTraces = array_merge(...array_column($latest, 'traces'));
        $since = CarbonImmutable::createFromTimestampUTC($latestAt);

        [$proof, $reason] = self::prove($column, $latest, $earlier, $was, $is);
        if ($proof === 'contradicted') {
            return [self::UNATTRIBUTED, $lastTraces, $reason, $since];
        }

        $staffAfter = array_values(array_filter($touching, static fn (InventoryTrace $t): bool => ! $t->isHermes && $t->at->gte($floor)));
        if ($staffAfter !== []) {
            return [self::AFTER_SCAN, $staffAfter, null, $since];
        }

        $workers = array_filter($lastTraces, static fn (InventoryTrace $t): bool => ! $t->isHermes) === [];
        $proven = $proof === 'proven';

        return [
            $workers ? ($proven ? self::HERMES : self::HERMES_UNPROVEN) : ($proven ? self::BEFORE_SCAN : self::BEFORE_SCAN_UNPROVEN),
            $lastTraces, $proven ? null : $reason, $since,
        ];
    }

    /**
     * The traces grouped into the acts they describe, with what each act
     * recorded writing to this column. Two records of one act that disagree
     * about the value prove nothing.
     *
     * @param  list<InventoryTrace>  $touching
     * @return list<array{at:int,traces:list<InventoryTrace>,to:array{0:bool,1:mixed},from:array{0:bool,1:mixed}}>
     */
    private static function acts(string $column, array $touching): array
    {
        $acts = [];
        foreach ($touching as $trace) {
            $key = $trace->actKey();
            $acts[$key] ??= ['at' => 0, 'traces' => [], 'to' => [false, null], 'from' => [false, null], 'conflict' => false];
            $acts[$key]['at'] = max($acts[$key]['at'], $trace->at->getTimestamp());
            $acts[$key]['traces'][] = $trace;
            foreach (['to', 'from'] as $side) {
                if (! array_key_exists($side, $trace->written[$column] ?? [])) {
                    continue;
                }
                $value = InventorySnapshot::canonical($column, $trace->written[$column][$side]);
                if ($acts[$key][$side][0] && $acts[$key][$side][1] !== $value) {
                    $acts[$key]['conflict'] = true;
                }
                $acts[$key][$side] = [true, $value];
            }
        }

        return array_values(array_map(static fn (array $act): array => $act['conflict']
            ? ['at' => $act['at'], 'traces' => $act['traces'], 'to' => [false, null], 'from' => [false, null]]
            : array_diff_key($act, ['conflict' => true]), $acts));
    }

    /**
     * @param  list<array{at:int,traces:list<InventoryTrace>,to:array{0:bool,1:mixed},from:array{0:bool,1:mixed}}>  $latest
     * @param  list<array{at:int,traces:list<InventoryTrace>,to:array{0:bool,1:mixed},from:array{0:bool,1:mixed}}>  $earlier
     * @return array{0:'proven'|'unproven'|'contradicted',1:?string}
     */
    private static function prove(string $column, array $latest, array $earlier, mixed $was, mixed $is): array
    {
        $recorded = array_filter($latest, static fn (array $act): bool => $act['to'][0]);
        if (count($latest) > 1) {
            // Two acts in one second: which came last is not known.
            $matching = array_filter($recorded, static fn (array $act): bool => $act['to'][1] === $is);

            return match (true) {
                count($recorded) === count($latest) && count($matching) === count($latest) => ['proven', null],
                count($recorded) === count($latest) && $matching === [] => ['contradicted', 'value_differs_from_last_write'],
                default => ['unproven', 'same_second_writes'],
            };
        }

        $act = $latest[0];
        if (! $act['to'][0]) {
            return ['unproven', 'no_recorded_value'];
        }
        if ($act['to'][1] !== $is) {
            return ['contradicted', 'value_differs_from_last_write'];
        }
        if ($act['from'][0]) {
            // What it replaced must be what stood before it: the export's
            // value, or what the act before it recorded writing.
            $previous = self::previousValue($earlier, $was);
            if ($previous[0] && $previous[1] !== $act['from'][1]) {
                return ['unproven', 'value_chain_broken'];
            }
        }

        return ['proven', null];
    }

    /**
     * @param  list<array{at:int,traces:list<InventoryTrace>,to:array{0:bool,1:mixed},from:array{0:bool,1:mixed}}>  $earlier
     * @return array{0:bool,1:mixed} whether the value standing before the latest act is known, and it
     */
    private static function previousValue(array $earlier, mixed $was): array
    {
        if ($earlier === []) {
            return [true, $was];
        }
        $at = max(array_column($earlier, 'at'));
        $last = array_values(array_filter($earlier, static fn (array $act): bool => $act['at'] === $at));

        return count($last) === 1 ? $last[0]['to'] : [false, null];
    }
}
