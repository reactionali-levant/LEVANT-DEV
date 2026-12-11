<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the estate can safely route requests by public code.
 *
 * Two things have to be true at once, and both are estate-wide facts rather
 * than per-request ones:
 *
 *  - every active Distribution Place has a valid, unique public code, or a
 *    sender could name a place that has no name to give — Places themselves
 *    are optional (owner, 2026-10-20), but the ones that exist are named
 *    by code;
 *  - every active sender chat resolves to one platform user with at least one
 *    usable Entity grant, and at least one linked trusted initiator or sender
 *    exists to file requests.
 *
 * `report()` is an **operational audit**, and only that. It answers "is the
 * estate coherent" for an engineer holding a terminal, and its answer is the
 * exit code of `intake:verify-entity-bound-readiness`.
 *
 * ## It is not what a request is judged by
 *
 * It used to be. `isReady()` — the same estate-wide boolean, cached — stood in
 * front of every code-routed submission, and one incomplete Entity anywhere in
 * the estate refused a New Activation for every healthy Entity in it. In
 * production that was twelve Entities with no Distribution Place, none of them
 * involved in the request, blocking a fully provisioned branch. An Entity is
 * created active and placeless — that is what `MasterDataService::createEntity()`
 * does — so the estate-wide read also meant creating one turned New Activation
 * off for everybody until somebody assigned it a place.
 *
 * A request is judged by `problemsForEntity()`, against the one Entity it is
 * for, live and uncached. See the note there.
 *
 * Neither half is authorisation, and neither may be mistaken for it: a green
 * result says an estate — or an Entity — is coherent, not that the person
 * sending this message may file this request. That question is asked
 * separately, per submission, by RequestInitiatorResolver and
 * RequestDestinationService.
 *
 * Read-only. It writes nothing, ever.
 */
final class EntityBoundReadinessService
{
    // Public-code failures.
    public const MIGRATION_MISSING = 'public_code_migration_not_run';

    public const PLACE_WITHOUT_CODE = 'active_place_without_public_code';

    public const PLACE_CODE_INVALID = 'public_code_invalid';

    public const PLACE_CODE_DUPLICATE = 'public_code_not_unique';

    // Sender failures.
    public const SENDER_NOT_LINKED = 'sender_not_linked_to_user';

    public const SENDER_NO_ENTITY = 'sender_has_no_entity';

    public const SENDER_USER_MISSING = 'sender_user_missing';

    public const SENDER_USER_DISABLED = 'sender_user_disabled';

    public const SENDER_WRONG_ROLE = 'sender_user_wrong_role';

    public const SENDER_TELEGRAM_MISMATCH = 'sender_telegram_mismatch';

    public const SENDER_ASSIGNMENT_UNUSABLE = 'sender_assignment_unusable';

    public const SENDER_ASSIGNMENT_MISMATCH = 'sender_assignment_entity_mismatch';

    public const SENDER_CLASSIFICATION_MISMATCH = 'sender_classification_mismatch';

    public const SENDER_ENTITY_INACTIVE = 'sender_entity_inactive';

    public const SENDER_CLASSIFICATION_INACTIVE = 'sender_classification_inactive';

    /** An Entity somebody may submit for, with no public code to name it by. */
    public const ENTITY_WITHOUT_CODE = 'entity_without_public_code';

    /**
     * An Entity somebody may submit for, with no selectable Distribution Place.
     *
     * A NOTICE, not a failure (owner, 2026-10-20). It used to block New
     * Activation for that Entity: somebody who held the branch reached the
     * Place step with nothing to choose and was refused. The Entity is the
     * lowest mandatory level of a destination and a Place is optional
     * metadata, so such an Entity is routable — its requests are filed with
     * no «الجهة الفرعية». The report still lists it, in `entities.notices`, so
     * an administrator who means to assign Places can find the branches that
     * have none; it never makes the estate "not ready" and never refuses a
     * request.
     */
    public const ENTITY_WITHOUT_PLACE = 'entity_without_selectable_place';

    public function __construct(
        private readonly DistributionPlacePublicCodeService $publicCodes,
        private readonly UserAssignmentService $assignments,
    ) {}

    /**
     * What stops this one Entity being used as a destination, right now.
     *
     * This is the check a request is judged by, and the whole of it. One fact,
     * about this Entity and not about the estate: it has a valid public code,
     * because the Telegram prompt has nothing else it may show and a code is
     * how it is named.
     *
     * ## Not its Places
     *
     * It used to require a *selectable* Distribution Place as well — and an
     * Entity whose only Place was deactivated, unassigned or code-less was
     * refused every New Activation. A Place is optional metadata (owner,
     * 2026-10-20): such an Entity is routed to with no Place. Whether it has
     * one is reported by `report()` as a notice (`ENTITY_WITHOUT_PLACE`) and
     * nowhere else.
     *
     * ## Live, uncached, every time
     *
     * No cache, and there is no longer one to use. The estate-wide result was
     * cached for a TTL because it stood in front of every Telegram update; this
     * reads one row and one indexed join for the one Entity in hand, so the
     * reason for caching is gone and with it the risk that a repaired estate
     * stays refused, or a broken one stays accepted, for as long as a TTL.
     *
     * It decides nothing about authority. An Entity can be perfectly healthy
     * and still not one this actor may file for — `RequestDestinationService`
     * is what answers that, before and after this.
     *
     * @return list<string> empty when the Entity is usable
     */
    public function problemsForEntity(Entity $entity): array
    {
        if (! $this->schemaSupportsRouting()) {
            // Fail closed, and say which kind of broken it is. Querying a
            // column the migration has not created would be a QueryException
            // in the middle of somebody's request.
            return [self::MIGRATION_MISSING];
        }

        $problems = [];

        if (! PublicCode::isValid($entity->public_code)) {
            $problems[] = self::ENTITY_WITHOUT_CODE;
        }

        return $problems;
    }

    /**
     * The full estate report.
     *
     * @return array{
     *   places:array{checked:int,failures:list<array<string,mixed>>},
     *   entities:array{checked:int,failures:list<array<string,mixed>>,notices:list<array<string,mixed>>},
     *   senders:array{checked:int,failures:list<array<string,mixed>>},
     *   ready:bool
     * }
     */
    public function report(): array
    {
        $places = $this->placeFailures();
        $entities = $this->entityFailures();
        $senders = $this->senderFailures();

        return [
            'places' => $places,
            'entities' => $entities,
            'senders' => $senders,
            // An estate with nothing in it is not ready, it is unpopulated, and
            // an empty failure list is the only evidence those two states share.
            //
            // `ready` was `failures === []` on both sides. With no places and no
            // senders that is vacuously true, so the command that exists to gate
            // entity-bound intake reported "Ready. Every active place has a code
            // and every active sender resolves to one entity" and exited 0 —
            // about an estate containing neither. It had exited 1 the day before
            // only because 66 unlinked senders happened to be there to fail.
            //
            // Deleting the broken data made the gate open. That is the wrong
            // direction for a gate to move — and it still is, even though no
            // submission consults this any more. This is the pre-enable gate a
            // deployment is held to, and a deployment certified against an
            // empty estate is certified against nothing.
            //
            // The entities section joins on the same terms: its failures block,
            // and `checked > 0` is required so an estate with no Entities at
            // all cannot pass by having nothing to fail. Its notices do not.
            //
            // Places are no longer required to EXIST (owner, 2026-10-20: a
            // Place is optional metadata, and an estate whose branches have
            // none routes every request to the branch). The ones that do exist
            // are still held to a valid, unique code — that is integrity, not
            // a requirement to have them — and the populated-estate guard now
            // rests on the Entities and the people who file for them.
            'ready' => $places['failures'] === [] && $senders['failures'] === []
                && $entities['failures'] === []
                && ($senders['checked'] > 0 || $this->hasTrustedInitiator())
                && $entities['checked'] > 0,
        ];
    }

    private function hasTrustedInitiator(): bool
    {
        $supervisor = IntakePartySupervisor::query()
            ->where('is_active', true)
            ->whereNotNull('user_id')
            ->with('user:id,telegram_chat_id,disabled_at')
            ->get()
            ->contains(fn (IntakePartySupervisor $row): bool => $row->user !== null
                && ! $row->user->isDisabled()
                && (string) $row->user->telegram_chat_id === (string) $row->telegram_id);
        if ($supervisor) {
            return true;
        }

        return IntakeOperator::query()
            ->where('is_active', true)
            ->whereHas('assignedClassifications', fn ($query) => $query->where('classifications.is_active', true))
            ->with('user:id,telegram_chat_id,disabled_at')
            ->get()
            ->contains(fn (IntakeOperator $row): bool => $row->user !== null
                && ! $row->user->isDisabled()
                && (string) $row->user->telegram_chat_id === (string) $row->telegram_id);
    }

    /**
     * Public-code health, delegated rather than re-derived.
     *
     * Phase 5 already owns what a valid code is and which places need one.
     * Asking it here — instead of writing a second version of the same rule —
     * is what keeps this command and `places:verify-public-codes` from ever
     * disagreeing about the same estate.
     *
     * @return array{checked:int,failures:list<array<string,mixed>>}
     */
    private function placeFailures(): array
    {
        if (! Schema::hasColumn('distribution_places', 'public_code')) {
            return [
                'checked' => 0,
                'failures' => [['reason' => self::MIGRATION_MISSING]],
            ];
        }

        $report = $this->publicCodes->report();
        $failures = [];

        foreach ($report['active_missing'] as $id) {
            $failures[] = ['distribution_place_id' => $id, 'reason' => self::PLACE_WITHOUT_CODE];
        }
        foreach ($report['invalid'] as $row) {
            $failures[] = [
                'distribution_place_id' => $row['id'],
                'reason' => self::PLACE_CODE_INVALID,
                'detail' => $row['reason'],
            ];
        }
        foreach ($report['duplicates'] as $row) {
            foreach ($row['ids'] as $id) {
                $failures[] = ['distribution_place_id' => $id, 'reason' => self::PLACE_CODE_DUPLICATE];
            }
        }

        return ['checked' => $report['total'], 'failures' => $failures];
    }

    /**
     * Every Entity somebody could actually be asked to choose.
     *
     * Scoped to Entities that are active, under an active Classification, and
     * **granted to at least one enabled sender or trusted initiator**. An Entity
     * nobody may submit for is not a readiness problem — it is a row in a table
     * — and failing on it would make the gate impossible to close on an estate
     * that carries history.
     *
     * What is required of each is `problemsForEntity()`, asked here row by row
     * rather than restated — the audit and the runtime gate must never be able
     * to disagree about whether an Entity is usable, and two copies of the
     * predicate is how they would.
     *
     * The audit still fails on every one of them. That is the point of an
     * audit: an Entity nobody can file for is a real fault an operator has to
     * repair, whether or not anybody tried to file for it today.
     *
     * An Entity with no selectable Place is listed under `notices`, not
     * `failures` — routable, and worth knowing about (`ENTITY_WITHOUT_PLACE`).
     *
     * @return array{checked:int,failures:list<array<string,mixed>>,notices:list<array<string,mixed>>}
     */
    private function entityFailures(): array
    {
        if (! $this->schemaSupportsRouting()) {
            return ['checked' => 0, 'failures' => [['reason' => self::MIGRATION_MISSING]], 'notices' => []];
        }

        $selectable = Entity::query()
            ->with('classification')
            ->where('is_active', true)
            ->whereHas('classification', fn ($q) => $q->where('is_active', true))
            ->where(function ($q): void {
                // Granted directly to a sender, or covered by a supervisor's
                // classification. Both routes, because both may be asked to
                // choose it.
                $q->whereExists(function ($inner): void {
                    $inner->selectRaw('1')
                        ->from('user_scope_grants as g')
                        ->join('users as u', 'u.id', '=', 'g.user_id')
                        ->whereColumn('g.entity_id', 'entities.id')
                        ->whereNull('u.disabled_at');
                })->orWhereExists(function ($inner): void {
                    $inner->selectRaw('1')
                        ->from('user_scope_grants as g')
                        ->join('users as u', 'u.id', '=', 'g.user_id')
                        ->whereColumn('g.classification_id', 'entities.classification_id')
                        ->whereNull('u.disabled_at');
                })->orWhereHas('classification.supervisors', function ($supervisors): void {
                    $supervisors
                        ->where('intake_party_supervisors.is_active', true)
                        ->whereNotNull('intake_party_supervisors.user_id')
                        ->whereHas('user', fn ($users) => $users->whereNull('disabled_at'));
                })->orWhereHas('classification.operators', function ($operators): void {
                    $operators
                        ->where('intake_operators.is_active', true)
                        ->whereHas('user', fn ($users) => $users->whereNull('disabled_at'));
                });
            })
            ->orderBy('id')
            ->get();

        $failures = [];
        $notices = [];

        foreach ($selectable as $entity) {
            foreach ($this->problemsForEntity($entity) as $reason) {
                $failures[] = ['entity_id' => (int) $entity->getKey(), 'reason' => $reason];
            }
            if (! $this->hasSelectablePlace((int) $entity->getKey())) {
                $notices[] = ['entity_id' => (int) $entity->getKey(), 'reason' => self::ENTITY_WITHOUT_PLACE];
            }
        }

        return ['checked' => $selectable->count(), 'failures' => $failures, 'notices' => $notices];
    }

    /**
     * One selectable Place, asked as a query rather than counted in PHP.
     *
     * Both halves of the relationship have to be live and the Place has to
     * carry a code: a live assignment to a deactivated Place is not selectable,
     * neither is a deactivated assignment to a live one, and neither is a live
     * Place the prompt cannot name.
     *
     * The code is validated in PHP against the canonical pattern rather than
     * with a `LIKE`, because `PublicCode` owns what a code is and a second
     * definition written in SQL is a second definition.
     */
    private function hasSelectablePlace(int $entityId): bool
    {
        return DB::table('entity_distribution_place_assignments as epa')
            ->join('distribution_places as p', 'p.id', '=', 'epa.distribution_place_id')
            ->where('epa.entity_id', $entityId)
            ->where('epa.is_active', true)
            ->where('p.is_active', true)
            ->pluck('p.public_code')
            ->contains(fn ($code): bool => PublicCode::isValid(is_string($code) ? $code : null));
    }

    /** Whether the public-code migrations this feature needs have actually run. */
    private function schemaSupportsRouting(): bool
    {
        return Schema::hasColumn('entities', 'public_code')
            && Schema::hasColumn('distribution_places', 'public_code')
            && Schema::hasTable('entity_distribution_place_assignments');
    }

    /**
     * Every active sender chat, judged against the platform user behind it.
     *
     * One row may produce several reasons. That is deliberate: an operator
     * repairing an estate wants the whole list for a record, not the first
     * thing that happened to be checked.
     *
     * @return array{checked:int,failures:list<array<string,mixed>>}
     */
    private function senderFailures(): array
    {
        $senders = IntakeSender::query()->where('is_active', true)->orderBy('id')->get();
        $failures = [];

        foreach ($senders as $sender) {
            foreach ($this->problemsFor($sender) as $reason) {
                // Ids and a machine-readable reason. A sender row carries a
                // label and a Telegram id, and neither belongs in a report an
                // operator will paste into a ticket.
                $failures[] = ['intake_sender_id' => (int) $sender->id, 'reason' => $reason];
            }
        }

        return ['checked' => $senders->count(), 'failures' => $failures];
    }

    /**
     * Everything wrong with one sender, or an empty list.
     *
     * @return list<string>
     */
    public function problemsFor(IntakeSender $sender): array
    {
        $problems = [];

        if ($sender->entity_id === null) {
            $problems[] = self::SENDER_NO_ENTITY;
        }
        if ($sender->user_id === null) {
            // Nothing further can be judged without the human.
            return [...$problems, self::SENDER_NOT_LINKED];
        }

        $user = User::query()->whereKey($sender->user_id)->first();
        if ($user === null) {
            return [...$problems, self::SENDER_USER_MISSING];
        }
        if ($user->isDisabled()) {
            $problems[] = self::SENDER_USER_DISABLED;
        }
        if ($user->role !== User::ROLE_SENDER) {
            $problems[] = self::SENDER_WRONG_ROLE;
        }

        // Only compared when both sides actually hold a chat id. A sender
        // provisioned through an invitation may not have linked Telegram yet,
        // and that is a pending state rather than a contradiction — but two
        // different chat ids for one person is a contradiction, every time.
        $userChat = (string) ($user->telegram_chat_id ?? '');
        $senderChat = (string) $sender->telegram_id;
        if ($userChat !== '' && $senderChat !== '' && $userChat !== $senderChat) {
            $problems[] = self::SENDER_TELEGRAM_MISMATCH;
        }

        /*
         * Every assigned Entity, not the first one.
         *
         * This read `$scope['entity_ids'][0]`, which was correct while a sender
         * belonged to exactly one Entity and is a silent half-check now that
         * several are allowed: a sender with a live branch and a deactivated
         * one would have been reported as fine, and the bot would have offered
         * one fewer destination than the operator expected with nothing
         * anywhere saying why.
         */
        $entityIds = $this->assignments->entityIdsFor($user);
        if ($entityIds === []) {
            // Missing, at the wrong level, or pointing at a deactivated record
            // — UserAssignmentService already decides which, and all of them
            // mean the same thing here: no usable entity.
            return [...$problems, self::SENDER_ASSIGNMENT_UNUSABLE];
        }

        /*
         * The compatibility row's own entity must be one of them.
         *
         * Compared against the *set*, not against the first. Equality with
         * `entity_ids[0]` would have flagged a perfectly correct sender whose
         * rows happened to come back in the other order — a failure that
         * depends on `ORDER BY id` is a failure that appears and disappears.
         */
        if ($sender->entity_id !== null && ! in_array((int) $sender->entity_id, $entityIds, true)) {
            $problems[] = self::SENDER_ASSIGNMENT_MISMATCH;
        }

        $entities = Entity::query()->with('classification')->whereIn('id', $entityIds)->get();
        if ($entities->count() !== count($entityIds)) {
            // A grant pointing at a row that is gone. The foreign key cascades,
            // so this should be unreachable; it is checked because "should be
            // unreachable" is how an orphan survives for a year.
            return [...$problems, self::SENDER_ASSIGNMENT_UNUSABLE];
        }

        foreach ($entities as $entity) {
            if (! $entity->is_active) {
                $problems[] = self::SENDER_ENTITY_INACTIVE;
            }
            if ($entity->classification !== null && ! $entity->classification->is_active) {
                $problems[] = self::SENDER_CLASSIFICATION_INACTIVE;
            }
        }

        /*
         * The compatibility row's classification must match one of them.
         *
         * A sender covering two branches in different classifications has no
         * single classification, so this can only ever be a membership test.
         */
        if ($sender->classification_id !== null) {
            $classificationIds = $entities->pluck('classification_id')
                ->map(fn ($id): int => (int) $id)->unique()->all();
            if (! in_array((int) $sender->classification_id, $classificationIds, true)) {
                $problems[] = self::SENDER_CLASSIFICATION_MISMATCH;
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Active places in one entity, for the sender workspace.
     *
     * Lives here because it is the same authority: a place a sender may file
     * against is a place this service would have required a code for.
     *
     * @return Collection<int,DistributionPlace>
     */
    public function placesForEntity(int $entityId): Collection
    {
        return DistributionPlace::query()
            ->where('entity_id', $entityId)
            ->where('is_active', true)
            ->orderBy('name_normalized')
            ->get(['id', 'entity_id', 'name', 'public_code', 'is_active']);
    }
}
