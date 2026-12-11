<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\ValueObjects\PublicCode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Read side of the hierarchy administration pages.
 *
 * Counts are computed with withCount rather than per-row queries so a list of
 * two hundred entities stays one query, not two hundred and one.
 */
final class MasterDataQueryService
{
    public const LEVELS = ['classifications', 'entities', 'distribution-places'];

    /**
     * @param  array<string,mixed>  $filters
     * @param  bool  $mayReadPublicCodes  whether this caller is allowed to
     *                                    resolve a Distribution Place by its
     *                                    public code — see the note below
     * @param  int|null  $confineAssignmentsTo  a scoped viewer's Classification —
     *                                          see `distributionPlacesQuery()`
     * @return LengthAwarePaginator<int,Model>
     */
    public function paginate(string $level, array $filters, bool $mayReadPublicCodes = false, ?int $confineAssignmentsTo = null): LengthAwarePaginator
    {
        $query = $this->baseQuery($level, boundedAssignmentPreview: true, confineAssignmentsTo: $confineAssignmentsTo);

        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            // A Distribution Place can be looked up by the code somebody read
            // off a screen or a printout. The code is matched exactly and only
            // when the input is canonically a code — six characters from the
            // approved alphabet, uppercased. Anything else, including a partial
            // code, is an ordinary name search and nothing more.
            //
            // The two are OR'd rather than branched so name search is never
            // disabled: a place genuinely named `7KM4QX` still matches by name.
            //
            // `$mayReadPublicCodes` is a separate parameter and not a key in
            // `$filters` on purpose. `$filters` comes from the request, and a
            // caller who could put this in it could turn the lookup on for
            // themselves. It arrives here already decided by the controller,
            // from the actor's permissions.
            //
            // Withholding the response field was not enough on its own. A
            // caller who cannot read codes but *can* reach this list would
            // still have learned the mapping from the result: submit a code,
            // receive the one place that holds it, read its name. The column
            // therefore never enters the SQL for such a caller, so a known code
            // and an unknown string produce the same rows, the same total and
            // the same page — there is nothing to compare.
            $publicCode = $mayReadPublicCodes && in_array($level, ['entities', 'distribution-places'], true)
                ? PublicCode::normalize($search)
                : null;

            $query->where(function (Builder $inner) use ($search, $publicCode): void {
                $inner->where('name', 'like', '%'.$search.'%');
                if ($publicCode !== null) {
                    $inner->orWhere('public_code', $publicCode);
                }
            });
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        // Used to confine a scoped actor's classification list to its own.
        if (($filters['id'] ?? null) !== null) {
            $query->whereKey((int) $filters['id']);
        }

        if ($level === 'entities' && ($filters['classification_id'] ?? null) !== null) {
            $query->where('classification_id', (int) $filters['classification_id']);
        }
        if ($level === 'distribution-places') {
            if (($filters['entity_id'] ?? null) !== null) {
                $entityId = (int) $filters['entity_id'];
                $query->whereHas('entityAssignments', fn (Builder $q) => $q
                    ->where('entity_id', $entityId)
                    ->where('is_active', true));
            }
            if (($filters['classification_id'] ?? null) !== null) {
                $classificationId = (int) $filters['classification_id'];
                $query->whereHas('entityAssignments', fn (Builder $q) => $q
                    ->where('is_active', true)
                    ->whereHas('entity', fn (Builder $entity) => $entity
                        ->where('classification_id', $classificationId)));
            }
        }

        return $query->orderBy('name_normalized')
            ->paginate((int) ($filters['per_page'] ?? 25))
            ->withQueryString();
    }

    /** @return Builder<Model> */
    public function baseQuery(string $level, bool $boundedAssignmentPreview = false, ?int $confineAssignmentsTo = null): Builder
    {
        return match ($level) {
            'classifications' => Classification::query()
                ->withCount(['entities', 'accounts', 'distributionPlaces'])
                ->with('createdBy:id,name'),
            'entities' => Entity::query()
                ->withCount(['distributionPlaces', 'accounts'])
                ->with(['classification:id,name,is_active', 'createdBy:id,name']),
            'distribution-places' => $this->distributionPlacesQuery($boundedAssignmentPreview, $confineAssignmentsTo),
            default => throw new InvalidArgumentException('invalid_level'),
        };
    }

    /**
     * `$confineAssignmentsTo` is a scoped viewer's own Classification. A Place
     * a global manager shared across Classifications is visible to a scoped
     * Supervisor because one of THEIR Entities uses it — and that is no reason
     * to show them which other companies' branches use it too. Confined, the
     * relationships loaded and the count reported are their Classification's
     * alone; unconfined (null) is everybody's, as before.
     *
     * @return Builder<DistributionPlace>
     */
    private function distributionPlacesQuery(bool $boundedAssignmentPreview, ?int $confineAssignmentsTo = null): Builder
    {
        // Untyped: an eager-load constraint receives the relation, a count
        // constraint the builder, and this narrows both the same way.
        $confine = fn ($q) => $confineAssignmentsTo === null
            ? $q
            : $q->whereHas('entity', fn (Builder $entity) => $entity->where('classification_id', $confineAssignmentsTo));

        $relations = [
            // `entity` is the legacy origin and remains loaded only for
            // compatibility fields. Current membership is the assignment
            // relation below.
            'entity:id,name,is_active,classification_id',
            'entity.classification:id,name',
            'entityAssignments.entity:id,name,is_active,classification_id',
            'createdBy:id,name',
        ];

        if ($boundedAssignmentPreview) {
            // The list renders three names and an authoritative count. Keep
            // that preview bounded even when a Place has hundreds of current
            // or retired relationships; detail still loads the full history.
            $relations['entityAssignments'] = fn ($q) => $confine($q
                ->where('is_active', true)
                ->orderBy('entity_id'))
                ->limit(3);
        } elseif ($confineAssignmentsTo !== null) {
            $relations['entityAssignments'] = fn ($q) => $confine($q);
        }

        return DistributionPlace::query()
            ->withCount([
                'accounts',
                'entityAssignments as entities_count' => fn (Builder $q) => $confine($q->where('is_active', true)),
            ])
            ->with($relations);
    }

    public function find(string $level, int $id, ?int $confineAssignmentsTo = null): ?Model
    {
        return $this->baseQuery($level, confineAssignmentsTo: $confineAssignmentsTo)->whereKey($id)->first();
    }

    /**
     * Direct grants on this record, plus the count of users who reach it by
     * inheritance from an ancestor.
     *
     * @return array{direct:list<array<string,mixed>>,inherited:list<array<string,mixed>>}
     */
    public function assignedUsers(string $level, Model $record): array
    {
        $column = $this->grantColumn($level);

        $direct = UserScopeGrant::query()
            ->where($column, $record->getKey())
            ->with(['user:id,name,email,disabled_at', 'grantedBy:id,name'])
            ->get()
            ->map(fn (UserScopeGrant $grant): array => [
                'grant_id' => $grant->id,
                'user_id' => $grant->user_id,
                'name' => $grant->user?->name,
                'email' => $grant->user?->email,
                'is_disabled' => $grant->user?->disabled_at !== null,
                'granted_by' => $grant->grantedBy?->name,
                'granted_at' => $grant->granted_at?->toIso8601String(),
                'source' => 'direct',
            ])->values()->all();

        return ['direct' => $direct, 'inherited' => $this->inheritedUsers($level, $record)];
    }

    /** @return list<array<string,mixed>> */
    private function inheritedUsers(string $level, Model $record): array
    {
        // A shared place inherits from every Entity it currently serves and
        // their Classifications; an entity inherits from its classification;
        // a classification inherits from nothing.
        $ancestors = [];
        if ($level === 'entities') {
            $ancestors['classification_id'] = [$record->classification_id];
        }
        if ($level === 'distribution-places') {
            $assignments = $record->entityAssignments->where('is_active', true);
            $ancestors['entity_id'] = $assignments->pluck('entity_id')->unique()->values()->all();
            $ancestors['classification_id'] = $assignments
                ->pluck('entity.classification_id')->filter()->unique()->values()->all();
        }
        if ($ancestors === []) {
            return [];
        }

        $query = UserScopeGrant::query()->with(['user:id,name,email,disabled_at', 'grantedBy:id,name']);
        $query->where(function (Builder $outer) use ($ancestors): void {
            foreach ($ancestors as $column => $ids) {
                $outer->orWhereIn($column, $ids);
            }
        });

        return $query->get()->map(fn (UserScopeGrant $grant): array => [
            'grant_id' => $grant->id,
            'user_id' => $grant->user_id,
            'name' => $grant->user?->name,
            'email' => $grant->user?->email,
            'is_disabled' => $grant->user?->disabled_at !== null,
            'granted_by' => $grant->grantedBy?->name,
            'granted_at' => $grant->granted_at?->toIso8601String(),
            'source' => $grant->classification_id !== null ? 'classification' : 'entity',
        ])->values()->all();
    }

    /**
     * Active administrators, counted by role. It does not try to count
     * everybody whose effective account scope mode is `all` — that is a
     * per-person answer from `AccountScopeModeResolver`, not a role count.
     */
    public function globalViewers(): int
    {
        return User::query()->whereNull('disabled_at')->where('role', User::ROLE_ADMIN)->count();
    }

    public function grantColumn(string $level): string
    {
        return match ($level) {
            'classifications' => 'classification_id',
            'entities' => 'entity_id',
            'distribution-places' => 'distribution_place_id',
            default => throw new InvalidArgumentException('invalid_level'),
        };
    }

    /** Maps a route segment to the singular level name the services expect. */
    public function singular(string $level): string
    {
        return match ($level) {
            'classifications' => 'classification',
            'entities' => 'entity',
            'distribution-places' => 'distribution_place',
            default => throw new InvalidArgumentException('invalid_level'),
        };
    }
}
