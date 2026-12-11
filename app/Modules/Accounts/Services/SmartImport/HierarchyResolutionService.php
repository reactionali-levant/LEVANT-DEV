<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Modules\Accounts\ValueObjects\PublicCode;
use Illuminate\Support\Collection;

/**
 * Resolves Classification → Entity → Place for a chunk of import rows.
 *
 * ## Exact, parent-first, and never clever
 *
 * There is no fuzzy matching, no partial matching, no "closest" candidate and no
 * scoring. A name either normalises to a name that exists under the resolved
 * parent, or it does not. Two records whose normalised names collide under one
 * parent are `ambiguous_exact_match` and the row is blocked — picking either
 * would be inventing an access-control boundary from a spreadsheet.
 *
 * Parent-first is a security property, not just an ordering convenience. The
 * same entity name may legitimately exist under two classifications, and the
 * same place name inside two of them. Resolving a child without its parent
 * already pinned is how an import ends up writing accounts into somebody else's
 * branch.
 *
 * ## A blank cell is not a missing record
 *
 * This resolver used to refuse a row whose Classification cell was empty, whose
 * Entity cell was empty, or that named a Place without an Entity. On a real
 * estate file that is most of the file: 823 rows refused for "مكان بدون جهة"
 * and 1,050 for a blank branch, none of which were wrong about anything — the
 * workbook simply did not restate hierarchy the estate already knew.
 *
 * The rule now is: a blank cell keeps what the account already has, a named
 * value that does not exist yet becomes a creation *plan*, and only a hierarchy
 * that cannot be represented or cannot be told apart is refused. Nothing is
 * invented to fill a gap — no placeholder branch, no Entity guessed from a
 * Place — because a fabricated parent is an access-control boundary nobody
 * decided.
 *
 * ## A Distribution Place belongs to many Entities
 *
 * `distribution_places.entity_id` is the Entity a Place was first created
 * under, and it is not ownership. The live relationship is
 * `entity_distribution_place_assignments`, which is what `HierarchyValidator`
 * and the intake router already read.
 *
 * That is why a Place is looked up **inside its Classification** rather than
 * inside one Entity: one depot named المركزية serving fifty branches is one
 * record with fifty links, and resolving per-Entity would have created fifty
 * depots that all look the same and none of which is the one the requests were
 * filed against. When the Place exists but this Entity is not linked to it yet,
 * the resolution says so and the apply adds the link.
 *
 * ## Why a chunk at a time
 *
 * Per-row lookups would be four queries per row — 40,000 for a 10,000-row file.
 * `prime()` collects every distinct name and code in the chunk, issues one
 * bulk query per level, and builds maps the row loop then reads from memory.
 * Query count scales with chunks, not with rows.
 */
final class HierarchyResolutionService
{
    /** @var array<string,list<int>> normalised classification name => ids */
    private array $classifications = [];

    /** @var array<string,list<int>> "{classificationId}\0{name}" => entity ids */
    private array $entities = [];

    /** @var array<string,array<int,true>> "{classificationId}\0{name}" => place ids reachable there */
    private array $places = [];

    /** @var array<string,array{id:int,classifications:list<int>,is_active:bool}> code => place */
    private array $placesByCode = [];

    /** @var array<int,bool> id => is_active, for every level */
    private array $activeClassifications = [];

    private array $activeEntities = [];

    private array $activePlaces = [];

    /** @var array<int,int> entity id => classification id */
    private array $entityParents = [];

    /** @var array<string,true> "{entityId}\0{placeId}" for every ACTIVE link */
    private array $assignments = [];

    /**
     * @var array<int,int> place id => the Entity it was created under
     *
     * `distribution_places.entity_id` is origin and never ownership — that rule
     * is unchanged and is why a Place is looked up per Classification. It is
     * kept here for one narrow purpose: telling two *legacy duplicate* rows
     * apart when the file has named the branch. See `narrowToEntity()`.
     */
    private array $placeOrigins = [];

    /**
     * Bulk-loads everything this chunk could possibly reference.
     *
     * The accounts matter as much as the rows do. A blank cell resolves to what
     * the account already holds, and deciding whether that value is still valid
     * — whether its Entity is still inside the resolved Classification, whether
     * its Place is still linked to its Entity — needs the estate's own links,
     * not the file's.
     *
     * @param  list<array<string,mixed>>  $rows
     * @param  iterable<StarlinkAccount>  $existing
     */
    public function prime(array $rows, iterable $existing = []): void
    {
        $this->reset();

        $classificationNames = [];
        $entityNames = [];
        $placeNames = [];
        $codes = [];

        foreach ($rows as $row) {
            if (($n = $this->normalize($row['source_classification'] ?? null)) !== null) {
                $classificationNames[$n] = true;
            }
            if (($n = $this->normalize($row['source_entity'] ?? null)) !== null) {
                $entityNames[$n] = true;
            }
            if (($n = $this->normalize($row['source_distribution_place'] ?? null)) !== null) {
                $placeNames[$n] = true;
            }
            if (($c = PublicCode::normalize($row['source_distribution_place_public_code'] ?? null)) !== null) {
                $codes[$c] = true;
            }
        }

        // The hierarchy the matched accounts already point at.
        $currentEntityIds = [];
        $currentPlaceIds = [];
        foreach ($existing as $account) {
            if ($account->entity_id !== null) {
                $currentEntityIds[(int) $account->entity_id] = true;
            }
            if ($account->distribution_place_id !== null) {
                $currentPlaceIds[(int) $account->distribution_place_id] = true;
            }
        }

        // One query per level. Names are matched on `name_normalized`, which is
        // the same column the canonical duplicate check uses — so the import
        // agrees with the hierarchy administration screens about what "the same
        // name" means.
        if ($classificationNames !== []) {
            foreach (Classification::query()
                ->whereIn('name_normalized', array_keys($classificationNames))
                ->get(['id', 'name_normalized', 'is_active']) as $record) {
                $this->classifications[(string) $record->name_normalized][] = (int) $record->id;
                $this->activeClassifications[(int) $record->id] = (bool) $record->is_active;
            }
        }

        $places = $this->loadPlaces($placeNames, $codes, $currentPlaceIds);

        // Every Entity the chunk could touch, in one query: the ones the file
        // names, the ones the matched accounts sit in, and the ones the
        // candidate Places are reachable through.
        $entityIds = $currentEntityIds;
        foreach ($places as $place) {
            $entityIds[(int) $place->entity_id] = true;
        }
        /** @var array<int,list<int>> place id => entity ids linked to it */
        $placeAssignments = [];
        foreach ($this->activeAssignmentsFor($places, $currentPlaceIds) as $assignment) {
            $entityIds[(int) $assignment->entity_id] = true;
            $this->assignments[((int) $assignment->entity_id)."\0".((int) $assignment->distribution_place_id)] = true;
            $placeAssignments[(int) $assignment->distribution_place_id][] = (int) $assignment->entity_id;
        }

        Entity::query()
            ->where(function ($query) use ($entityNames, $entityIds): void {
                if ($entityNames !== []) {
                    $query->orWhereIn('name_normalized', array_keys($entityNames));
                }
                if ($entityIds !== []) {
                    $query->orWhereIn('id', array_keys($entityIds));
                }
            })
            ->when($entityNames === [] && $entityIds === [], fn ($q) => $q->whereRaw('1 = 0'))
            ->get(['id', 'classification_id', 'name_normalized', 'is_active'])
            ->each(function (Entity $record) use ($entityNames): void {
                $id = (int) $record->id;
                $this->activeEntities[$id] = (bool) $record->is_active;
                $this->entityParents[$id] = (int) $record->classification_id;

                // Only the names the file actually used become match keys. An
                // Entity loaded because an account or a Place pointed at it is
                // context, not a candidate.
                if (isset($entityNames[(string) $record->name_normalized])) {
                    $this->entities[((int) $record->classification_id)."\0".$record->name_normalized][] = $id;
                }
            });

        // A Place is reachable inside a Classification through its origin
        // Entity or through any active assignment. Both are folded in here, so
        // the row loop never asks the difference — and a Place created before
        // sharing existed, whose only link is the backfilled one to its own
        // Entity, resolves exactly as it always did.
        foreach ($places as $place) {
            $id = (int) $place->id;
            $this->activePlaces[$id] = (bool) $place->is_active;
            $this->placeOrigins[$id] = (int) $place->entity_id;

            $classificationIds = [];
            $origin = $this->entityParents[(int) $place->entity_id] ?? null;
            if ($origin !== null) {
                $classificationIds[$origin] = true;
            }
            foreach ($placeAssignments[$id] ?? [] as $linkedEntityId) {
                if (isset($this->entityParents[$linkedEntityId])) {
                    $classificationIds[$this->entityParents[$linkedEntityId]] = true;
                }
            }

            /*
             * The map carries each match's activity rather than a bare `true`.
             *
             * Candidacy is then decided from that flag in `resolvePlace()`,
             * which is the single point the rule is enforced. Keeping retired
             * rows in the map — flagged, not dropped — is what lets the
             * resolver tell "this name is retired" apart from "this name is
             * unknown", and the two need different answers.
             */
            if (isset($placeNames[(string) $place->name_normalized])) {
                foreach (array_keys($classificationIds) as $classificationId) {
                    $this->places[$classificationId."\0".$place->name_normalized][$id] = (bool) $place->is_active;
                }
            }

            // Re-checked against the canonical pattern: MySQL's collation is
            // case-insensitive, so a corrupted lowercase row must not start
            // answering to a canonical code.
            if (PublicCode::isValid($place->public_code) && isset($codes[(string) $place->public_code])) {
                $this->placesByCode[(string) $place->public_code] = [
                    'id' => $id,
                    'classifications' => array_map('intval', array_keys($classificationIds)),
                    'is_active' => (bool) $place->is_active,
                ];
            }
        }
    }

    /**
     * @param  array<string,true>  $placeNames
     * @param  array<string,true>  $codes
     * @param  array<int,true>  $currentPlaceIds
     * @return Collection<int,DistributionPlace>
     */
    private function loadPlaces(array $placeNames, array $codes, array $currentPlaceIds)
    {
        if ($placeNames === [] && $codes === [] && $currentPlaceIds === []) {
            return DistributionPlace::query()->whereRaw('1 = 0')->get();
        }

        return DistributionPlace::query()
            ->where(function ($query) use ($placeNames, $codes, $currentPlaceIds): void {
                /*
                 * Retired rows are fetched too, deliberately.
                 *
                 * They are never candidates — `resolvePlace()` filters them —
                 * but the resolver still has to RECOGNISE them. A name whose
                 * only match is retired must answer `inactive_hierarchy` rather
                 * than "no such place", and it must not turn into a creation
                 * proposal: `places_parent_name_unique (entity_id,
                 * name_normalized)` counts retired rows, so proposing one would
                 * be an insert the database refuses.
                 *
                 * Filtering `is_active` in this query was tried and reverted for
                 * exactly that reason. Candidacy is decided in one place, and
                 * this is not it.
                 */
                if ($placeNames !== []) {
                    $query->orWhereIn('name_normalized', array_keys($placeNames));
                }
                if ($codes !== []) {
                    $query->orWhereIn('public_code', array_keys($codes));
                }
                if ($currentPlaceIds !== []) {
                    $query->orWhereIn('id', array_keys($currentPlaceIds));
                }
            })
            ->get(['id', 'entity_id', 'name_normalized', 'public_code', 'is_active']);
    }

    /**
     * @param  Collection<int,DistributionPlace>  $places
     * @param  array<int,true>  $currentPlaceIds
     * @return Collection<int,EntityDistributionPlaceAssignment>
     */
    private function activeAssignmentsFor($places, array $currentPlaceIds)
    {
        $ids = $currentPlaceIds;
        foreach ($places as $place) {
            $ids[(int) $place->id] = true;
        }
        if ($ids === []) {
            return EntityDistributionPlaceAssignment::query()->whereRaw('1 = 0')->get();
        }

        return EntityDistributionPlaceAssignment::query()
            ->whereIn('distribution_place_id', array_keys($ids))
            ->where('is_active', true)
            ->get(['entity_id', 'distribution_place_id']);
    }

    /**
     * Resolves one row against the primed maps, the actor's scope, and — for a
     * row that names an account the estate already has — that account.
     *
     * @param  array<string,mixed>  $row
     */
    public function resolve(array $row, SmartImportScope $scope, ?StarlinkAccount $current = null): HierarchyResolution
    {
        $warnings = [];

        $currentClassification = $current?->classification_id === null ? null : (int) $current->classification_id;
        $currentEntity = $current?->entity_id === null ? null : (int) $current->entity_id;
        $currentPlace = $current?->distribution_place_id === null ? null : (int) $current->distribution_place_id;

        // ---- classification ------------------------------------------------
        $rawClassification = $row['source_classification'] ?? null;
        $classificationName = $this->normalize($rawClassification);
        if ($classificationName === null && ! $this->isBlank($rawClassification)) {
            return HierarchyResolution::blocked(HierarchyResolution::MALFORMED_ROW);
        }

        $entityName = $this->normalize($row['source_entity'] ?? null);
        $placeName = $this->normalize($row['source_distribution_place'] ?? null);

        if ($scope->fixedClassificationId !== null) {
            // A scoped supervisor's classification is server-derived and fixed.
            // A name in the file is only ever checked AGAINST it; it can never
            // select a different one. A foreign name is a scope violation, and
            // the response says exactly that and nothing about the foreign
            // record.
            $classificationId = $scope->fixedClassificationId;
            if ($classificationName !== null
                && ! in_array($classificationId, $this->classifications[$classificationName] ?? [], true)) {
                return HierarchyResolution::blocked(HierarchyResolution::CLASSIFICATION_SCOPE);
            }
            // An account already sitting in another branch is not this actor's
            // to move, whatever the file says.
            if ($currentClassification !== null && $currentClassification !== $classificationId) {
                return HierarchyResolution::blocked(HierarchyResolution::CLASSIFICATION_SCOPE);
            }
        } elseif ($scope->allowedClassificationIds !== null) {
            /*
             * An actor confined to a SET of branches — an Intake Operator
             * serving more than one classification.
             *
             * The set cannot fill a blank cell the way one fixed branch can:
             * there is no single answer, and picking whichever came back first
             * would file the row against a branch nobody named. So a blank
             * falls back to the branch the account already sits in, and that
             * branch has to be one of theirs too — which is what stops a row
             * carrying nothing but an account number from re-homing somebody
             * else's estate.
             */
            $allowed = $scope->allowedClassificationIds;
            if ($classificationName === null) {
                $classificationId = $currentClassification;
            } else {
                $candidates = array_values(array_intersect($this->classifications[$classificationName] ?? [], $allowed));
                if (count($candidates) > 1) {
                    return HierarchyResolution::blocked(HierarchyResolution::AMBIGUOUS);
                }
                // Unknown here and foreign here answer the same way: a
                // confined actor learns nothing about what exists outside
                // their branches, including whether a name is one.
                $classificationId = $candidates[0] ?? null;
            }
            if ($classificationId === null || ! in_array($classificationId, $allowed, true)) {
                return HierarchyResolution::blocked(HierarchyResolution::CLASSIFICATION_SCOPE);
            }
            if ($currentClassification !== null && $currentClassification !== $classificationId) {
                return HierarchyResolution::blocked(HierarchyResolution::CLASSIFICATION_SCOPE);
            }
        } elseif ($classificationName !== null) {
            $candidates = $this->classifications[$classificationName] ?? [];
            if (count($candidates) > 1) {
                return HierarchyResolution::blocked(HierarchyResolution::AMBIGUOUS);
            }
            if ($candidates === []) {
                return $this->proposeWholeBranch($row, $scope, $classificationName, $entityName, $placeName, $warnings);
            }
            $classificationId = $candidates[0];
        } elseif ($this->instructs($row, 'classification')) {
            /*
             * The column is there and the cell is blank: clear it.
             *
             * This is the workbook-authoritative rule, and the Classification is
             * where it bites hardest — an Entity belongs to exactly one
             * Classification and a Place is reached through an Entity, so
             * clearing this necessarily invalidates everything under it. That
             * cascade is not written here: `$classificationId` being null makes
             * the Entity unresolvable below, which makes the Place
             * unresolvable in turn. One decision, and the levels beneath it
             * follow because they cannot do otherwise.
             */
            $classificationId = null;
            if ($currentClassification !== null) {
                $warnings[] = HierarchyResolution::WARN_CLEARED_BY_BLANK;
            }
        } else {
            // No column for this level, so the file said nothing about it.
            $classificationId = $currentClassification;
            if ($classificationId !== null) {
                $warnings[] = HierarchyResolution::WARN_PRESERVED;
            }
        }

        if ($classificationId !== null && ($this->activeClassifications[$classificationId] ?? true) === false) {
            return HierarchyResolution::blocked(HierarchyResolution::INACTIVE_HIERARCHY);
        }

        // ---- entity, inside that classification only -----------------------
        $entityId = null;

        if ($entityName !== null && $classificationId === null) {
            /*
             * An Entity name with no Classification to resolve it under.
             *
             * The same Entity name may exist in several Classifications, so
             * there is nothing to resolve it against and nothing safe to create
             * it under. What happens next depends on whether the file *said*
             * the Classification was empty or merely never mentioned it.
             */
            if ($this->instructs($row, 'classification')) {
                // It said so. That is a contradiction, and refusing the row is
                // the only answer that neither invents a parent nor throws the
                // Entity away.
                return HierarchyResolution::blocked(HierarchyResolution::CONTRADICTORY_HIERARCHY);
            }

            // The file has no Classification column, so it is silent rather
            // than contradictory. The rest of the row is still applied — an
            // account's name and serial are worth keeping — and the branch is
            // reported rather than guessed.
            $warnings[] = HierarchyResolution::WARN_ENTITY_NEEDS_CLASSIFICATION;
        } elseif ($entityName !== null) {
            $candidates = $this->entities[$classificationId."\0".$entityName] ?? [];
            if (count($candidates) > 1) {
                return HierarchyResolution::blocked(HierarchyResolution::AMBIGUOUS);
            }
            if ($candidates === []) {
                if (! $scope->canCreateEntities) {
                    return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
                }
                if ($placeName !== null && ! $scope->canCreatePlaces) {
                    return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
                }

                return HierarchyResolution::proposes(
                    $classificationId, null, null, $entityName, $placeName, $warnings,
                );
            }
            $entityId = $candidates[0];
            if (($this->activeEntities[$entityId] ?? true) === false) {
                return HierarchyResolution::blocked(HierarchyResolution::INACTIVE_HIERARCHY);
            }
        } elseif ($this->instructs($row, 'entity')) {
            // Column present, cell blank: the account has no Entity. The Place
            // is reached through the Entity, so it cannot survive either — see
            // resolvePlace(), which finds no link to stand on.
            if ($currentEntity !== null) {
                $warnings[] = HierarchyResolution::WARN_CLEARED_BY_BLANK;
            }
        } elseif ($currentEntity !== null) {
            // No Entity column at all, so the file said nothing. Kept only while
            // it is still inside the resolved Classification: an Entity belongs
            // to exactly one, so carrying it through a move would point the
            // account at a branch it is no longer in.
            if ($classificationId !== null && ($this->entityParents[$currentEntity] ?? null) === $classificationId) {
                $entityId = $currentEntity;
                $warnings[] = HierarchyResolution::WARN_PRESERVED;
            } else {
                $warnings[] = HierarchyResolution::WARN_RESET_BY_MOVE;
            }
        }

        // ---- place ---------------------------------------------------------
        return $this->resolvePlace(
            $row, $scope, $classificationId, $entityId, $currentPlace, $placeName, $warnings,
        );
    }

    /**
     * The Classification itself has to be created, so everything under it does too.
     *
     * @param  array<string,mixed>  $row
     * @param  list<string>  $warnings
     */
    private function proposeWholeBranch(
        array $row,
        SmartImportScope $scope,
        string $classificationName,
        ?string $entityName,
        ?string $placeName,
        array $warnings,
    ): HierarchyResolution {
        if (! $scope->canCreateClassifications) {
            return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
        }

        if ($placeName !== null && $entityName === null) {
            // Nothing to hang it from, and inventing an Entity from a Place name
            // is the one repair that must never happen. The same fork as the
            // resolved path: an emptied Entity cell contradicts the named Place,
            // an absent Entity column merely fails to mention one.
            if ($this->instructs($row, 'entity')) {
                return HierarchyResolution::blocked(HierarchyResolution::CONTRADICTORY_HIERARCHY);
            }

            $placeName = null;
            $warnings[] = HierarchyResolution::WARN_PLACE_NEEDS_ENTITY;
        }
        if ($entityName !== null && ! $scope->canCreateEntities) {
            return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
        }
        if ($placeName !== null && ! $scope->canCreatePlaces) {
            return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
        }

        return HierarchyResolution::proposes(
            null, null, $classificationName, $entityName, $placeName, self::unique($warnings),
        );
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  list<string>  $warnings
     */
    private function resolvePlace(
        array $row,
        SmartImportScope $scope,
        ?int $classificationId,
        ?int $entityId,
        ?int $currentPlace,
        ?string $placeName,
        array $warnings,
    ): HierarchyResolution {
        $rawCode = $row['source_distribution_place_public_code'] ?? null;
        $named = $placeName !== null || ! $this->isBlank($rawCode);

        if (! $named) {
            $placeId = null;

            if ($this->instructs($row, 'distribution_place')) {
                // Column present, cell blank: clear the Place and nothing else.
                // This is the one level with no descendants, so it is also the
                // only clear that cascades nowhere.
                if ($currentPlace !== null) {
                    $warnings[] = HierarchyResolution::WARN_CLEARED_BY_BLANK;
                }
            } elseif ($currentPlace !== null && $entityId !== null
                && isset($this->assignments[$entityId."\0".$currentPlace])) {
                // No Place column. Keep what the account has, but only while the
                // link that makes it reachable is still there.
                $placeId = $currentPlace;
                $warnings[] = HierarchyResolution::WARN_PRESERVED;
            } elseif ($currentPlace !== null) {
                $warnings[] = HierarchyResolution::WARN_RESET_BY_MOVE;
            }

            return HierarchyResolution::resolved(
                $classificationId, $entityId, $placeId, false, self::unique($warnings),
            );
        }

        if ($entityId === null || $classificationId === null) {
            /*
             * A Place is resolved and created inside an Entity, and there is
             * none. Same fork as the Entity above: did the file say the Entity
             * was empty, or does it simply have no such column?
             *
             * A shared Place makes this stricter rather than looser. A Place may
             * serve many Entities, so it can never say which one a row means —
             * that is precisely why an Entity is never inferred from it.
             */
            if ($this->instructs($row, 'entity')) {
                return HierarchyResolution::blocked(HierarchyResolution::CONTRADICTORY_HIERARCHY);
            }

            // Silent, not contradictory: the Place is dropped and said, never
            // blocked and never turned into an invented Entity.
            $warnings[] = HierarchyResolution::WARN_PLACE_NEEDS_ENTITY;

            return HierarchyResolution::resolved(
                $classificationId, $entityId, null, false, self::unique($warnings),
            );
        }

        $byCode = null;
        if (! $this->isBlank($rawCode)) {
            $code = PublicCode::normalize($rawCode);
            if ($code === null) {
                return HierarchyResolution::blocked(HierarchyResolution::INVALID_PUBLIC_CODE);
            }

            $found = $this->placesByCode[$code] ?? null;
            if ($found === null) {
                // A code nobody holds. Creating a place with a client-chosen
                // code is never allowed, so this needs a name-based proposal
                // and the server will generate the code itself.
                if ($placeName === null) {
                    return HierarchyResolution::blocked(HierarchyResolution::PLACE_NOT_FOUND);
                }
            } else {
                // The code found a place. That is a lookup, not permission: the
                // place still has to be reachable inside this Classification.
                if (! in_array($classificationId, $found['classifications'], true)) {
                    return HierarchyResolution::blocked(HierarchyResolution::PLACE_SCOPE);
                }
                if (! $found['is_active']) {
                    return HierarchyResolution::blocked(HierarchyResolution::INACTIVE_HIERARCHY);
                }
                $byCode = $found['id'];
            }
        }

        $byName = null;
        if ($placeName !== null) {
            $matched = $this->places[$classificationId."\0".$placeName] ?? [];

            /*
             * Retired Places are not candidates — at any stage, by any route.
             *
             * This one line is the rule. Activity used to be checked *after*
             * ambiguity had been decided, as a guard on the single winner: a
             * retired row could never be selected, but it was still counted.
             * Counting was the part that mattered, and the duplicate-Place
             * consolidation is what exposed it — retiring 144 rows made the
             * Preview worse, because a branch that had reached only its own row
             * now reached the canonical row *and* its own retired one.
             *
             * Filtering here rather than in the query is deliberate: the
             * retired rows still have to be visible below.
             */
            $candidates = array_keys(array_filter($matched));

            if ($candidates === [] && $matched !== []) {
                /*
                 * Every match is retired. Not "unknown", and not something to
                 * create: `places_parent_name_unique` counts retired rows, so a
                 * proposal here would be an insert the database refuses. The
                 * operator is told the name exists and is switched off.
                 */
                return HierarchyResolution::blocked(HierarchyResolution::INACTIVE_HIERARCHY);
            }

            if (count($candidates) > 1) {
                // Legacy duplicates, and the row named the branch. See
                // `narrowToEntity()` for why that is a lookup and not a guess.
                $candidates = $this->narrowToEntity($candidates, $entityId);
                if (count($candidates) !== 1) {
                    return HierarchyResolution::blocked(HierarchyResolution::AMBIGUOUS);
                }
            }
            $byName = $candidates[0] ?? null;
        }

        // Code and name each found a place, and they disagree. Neither wins:
        // the row is blocked, the place is not rewritten, and the response says
        // only that they conflict.
        if ($byCode !== null && $byName !== null && $byCode !== $byName) {
            return HierarchyResolution::blocked(HierarchyResolution::CODE_NAME_CONFLICT);
        }

        $placeId = $byCode ?? $byName;
        if ($placeId !== null) {
            if (($this->activePlaces[$placeId] ?? true) === false) {
                return HierarchyResolution::blocked(HierarchyResolution::INACTIVE_HIERARCHY);
            }

            // Reached inside the Classification, but this Entity may not be
            // linked to it yet — which is the ordinary case for a shared depot
            // gaining another branch. The link is a Place-management act.
            $needsAssignment = ! isset($this->assignments[$entityId."\0".$placeId]);
            if ($needsAssignment && ! $scope->canCreatePlaces) {
                return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
            }

            return HierarchyResolution::resolved(
                $classificationId, $entityId, $placeId, $needsAssignment, self::unique($warnings),
            );
        }

        if (! $scope->canCreatePlaces) {
            return HierarchyResolution::blocked(HierarchyResolution::REQUIRES_ADMIN);
        }

        return HierarchyResolution::proposes(
            $classificationId, $entityId, null, null, $placeName, self::unique($warnings),
        );
    }

    /** @param list<string> $warnings @return list<string> */
    private static function unique(array $warnings): array
    {
        return array_values(array_unique($warnings));
    }

    /**
     * The canonical normaliser, and only it.
     *
     * A second normalisation rule here would mean the import and the hierarchy
     * pages disagreed about whether two names are the same — which surfaces as
     * a duplicate record nobody asked for.
     */
    private function normalize(mixed $raw): ?string
    {
        if ($this->isBlank($raw)) {
            return null;
        }

        try {
            return NormalizedName::from((string) $raw)?->normalized;
        } catch (\InvalidArgumentException) {
            // Too long, or not normalisable. Not a match, and not an error the
            // caller needs the detail of.
            return null;
        }
    }

    private function isBlank(mixed $raw): bool
    {
        return $raw === null || (is_string($raw) && trim($raw) === '');
    }

    /**
     * Which of these Places the row's own Entity can actually reach.
     *
     * A compatibility rule for an estate that predates the shared-Place model.
     * One depot serving three branches should be one record with three
     * assignments; historically it was three `distribution_places` rows with
     * the same name, one per branch. Places resolve per Classification — which
     * is correct, and is what lets a genuinely shared depot resolve to a single
     * record — so those legacy rows collide and every row naming that depot was
     * refused as ambiguous.
     *
     * The refusal is right when nothing distinguishes the candidates. It is
     * wrong when the workbook has already said which branch the account is in:
     * the Entity was resolved from the row, and exactly one of the legacy rows
     * belongs to it. Choosing that one reads the data rather than picking
     * between equals.
     *
     * Reachability is the same union the Classification bucket is built from —
     * an active assignment, or the origin column — so this narrows an existing
     * answer and never widens it. `entity_id` still is not ownership; it is
     * consulted here only to tell duplicates apart, and only for candidates the
     * Classification lookup already returned.
     *
     * ## What this deliberately does not do
     *
     * It does not run at all unless there is more than one candidate, so
     * healthy data takes the unchanged path. It returns whatever it finds — the
     * caller demands **exactly one** and stays ambiguous for zero or for many.
     * There is no first-wins, no scoring, and no nearest match, because two
     * rows a branch can both reach are genuinely indistinguishable and merging
     * them is a master-data decision rather than an import one.
     *
     * @param  list<int>  $candidates
     * @return list<int>
     */
    private function narrowToEntity(array $candidates, int $entityId): array
    {
        return array_values(array_filter(
            $candidates,
            fn (int $placeId): bool => isset($this->assignments[$entityId."\0".$placeId])
                || ($this->placeOrigins[$placeId] ?? null) === $entityId,
        ));
    }

    /**
     * Does the file carry a column for this level, and so mean its blanks?
     *
     * The whole workbook-authoritative rule rests on this one distinction. A
     * blank cell in a column the file HAS is an instruction to clear; a level
     * the file has no column for is an omission and must leave the account
     * alone. Both arrive at the resolver as null, so the readers report which
     * columns existed and this reads their answer.
     *
     * Defaults to "not instructed" when the key is missing entirely, which is
     * the safe direction: an older caller that does not report presence gets
     * the preserving behaviour rather than silently clearing an estate.
     *
     * @param  array<string,mixed>  $row
     */
    private function instructs(array $row, string $level): bool
    {
        $present = $row['hierarchy_present'] ?? null;

        return is_array($present) && in_array($level, $present, true);
    }

    private function reset(): void
    {
        $this->classifications = [];
        $this->entities = [];
        $this->places = [];
        $this->placesByCode = [];
        $this->activeClassifications = [];
        $this->activeEntities = [];
        $this->activePlaces = [];
        $this->entityParents = [];
        $this->assignments = [];
        $this->placeOrigins = [];
    }
}
