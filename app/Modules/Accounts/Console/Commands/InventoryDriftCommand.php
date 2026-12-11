<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\InventoryDrift\InventoryAccountVerdict;
use App\Modules\Accounts\Services\InventoryDrift\InventoryDriftReport;
use App\Modules\Accounts\Services\InventoryDrift\InventoryFile;
use App\Modules\Accounts\Services\InventoryDrift\InventoryLedger;
use App\Modules\Accounts\Services\InventoryDrift\InventorySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;

/**
 * Which accounts an inventory scanned changed afterwards, by which path and
 * whom — the worker's own work told apart from staff's, and every change
 * nobody can account for shown as one.
 *
 * Read-only: SELECTs only, no audit row. `--out` writes the full JSON report
 * (owner-only, never over an existing file); `--format` chooses what is
 * printed. The table prints field NAMES, never values.
 */
final class InventoryDriftCommand extends Command
{
    protected $signature = 'accounts:inventory-drift
        {--ledger= : the inventory ledger (JSON): batch, hermes_user_id?, accounts[{account_number, scanned_at, sync_operation_ids}]}
        {--hermes-user= : the LEVANT user id the worker is paired as (must agree with the ledger when both are given)}
        {--begin-export= : the accounts:inventory-export file taken at the start of the batch}
        {--end-export= : the accounts:inventory-export file taken at its end}
        {--out= : write the full JSON report to this new file}
        {--format=table : what to print: table or json}
        {--tolerance=60 : seconds between a trace and updated_at that still explain one another}';

    protected $description = 'Read-only: accounts whose LEVANT record changed after their inventory scan, by path and actor, with every gap named.';

    public function handle(InventoryDriftReport $report): int
    {
        $format = (string) $this->option('format');
        if (! in_array($format, ['table', 'json'], true)) {
            return $this->refuse('--format must be table or json.');
        }
        $tolerance = (string) $this->option('tolerance');
        if (preg_match('/^\d{1,4}$/', $tolerance) !== 1) {
            return $this->refuse('--tolerance must be a whole number of seconds (0–9999).');
        }
        $out = $this->option('out') === null ? null : trim((string) $this->option('out'));
        if ($out === '') {
            return $this->refuse('--out must name a file that does not exist yet.');
        }

        try {
            $ledger = InventoryLedger::read(trim((string) $this->option('ledger')));
            $hermes = $this->option('hermes-user') === null
                ? null
                : InventoryLedger::userId((string) $this->option('hermes-user'), 'hermes_user_option_invalid');
            $begin = $this->export('begin-export');
            $end = $this->export('end-export');
            $result = $report->build($ledger, $hermes, $begin, $end, (int) $tolerance, CarbonImmutable::now());
        } catch (InvalidArgumentException $refused) {
            return $this->refuse('Refused, nothing was read further: '.$refused->getMessage());
        }

        try {
            $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->refuse('The report could not be encoded.');
        }
        if ($out !== null) {
            $written = InventoryFile::writeNew($out, $json."\n");
            if ($written !== InventoryFile::WRITTEN) {
                return $this->refuse($written === InventoryFile::EXISTS
                    ? '--out must name a file that does not exist yet.'
                    : 'The --out file could not be written (missing or read-only directory).');
            }
        }

        $format === 'json' ? $this->line($json) : $this->printTable($result);

        return self::SUCCESS;
    }

    /** @return array{exported_at:CarbonImmutable,scope:string,sha256:string,rows:array<int,array<string,mixed>>}|null */
    private function export(string $option): ?array
    {
        $path = $this->option($option);

        return $path === null ? null : InventorySnapshot::read(trim((string) $path));
    }

    /** @param array<string,mixed> $result */
    private function printTable(array $result): void
    {
        $this->info('Read-only — nothing was written to the database.');
        $this->line(sprintf('batch: %s   hermes user: %s (%s)   scans: %s → %s',
            $result['batch'] ?? '-', $result['hermes_user_id'] ?? 'none', $result['hermes_user_source'] ?? 'not given',
            $result['window']['earliest_scan'], $result['window']['latest_scan']));
        if ($result['hermes_user_id'] === null) {
            $this->warn('No Hermes user: only the ledger\'s operation ids are attributed to the worker.');
        }

        $listed = array_filter($result['accounts'], static fn (array $a): bool => $a['status'] !== InventoryAccountVerdict::UNCHANGED || ! $a['certain'] || $a['anomalies'] !== []);
        $this->table(['account', 'scanned at', 'status', 'certain', 'paths', 'actors', 'fields', 'anomalies'], array_map(
            static fn (array $a): array => [
                $a['account_number'],
                $a['scanned_at'],
                $a['status'],
                $a['certain'] ? 'yes' : 'no ('.implode(', ', $a['uncertain_because']).')',
                implode(', ', array_unique(array_column($a['changes'], 'path'))) ?: ($a['unattributed_change']['reason'] ?? '-'),
                implode(', ', array_unique(array_map(
                    static fn (array $c): string => ($c['actor_user_id'] ?? 'none').($c['is_hermes'] ? ' (hermes)' : ''),
                    $a['changes'],
                ))) ?: '-',
                implode(', ', array_map(
                    static fn (array $f): string => $f['field'].':'.$f['class'],
                    $a['field_diff']['fields'] ?? [],
                )) ?: '-',
                implode(', ', array_unique(array_column($a['anomalies'], 'anomaly'))) ?: '-',
            ],
            array_values($listed),
        ));

        if ($result['global_events'] !== []) {
            $this->line('Global events — they write accounts without naming them:');
            $this->table(['audit id', 'at', 'action', 'path', 'actor', 'may affect', 'per account'], array_map(
                static fn (array $e): array => [
                    $e['audit_event_id'], $e['at'], $e['action'], $e['path'], $e['actor_user_id'] ?? 'none',
                    $e['may_affect_accounts'] ? 'yes' : 'no', $e['resolved_per_account'] ? 'yes (journal)' : 'NO',
                ],
                $result['global_events'],
            ));
        }
        foreach ($result['anomalies'] as $anomaly) {
            $this->warn('Anomaly: '.$anomaly['anomaly']);
        }
        if ($result['only_in_begin_export'] !== [] || $result['only_in_end_export'] !== []) {
            $this->warn(sprintf('In one export only: %d at the start, %d at the end (listed in the JSON report).',
                count($result['only_in_begin_export']), count($result['only_in_end_export'])));
        }
        $this->line('Never traced, so never reported: '.implode('; ', $result['untracked_paths']).'.');

        $this->table(['total', 'count'], array_map(
            static fn (string $key, int $count): array => [$key, $count],
            array_keys($result['totals']), $result['totals'],
        ));
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
