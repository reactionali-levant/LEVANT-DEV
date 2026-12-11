<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\Classification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Empty the account estate, keeping exactly the classifications named.
 *
 * ## Why this exists
 *
 * The estate carries years of accounts and hierarchy nobody can repair row by
 * row. The owner's plan is to delete the accounts, keep the three
 * classifications actually in use with everything beneath them, and rebuild
 * from the authoritative workbook through Smart Import.
 *
 * ## What it must never destroy
 *
 * **Provider billing history.** The supplier was really paid and those records
 * are the company's financial history. They survive by design rather than by
 * care here: `provider_billing_entries.starlink_account_id` is
 * `nullOnDelete()`, so deleting an account releases the live link and leaves
 * the row — `acc_snapshot`, the amount, the evidence and the invoice batches
 * are all historical facts that never referenced the account row to begin
 * with. This service simply does not touch those tables.
 *
 * Also untouched: users, roles, permissions, Telegram configuration, and every
 * intake record whose foreign keys are nullable — those become history with a
 * null current link rather than being deleted.
 *
 * ## Delete order is derived, not guessed
 *
 * Every foreign key pointing at the four tables was read before this was
 * written, and each one falls into exactly one of three cases:
 *
 *   - `cascadeOnDelete` / `nullOnDelete` — the database handles it, and this
 *     service must NOT pre-empt it. `billing_account_reservations` cascade;
 *     provider billing entries and the intake hierarchy snapshots go null.
 *   - `restrictOnDelete` on a NULLABLE column — the link is released by setting
 *     it null, which keeps the history. `intake_activation_jobs`,
 *     `intake_conversations`, `intake_senders`,
 *     `intake_identity_provisionings`.
 *   - `restrictOnDelete` on a NOT NULL column — the row cannot exist without
 *     its parent, so it is deleted. `activation_data_entry_tasks` (work items
 *     for accounts that are going away), `entities`, `distribution_places` and
 *     `entity_distribution_place_assignments`.
 *
 * Foreign key checks are never disabled. If an FK is violated the transaction
 * rolls back and the estate is untouched — which is the point: a reset that
 * half-succeeded would be worse than one that refused.
 */
final class AccountEstateCleanResetService
{
    /**
     * Exactly three, and that is a safety rule rather than a business one.
     *
     * The destructive half of this command is "delete every classification you
     * did NOT name". A typo that drops one id from the list silently widens the
     * deletion, and there is no undo. Requiring the count the owner stated
     * turns that typo into a refusal.
     */
    public const REQUIRED_KEEP_COUNT = 3;

    /**
     * What the reset would do, touching nothing.
     *
     * @param  list<int>  $keepClassificationIds
     * @return array<string,mixed>
     */
    public function plan(array $keepClassificationIds): array
    {
        $keep = $this->validatedKeepIds($keepClassificationIds);
        $shape = $this->shape($keep);
        $reanchors = $this->resolveReanchorTargets(
            $shape['reanchor_place_ids'],
            $shape['keep_entity_ids'],
        );

        return [
            'accounts_to_delete' => DB::table('starlink_accounts')->count(),

            'classifications_to_keep' => Classification::query()
                ->whereIn('id', $keep)->orderBy('id')->pluck('name', 'id')->all(),
            'classifications_to_delete' => Classification::query()
                ->whereIn('id', $shape['drop_classification_ids'])->orderBy('id')->pluck('name', 'id')->all(),

            'entities_to_keep' => count($shape['keep_entity_ids']),
            'entities_to_delete' => count($shape['drop_entity_ids']),

            'places_to_keep' => count($shape['surviving_place_ids']),
            'places_to_delete' => count($shape['drop_place_ids']),

            /*
             * A Place kept for an assignment while its ORIGIN Entity is being
             * deleted. Reported because it is the one thing this command
             * CHANGES rather than deletes, and an operator reading a dry run
             * should see it before it happens — see `shape()`.
             *
             * Resolved here, not merely counted: `resolveReanchorTargets()` is
             * where a Place with no usable target REFUSES, so a dry run that
             * prints a preview is a dry run whose execute cannot fail that way.
             * The alternative is a plan that reads fine and an execute that
             * stops halfway through the operator's one destructive run.
             */
            'places_to_reanchor' => count($reanchors),
            'reanchor_places' => $reanchors,

            'place_assignments_to_delete' => $this->doomedAssignmentQuery(
                $shape['drop_entity_ids'],
                $shape['drop_place_ids'],
            )->count(),

            // Deleted because the column cannot be null — these are work items
            // for accounts that are going away.
            'data_entry_tasks_to_delete' => DB::table('activation_data_entry_tasks')->count(),

            // Released, not deleted. The job history survives with a null link.
            'activation_jobs_to_unlink' => DB::table('intake_activation_jobs')
                ->whereNotNull('starlink_account_id')->count(),

            // Untouched, and reported so the operator can see it is untouched.
            'provider_billing_entries_preserved' => DB::table('provider_billing_entries')->count(),
            'invoice_batches_preserved' => DB::table('provider_billing_invoice_batches')->count(),
            'users_preserved' => DB::table('users')->count(),
        ];
    }

    /**
     * Do it. One transaction; any failure leaves the estate as it was.
     *
     * @param  list<int>  $keepClassificationIds
     * @return array<string,mixed> the plan that was carried out
     */
    public function execute(array $keepClassificationIds): array
    {
        $plan = $this->plan($keepClassificationIds);
        $keep = $this->validatedKeepIds($keepClassificationIds);

        DB::transaction(function () use ($keep): void {
            $this->deleteAllAccounts();
            $this->deleteHierarchyOutside($keep);
        });

        return $plan;
    }

    /**
     * Every account goes. The order releases the two restricting links first.
     */
    private function deleteAllAccounts(): void
    {
        /*
         * `activation_data_entry_tasks.starlink_account_id` is NOT NULL and
         * restricts. A data-entry work item for an account that no longer
         * exists is not history anybody can act on, so the rows go.
         */
        DB::table('activation_data_entry_tasks')->delete();

        /*
         * `intake_activation_jobs.starlink_account_id` restricts too, but it is
         * NULLABLE — so the link is released and the job survives. That matters:
         * an activation job records that somebody requested a device and what
         * happened, which stays true after the account row is gone.
         */
        DB::table('intake_activation_jobs')
            ->whereNotNull('starlink_account_id')
            ->update(['starlink_account_id' => null]);

        /*
         * Now the accounts themselves. The database does the rest:
         * `billing_account_reservations` cascade, and
         * `provider_billing_entries.starlink_account_id` goes null — which is
         * exactly how the financial history is meant to outlive the account.
         */
        DB::table('starlink_accounts')->delete();
    }

    /**
     * Who survives, decided from the real relationship model.
     *
     * ## `distribution_places.entity_id` is ORIGIN, not ownership
     *
     * A Place records the Entity it was CREATED under. The Entities it may
     * actually serve live in `entity_distribution_place_assignments`, and one
     * depot legitimately serves many branches — `EntityPlaceAssignmentService`
     * lets a GLOBAL manager link across Classifications (`! $global` guards the
     * cross-classification refusal), so a Place created under one branch can be
     * in daily use by another.
     *
     * This method exists because the first version of this command read the
     * origin column as though it meant ownership. A Place created under a
     * classification being deleted, but assigned to an Entity inside one of the
     * three being KEPT, was deleted along with that assignment — silently
     * removing a branch the owner explicitly asked to preserve, with no undo.
     *
     * So a Place survives if EITHER end of the real model keeps it:
     *
     *  - its origin Entity is kept, or
     *  - any assignment row ties it to a kept Entity.
     *
     * The assignment is counted whether or not it is active. An inactive row is
     * retired history that still belongs to a kept branch, and the foreign key
     * restricts, so deleting the Place would force deleting that history too.
     *
     * `plan()` and `deleteHierarchyOutside()` both read this, so the dry run
     * cannot describe a different estate from the one the execute produces —
     * structurally, rather than by two definitions kept in step by hand.
     *
     * @param  list<int>  $keepClassificationIds
     * @return array{
     *     drop_classification_ids: list<int>,
     *     keep_entity_ids: list<int>,
     *     drop_entity_ids: list<int>,
     *     surviving_place_ids: list<int>,
     *     drop_place_ids: list<int>,
     *     reanchor_place_ids: list<int>,
     * }
     */
    private function shape(array $keepClassificationIds): array
    {
        $dropClassificationIds = Classification::query()
            ->whereNotIn('id', $keepClassificationIds)->pluck('id')->all();

        $keepEntityIds = $this->entityIdsOf($keepClassificationIds);
        $dropEntityIds = $this->entityIdsOf($dropClassificationIds);

        $originKept = $keepEntityIds === []
            ? []
            : DB::table('distribution_places')->whereIn('entity_id', $keepEntityIds)->pluck('id')->all();

        $assignedToKept = $keepEntityIds === []
            ? []
            : DB::table('entity_distribution_place_assignments')
                ->whereIn('entity_id', $keepEntityIds)
                ->pluck('distribution_place_id')->all();

        $surviving = array_values(array_unique(array_map('intval', [...$originKept, ...$assignedToKept])));

        $originDropped = $dropEntityIds === []
            ? []
            : DB::table('distribution_places')->whereIn('entity_id', $dropEntityIds)->pluck('id')->all();
        $originDropped = array_map('intval', $originDropped);

        // Origin is dying. Kept only by an assignment, so its origin pointer
        // has to move before that Entity goes — the column is NOT NULL and
        // restricts, so it cannot simply be released.
        $reanchor = array_values(array_intersect($originDropped, $surviving));

        // Everything whose origin is dying and which nothing kept holds.
        $drop = array_values(array_diff($originDropped, $surviving));

        sort($surviving);
        sort($reanchor);
        sort($drop);

        return [
            'drop_classification_ids' => array_map('intval', $dropClassificationIds),
            'keep_entity_ids' => array_map('intval', $keepEntityIds),
            'drop_entity_ids' => array_map('intval', $dropEntityIds),
            'surviving_place_ids' => $surviving,
            'drop_place_ids' => $drop,
            'reanchor_place_ids' => $reanchor,
        ];
    }

    /** @param  list<int>  $keepClassificationIds */
    private function deleteHierarchyOutside(array $keepClassificationIds): void
    {
        $shape = $this->shape($keepClassificationIds);

        $dropClassificationIds = $shape['drop_classification_ids'];
        $dropEntityIds = $shape['drop_entity_ids'];
        $dropPlaceIds = $shape['drop_place_ids'];

        if ($dropClassificationIds === []) {
            return;
        }

        /*
         * Move surviving Places off their dying origin FIRST.
         *
         * Before any delete, because `distribution_places.entity_id` is NOT
         * NULL and `restrictOnDelete()`: the Entity cannot go while a Place
         * still points at it, and the Place is one we are keeping.
         */
        $this->reanchorOrphanedOrigins($shape['reanchor_place_ids'], $shape['keep_entity_ids']);

        /*
         * Release every nullable link first.
         *
         * These all restrict, so the delete below would fail; and all of them
         * are history — a conversation that once selected a branch, a sender's
         * entity grant, a pending invitation's target. Nulling keeps the row.
         */
        $this->releaseNullable('intake_conversations', 'selected_distribution_place_id', $dropPlaceIds);
        $this->releaseNullable('intake_conversations', 'selected_entity_id', $dropEntityIds);
        /*
         * A conversation narrowed to a dying Classification is released AND
         * ended. Released alone, its null would read as "no Classification
         * chosen" and offer every branch the Operator still holds — the
         * request they started for one Classification finished in another.
         */
        DB::table('intake_conversations')
            ->whereIn('selected_classification_id', $dropClassificationIds)
            ->update(['selected_classification_id' => null, 'expires_at' => now()]);
        $this->releaseNullable('intake_senders', 'entity_id', $dropEntityIds);
        $this->releaseNullable('intake_identity_provisionings', 'entity_id', $dropEntityIds);
        $this->releaseNullable('intake_identity_provisionings', 'classification_id', $dropClassificationIds);

        /*
         * Then the structure itself, child before parent.
         *
         * `entity_distribution_place_assignments` restricts on BOTH sides, so
         * it must go before either. A relationship to a branch that no longer
         * exists is not a relationship — but a relationship whose BOTH ends
         * survive is one the owner asked to keep, and it stays.
         */
        if ($dropEntityIds !== [] || $dropPlaceIds !== []) {
            $this->doomedAssignmentQuery($dropEntityIds, $dropPlaceIds)->delete();
        }
        if ($dropPlaceIds !== []) {
            DB::table('distribution_places')->whereIn('id', $dropPlaceIds)->delete();
        }
        if ($dropEntityIds !== []) {
            DB::table('entities')->whereIn('id', $dropEntityIds)->delete();
        }

        /*
         * Finally the classifications. `user_scope_grants` cascade — a grant
         * into a branch that no longer exists authorises nothing, and leaving
         * it would be the one direction that widens permissions.
         */
        DB::table('classifications')->whereIn('id', $dropClassificationIds)->delete();
    }

    /** @param  list<int>  $parentIds */
    private function releaseNullable(string $table, string $column, array $parentIds): void
    {
        if ($parentIds === []) {
            return;
        }

        DB::table($table)->whereIn($column, $parentIds)->update([$column => null]);
    }

    /**
     * Assignments that cannot survive, because an END of them is being deleted.
     *
     * Both sides are checked because the table restricts on both: an assignment
     * survives only if BOTH ends survive. The places are the ones actually
     * being DELETED (`shape()['drop_place_ids']`), never "every place whose
     * origin Entity is dying" — that older reading took kept-Entity
     * relationships down with a Place the kept branch was still using.
     *
     * @param  list<int>  $dropEntityIds
     * @param  list<int>  $dropPlaceIds
     */
    private function doomedAssignmentQuery(array $dropEntityIds, array $dropPlaceIds): Builder
    {
        return DB::table('entity_distribution_place_assignments')
            ->where(function ($q) use ($dropEntityIds, $dropPlaceIds): void {
                $q->whereIn('entity_id', $dropEntityIds ?: [0]);
                if ($dropPlaceIds !== []) {
                    $q->orWhereIn('distribution_place_id', $dropPlaceIds);
                }
            });
    }

    /**
     * Point a surviving Place at a kept Entity, because its origin is dying.
     *
     * The SAME row: same id, same `public_code`, same assignments. Nothing is
     * cloned and no new code is minted — the Place the branch uses every day
     * has to still be the Place their history refers to.
     *
     * The target is the LOWEST kept Entity id already assigned to the Place.
     * Deterministic on purpose: this runs once against a real estate, and two
     * operators reading the dry run must be able to predict the same result.
     * The assignment table is the business relationship, so a target drawn from
     * it is an Entity that genuinely uses the Place rather than an arbitrary
     * survivor.
     *
     * `places_parent_name_unique` is `(entity_id, name_normalized)`, so a
     * candidate that already has its own Place of the same name is skipped —
     * moving there would collide. If every candidate collides the command
     * REFUSES rather than guessing: two same-named Places under one Entity is a
     * data conflict a person has to resolve, and the alternative is dropping a
     * Place the owner asked to keep.
     *
     * Both the dry run and the execute call this, so what the operator reads is
     * what the execute will do — including the refusal.
     *
     * @param  list<int>  $placeIds
     * @param  list<int>  $keepEntityIds
     * @return list<array{
     *     place_id: int, place_name: string,
     *     from_entity_id: int, from_entity_name: string,
     *     to_entity_id: int, to_entity_name: string,
     * }>
     */
    private function resolveReanchorTargets(array $placeIds, array $keepEntityIds): array
    {
        if ($placeIds === [] || $keepEntityIds === []) {
            return [];
        }

        $places = DB::table('distribution_places')
            ->whereIn('id', $placeIds)->orderBy('id')->get();

        $entityNames = DB::table('entities')->pluck('name', 'id');
        $moves = [];

        /*
         * Pairs this pass has already promised to somebody.
         *
         * The database check below cannot see them: nothing is written until
         * the execute, so two Places of the SAME name, both orphaned and both
         * assigned to one kept Entity, each look free and both resolve to it.
         * The execute then writes the first and the second violates
         * `places_parent_name_unique`. The transaction keeps the data safe, but
         * the operator was told the plan would run — which is the one promise
         * the dry run exists to make.
         *
         * Nested by entity then name rather than joined into one key: there is
         * no delimiter, so no name can shift a boundary and make two different
         * pairs read as one.
         *
         * @var array<int,array<string,true>>
         */
        $reserved = [];

        foreach ($places as $place) {
            $candidates = DB::table('entity_distribution_place_assignments')
                ->where('distribution_place_id', $place->id)
                ->whereIn('entity_id', $keepEntityIds)
                ->orderBy('entity_id')
                ->pluck('entity_id')->all();

            $target = null;
            foreach ($candidates as $entityId) {
                if (isset($reserved[$entityId][$place->name_normalized])) {
                    continue;
                }

                /*
                 * A Place already under a kept Entity always survives — origin
                 * under a kept Entity is itself a survival rule — so a row
                 * found here is a real blocker rather than one about to be
                 * deleted out of the way.
                 */
                $taken = DB::table('distribution_places')
                    ->where('entity_id', $entityId)
                    ->where('name_normalized', $place->name_normalized)
                    ->where('id', '!=', $place->id)
                    ->exists();

                if (! $taken) {
                    $target = (int) $entityId;
                    break;
                }
            }

            if ($target === null) {
                throw new InvalidArgumentException(sprintf(
                    'distribution place %d (%s) is kept by an assignment but every kept entity '
                    .'already has a place of that name; resolve the duplicate before resetting',
                    $place->id,
                    $place->name,
                ));
            }

            $reserved[$target][$place->name_normalized] = true;

            $moves[] = [
                'place_id' => (int) $place->id,
                'place_name' => (string) $place->name,
                'from_entity_id' => (int) $place->entity_id,
                'from_entity_name' => (string) ($entityNames[$place->entity_id] ?? '?'),
                'to_entity_id' => $target,
                'to_entity_name' => (string) ($entityNames[$target] ?? '?'),
            ];
        }

        return $moves;
    }

    /**
     * Apply what `resolveReanchorTargets()` decided.
     *
     * Re-resolved inside the transaction rather than carried in from `plan()`:
     * the decision has to be made against the rows actually being written.
     *
     * @param  list<int>  $placeIds
     * @param  list<int>  $keepEntityIds
     */
    private function reanchorOrphanedOrigins(array $placeIds, array $keepEntityIds): void
    {
        foreach ($this->resolveReanchorTargets($placeIds, $keepEntityIds) as $move) {
            DB::table('distribution_places')
                ->where('id', $move['place_id'])
                ->update(['entity_id' => $move['to_entity_id']]);
        }
    }

    /**
     * @param  list<int>  $classificationIds
     * @return list<int>
     */
    private function entityIdsOf(array $classificationIds): array
    {
        if ($classificationIds === []) {
            return [];
        }

        return DB::table('entities')->whereIn('classification_id', $classificationIds)->pluck('id')->all();
    }

    /**
     * Exactly three ids, all real, no duplicates.
     *
     * A nonexistent id is refused rather than ignored: if the operator meant a
     * classification that is not there, the set they believe they are keeping
     * is not the set that would survive, and the difference is unrecoverable.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function validatedKeepIds(array $ids): array
    {
        $unique = array_values(array_unique(array_map('intval', $ids)));

        if (count($unique) !== self::REQUIRED_KEEP_COUNT) {
            throw new InvalidArgumentException(sprintf(
                'exactly %d distinct classification ids must be kept, %d given',
                self::REQUIRED_KEEP_COUNT,
                count($unique),
            ));
        }

        $found = Classification::query()->whereIn('id', $unique)->pluck('id')->all();
        $missing = array_diff($unique, $found);

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'these classification ids do not exist: '.implode(', ', $missing)
            );
        }

        return $unique;
    }
}
