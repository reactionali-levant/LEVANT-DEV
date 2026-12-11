<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\MasterDataService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Cascading hierarchy options plus inline creation and pending-value mapping.
 *
 * Options are scoped: a user only ever sees the classifications, entities and
 * places they may actually assign an account to. The dropdown filtering in the
 * SPA is a convenience — this endpoint and HierarchyValidator are the control.
 */
final class MasterDataController extends Controller
{
    private const LEVELS = ['classification', 'entity', 'distribution_place'];

    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'classification_not_found' => 404,
        'entity_not_found' => 404,
        'target_not_found' => 404,
    ];

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AccountScopeResolver $resolver,
        private readonly MasterDataService $masterData,
    ) {}

    public function classificationOptions(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }
        $actor = $this->actor($request);
        $allowed = $this->resolver->assignableClassificationIds($actor);

        $query = Classification::query()->where('is_active', true);
        if ($allowed !== null) {
            $query->whereIn('id', $allowed);
        }

        return response()->json(['options' => $this->options($query, $request)]);
    }

    public function entityOptions(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }
        $data = $request->validate(['classification_id' => ['required', 'integer', 'min:1']]);
        $actor = $this->actor($request);
        $allowed = $this->resolver->assignableEntityIds($actor);

        $query = Entity::query()
            ->where('is_active', true)
            ->where('classification_id', $data['classification_id']);
        if ($allowed !== null) {
            $query->whereIn('id', $allowed);
        }

        /*
         * Whether THIS reader may file an account at the Entity with no Place.
         * An Entity reached only through a Place grant is offered so the
         * cascade can reach that Place, but filing above the Place would make
         * an account its author cannot see — `HierarchyValidator` refuses it
         * with `distribution_place_required`. The flag lets the form say so
         * before Save instead of after; the server still decides.
         */
        $wide = $this->resolver->entityWideIds($actor);
        $options = array_map(
            fn (array $option): array => $option + [
                'requires_place' => $wide !== null && ! in_array($option['id'], $wide, true),
            ],
            $this->options($query, $request),
        );

        return response()->json(['options' => $options]);
    }

    public function distributionPlaceOptions(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }
        $data = $request->validate(['entity_id' => ['required', 'integer', 'min:1']]);
        $actor = $this->actor($request);
        $allowed = $this->resolver->assignablePlaceIds($actor);

        /*
         * The assignments table, not `distribution_places.entity_id`.
         *
         * An Entity has MANY Places. The column records only the Entity a Place
         * was first created under, so a depot serving fifty branches is one row
         * there and fifty here — and filtering by it silently returns at most
         * the Places that happen to have originated under this Entity. That is
         * a many-to-many relationship rendered as a one-to-many list, with no
         * error to notice: an operator saw one option where two branches were
         * linked, and the second Place had not been deleted, deactivated or
         * replaced by anything. It was never asked for.
         *
         * `whereHas` and not a join, deliberately: a Place shared with several
         * Entities carries several assignment rows, and a join would return it
         * once per row. The admin Distribution Places table and
         * `HierarchyValidator` already read this table, so this is the third
         * reader agreeing rather than a new rule — and the validator accepting
         * what the dropdown would not offer is what made the defect survivable.
         */
        $query = DistributionPlace::query()
            ->where('is_active', true)
            ->whereHas('entityAssignments', function ($assignment) use ($data): void {
                $assignment->where('entity_id', $data['entity_id'])->where('is_active', true);
            });
        if ($allowed !== null) {
            $query->whereIn('id', $allowed);
        }

        return response()->json(['options' => $this->options($query, $request)]);
    }

    public function storeClassification(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'short_name' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $record = $this->masterData->createClassification(
                $this->actor($request), $data['name'], $data['short_name'] ?? null, $data['code'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json(['option' => ['id' => $record->id, 'name' => $record->name]], 201);
    }

    public function storeEntity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'classification_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:160'],
            'short_name' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $record = $this->masterData->createEntity(
                $this->actor($request), (int) $data['classification_id'],
                $data['name'], $data['short_name'] ?? null, $data['code'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json(['option' => ['id' => $record->id, 'name' => $record->name]], 201);
    }

    public function storeDistributionPlace(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:160'],
            'short_name' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $record = $this->masterData->createDistributionPlace(
                $this->actor($request), (int) $data['entity_id'],
                $data['name'], $data['short_name'] ?? null, $data['code'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json(['option' => ['id' => $record->id, 'name' => $record->name]], 201);
    }

    /**
     * Unresolved imported hierarchy values, grouped by their normalised hash so
     * the operator maps a whole group in one confirmed action.
     */
    public function pending(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }
        $data = $request->validate(['level' => ['required', Rule::in(self::LEVELS)]]);
        [$hashColumn, $nameColumn] = $this->pendingColumns($data['level']);

        $rows = $this->resolver->apply(StarlinkAccount::query(), $this->actor($request))
            ->whereNotNull($hashColumn)
            ->select($hashColumn, $nameColumn)
            ->selectRaw('COUNT(*) as account_count')
            ->groupBy($hashColumn, $nameColumn)
            ->orderBy($nameColumn)
            ->get()
            ->map(fn ($row): array => [
                'hash' => $row->{$hashColumn},
                'name' => $row->{$nameColumn},
                'account_count' => (int) $row->account_count,
            ])->all();

        return response()->json(['items' => $rows]);
    }

    /**
     * Applies one mapping to every account carrying the same pending hash. The
     * SPA must confirm explicitly first — this is a bulk write.
     */
    public function resolvePending(Request $request): JsonResponse
    {
        $data = $request->validate([
            'level' => ['required', Rule::in(self::LEVELS)],
            'hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'target_id' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $updated = $this->masterData->resolvePending(
                $this->actor($request), $data['level'], $data['hash'], (int) $data['target_id'],
            );
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json(['accounts_updated' => $updated]);
    }

    /** @return array{0:string,1:string} */
    private function pendingColumns(string $level): array
    {
        return match ($level) {
            'classification' => ['pending_classification_hash', 'pending_classification_name'],
            'entity' => ['pending_entity_hash', 'pending_entity_name'],
            default => ['pending_distribution_place_hash', 'pending_distribution_place_name'],
        };
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return list<array{id:int,name:string}>
     */
    private function options(Builder $query, Request $request): array
    {
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query->orderBy('name_normalized')->limit(200)
            ->get(['id', 'name'])
            ->map(fn ($row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    private function canView(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null && $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_VIEW);
    }

    private function failFromService(InvalidArgumentException $e): JsonResponse
    {
        return $this->fail($e->getMessage(), self::ERROR_STATUS[$e->getMessage()] ?? 422);
    }

    private function fail(string $code, int $status): JsonResponse
    {
        return response()->json(['code' => $code], $status);
    }
}
