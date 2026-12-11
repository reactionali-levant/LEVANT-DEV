<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ReferenceData;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Services\EntityPlaceAssignmentService;
use App\Modules\Accounts\Services\MasterDataService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The hierarchy a batch of workbook rows needs, and what it would take to have it.
 *
 * ## The daily problem this removes
 *
 * Data Entry receives rows naming branches that do not exist yet. Those are
 * ordinary business additions and they arrive constantly, but Excel Sync refuses
 * such a row until somebody opens the website and types the same three names in
 * by hand. That is real repeated work for something the operator has already
 * told us.
 *
 * ## And the reason it is NOT solved by creating on sight
 *
 * `شركة الشمأل` is a typo for `شركة الشمال`. A sync that quietly created every
 * unknown name would turn every typo into permanent master data, and master data
 * is the thing every account, export and report is filed under. So the workflow
 * has a person in the middle: PREVIEW says what is missing, a human reads the
 * names and confirms, and only then does APPLY create anything.
 *
 * Preview writes nothing. That is not a convention here, it is the contract, and
 * `ReferenceDataApiTest` asserts it against the whole master-data table set.
 *
 * ## One matching engine, not a second one
 *
 * Names are normalised by `NormalizedName` — the same class Smart Import, the
 * website and the CSV reader use — and matched EXACTLY on the normalised form.
 * There is deliberately no fuzzy matching: a suggestion engine is a fine thing
 * for a human choosing between candidates and a terrible one for deciding
 * whether to create a row, because "close enough" is how two spellings of one
 * branch become two branches.
 *
 * ## A Distribution Place is `(classification, name)`
 *
 * Not `(entity, name)`. One depot serving fifty branches is ONE place with fifty
 * `entity_distribution_place_assignments` rows, and
 * `distribution_places.entity_id` is where it was created, never who currently
 * uses it. So a place that exists in this classification but is not linked to
 * this entity produces an ASSIGN action — never a second place with the same
 * name, which is the duplicate this workflow exists to avoid making by hand.
 */
final class ReferenceDataPlanner
{
    public const ACTION_CREATE_CLASSIFICATION = 'create_classification';

    public const ACTION_CREATE_ENTITY = 'create_entity';

    public const ACTION_CREATE_PLACE = 'create_place';

    public const ACTION_ASSIGN_PLACE = 'assign_place';

    /** A row naming a child with no parent. Never guessed at. */
    public const BLOCKED_ENTITY_WITHOUT_CLASSIFICATION = 'entity_without_classification';

    public const BLOCKED_PLACE_WITHOUT_ENTITY = 'place_without_entity';

    /** More than one existing record answers to this name. */
    public const BLOCKED_AMBIGUOUS = 'ambiguous_existing_name';

    /** The name matches a record that has been retired. */
    public const BLOCKED_INACTIVE = 'inactive_hierarchy';

    /** The actor may not create at this level. */
    public const BLOCKED_FORBIDDEN = 'permission_denied';

    /**
     * The name-length ceiling, taken from `NormalizedName` rather than restated.
     *
     * A second number here would be a second rule, and the one that refused
     * first would silently become the real one.
     */
    private const MAX_NAME = NormalizedName::MAX_LENGTH;

    public function __construct(
        private readonly MasterDataService $masterData,
        private readonly EntityPlaceAssignmentService $assignments,
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $userAssignments,
    ) {}

    /**
     * What this selection would create. Reads only.
     *
     * @param  list<array<string,mixed>>  $triples  as the workbook sent them
     * @return array<string,mixed>
     */
    public function preview(User $actor, array $triples): array
    {
        $plan = $this->plan($actor, $triples);

        return [
            'actions' => $plan['actions'],
            'existing' => $plan['existing'],
            'blocked' => $plan['blocked'],
            'summary' => $this->summarize($plan),
        ];
    }

    /**
     * Create exactly what a preview of the same selection would have listed.
     *
     * ## All of it, or none of it
     *
     * One confirmed plan is one transaction. The alternative — classification
     * created, entity failed, place never attempted — leaves the operator with a
     * half-built branch they did not ask for and cannot see, and the natural
     * response to the error message is to press the button again.
     *
     * ## Two people pressing Create at the same moment
     *
     * Both previews say the classification is missing, because when they looked
     * it was. The first Apply creates it; the second must find it and carry on,
     * not fail and not make a second one. Every step therefore re-resolves under
     * the transaction and treats a unique-index collision as "somebody else just
     * created this" — which is true, and is not an error.
     *
     * @param  list<array<string,mixed>>  $triples
     * @return array<string,mixed>
     */
    public function apply(User $actor, array $triples): array
    {
        $plan = $this->plan($actor, $triples);

        // A blocked row is a refusal to be shown, never something to work
        // around: applying the rest would create half of what the operator
        // confirmed and silently drop the part they most need to know about.
        if ($plan['blocked'] !== []) {
            return [
                'applied' => false,
                'created' => ['classifications' => 0, 'entities' => 0, 'distribution_places' => 0, 'assignments' => 0],
                'blocked' => $plan['blocked'],
                'summary' => $this->summarize($plan),
            ];
        }

        $created = DB::transaction(fn (): array => $this->execute($actor, $plan['actions']), 3);

        return [
            'applied' => true,
            'created' => $created,
            'blocked' => [],
            'summary' => $this->summarize($plan),
        ];
    }

    /**
     * The deduplicated, resolved plan.
     *
     * Deduplication happens HERE rather than being trusted from the client:
     * fifty rows naming one new entity is one action, and a client that forgot
     * to collapse them must not produce fifty creates.
     *
     * @param  list<array<string,mixed>>  $triples
     * @return array{actions:list<array<string,mixed>>,existing:list<array<string,mixed>>,blocked:list<array<string,mixed>>}
     */
    private function plan(User $actor, array $triples): array
    {
        $actions = [];
        $existing = [];
        $blocked = [];
        $seen = [];

        foreach ($triples as $triple) {
            $classification = $this->name($triple['classification_name'] ?? null);
            $entity = $this->name($triple['entity_name'] ?? null);
            $place = $this->name($triple['distribution_place_name'] ?? null);
            $row = isset($triple['row']) && is_numeric($triple['row']) ? (int) $triple['row'] : null;

            // A blank hierarchy is a row this workflow has no opinion about.
            if ($classification === null && $entity === null && $place === null) {
                continue;
            }

            // A child with no parent is not a partial plan, it is an incoherent
            // one. The parent is never inferred: there is nothing to infer it
            // from, and inventing one is how an account gets filed under a
            // branch nobody chose.
            if ($classification === null) {
                $blocked[] = $this->refusal(self::BLOCKED_ENTITY_WITHOUT_CLASSIFICATION, $triple, $row);

                continue;
            }
            if ($entity === null && $place !== null) {
                $blocked[] = $this->refusal(self::BLOCKED_PLACE_WITHOUT_ENTITY, $triple, $row);

                continue;
            }

            $key = $classification->normalized.'|'.($entity?->normalized ?? '').'|'.($place?->normalized ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $this->planTriple($actor, $classification, $entity, $place, $row, $actions, $existing, $blocked);
        }

        return [
            'actions' => $this->dedupeActions($actions),
            'existing' => $existing,
            'blocked' => $blocked,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $actions
     * @param  list<array<string,mixed>>  $existing
     * @param  list<array<string,mixed>>  $blocked
     */
    private function planTriple(
        User $actor,
        NormalizedName $classification,
        ?NormalizedName $entity,
        ?NormalizedName $place,
        ?int $row,
        array &$actions,
        array &$existing,
        array &$blocked,
    ): void {
        // ---- classification ---------------------------------------------------
        $classificationRecords = Classification::query()
            ->where('name_normalized', $classification->normalized)
            ->get(['id', 'name', 'is_active']);

        if ($classificationRecords->count() > 1) {
            $blocked[] = $this->refusal(self::BLOCKED_AMBIGUOUS, ['classification_name' => $classification->value], $row, 'classification');

            return;
        }

        $classificationRecord = $classificationRecords->first();
        if ($classificationRecord !== null && ! $classificationRecord->is_active) {
            $blocked[] = $this->refusal(self::BLOCKED_INACTIVE, ['classification_name' => $classification->value], $row, 'classification');

            return;
        }

        if ($classificationRecord === null) {
            if (! $this->mayCreateReferenceData($actor)
                && ! $this->may($actor, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE)) {
                $blocked[] = $this->refusal(self::BLOCKED_FORBIDDEN, ['classification_name' => $classification->value], $row, 'classification');

                return;
            }
            $actions[] = [
                'action' => self::ACTION_CREATE_CLASSIFICATION,
                'classification_name' => $classification->value,
            ];
        } else {
            $existing[] = ['level' => 'classification', 'name' => $classificationRecord->name];
        }

        if ($entity === null) {
            return;
        }

        // ---- entity -----------------------------------------------------------
        //
        // Scoped to the classification, which is why a classification that does
        // not exist yet cannot have an existing entity: there is nothing to
        // scope the search to, and a same-named entity under a DIFFERENT
        // classification is a different branch.
        $entityRecord = null;
        if ($classificationRecord !== null) {
            $entityRecords = Entity::query()
                ->where('classification_id', $classificationRecord->id)
                ->where('name_normalized', $entity->normalized)
                ->get(['id', 'name', 'classification_id', 'is_active']);

            if ($entityRecords->count() > 1) {
                $blocked[] = $this->refusal(self::BLOCKED_AMBIGUOUS, ['entity_name' => $entity->value], $row, 'entity');

                return;
            }
            $entityRecord = $entityRecords->first();
            if ($entityRecord !== null && ! $entityRecord->is_active) {
                $blocked[] = $this->refusal(self::BLOCKED_INACTIVE, ['entity_name' => $entity->value], $row, 'entity');

                return;
            }
        }

        if ($entityRecord === null) {
            if (! $this->mayScoped($actor, $classificationRecord?->id)) {
                $blocked[] = $this->refusal(self::BLOCKED_FORBIDDEN, ['entity_name' => $entity->value], $row, 'entity');

                return;
            }
            $actions[] = [
                'action' => self::ACTION_CREATE_ENTITY,
                'classification_name' => $classification->value,
                'entity_name' => $entity->value,
            ];
        } else {
            $existing[] = ['level' => 'entity', 'name' => $entityRecord->name];
        }

        if ($place === null) {
            return;
        }

        // ---- distribution place ------------------------------------------------
        $placeRecord = $classificationRecord === null
            ? null
            : $this->placeInClassification($classificationRecord->id, $place);

        if ($placeRecord === 'ambiguous') {
            $blocked[] = $this->refusal(self::BLOCKED_AMBIGUOUS, ['distribution_place_name' => $place->value], $row, 'distribution_place');

            return;
        }

        if ($placeRecord === null) {
            if (! $this->mayScopedPlaces($actor, $classificationRecord?->id)) {
                $blocked[] = $this->refusal(self::BLOCKED_FORBIDDEN, ['distribution_place_name' => $place->value], $row, 'distribution_place');

                return;
            }
            $actions[] = [
                'action' => self::ACTION_CREATE_PLACE,
                'classification_name' => $classification->value,
                'entity_name' => $entity->value,
                'distribution_place_name' => $place->value,
            ];

            return;
        }

        // It exists in this classification. The only question left is whether
        // THIS entity currently uses it — and that answer lives in the
        // assignment table, never in `distribution_places.entity_id`.
        $linked = $entityRecord !== null && EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entityRecord->id)
            ->where('distribution_place_id', $placeRecord->id)
            ->where('is_active', true)
            ->exists();

        if ($linked) {
            $existing[] = ['level' => 'distribution_place', 'name' => $placeRecord->name];

            return;
        }

        // The Place's ORIGIN decides as well. It may have been found here
        // through a link a global manager made from another company, and
        // `link()` lets nobody but a global place manager attach it to a
        // further branch: asked through the service's own rule, so the plan
        // cannot promise a link the apply refuses (ACC-13).
        if (! $this->mayScopedPlaces($actor, $classificationRecord?->id)
            || ! $this->assignments->mayLinkAcrossOrigin($actor, $placeRecord, (int) $classificationRecord->id)) {
            $blocked[] = $this->refusal(self::BLOCKED_FORBIDDEN, ['distribution_place_name' => $place->value], $row, 'distribution_place');

            return;
        }

        $actions[] = [
            'action' => self::ACTION_ASSIGN_PLACE,
            'classification_name' => $classification->value,
            'entity_name' => $entity->value,
            'distribution_place_name' => $place->value,
        ];
    }

    /**
     * The one active place of this name in this classification.
     *
     * `'ambiguous'` when more than one answers to it, null when none does.
     * Membership is by the assignment table OR the origin column, because a
     * place created under an entity and never shared has only the origin link
     * until its own backfilled assignment row — both are "in this
     * classification", and neither is evidence of a CURRENT entity link. That
     * question is asked separately and only of the assignment table.
     *
     * @return DistributionPlace|'ambiguous'|null
     */
    private function placeInClassification(int $classificationId, NormalizedName $place): DistributionPlace|string|null
    {
        $entityIds = Entity::query()->where('classification_id', $classificationId)->pluck('id')->all();
        if ($entityIds === []) {
            return null;
        }

        $linkedPlaceIds = EntityDistributionPlaceAssignment::query()
            ->whereIn('entity_id', $entityIds)
            ->where('is_active', true)
            ->pluck('distribution_place_id')
            ->all();

        $matches = DistributionPlace::query()
            ->where('name_normalized', $place->normalized)
            ->where('is_active', true)
            ->where(function ($query) use ($entityIds, $linkedPlaceIds): void {
                $query->whereIn('entity_id', $entityIds);
                if ($linkedPlaceIds !== []) {
                    $query->orWhereIn('id', $linkedPlaceIds);
                }
            })
            ->get(['id', 'name', 'entity_id']);

        if ($matches->count() > 1) {
            return 'ambiguous';
        }

        return $matches->first();
    }

    /**
     * Do the plan, re-resolving every parent as it goes.
     *
     * Ordered classification → entity → place → assignment, because each level
     * needs the id of the one above it and that id may have been created by the
     * action before it, or by somebody else's Apply a moment ago.
     *
     * @param  list<array<string,mixed>>  $actions
     * @return array<string,int>
     */
    private function execute(User $actor, array $actions): array
    {
        $created = ['classifications' => 0, 'entities' => 0, 'distribution_places' => 0, 'assignments' => 0];

        foreach ($this->ordered($actions) as $action) {
            switch ($action['action']) {
                case self::ACTION_CREATE_CLASSIFICATION:
                    if ($this->resolveClassification($action['classification_name']) === null) {
                        $this->writeOrAdopt(
                            fn () => $this->masterData->createClassification($actor, $action['classification_name']),
                            fn (): bool => $this->resolveClassification($action['classification_name']) !== null,
                        );
                        $created['classifications']++;
                    }
                    break;

                case self::ACTION_CREATE_ENTITY:
                    $classification = $this->requireClassification($action['classification_name']);
                    if ($this->resolveEntity($classification->id, $action['entity_name']) === null) {
                        $this->writeOrAdopt(
                            fn () => $this->masterData->createEntity($actor, $classification->id, $action['entity_name']),
                            fn (): bool => $this->resolveEntity($classification->id, $action['entity_name']) !== null,
                        );
                        $created['entities']++;
                    }
                    break;

                case self::ACTION_CREATE_PLACE:
                    $classification = $this->requireClassification($action['classification_name']);
                    $entity = $this->requireEntity($classification->id, $action['entity_name']);
                    $place = $this->placeInClassification($classification->id, $this->normalized($action['distribution_place_name']));
                    if ($place === null) {
                        $this->writeOrAdopt(
                            fn () => $this->masterData->createDistributionPlace($actor, $entity->id, $action['distribution_place_name']),
                            fn (): bool => $this->placeInClassification($classification->id, $this->normalized($action['distribution_place_name'])) instanceof DistributionPlace,
                        );
                        $created['distribution_places']++;
                        break;
                    }
                    // Somebody created it between preview and apply. That is the
                    // race this workflow is built to survive, and the right
                    // answer is the assignment the operator actually wanted —
                    // never a second place with the same name.
                    if (is_string($place)) {
                        throw new InvalidArgumentException(self::BLOCKED_AMBIGUOUS);
                    }
                    if ($this->link($actor, $entity->id, (int) $place->id)) {
                        $created['assignments']++;
                    }
                    break;

                case self::ACTION_ASSIGN_PLACE:
                    $classification = $this->requireClassification($action['classification_name']);
                    $entity = $this->requireEntity($classification->id, $action['entity_name']);
                    $place = $this->placeInClassification($classification->id, $this->normalized($action['distribution_place_name']));
                    if (! $place instanceof DistributionPlace) {
                        throw new InvalidArgumentException(self::BLOCKED_AMBIGUOUS);
                    }
                    if ($this->link($actor, $entity->id, (int) $place->id)) {
                        $created['assignments']++;
                    }
                    break;
            }
        }

        return $created;
    }

    /** True when a link was made; false when it was already there. */
    private function link(User $actor, int $entityId, int $placeId): bool
    {
        $already = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entityId)
            ->where('distribution_place_id', $placeId)
            ->where('is_active', true)
            ->exists();
        if ($already) {
            return false;
        }

        $this->writeOrAdopt(
            fn () => $this->assignments->link($actor, $entityId, $placeId),
            fn (): bool => EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entityId)
                ->where('distribution_place_id', $placeId)
                ->where('is_active', true)
                ->exists(),
        );

        return true;
    }

    /**
     * Write, and treat "somebody else already did" as success — once verified.
     *
     * A duplicate-key collision here means another operator's Apply won the race
     * between our lookup and our INSERT. That is the expected outcome of two
     * people confirming the same preview, not a server error: the object the
     * operator asked for exists, which is what they wanted. `duplicate_name` is
     * the domain's own spelling of the same fact and is tolerated alongside it.
     *
     * ## But it is VERIFIED, not assumed
     *
     * Swallowing the error on its own would report success for an object that
     * may not be there — if the racing transaction later rolled back, or if the
     * collision came from a row this code cannot see, nothing was created and
     * the batch would carry on as though it had been. So the reason for
     * swallowing is checked: `$exists` must agree, and if it does not the
     * original failure is re-raised and the whole Apply rolls back.
     *
     * @param  callable():bool  $exists  re-resolves the object after the failure
     */
    private function writeOrAdopt(callable $write, callable $exists): void
    {
        try {
            $write();

            return;
        } catch (UniqueConstraintViolationException $e) {
            $failure = $e;
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() !== 'duplicate_name') {
                throw $e;
            }
            $failure = $e;
        }

        if (! $exists()) {
            throw $failure;
        }
    }

    /**
     * Creates before assignments, and parents before children.
     *
     * @param  list<array<string,mixed>>  $actions
     * @return list<array<string,mixed>>
     */
    private function ordered(array $actions): array
    {
        $rank = [
            self::ACTION_CREATE_CLASSIFICATION => 0,
            self::ACTION_CREATE_ENTITY => 1,
            self::ACTION_CREATE_PLACE => 2,
            self::ACTION_ASSIGN_PLACE => 3,
        ];
        usort($actions, static fn ($a, $b) => $rank[$a['action']] <=> $rank[$b['action']]);

        return $actions;
    }

    private function resolveClassification(string $name): ?Classification
    {
        return Classification::query()
            ->where('name_normalized', $this->normalized($name)->normalized)
            ->where('is_active', true)
            ->first();
    }

    private function requireClassification(string $name): Classification
    {
        $record = $this->resolveClassification($name);
        if ($record === null) {
            throw new InvalidArgumentException('classification_not_found');
        }

        return $record;
    }

    private function resolveEntity(int $classificationId, string $name): ?Entity
    {
        return Entity::query()
            ->where('classification_id', $classificationId)
            ->where('name_normalized', $this->normalized($name)->normalized)
            ->where('is_active', true)
            ->first();
    }

    private function requireEntity(int $classificationId, string $name): Entity
    {
        $record = $this->resolveEntity($classificationId, $name);
        if ($record === null) {
            throw new InvalidArgumentException('entity_not_found');
        }

        return $record;
    }

    /** @param array<string,mixed> $context */
    private function refusal(string $reason, array $context, ?int $row, ?string $level = null): array
    {
        return array_filter([
            'reason' => $reason,
            'level' => $level,
            // Carried for the operator's benefit only. The server never treats a
            // workbook row number as authority for anything.
            'row' => $row,
            'classification_name' => $context['classification_name'] ?? null,
            'entity_name' => $context['entity_name'] ?? null,
            'distribution_place_name' => $context['distribution_place_name'] ?? null,
        ], static fn ($value) => $value !== null);
    }

    /**
     * @param  array{actions:list<array<string,mixed>>,existing:list<array<string,mixed>>,blocked:list<array<string,mixed>>}  $plan
     * @return array<string,int>
     */
    private function summarize(array $plan): array
    {
        $count = static fn (array $actions, string $type): int => count(array_filter(
            $actions,
            static fn (array $action): bool => $action['action'] === $type,
        ));

        return [
            'classifications' => $count($plan['actions'], self::ACTION_CREATE_CLASSIFICATION),
            'entities' => $count($plan['actions'], self::ACTION_CREATE_ENTITY),
            'distribution_places' => $count($plan['actions'], self::ACTION_CREATE_PLACE),
            'assignments' => $count($plan['actions'], self::ACTION_ASSIGN_PLACE),
            'existing' => count($plan['existing']),
            'blocked' => count($plan['blocked']),
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $actions
     * @return list<array<string,mixed>>
     */
    private function dedupeActions(array $actions): array
    {
        $out = [];
        foreach ($actions as $action) {
            $out[implode('|', [
                $action['action'],
                $action['classification_name'] ?? '',
                $action['entity_name'] ?? '',
                $action['distribution_place_name'] ?? '',
            ])] = $action;
        }

        return array_values($out);
    }

    private function name(mixed $raw): ?NormalizedName
    {
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed) > self::MAX_NAME) {
            throw new InvalidArgumentException('invalid_name');
        }

        $normalized = NormalizedName::from($trimmed);
        if ($normalized === null) {
            throw new InvalidArgumentException('invalid_name');
        }

        return $normalized;
    }

    /** `NormalizedName::from` is nullable; a name that reaches here is not blank. */
    private function normalized(string $raw): NormalizedName
    {
        $normalized = NormalizedName::from($raw);
        if ($normalized === null) {
            throw new InvalidArgumentException('invalid_name');
        }

        return $normalized;
    }

    private function may(User $actor, string $permission): bool
    {
        return $this->permissions->allows($actor, $permission);
    }

    /**
     * The narrow key this workflow exists for.
     *
     * `master-data.reference-data.create` authorises creation at all three
     * levels and the Place link, and nothing else. It is checked first at every
     * level because it is what the intended operator actually holds: an
     * `employee` doing Excel data entry has none of the `…manage` keys, which
     * is why this workflow refused them at every level before it existed.
     */
    private function mayCreateReferenceData(User $actor): bool
    {
        return $this->may($actor, PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE);
    }

    /** Entities: the narrow create key, the platform-wide key, or the own-classification one. */
    private function mayScoped(User $actor, ?int $classificationId): bool
    {
        return $this->mayCreateReferenceData($actor)
            || $this->may($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            || ($this->may($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN)
                && $this->isOwnClassification($actor, $classificationId));
    }

    /** Places: same three, their own keys. */
    private function mayScopedPlaces(User $actor, ?int $classificationId): bool
    {
        return $this->mayCreateReferenceData($actor)
            || $this->may($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || ($this->may($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN)
                && $this->isOwnClassification($actor, $classificationId));
    }

    /**
     * Is this the one Classification the actor's assignment confines them to?
     *
     * The question the apply asks (`MasterDataService::authorizeScoped()`,
     * `EntityPlaceAssignmentService::assertMayManage()`). Both helpers above
     * took the Classification and never read it, so an own-Classification
     * holder's preview promised a branch in another company that the apply
     * then refused, rolling the whole batch back (ACC-13). A Classification
     * this batch is still to create is nobody's own — null, refused.
     */
    private function isOwnClassification(User $actor, ?int $classificationId): bool
    {
        return $classificationId !== null
            && $this->userAssignments->classificationIdFor($actor) === $classificationId;
    }
}
