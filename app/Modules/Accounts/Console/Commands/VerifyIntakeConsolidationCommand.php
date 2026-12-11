<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only proof that the consolidation moved everything and moved it intact.
 *
 * Run after `migrate --force` on production, before leaving maintenance mode.
 * Writes nothing — it only compares the old party-keyed view of the data with
 * the new classification-keyed one and reports any row that did not arrive.
 *
 * Non-zero exit means the deployment must not be released.
 */
final class VerifyIntakeConsolidationCommand extends Command
{
    protected $signature = 'classifications:verify-intake-consolidation {--json : machine-readable output}';

    protected $description = 'Read-only verification that every intake party relation now lives on its classification.';

    /** relation => [table, party column] */
    private const RELATIONS = [
        'senders' => ['intake_senders', 'party_id'],
        'supervisors' => ['intake_party_supervisors', 'intake_party_id'],
        'operators' => ['intake_operator_party', 'intake_party_id'],
        'relay_threads' => ['intake_relay_threads', 'party_id'],
        'submissions' => ['intake_submissions', 'party_id'],
        'activation_jobs' => ['intake_activation_jobs', 'intake_party_id'],
        'accounts' => ['starlink_accounts', 'intake_party_id'],
    ];

    /** @var list<string> */
    private array $failures = [];

    public function handle(): int
    {
        if (! DB::getSchemaBuilder()->hasTable('intake_parties')) {
            $this->info('intake_parties no longer exists — consolidation is complete.');

            return self::SUCCESS;
        }

        $report = [
            'parties' => $this->partyMapping(),
            'relations' => $this->relationParity(),
            'queues' => $this->queueParity(),
            'integrity' => $this->integrity(),
        ];
        $report['failures'] = $this->failures;
        $report['verified'] = $this->failures === [];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->render($report);
        }

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Every party must map to exactly one live classification. */
    private function partyMapping(): array
    {
        $total = IntakeParty::query()->count();
        $mapped = IntakeParty::query()->whereNotNull('classification_id')->count();
        $unmapped = $total - $mapped;

        if ($unmapped > 0) {
            $this->failures[] = "{$unmapped} intake party(ies) still have no classification";
        }

        $dangling = IntakeParty::query()
            ->whereNotNull('classification_id')
            ->whereNotIn('classification_id', Classification::query()->select('id'))
            ->count();
        if ($dangling > 0) {
            $this->failures[] = "{$dangling} party(ies) point at a classification that does not exist";
        }

        // One-to-one: no classification may serve two parties.
        $shared = IntakeParty::query()
            ->whereNotNull('classification_id')
            ->select('classification_id')
            ->groupBy('classification_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()->count();
        if ($shared > 0) {
            $this->failures[] = "{$shared} classification(s) are claimed by more than one party";
        }

        return [
            'intake_parties' => $total,
            'mapped' => $mapped,
            'unmapped' => $unmapped,
            'dangling' => $dangling,
            'classifications_shared_by_several_parties' => $shared,
            'classifications_total' => Classification::query()->count(),
        ];
    }

    /**
     * For each relation: rows still pointing at a party must also carry that
     * party's classification. A shortfall means rows were left behind.
     */
    private function relationParity(): array
    {
        $result = [];

        foreach (self::RELATIONS as $relation => [$table, $column]) {
            if (! DB::getSchemaBuilder()->hasTable($table)
                || ! DB::getSchemaBuilder()->hasColumn($table, 'classification_id')) {
                $result[$relation] = ['skipped' => true];

                continue;
            }

            $withParty = DB::table($table)->whereNotNull($column)->count();

            // Left behind: points at a mapped party but carries no
            // classification. Unambiguous damage — the consolidation missed it.
            $stranded = DB::table($table.' as r')
                ->join('intake_parties as p', 'p.id', '=', 'r.'.$column)
                ->whereNotNull('p.classification_id')
                ->whereNull('r.classification_id')
                ->count();
            if ($stranded > 0) {
                $this->failures[] = "{$relation}: {$stranded} row(s) point at a mapped party but have no classification";
            }

            // Reassigned: carries a different classification from its party's.
            // Reported, not failed — after the initial migration this should be
            // zero, but later it is how a deliberate administrative move looks.
            $reassigned = DB::table($table.' as r')
                ->join('intake_parties as p', 'p.id', '=', 'r.'.$column)
                ->whereNotNull('p.classification_id')
                ->whereNotNull('r.classification_id')
                ->whereColumn('r.classification_id', '!=', 'p.classification_id')
                ->count();

            $result[$relation] = [
                'rows_with_party' => $withParty,
                'rows_without_classification' => $stranded,
                'rows_reassigned_since_migration' => $reassigned,
            ];
        }

        return $result;
    }

    /**
     * The queue must be identical whether read through the party or through the
     * classification — same accounts, same order.
     */
    private function queueParity(): array
    {
        if (! DB::getSchemaBuilder()->hasTable('starlink_accounts')) {
            return ['skipped' => true];
        }

        $checked = 0;
        $mismatches = 0;

        foreach (IntakeParty::query()->whereNotNull('classification_id')->get(['id', 'classification_id']) as $party) {
            $viaParty = $this->queue('intake_party_id', (int) $party->id);
            $viaClassification = $this->queue('classification_id', (int) $party->classification_id);

            foreach ($viaParty as $deviceType => $ids) {
                $checked++;
                // Every account still in this party's queue must be reachable
                // through the classification, in the same relative order. A
                // superset is fine (another party could map here); a missing or
                // reordered account is not.
                $reachable = $viaClassification[$deviceType] ?? [];
                $projected = array_values(array_intersect($reachable, $ids));
                if ($projected !== $ids) {
                    $mismatches++;
                    $this->failures[] = "party #{$party->id}: {$deviceType} queue order differs when read through the classification";
                }
            }
        }

        return ['queues_checked' => $checked, 'queues_mismatched' => $mismatches];
    }

    /** Orphans, duplicate pivots and slot collisions. */
    private function integrity(): array
    {
        $collisions = DB::getSchemaBuilder()->hasTable('starlink_accounts')
            ? DB::table('starlink_accounts')
                ->whereNotNull('classification_id')->whereNotNull('allocation_order')
                ->select('classification_id', 'device_type', 'allocation_order')
                ->groupBy('classification_id', 'device_type', 'allocation_order')
                ->havingRaw('COUNT(*) > 1')->get()->count()
            : 0;
        if ($collisions > 0) {
            $this->failures[] = "{$collisions} (classification, device_type, allocation_order) collision(s)";
        }

        $duplicatePivots = 0;
        if (DB::getSchemaBuilder()->hasTable('intake_operator_party')
            && DB::getSchemaBuilder()->hasColumn('intake_operator_party', 'classification_id')) {
            $duplicatePivots = DB::table('intake_operator_party')
                ->whereNotNull('classification_id')
                ->select('intake_operator_id', 'classification_id')
                ->groupBy('intake_operator_id', 'classification_id')
                ->havingRaw('COUNT(*) > 1')->get()->count();
            if ($duplicatePivots > 0) {
                $this->failures[] = "{$duplicatePivots} duplicate operator/classification pivot(s)";
            }
        }

        $orphans = [];
        foreach (self::RELATIONS as $relation => [$table, $column]) {
            if (! DB::getSchemaBuilder()->hasTable($table) || ! DB::getSchemaBuilder()->hasColumn($table, $column)) {
                continue;
            }
            $count = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, DB::table('intake_parties')->select('id'))
                ->count();
            $orphans[$relation] = $count;
            if ($count > 0) {
                $this->failures[] = "{$relation}: {$count} row(s) reference a missing party";
            }
        }

        return [
            'allocation_slot_collisions' => $collisions,
            'duplicate_operator_pivots' => $duplicatePivots,
            'orphans' => $orphans,
        ];
    }

    /** @return array<string,list<int>> */
    private function queue(string $column, int $id): array
    {
        $queues = [];
        $rows = DB::table('starlink_accounts')
            ->where($column, $id)
            ->whereNotNull('allocation_order')
            ->orderBy('device_type')->orderBy('allocation_order')->orderBy('id')
            ->get(['id', 'device_type']);

        foreach ($rows as $row) {
            $queues[(string) $row->device_type][] = (int) $row->id;
        }

        return $queues;
    }

    /** @param array<string,mixed> $report */
    private function render(array $report): void
    {
        $this->info('Intake consolidation verification (read-only)');
        $this->newLine();

        foreach (['parties', 'integrity'] as $section) {
            $this->line("<comment>{$section}</comment>");
            foreach ($report[$section] as $key => $value) {
                $this->line(sprintf('  %-46s %s', $key, is_array($value) ? json_encode($value) : $value));
            }
            $this->newLine();
        }

        $this->line('<comment>relations</comment>');
        foreach ($report['relations'] as $relation => $data) {
            $this->line(sprintf('  %-24s %s', $relation, json_encode($data)));
        }
        $this->newLine();

        $this->line('<comment>queues</comment>');
        foreach ($report['queues'] as $key => $value) {
            $this->line(sprintf('  %-46s %s', $key, $value));
        }

        $this->newLine();
        if ($report['verified']) {
            $this->info('RESULT: every relation and every queue moved intact.');
        } else {
            $this->error('RESULT: verification FAILED — do not release this deployment.');
            foreach ($report['failures'] as $failure) {
                $this->line('  • '.$failure);
            }
        }
    }
}
