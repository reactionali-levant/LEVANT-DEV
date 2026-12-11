<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which ledger accounts changed after their scan, by which path and whom.
 *
 * Read-only: SELECTs, no write, no audit. What it cannot see it says: the
 * audit actions that write accounts without naming them are listed as global
 * events, the paths that leave no trace at all are listed by name, and an
 * account scanned before an unresolved global event — or carrying a field
 * whose end value no record proves — is never called unchanged with
 * certainty. The exports' field diff is what catches a write no trace
 * recorded (`InventoryFieldDiff`).
 */
final readonly class InventoryDriftReport
{
    public const FORMAT = 'levant.inventory_drift';

    public const VERSION = 1;

    /** Paths that write accounts and leave no per-account trace and no audit row, and what nothing here can see. */
    public const UNTRACKED_PATHS = [
        'accounts:clean-reset deletes every account without an audit row',
        'migrations that write accounts (the intake-party consolidation filled classification_id) write no audit row',
        'direct SQL or a database console',
        'a write that keeps updated_at still and is audited nowhere is seen only by the export field diff',
        'a change undone before the end export is seen by nothing',
        'a column the export does not carry is not compared',
        'a change on the Starlink line nobody re-read into LEVANT is not in LEVANT to see',
    ];

    private const CHUNK = 500;

    public function __construct(private InventoryTraceCollector $collector) {}

    /**
     * @param  array{exported_at:CarbonImmutable,scope:string,sha256:string,rows:array<int,array<string,mixed>>}|null  $begin
     * @param  array{exported_at:CarbonImmutable,scope:string,sha256:string,rows:array<int,array<string,mixed>>}|null  $end
     * @return array<string,mixed>
     *
     * @throws InvalidArgumentException hermes_user_conflict | hermes_user_not_found | exports_need_both
     */
    public function build(InventoryLedger $ledger, ?int $hermesOption, ?array $begin, ?array $end, int $tolerance, CarbonImmutable $now): array
    {
        if (($begin === null) !== ($end === null)) {
            throw new InvalidArgumentException('exports_need_both');
        }
        if ($hermesOption !== null && $ledger->hermesUserId !== null && $hermesOption !== $ledger->hermesUserId) {
            throw new InvalidArgumentException('hermes_user_conflict');
        }
        $hermesUser = $hermesOption ?? $ledger->hermesUserId;
        if ($hermesUser !== null && ! DB::table('users')->where('id', $hermesUser)->exists()) {
            throw new InvalidArgumentException('hermes_user_not_found');
        }
        $hermes = new HermesAttribution($hermesUser, $ledger->operationAccounts());

        $numbers = array_column($ledger->accounts, 'account_number');
        $rows = $this->currentRows($numbers);
        $ids = $this->resolve($numbers, $rows, $begin, $end);

        $earliest = $ledger->earliestScan()->startOfSecond();
        $since = ($begin !== null && $begin['exported_at']->lt($earliest) ? $begin['exported_at'] : $earliest)
            ->startOfSecond()->subSeconds($tolerance);
        $collected = $this->collector->collect(array_flip($ids), $since, $hermes);
        $missingOperations = $this->missingOperations(array_keys($ledger->operationAccounts()));

        $accounts = [];
        foreach ($ledger->accounts as $entry) {
            $id = $ids[$entry['account_number']] ?? null;
            if ($id === null) {
                $accounts[] = InventoryAccountVerdict::notFound($entry);

                continue;
            }
            $anomalies = $collected['anomalies'][$id] ?? [];
            foreach ($entry['sync_operation_ids'] as $operation) {
                if (isset($missingOperations[$operation])) {
                    // The worker says it synced; LEVANT never recorded the run.
                    $anomalies[] = ['anomaly' => 'ledger_operation_id_not_recorded', 'operation_id' => $operation];
                }
            }
            $accounts[] = InventoryAccountVerdict::decide(
                $entry, $id, $rows[$entry['account_number']] ?? null, $collected['traces'][$id] ?? [],
                $anomalies, $collected['global'], $begin, $end, $tolerance,
            );
        }

        $onlyBegin = $begin === null ? [] : self::onlyIn($begin['rows'], $end['rows']);
        $onlyEnd = $end === null ? [] : self::onlyIn($end['rows'], $begin['rows']);

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'generated_at' => StoredTime::iso($now),
            'batch' => $ledger->batch,
            'ledger_sha256' => $ledger->sha256,
            'hermes_user_id' => $hermesUser,
            'hermes_user_source' => match (true) {
                $hermesOption !== null => 'option',
                $ledger->hermesUserId !== null => 'ledger',
                default => null,
            },
            'tolerance_seconds' => $tolerance,
            'window' => [
                'earliest_scan' => StoredTime::iso($ledger->earliestScan()),
                'latest_scan' => StoredTime::iso(max(array_column($ledger->accounts, 'scanned_at'))),
                'traces_since' => StoredTime::iso($since),
            ],
            'exports' => $begin === null ? null : [
                'begin' => self::exportSummary($begin),
                'end' => self::exportSummary($end),
            ],
            'untracked_paths' => self::UNTRACKED_PATHS,
            'global_events' => $collected['global'],
            'accounts' => $accounts,
            'only_in_begin_export' => $onlyBegin,
            'only_in_end_export' => $onlyEnd,
            'anomalies' => self::reportAnomalies($ledger, $begin, $end),
            'totals' => self::totals($accounts, $collected['global'], $onlyBegin, $onlyEnd),
        ];
    }

    /**
     * @param  list<string>  $numbers
     * @return array<string,object> account number → the row's bookkeeping now
     */
    private function currentRows(array $numbers): array
    {
        $rows = [];
        foreach (array_chunk($numbers, self::CHUNK) as $chunk) {
            foreach (DB::table('starlink_accounts')->whereIn('account_number', $chunk)
                ->get(['id', 'account_number', 'updated_at', 'updated_by_user_id']) as $row) {
                $rows[(string) $row->account_number] = $row;
            }
        }

        return $rows;
    }

    /**
     * The account id behind each ledger number: as stored now, else as either
     * export recorded it — an account deleted since keeps its id, and its
     * traces still name it.
     *
     * @param  list<string>  $numbers
     * @param  array<string,object>  $rows
     * @return array<string,int>
     */
    private function resolve(array $numbers, array $rows, ?array $begin, ?array $end): array
    {
        $exported = [];
        foreach ([$end, $begin] as $export) {
            foreach ($export['rows'] ?? [] as $id => $row) {
                $exported[(string) $row['account_number']] = (int) $id;
            }
        }

        $ids = [];
        foreach ($numbers as $number) {
            $id = isset($rows[$number]) ? (int) $rows[$number]->id : ($exported[$number] ?? null);
            if ($id !== null) {
                $ids[$number] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $operations
     * @return array<string,true>
     */
    private function missingOperations(array $operations): array
    {
        $recorded = [];
        foreach (array_chunk($operations, self::CHUNK) as $chunk) {
            foreach (DB::table('provider_sync_runs')->whereIn(DB::raw('LOWER(client_operation_id)'), $chunk)->pluck('client_operation_id') as $id) {
                $recorded[strtolower((string) $id)] = true;
            }
        }

        return array_fill_keys(array_values(array_diff($operations, array_keys($recorded))), true);
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @param  array<int,array<string,mixed>>  $other
     * @return list<array{account_id:int,account_number:string}>
     */
    private static function onlyIn(array $rows, array $other): array
    {
        $out = [];
        foreach (array_diff_key($rows, $other) as $id => $row) {
            $out[] = ['account_id' => (int) $id, 'account_number' => (string) $row['account_number']];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private static function exportSummary(array $export): array
    {
        return [
            'exported_at' => StoredTime::iso($export['exported_at']),
            'scope' => $export['scope'],
            'sha256' => $export['sha256'],
            'row_count' => count($export['rows']),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function reportAnomalies(InventoryLedger $ledger, ?array $begin, ?array $end): array
    {
        if ($begin === null || $end === null) {
            return [];
        }
        $out = [];
        if ($begin['scope'] !== $end['scope']) {
            // A list export beside a full one makes "present in one only" mean nothing.
            $out[] = ['anomaly' => 'exports_scope_differs', 'begin' => $begin['scope'], 'end' => $end['scope']];
        }
        if ($end['exported_at']->lt($begin['exported_at'])) {
            $out[] = ['anomaly' => 'end_export_older_than_begin_export'];
        }
        if ($begin['exported_at']->gt($ledger->earliestScan())) {
            $out[] = ['anomaly' => 'begin_export_after_first_scan'];
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $accounts
     * @param  list<array<string,mixed>>  $global
     * @return array<string,int>
     */
    private static function totals(array $accounts, array $global, array $onlyBegin, array $onlyEnd): array
    {
        $totals = ['accounts' => count($accounts)] + array_fill_keys(InventoryAccountVerdict::STATUSES, 0);
        foreach ($accounts as $account) {
            $totals[$account['status']]++;
        }

        return $totals + [
            'uncertain' => count(array_filter($accounts, static fn (array $a): bool => ! $a['certain'])),
            'with_unproven_fields' => count(array_filter($accounts, static fn (array $a): bool => in_array(InventoryAccountVerdict::UNCERTAIN_FIELD_VALUE, $a['uncertain_because'], true))),
            'with_anomalies' => count(array_filter($accounts, static fn (array $a): bool => $a['anomalies'] !== [])),
            'global_events' => count($global),
            'unresolved_global_events' => count(array_filter($global, static fn (array $e): bool => $e['may_affect_accounts'] && ! $e['resolved_per_account'])),
            'only_in_begin_export' => count($onlyBegin),
            'only_in_end_export' => count($onlyEnd),
        ];
    }
}
