<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates and maintains the Classification -> Entity -> Distribution Place
 * hierarchy, and resolves pending imported values onto real records.
 *
 * Master data is never created implicitly by an import: an unknown CSV value is
 * parked as a pending name until a human maps or creates it here. Auto-creating
 * would silently invent access-control boundaries.
 */
final class MasterDataService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
        private readonly DistributionPlacePublicCodeService $publicCodes,
    ) {}

    public function createClassification(User $actor, string $name, ?string $shortName = null, ?string $code = null): Classification
    {
        // Create is the one act the narrow reference-data key authorises. It is
        // accepted HERE and in the two creates below and nowhere else in this
        // class — `update()`, `setActive()` and `resolvePending()` still demand
        // the full manage key, which is what keeps "may add a branch" from
        // becoming "may rename or retire every branch".
        $this->authorizeAny($actor, [
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE,
        ]);
        $normalized = $this->normalize($name);

        return DB::transaction(function () use ($actor, $normalized, $shortName, $code): Classification {
            if (Classification::query()->where('name_normalized', $normalized->normalized)->exists()) {
                throw new InvalidArgumentException('duplicate_name');
            }
            $record = new Classification;
            $record->forceFill([
                'name' => $normalized->value,
                'name_normalized' => $normalized->normalized,
                'short_name' => $shortName,
                'code' => $code,
                'is_active' => true,
                'created_by_user_id' => $actor->id,
            ])->save();

            $this->audit->success('accounts', 'master-data.classification.created', $actor, [
                'classification_id' => $record->id,
                'name' => $record->name,
            ]);

            return $record;
        }, 3);
    }

    public function createEntity(User $actor, int $classificationId, string $name, ?string $shortName = null, ?string $code = null): Entity
    {
        $this->authorizeScoped(
            $actor,
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN,
            $classificationId,
            PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE,
        );
        $normalized = $this->normalize($name);

        return DB::transaction(function () use ($actor, $classificationId, $normalized, $shortName, $code): Entity {
            $classification = Classification::query()->lockForUpdate()->find($classificationId);
            if ($classification === null || ! $classification->is_active) {
                throw new InvalidArgumentException('classification_not_found');
            }
            $exists = Entity::query()
                ->where('classification_id', $classification->id)
                ->where('name_normalized', $normalized->normalized)->exists();
            if ($exists) {
                throw new InvalidArgumentException('duplicate_name');
            }
            $record = new Entity;
            $record->forceFill([
                'classification_id' => $classification->id,
                'name' => $normalized->value,
                'name_normalized' => $normalized->normalized,
                'short_name' => $shortName,
                'code' => $code,
                'is_active' => true,
                'created_by_user_id' => $actor->id,
            ])->save();

            $this->audit->success('accounts', 'master-data.entity.created', $actor, [
                'entity_id' => $record->id,
                'classification_id' => $classification->id,
                'name' => $record->name,
            ]);

            return $record;
        }, 3);
    }

    public function createDistributionPlace(User $actor, int $entityId, string $name, ?string $shortName = null, ?string $code = null): DistributionPlace
    {
        // The place's classification is its entity's. Resolved before the
        // permission check so a scoped actor cannot reach a foreign branch by
        // naming one of its entities.
        $this->authorizeScoped(
            $actor,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN,
            Entity::query()->whereKey($entityId)->value('classification_id'),
            PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE,
        );
        $normalized = $this->normalize($name);

        return DB::transaction(function () use ($actor, $entityId, $normalized, $shortName, $code): DistributionPlace {
            $entity = Entity::query()->lockForUpdate()->find($entityId);
            if ($entity === null || ! $entity->is_active) {
                throw new InvalidArgumentException('entity_not_found');
            }
            $exists = DistributionPlace::query()
                ->where('entity_id', $entity->id)
                ->where('name_normalized', $normalized->normalized)->exists();
            if ($exists) {
                throw new InvalidArgumentException('duplicate_name');
            }
            $record = new DistributionPlace;
            $record->forceFill([
                'entity_id' => $entity->id,
                'name' => $normalized->value,
                'name_normalized' => $normalized->normalized,
                'short_name' => $shortName,
                'code' => $code,
                'is_active' => true,
                'created_by_user_id' => $actor->id,
            ])->save();

            // The public code is issued here, by the server, inside the same
            // transaction — never taken from the payload and never optional.
            // If it cannot be issued the place does not exist either, which is
            // the only way to guarantee no row is ever created without one.
            //
            // `$code` above is the legacy operator-typed label and is a
            // different column; the two are never confused because the public
            // code has no parameter to arrive through.
            $this->publicCodes->assign($record);
            $this->publicCodes->auditAssignment($actor, $record);

            $this->audit->success('accounts', 'master-data.distribution_place.created', $actor, [
                'distribution_place_id' => $record->id,
                'entity_id' => $entity->id,
                'name' => $record->name,
            ]);

            return $record;
        }, 3);
    }

    /**
     * Applies a pending imported value to every account carrying the same hash.
     * Bulk by design: the operator confirms one mapping and it clears the whole
     * group, which is why the caller must obtain explicit confirmation first.
     *
     * @return int number of accounts updated
     */
    public function resolvePending(User $actor, string $level, string $hash, int $targetId): int
    {
        $permission = match ($level) {
            'classification' => PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            'entity' => PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            'distribution_place' => PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
            default => throw new InvalidArgumentException('invalid_level'),
        };
        $this->authorize($actor, $permission);

        return DB::transaction(function () use ($actor, $level, $hash, $targetId): int {
            [$hashColumn, $nameColumn, $idColumn, $model] = match ($level) {
                'classification' => ['pending_classification_hash', 'pending_classification_name', 'classification_id', Classification::class],
                'entity' => ['pending_entity_hash', 'pending_entity_name', 'entity_id', Entity::class],
                default => ['pending_distribution_place_hash', 'pending_distribution_place_name', 'distribution_place_id', DistributionPlace::class],
            };

            $target = $model::query()->find($targetId);
            if ($target === null || ! $target->is_active) {
                throw new InvalidArgumentException('target_not_found');
            }

            $updated = StarlinkAccount::query()
                ->where($hashColumn, $hash)
                ->update([
                    $idColumn => $target->id,
                    $hashColumn => null,
                    $nameColumn => null,
                    'updated_by_user_id' => $actor->id,
                ]);

            $this->audit->success('accounts', "master-data.{$level}.pending_resolved", $actor, [
                'target_id' => $target->id,
                'pending_hash' => $hash,
                'accounts_updated' => $updated,
            ]);

            return $updated;
        }, 3);
    }

    /**
     * Renames a record and/or updates its optional labels. The parent is
     * deliberately not editable here: moving a child between parents rewrites
     * the meaning of every account beneath it and needs its own audited
     * operation, not a rename form.
     *
     * @param  array{name?:string,short_name?:?string,code?:?string}  $data
     */
    public function update(User $actor, string $level, int $id, array $data): Model
    {
        $this->authorizeScoped(
            $actor,
            $this->permissionFor($level),
            $this->ownPermissionFor($level),
            $this->classificationOf($level, $id),
        );

        return DB::transaction(function () use ($actor, $level, $id, $data): Model {
            $record = $this->modelFor($level)::query()->lockForUpdate()->find($id);
            if ($record === null) {
                throw new InvalidArgumentException('target_not_found');
            }

            $before = $this->auditableState($level, $record);

            if (array_key_exists('name', $data)) {
                $normalized = $this->normalize($data['name']);
                $duplicate = $this->modelFor($level)::query()
                    ->where('name_normalized', $normalized->normalized)
                    ->whereKeyNot($record->getKey());
                if ($level === 'entity') {
                    $duplicate->where('classification_id', $record->classification_id);
                }
                if ($level === 'distribution_place') {
                    $duplicate->where('entity_id', $record->entity_id);
                }
                if ($duplicate->exists()) {
                    throw new InvalidArgumentException('duplicate_name');
                }
                $record->name = $normalized->value;
            }
            foreach (['short_name', 'code'] as $optional) {
                if (array_key_exists($optional, $data)) {
                    $record->{$optional} = $data[$optional];
                }
            }

            /*
             * Whether this branch's Entities may be named in Telegram.
             *
             * Routed through this method rather than given an endpoint of its
             * own, so it inherits the authorisation, the row lock and the audit
             * entry that every other Classification edit already gets. A second
             * update path is a second place for the scope check to drift.
             *
             * Classification only. An Entity or a Place has no such setting,
             * and silently accepting the key for them would make a caller
             * believe they had configured something.
             */
            if ($level === 'classification' && array_key_exists('telegram_show_entity_names', $data)) {
                $record->telegram_show_entity_names = (bool) $data['telegram_show_entity_names'];
            }

            /*
             * Whether this Classification's New Activations ask «رقم الكتاب».
             * The same route for the same reason: it changes what every one
             * of its senders is asked, so it gets this edit's authorisation,
             * row lock and audit entry rather than a path of its own.
             */
            if ($level === 'classification' && array_key_exists('new_activation_book_number_enabled', $data)) {
                $record->new_activation_book_number_enabled = (bool) $data['new_activation_book_number_enabled'];
            }

            $record->save();

            $this->audit->success('accounts', "master-data.{$level}.updated", $actor, [
                'id' => $record->getKey(),
                'before' => $before,
                'after' => $this->auditableState($level, $record),
            ]);

            return $record;
        }, 3);
    }

    /**
     * The fields an update is allowed to change, for the audit trail.
     *
     * Read before and after the write from one place, so a field added to the
     * update above cannot be forgotten here — an audit entry that reports
     * `before` and `after` while omitting the field that changed is worse than
     * no entry: it looks like a complete record of an edit that did nothing.
     *
     * @return array<string,mixed>
     */
    private function auditableState(string $level, Model $record): array
    {
        $state = [
            'name' => $record->name,
            'short_name' => $record->short_name,
            'code' => $record->code,
        ];

        if ($level === 'classification') {
            $state['telegram_show_entity_names'] = (bool) $record->telegram_show_entity_names;
            $state['new_activation_book_number_enabled'] = (bool) $record->new_activation_book_number_enabled;
        }

        return $state;
    }

    public function setActive(User $actor, string $level, int $id, bool $isActive): void
    {
        $permission = match ($level) {
            'classification' => PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            'entity' => PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            'distribution_place' => PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
            default => throw new InvalidArgumentException('invalid_level'),
        };
        $this->authorizeScoped($actor, $permission, $this->ownPermissionFor($level), $this->classificationOf($level, $id));

        $model = match ($level) {
            'classification' => Classification::class,
            'entity' => Entity::class,
            default => DistributionPlace::class,
        };

        DB::transaction(function () use ($actor, $model, $id, $isActive, $level): void {
            $record = $model::query()->lockForUpdate()->find($id);
            if ($record === null) {
                throw new InvalidArgumentException('target_not_found');
            }
            $record->forceFill(['is_active' => $isActive])->save();
            $this->audit->success('accounts', "master-data.{$level}.".($isActive ? 'activated' : 'deactivated'), $actor, [
                'id' => $record->id,
                'name' => $record->name,
            ]);
        }, 3);
    }

    /** @return class-string<Model> */
    private function modelFor(string $level): string
    {
        return match ($level) {
            'classification' => Classification::class,
            'entity' => Entity::class,
            'distribution_place' => DistributionPlace::class,
            default => throw new InvalidArgumentException('invalid_level'),
        };
    }

    private function permissionFor(string $level): string
    {
        return match ($level) {
            'classification' => PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            'entity' => PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            'distribution_place' => PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
            default => throw new InvalidArgumentException('invalid_level'),
        };
    }

    /**
     * Deactivation is the safe alternative to deletion: existing accounts and
     * submissions keep resolving the name, but nothing new can be attached.
     */
    public function assertNotReferenced(string $level, int $id): void
    {
        $referenced = match ($level) {
            'classification' => Entity::query()->where('classification_id', $id)->exists()
                || StarlinkAccount::query()->where('classification_id', $id)->exists(),
            'entity' => DistributionPlace::query()->where('entity_id', $id)->exists()
                || StarlinkAccount::query()->where('entity_id', $id)->exists(),
            default => StarlinkAccount::query()->where('distribution_place_id', $id)->exists(),
        };
        if ($referenced) {
            throw new InvalidArgumentException('record_in_use');
        }
    }

    private function normalize(string $name): NormalizedName
    {
        $normalized = NormalizedName::from($name);
        if ($normalized === null) {
            throw new InvalidArgumentException('invalid_name');
        }

        return $normalized;
    }

    /**
     * The classification a record belongs to, or null for a classification
     * itself — nothing scopes a classification but the global permission.
     */
    private function classificationOf(string $level, int $id): ?int
    {
        return match ($level) {
            'entity' => Entity::query()->whereKey($id)->value('classification_id'),
            'distribution_place' => DistributionPlace::query()->whereKey($id)
                ->join('entities', 'entities.id', '=', 'distribution_places.entity_id')
                ->value('entities.classification_id'),
            default => null,
        };
    }

    /** @return ?string null where no own-classification variant exists */
    private function ownPermissionFor(string $level): ?string
    {
        return match ($level) {
            'entity' => PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN,
            'distribution_place' => PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN,
            // Deliberately none. A classification supervisor administering the
            // classification it is assigned to could rename, deactivate or
            // otherwise reshape its own authorisation boundary.
            default => null,
        };
    }

    /**
     * Global permission, or the own-classification one plus a match.
     *
     * The actor's classification is re-resolved from its own assignment on
     * every call — never taken from the request — and an assignment that is
     * missing, duplicated, at the wrong level or deactivated resolves to null
     * and denies. A target whose classification cannot be determined denies
     * too: a scoped actor may not act on a record whose branch is unknown.
     */
    /**
     * @param  string|null  $createPermission  a narrow key that authorises CREATION
     *                                         at this level, estate-wide. Passed only
     *                                         by the create methods; an update never
     *                                         offers one.
     */
    private function authorizeScoped(User $actor, string $globalPermission, ?string $ownPermission, ?int $targetClassificationId, ?string $createPermission = null): void
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || $canonical->isDisabled()) {
            $this->denyChange($canonical, $globalPermission);
        }
        if ($this->permissions->allows($canonical, $globalPermission)) {
            return;
        }
        if ($createPermission !== null && $this->permissions->allows($canonical, $createPermission)) {
            return;
        }
        if ($ownPermission === null || ! $this->permissions->allows($canonical, $ownPermission)) {
            $this->denyChange($canonical, $globalPermission);
        }

        $actorClassificationId = $this->assignments->classificationIdFor($canonical);
        if ($actorClassificationId === null
            || $targetClassificationId === null
            || $actorClassificationId !== (int) $targetClassificationId) {
            $this->denyChange($canonical, $ownPermission);
        }
    }

    private function denyChange(?User $actor, string $permission): never
    {
        $this->audit->denied('accounts', 'master-data.change_denied', $actor, ['permission' => $permission]);

        throw new InvalidArgumentException('permission_denied');
    }

    /**
     * Any one of these permissions is enough.
     *
     * The denial names the FIRST — the one an administrator would normally
     * grant — so the audit row and the operator's message point at the usual
     * answer rather than at whichever alternative happened to be listed last.
     *
     * @param  list<string>  $permissions
     */
    private function authorizeAny(User $actor, array $permissions): void
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical !== null && ! $canonical->isDisabled()) {
            foreach ($permissions as $permission) {
                if ($this->permissions->allows($canonical, $permission)) {
                    return;
                }
            }
        }

        $this->denyChange($canonical, $permissions[0]);
    }

    private function authorize(User $actor, string $permission): void
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || $canonical->isDisabled() || ! $this->permissions->allows($canonical, $permission)) {
            $this->audit->denied('accounts', 'master-data.change_denied', $canonical, ['permission' => $permission]);
            throw new InvalidArgumentException('permission_denied');
        }
    }
}
