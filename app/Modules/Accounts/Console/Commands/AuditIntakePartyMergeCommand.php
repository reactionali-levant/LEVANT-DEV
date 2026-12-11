<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only preflight for merging intake parties into classifications.
 *
 * Writes nothing, ever. Its job is to answer one question before any migration
 * runs: can every intake party be mapped to exactly one classification without
 * guessing? If it cannot, this command says so and exits non-zero, and the data
 * migration must not be attempted.
 *
 * Run it on production before the hotfix, and again after, as verification.
 */
final class AuditIntakePartyMergeCommand extends Command
{
    protected $signature = 'classifications:audit-intake-party-merge {--json : machine-readable output}';

    protected $description = 'Read-only report on whether intake parties can be merged into classifications deterministically.';

    /** Rows that make the merge ambiguous. Any of these blocks the migration. */
    private array $blockers = [];

    private array $warnings = [];

    public function handle(): int
    {
        if (! $this->tablesExist()) {
            $this->error('intake_parties or classifications table is missing — nothing to audit.');

            return self::FAILURE;
        }

        $report = [
            'totals' => $this->totals(),
            'links' => $this->linkAnalysis(),
            'relationships' => $this->relationshipCounts(),
            'plan' => $this->mappingPlan(),
            'inventory' => $this->inventoryRisks(),
        ];

        $report['blockers'] = $this->blockers;
        $report['warnings'] = $this->warnings;
        $report['safe_to_merge'] = $this->blockers === [];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->render($report);
        }

        return $this->blockers === [] ? self::SUCCESS : self::FAILURE;
    }

    private function tablesExist(): bool
    {
        return DB::getSchemaBuilder()->hasTable('intake_parties')
            && DB::getSchemaBuilder()->hasTable('classifications');
    }

    /** @return array<string,int> */
    private function totals(): array
    {
        return [
            'classifications_total' => Classification::query()->count(),
            'classifications_active' => Classification::query()->where('is_active', true)->count(),
            'classifications_inactive' => Classification::query()->where('is_active', false)->count(),
            'intake_parties_total' => IntakeParty::query()->count(),
            'intake_parties_active' => IntakeParty::query()->where('is_active', true)->count(),
            'intake_parties_inactive' => IntakeParty::query()->where('is_active', false)->count(),
        ];
    }

    /** @return array<string,mixed> */
    private function linkAnalysis(): array
    {
        $linked = IntakeParty::query()->whereNotNull('classification_id')->count();

        // A party pointing at a classification row that no longer exists cannot
        // be trusted as an explicit link.
        $danglingLinks = IntakeParty::query()
            ->whereNotNull('classification_id')
            ->whereNotIn('classification_id', Classification::query()->select('id'))
            ->count();
        if ($danglingLinks > 0) {
            $this->blockers[] = "{$danglingLinks} intake party(ies) point at a classification_id that does not exist";
        }

        // Two parties claiming the same classification is only safe if their
        // operational configuration can actually be combined.
        $sharedClassifications = IntakeParty::query()
            ->whereNotNull('classification_id')
            ->select('classification_id', DB::raw('COUNT(*) as party_count'))
            ->groupBy('classification_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('party_count', 'classification_id')
            ->all();
        foreach ($sharedClassifications as $classificationId => $count) {
            $this->blockers[] = "classification #{$classificationId} is claimed by {$count} intake parties — merging would combine separate routing configurations";
        }

        // Duplicate names among unlinked parties make rule 2 non-deterministic.
        $unlinked = IntakeParty::query()->whereNull('classification_id')->get(['id', 'name']);
        $byNormalized = [];
        foreach ($unlinked as $party) {
            $byNormalized[$this->normalized((string) $party->name)][] = $party->id;
        }
        $duplicateNames = array_filter($byNormalized, fn (array $ids): bool => count($ids) > 1);
        foreach ($duplicateNames as $ids) {
            $this->blockers[] = 'intake parties #'.implode(', #', $ids).' normalise to the same name — cannot decide which classification they become';
        }

        // How many unlinked parties match an existing classification by name.
        $exactMatches = 0;
        $ambiguousMatches = 0;
        $noMatch = 0;
        foreach ($unlinked as $party) {
            $normalized = $this->normalized((string) $party->name);
            $matches = Classification::query()->where('name_normalized', $normalized)->count();
            if ($matches === 1) {
                $exactMatches++;
            } elseif ($matches > 1) {
                $ambiguousMatches++;
                $this->blockers[] = "intake party #{$party->id} matches {$matches} classifications by normalised name";
            } else {
                $noMatch++;
            }
        }

        return [
            'parties_with_explicit_link' => $linked,
            'parties_with_dangling_link' => $danglingLinks,
            'classifications_claimed_by_multiple_parties' => count($sharedClassifications),
            'unlinked_parties' => $unlinked->count(),
            'unlinked_matching_one_classification_by_name' => $exactMatches,
            'unlinked_matching_several_classifications' => $ambiguousMatches,
            'unlinked_with_no_classification_match' => $noMatch,
            'duplicate_normalised_party_names' => count($duplicateNames),
        ];
    }

    /**
     * What each party owns operationally. These are the rows a merge has to
     * carry across, and the reason a bad merge would lose history.
     *
     * @return array<string,mixed>
     */
    private function relationshipCounts(): array
    {
        $rows = [];
        $totals = ['groups' => 0, 'senders' => 0, 'supervisors' => 0, 'operators' => 0, 'submissions' => 0, 'jobs' => 0, 'accounts' => 0];

        foreach (IntakeParty::query()->orderBy('id')->get() as $party) {
            $counts = [
                'party_id' => $party->id,
                // The name is business data the operator typed, not a secret.
                'name' => (string) $party->name,
                'active' => (bool) $party->is_active,
                'classification_id' => $party->classification_id,
                'group_id' => $party->group_id,
                'senders' => $this->countIn('intake_senders', 'party_id', $party->id),
                'supervisors' => $this->countIn('intake_party_supervisors', 'intake_party_id', $party->id),
                'operators' => $this->countIn('intake_operator_party', 'intake_party_id', $party->id),
                'submissions' => $this->countIn('intake_submissions', 'party_id', $party->id),
                'activation_jobs' => $this->countIn('intake_activation_jobs', 'intake_party_id', $party->id),
                'accounts' => $this->countIn('starlink_accounts', 'intake_party_id', $party->id),
                'relay_threads' => $this->countIn('intake_relay_threads', 'party_id', $party->id),
            ];

            $totals['groups'] += $party->group_id !== null ? 1 : 0;
            $totals['senders'] += $counts['senders'];
            $totals['supervisors'] += $counts['supervisors'];
            $totals['operators'] += $counts['operators'];
            $totals['submissions'] += $counts['submissions'];
            $totals['jobs'] += $counts['activation_jobs'];
            $totals['accounts'] += $counts['accounts'];

            $rows[] = $counts;
        }

        // Orphans: rows pointing at a party that no longer exists.
        $orphans = [
            'senders' => $this->countOrphans('intake_senders', 'party_id'),
            'submissions' => $this->countOrphans('intake_submissions', 'party_id'),
            'activation_jobs' => $this->countOrphans('intake_activation_jobs', 'intake_party_id'),
            'accounts' => $this->countOrphans('starlink_accounts', 'intake_party_id'),
        ];
        foreach ($orphans as $table => $count) {
            if ($count > 0) {
                $this->warnings[] = "{$count} row(s) in {$table} reference a missing intake party";
            }
        }

        return ['per_party' => $rows, 'totals' => $totals, 'orphans' => $orphans];
    }

    /**
     * The mapping each party would receive, by the documented rules, without
     * applying anything.
     *
     * @return array<string,mixed>
     */
    private function mappingPlan(): array
    {
        $plan = ['reuse_explicit_link' => 0, 'reuse_name_match' => 0, 'create_new' => 0, 'blocked' => 0, 'rows' => []];

        foreach (IntakeParty::query()->orderBy('id')->get() as $party) {
            $normalized = $this->normalized((string) $party->name);

            if ($party->classification_id !== null
                && Classification::query()->whereKey($party->classification_id)->exists()) {
                $plan['reuse_explicit_link']++;
                $plan['rows'][] = ['party_id' => $party->id, 'action' => 'reuse', 'classification_id' => $party->classification_id, 'rule' => 1];

                continue;
            }

            $matches = Classification::query()->where('name_normalized', $normalized)->pluck('id')->all();
            if (count($matches) === 1) {
                $plan['reuse_name_match']++;
                $plan['rows'][] = ['party_id' => $party->id, 'action' => 'reuse', 'classification_id' => $matches[0], 'rule' => 2];

                continue;
            }
            if (count($matches) > 1) {
                $plan['blocked']++;
                $plan['rows'][] = ['party_id' => $party->id, 'action' => 'BLOCKED', 'classification_id' => null, 'rule' => 6];

                continue;
            }

            $plan['create_new']++;
            $plan['rows'][] = ['party_id' => $party->id, 'action' => 'create', 'classification_id' => null, 'rule' => 3];
        }

        return $plan;
    }

    /**
     * The two ways consolidation can damage inventory, which no name-matching
     * check would catch.
     *
     * 1. `starlink_accounts` carries BOTH `intake_party_id` (the allocation
     *    bucket the importer filled) and `classification_id` (the operational
     *    hierarchy). Where the party's classification and the account's own
     *    classification disagree, collapsing the two columns has to pick a
     *    winner — and picking wrong sends physical hardware to the wrong branch.
     *
     * 2. `UNIQUE (intake_party_id, device_type, allocation_order)` is the FIFO
     *    queue. Two parties merging into one classification collide on it: both
     *    hold order #1 for `standard`. That is a constraint violation at best,
     *    and a silently reshuffled hand-out queue at worst.
     *
     * @return array<string,mixed>
     */
    private function inventoryRisks(): array
    {
        if (! DB::getSchemaBuilder()->hasTable('starlink_accounts')) {
            return ['checked' => false];
        }

        // (1) ownership disagreement
        $disagreements = DB::table('starlink_accounts as a')
            ->join('intake_parties as p', 'p.id', '=', 'a.intake_party_id')
            ->whereNotNull('a.classification_id')
            ->whereNotNull('p.classification_id')
            ->whereColumn('a.classification_id', '!=', 'p.classification_id')
            ->count();
        if ($disagreements > 0) {
            $this->blockers[] = "{$disagreements} account(s) have a classification that disagrees with their intake party's classification — consolidation would have to overwrite one of them";
        }

        // (2) allocation_order collisions after the planned merge
        $collisions = 0;
        $targets = [];
        foreach ($this->plannedTargets() as $partyId => $target) {
            $targets[$target][] = $partyId;
        }
        foreach ($targets as $target => $partyIds) {
            if (count($partyIds) < 2) {
                continue;
            }
            $clash = DB::table('starlink_accounts')
                ->whereIn('intake_party_id', $partyIds)
                ->whereNotNull('allocation_order')
                ->select('device_type', 'allocation_order')
                ->groupBy('device_type', 'allocation_order')
                ->havingRaw('COUNT(*) > 1')
                ->get()
                ->count();
            if ($clash > 0) {
                $collisions += $clash;
                $this->blockers[] = 'merging parties #'.implode(', #', $partyIds)." would collide on {$clash} (device_type, allocation_order) pair(s) — the inventory FIFO queue is unique per bucket";
            }
        }

        return [
            'checked' => true,
            'accounts_with_conflicting_classification' => $disagreements,
            'allocation_order_collisions' => $collisions,
            'accounts_with_party_but_no_classification' => DB::table('starlink_accounts')
                ->whereNotNull('intake_party_id')->whereNull('classification_id')->count(),
            'accounts_with_classification_but_no_party' => DB::table('starlink_accounts')
                ->whereNull('intake_party_id')->whereNotNull('classification_id')->count(),
        ];
    }

    /**
     * party id => the classification id it would map to, for parties whose
     * target is already known. Parties that would create a new classification
     * get a synthetic key, since they cannot collide with anything existing.
     *
     * @return array<int,string>
     */
    private function plannedTargets(): array
    {
        $targets = [];
        foreach (IntakeParty::query()->orderBy('id')->get() as $party) {
            if ($party->classification_id !== null
                && Classification::query()->whereKey($party->classification_id)->exists()) {
                $targets[$party->id] = 'existing:'.$party->classification_id;

                continue;
            }
            $matches = Classification::query()
                ->where('name_normalized', $this->normalized((string) $party->name))
                ->pluck('id')->all();
            $targets[$party->id] = count($matches) === 1
                ? 'existing:'.$matches[0]
                : 'new:'.$party->id;
        }

        return $targets;
    }

    private function countIn(string $table, string $column, int $id): int
    {
        if (! DB::getSchemaBuilder()->hasTable($table) || ! DB::getSchemaBuilder()->hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)->where($column, $id)->count();
    }

    private function countOrphans(string $table, string $column): int
    {
        if (! DB::getSchemaBuilder()->hasTable($table) || ! DB::getSchemaBuilder()->hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)
            ->whereNotNull($column)
            ->whereNotIn($column, DB::table('intake_parties')->select('id'))
            ->count();
    }

    /** @param array<string,mixed> $report */
    private function render(array $report): void
    {
        $this->info('Intake party → classification merge preflight (read-only)');
        $this->newLine();

        $this->line('<comment>Totals</comment>');
        foreach ($report['totals'] as $key => $value) {
            $this->line(sprintf('  %-42s %d', $key, $value));
        }

        $this->newLine();
        $this->line('<comment>Link analysis</comment>');
        foreach ($report['links'] as $key => $value) {
            $this->line(sprintf('  %-42s %s', $key, is_array($value) ? count($value) : $value));
        }

        $this->newLine();
        $this->line('<comment>What each party owns</comment>');
        if ($report['relationships']['per_party'] === []) {
            $this->line('  (no intake parties)');
        } else {
            $this->table(
                ['id', 'name', 'active', 'class_id', 'group', 'senders', 'sup', 'ops', 'subs', 'jobs', 'accounts', 'relay'],
                array_map(fn (array $r): array => [
                    $r['party_id'], mb_strimwidth($r['name'], 0, 28, '…'), $r['active'] ? 'yes' : 'no',
                    $r['classification_id'] ?? '—', $r['group_id'] ?? '—',
                    $r['senders'], $r['supervisors'], $r['operators'],
                    $r['submissions'], $r['activation_jobs'], $r['accounts'], $r['relay_threads'],
                ], $report['relationships']['per_party']),
            );
        }

        $this->newLine();
        $this->line('<comment>Inventory risk</comment>');
        if (($report['inventory']['checked'] ?? false) === false) {
            $this->line('  (starlink_accounts not present)');
        } else {
            foreach ($report['inventory'] as $key => $value) {
                if ($key === 'checked') {
                    continue;
                }
                $this->line(sprintf('  %-42s %s', $key, $value));
            }
        }

        $this->newLine();
        $this->line('<comment>Mapping plan</comment>');
        $this->line(sprintf('  reuse existing link (rule 1)      %d', $report['plan']['reuse_explicit_link']));
        $this->line(sprintf('  reuse name match    (rule 2)      %d', $report['plan']['reuse_name_match']));
        $this->line(sprintf('  create new          (rule 3)      %d', $report['plan']['create_new']));
        $this->line(sprintf('  blocked             (rule 6)      %d', $report['plan']['blocked']));

        if ($report['warnings'] !== []) {
            $this->newLine();
            $this->line('<comment>Warnings</comment>');
            foreach ($report['warnings'] as $warning) {
                $this->warn('  '.$warning);
            }
        }

        $this->newLine();
        if ($report['safe_to_merge']) {
            $this->info('RESULT: mapping is deterministic — safe to run the data migration.');
        } else {
            $this->error('RESULT: merge is NOT deterministic. Do not run the data migration.');
            foreach ($report['blockers'] as $blocker) {
                $this->line('  • '.$blocker);
            }
        }
    }

    /**
     * The same normalisation the master-data models apply on write, so a name
     * comparison here means what a uniqueness check would mean.
     *
     * An unnormalisable name yields '', which matches no classification and so
     * routes the party to rule 3 (create) rather than to a wrong reuse.
     */
    private function normalized(string $name): string
    {
        return NormalizedName::from($name)?->normalized ?? '';
    }
}
