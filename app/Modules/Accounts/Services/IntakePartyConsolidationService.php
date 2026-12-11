<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Maps every intake party onto exactly one canonical classification, then
 * re-points the relations the party used to own.
 *
 * Two properties make this safe to run against production:
 *
 *  - **It refuses rather than guesses.** Every rule that could be ambiguous
 *    throws instead of picking a winner. Fuzzy name similarity is never used.
 *  - **It is idempotent.** Re-running assigns the same classification to the
 *    same party and never creates a second sender, supervisor, operator link or
 *    classification. Safe after a partial failure.
 *
 * Mapping rules, in order:
 *   1. the party already links to a live classification  → reuse it
 *   2. exactly one classification shares its normalised name → reuse that
 *   3. no classification matches                          → create one
 *   4. two parties normalise to the same name             → REFUSE
 *   5. two parties claim one classification               → REFUSE unless their
 *      operational relations can actually be combined (checked by the preflight)
 *   6. anything else ambiguous                            → REFUSE
 */
final class IntakePartyConsolidationService
{
    /** relation name => [table, party column], used by the verification pass. */
    private const RELATION_TABLES = [
        'senders' => ['intake_senders', 'party_id'],
        'supervisors' => ['intake_party_supervisors', 'intake_party_id'],
        'operators' => ['intake_operator_party', 'intake_party_id'],
        'relay_threads' => ['intake_relay_threads', 'party_id'],
        'submissions' => ['intake_submissions', 'party_id'],
        'activation_jobs' => ['intake_activation_jobs', 'intake_party_id'],
        'accounts' => ['starlink_accounts', 'intake_party_id'],
    ];

    /** @var array<int,int> party id => classification id, resolved this run */
    private array $mapping = [];

    /**
     * Resolves the party → classification mapping without writing anything but
     * newly created classifications.
     *
     * @return array{mapping:array<int,int>,created:int,reused:int}
     *
     * @throws RuntimeException when the mapping is not deterministic
     */
    public function resolveMapping(): array
    {
        $this->assertDeterministic();

        $created = 0;
        $reused = 0;

        foreach (IntakeParty::query()->orderBy('id')->get() as $party) {
            $existing = $this->existingTarget($party);
            if ($existing !== null) {
                $this->mapping[$party->id] = $existing;
                $reused++;

                continue;
            }

            // Rule 3 — carry the party's own identity across rather than
            // inventing one: same name, same active state, same creator.
            $classification = new Classification;
            $classification->forceFill([
                'name' => $party->name,
                'is_active' => (bool) $party->is_active,
                'created_by_user_id' => $party->added_by_user_id,
                'created_at' => $party->created_at,
                'updated_at' => $party->updated_at,
            ])->save();

            $this->mapping[$party->id] = $classification->id;
            $created++;
        }

        return ['mapping' => $this->mapping, 'created' => $created, 'reused' => $reused];
    }

    /**
     * Re-points every relation the party owned onto its classification.
     *
     * Only fills columns that are still null, so a re-run cannot overwrite a
     * value an administrator has since corrected by hand.
     *
     * @param  array<int,int>  $mapping
     * @return array<string,int> rows touched per relation
     */
    public function applyMapping(array $mapping): array
    {
        $touched = [];

        // Photograph what must survive, before anything moves. The verification
        // at the end compares against this inside the same transaction, so a
        // mismatch rolls the whole consolidation back rather than leaving a
        // half-moved queue behind.
        $before = $this->snapshotBefore($mapping);

        DB::transaction(function () use ($mapping, $before, &$touched): void {
            foreach ($mapping as $partyId => $classificationId) {
                // The party's own link, so the mapping is recorded on the row
                // itself and a re-run resolves through rule 1.
                DB::table('intake_parties')->where('id', $partyId)
                    ->whereNull('classification_id')
                    ->update(['classification_id' => $classificationId]);

                $touched['senders'] = ($touched['senders'] ?? 0) + $this->repoint(
                    'intake_senders', 'party_id', $partyId, $classificationId,
                );
                $touched['supervisors'] = ($touched['supervisors'] ?? 0) + $this->repoint(
                    'intake_party_supervisors', 'intake_party_id', $partyId, $classificationId,
                );
                $touched['operators'] = ($touched['operators'] ?? 0) + $this->repoint(
                    'intake_operator_party', 'intake_party_id', $partyId, $classificationId,
                );
                $touched['relay_threads'] = ($touched['relay_threads'] ?? 0) + $this->repoint(
                    'intake_relay_threads', 'party_id', $partyId, $classificationId,
                );
                $touched['submissions'] = ($touched['submissions'] ?? 0) + $this->repoint(
                    'intake_submissions', 'party_id', $partyId, $classificationId,
                );
                $touched['activation_jobs'] = ($touched['activation_jobs'] ?? 0) + $this->repoint(
                    'intake_activation_jobs', 'intake_party_id', $partyId, $classificationId,
                );
                $touched['accounts'] = ($touched['accounts'] ?? 0) + $this->repoint(
                    'starlink_accounts', 'intake_party_id', $partyId, $classificationId,
                );

                // The Telegram group the party routed to becomes the
                // classification's group — only if the classification has none,
                // so a merge never silently replaces one group with another.
                $groupId = DB::table('intake_parties')->where('id', $partyId)->value('group_id');
                if ($groupId !== null) {
                    $touched['groups'] = ($touched['groups'] ?? 0) + DB::table('classifications')
                        ->where('id', $classificationId)
                        ->whereNull('intake_group_id')
                        ->update(['intake_group_id' => $groupId]);
                }
            }

            // Still inside the transaction: throwing here rolls everything back.
            $this->verifyAgainst($before, $mapping);
        }, 3);

        return $touched;
    }

    /**
     * The state that must be identical after the move, captured per party.
     *
     * The allocation queue is the part that matters most: `allocation_order`
     * within a (bucket, device_type) is the sequence physical accounts are
     * handed out in, so the *ordered list of account ids* is recorded, not just
     * a count. A count would pass while the queue was silently reshuffled.
     *
     * @param  array<int,int>  $mapping
     * @return array<string,mixed>
     */
    private function snapshotBefore(array $mapping): array
    {
        $snapshot = ['queues' => [], 'counts' => []];

        foreach (array_keys($mapping) as $partyId) {
            $counts = [];
            foreach (self::RELATION_TABLES as $relation => [$table, $column]) {
                $counts[$relation] = $this->countBy($table, $column, $partyId);
            }
            $snapshot['counts'][$partyId] = $counts;
            $snapshot['queues'][$partyId] = $this->queueFor('intake_party_id', $partyId);
        }

        return $snapshot;
    }

    /**
     * Confirms every relation arrived and every queue kept its exact order.
     *
     * @param  array<string,mixed>  $before
     * @param  array<int,int>  $mapping
     *
     * @throws RuntimeException on any mismatch, which aborts the transaction
     */
    private function verifyAgainst(array $before, array $mapping): void
    {
        $problems = [];

        foreach ($mapping as $partyId => $classificationId) {
            // Nothing may be left behind: no row that points at this party may
            // still have a null classification.
            //
            // Deliberately *not* "must equal this party's classification" — an
            // administrator may have moved a sender to a different classification
            // since, and a re-run must preserve that correction rather than
            // report it as damage. A null is unambiguous damage; a different
            // non-null value is a decision someone made.
            foreach (array_keys($before['counts'][$partyId]) as $relation) {
                [$table, $column] = self::RELATION_TABLES[$relation];
                if (! DB::getSchemaBuilder()->hasColumn($table, 'classification_id')) {
                    continue;
                }
                $stranded = DB::table($table)
                    ->where($column, $partyId)
                    ->whereNull('classification_id')
                    ->count();
                if ($stranded > 0) {
                    $problems[] = "party #{$partyId}: {$relation} left {$stranded} row(s) with no classification";
                }
            }

            // Queue order, per device type, compared id-for-id in sequence.
            //
            // Read back through the party rather than the classification, so the
            // comparison is against the same set of accounts that was
            // photographed. That is what proves allocation_order was untouched;
            // membership of the classification is proved by the null check above.
            $after = $this->queueFor('intake_party_id', $partyId);
            foreach ($before['queues'][$partyId] as $deviceType => $expectedIds) {
                $actualIds = $after[$deviceType] ?? [];
                if ($actualIds !== $expectedIds) {
                    $problems[] = "party #{$partyId}: {$deviceType} allocation queue changed order or membership";
                }
            }
        }

        // No two accounts may share a slot in the new bucket.
        $collisions = DB::table('starlink_accounts')
            ->whereNotNull('classification_id')
            ->whereNotNull('allocation_order')
            ->select('classification_id', 'device_type', 'allocation_order')
            ->groupBy('classification_id', 'device_type', 'allocation_order')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        if ($collisions->isNotEmpty()) {
            $problems[] = $collisions->count().' (classification, device_type, allocation_order) collision(s)';
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "consolidation verification failed, rolling back:\n  - ".implode("\n  - ", $problems)
            );
        }
    }

    /**
     * Ordered account ids per device type for one bucket.
     *
     * @return array<string,list<int>>
     */
    private function queueFor(string $column, int $id): array
    {
        if (! DB::getSchemaBuilder()->hasTable('starlink_accounts')) {
            return [];
        }

        $queues = [];
        $rows = DB::table('starlink_accounts')
            ->where($column, $id)
            ->whereNotNull('allocation_order')
            ->orderBy('device_type')
            ->orderBy('allocation_order')
            ->orderBy('id')
            ->get(['id', 'device_type', 'allocation_order']);

        foreach ($rows as $row) {
            $queues[(string) $row->device_type][] = (int) $row->id;
        }

        return $queues;
    }

    private function countBy(string $table, string $column, int $id): int
    {
        if (! DB::getSchemaBuilder()->hasTable($table) || ! DB::getSchemaBuilder()->hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)->where($column, $id)->count();
    }

    /**
     * Everything that would make the merge a guess rather than a mapping.
     *
     * @throws RuntimeException
     */
    public function assertDeterministic(): void
    {
        $problems = [];

        // Rule 4 — duplicate normalised names among unlinked parties.
        $byName = [];
        foreach (IntakeParty::query()->whereNull('classification_id')->get(['id', 'name']) as $party) {
            $byName[$this->normalized((string) $party->name)][] = $party->id;
        }
        foreach ($byName as $ids) {
            if (count($ids) > 1) {
                $problems[] = 'intake parties #'.implode(', #', $ids).' normalise to the same name';
            }
        }

        // Rule 5 — several parties claiming one classification.
        $shared = IntakeParty::query()
            ->whereNotNull('classification_id')
            ->select('classification_id', DB::raw('COUNT(*) as c'))
            ->groupBy('classification_id')->havingRaw('COUNT(*) > 1')
            ->pluck('c', 'classification_id')->all();
        foreach ($shared as $classificationId => $count) {
            $problems[] = "classification #{$classificationId} is claimed by {$count} parties";
        }

        // Rule 6 — a name matching more than one classification.
        foreach (IntakeParty::query()->whereNull('classification_id')->get(['id', 'name']) as $party) {
            $matches = Classification::query()
                ->where('name_normalized', $this->normalized((string) $party->name))->count();
            if ($matches > 1) {
                $problems[] = "intake party #{$party->id} matches {$matches} classifications by name";
            }
        }

        // A dangling link cannot be trusted as rule 1.
        $dangling = IntakeParty::query()->whereNotNull('classification_id')
            ->whereNotIn('classification_id', Classification::query()->select('id'))->count();
        if ($dangling > 0) {
            $problems[] = "{$dangling} party(ies) link to a classification that no longer exists";
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "intake party consolidation is not deterministic:\n  - ".implode("\n  - ", $problems)
            );
        }
    }

    private function existingTarget(IntakeParty $party): ?int
    {
        if ($party->classification_id !== null
            && Classification::query()->whereKey($party->classification_id)->exists()) {
            return (int) $party->classification_id;
        }

        $matches = Classification::query()
            ->where('name_normalized', $this->normalized((string) $party->name))
            ->pluck('id')->all();

        return count($matches) === 1 ? (int) $matches[0] : null;
    }

    /**
     * Sets `classification_id` on rows that still point at the party and have no
     * classification yet. The `whereNull` is what makes a re-run a no-op.
     */
    private function repoint(string $table, string $partyColumn, int $partyId, int $classificationId): int
    {
        if (! DB::getSchemaBuilder()->hasTable($table)
            || ! DB::getSchemaBuilder()->hasColumn($table, 'classification_id')
            || ! DB::getSchemaBuilder()->hasColumn($table, $partyColumn)) {
            return 0;
        }

        return DB::table($table)
            ->where($partyColumn, $partyId)
            ->whereNull('classification_id')
            ->update(['classification_id' => $classificationId]);
    }

    private function normalized(string $name): string
    {
        return NormalizedName::from($name)?->normalized ?? '';
    }
}
