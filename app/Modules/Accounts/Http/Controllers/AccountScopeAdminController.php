<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\ScopeGrantService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * One person's account scope, from the access page: the mode, the grants,
 * and the chooser that finds what to grant.
 *
 * Everything here — reads included — needs `starlink-accounts.scope-grants.manage`
 * (EXPLICIT_ONLY). Who can see which accounts is itself access-control data,
 * and a page that only hides its edit buttons would still answer the read.
 * Writes are authorised again inside `ScopeGrantService` under row locks; the
 * check here keeps the reads honest and never replaces that one.
 */
final class AccountScopeAdminController extends Controller
{
    private const LEVELS = ['classification', 'entity', 'distribution_place', 'account'];

    private const OPTIONS_LIMIT = 20;

    public function __construct(
        private readonly ScopeGrantService $grants,
        private readonly AccountScopeModeResolver $modes,
        private readonly PlatformPermissionService $permissions,
    ) {}

    public function show(Request $request, int $user): JsonResponse
    {
        if (! $this->mayManage($request)) {
            return $this->fail('permission_denied', 403);
        }
        $target = User::query()->notDeleted()->find($user);
        if ($target === null) {
            return $this->fail('user_not_found', 404);
        }

        return response()->json(['scope' => $this->shape($target)]);
    }

    public function setMode(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in([ScopeGrantService::MODE_INHERIT, AccountScopeModeResolver::MODE_ALL, AccountScopeModeResolver::MODE_RESTRICTED])],
        ]);
        $target = User::query()->notDeleted()->find($user);
        if ($target === null) {
            return $this->fail('user_not_found', 404);
        }

        try {
            $this->grants->setMode($this->actor($request), $target, $data['mode']);
        } catch (InvalidArgumentException $e) {
            return $this->failFor($e);
        }

        return response()->json(['scope' => $this->shape($target->fresh() ?? $target)]);
    }

    public function grant(Request $request, int $user): JsonResponse
    {
        return $this->mutate($request, $user, true);
    }

    public function revoke(Request $request, int $user): JsonResponse
    {
        return $this->mutate($request, $user, false);
    }

    /**
     * What may be granted at one level, searched by name — or, for accounts,
     * by account number, ACC, serial or name. Active hierarchy records only;
     * a grant into a retired branch would authorise nothing while reading as
     * though it did.
     */
    public function options(Request $request): JsonResponse
    {
        if (! $this->mayManage($request)) {
            return $this->fail('permission_denied', 403);
        }
        $data = $request->validate([
            'level' => ['required', Rule::in(self::LEVELS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $term = trim((string) ($data['q'] ?? ''));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $options = match ($data['level']) {
            'classification' => Classification::query()
                ->where('is_active', true)
                ->when($term !== '', fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$like]))
                ->orderBy('name')->limit(self::OPTIONS_LIMIT)->get()
                ->map(fn (Classification $row): array => ['id' => $row->id, 'label' => $row->name, 'sublabel' => null]),
            'entity' => Entity::query()->with('classification:id,name')
                ->where('is_active', true)
                ->when($term !== '', fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$like]))
                ->orderBy('name')->limit(self::OPTIONS_LIMIT)->get()
                ->map(fn (Entity $row): array => ['id' => $row->id, 'label' => $row->name, 'sublabel' => $row->classification?->name]),
            // A Place belongs to a Classification through the Entity it was
            // created under; that origin is shown only to tell two same-named
            // Places apart, never as ownership.
            'distribution_place' => DistributionPlace::query()->with('entity.classification:id,name')
                ->where('is_active', true)
                ->when($term !== '', fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$like]))
                ->orderBy('name')->limit(self::OPTIONS_LIMIT)->get()
                ->map(fn (DistributionPlace $row): array => ['id' => $row->id, 'label' => $row->name, 'sublabel' => $row->entity?->classification?->name]),
            default => StarlinkAccount::query()
                ->when($term !== '', fn ($query) => $query->where(function ($inner) use ($like, $term): void {
                    $inner->whereRaw("account_number LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("account_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhere('acc_number', $term)
                        ->orWhere('serial_number', $term);
                }))
                ->orderBy('account_number')->limit(self::OPTIONS_LIMIT)->get(['id', 'account_number', 'account_name'])
                ->map(fn (StarlinkAccount $row): array => ['id' => $row->id, 'label' => (string) $row->account_number, 'sublabel' => $row->account_name]),
        };

        return response()->json(['options' => $options->values()]);
    }

    private function mutate(Request $request, int $user, bool $grant): JsonResponse
    {
        $data = $request->validate([
            'level' => ['required', Rule::in(self::LEVELS)],
            'id' => ['required', 'integer', 'min:1'],
        ]);
        $target = User::query()->notDeleted()->find($user);
        if ($target === null) {
            return $this->fail('user_not_found', 404);
        }

        try {
            if ($grant) {
                $this->grants->grant($this->actor($request), $target, $data['level'], (int) $data['id']);
            } else {
                $this->grants->revoke($this->actor($request), $target, $data['level'], (int) $data['id']);
            }
        } catch (InvalidArgumentException $e) {
            return $this->failFor($e);
        }

        return response()->json(['scope' => $this->shape($target->fresh() ?? $target)]);
    }

    /** @return array<string,mixed> */
    private function shape(User $target): array
    {
        $rows = UserScopeGrant::query()
            ->with(['classification:id,name', 'entity:id,name', 'distributionPlace:id,name', 'starlinkAccount:id,account_number,account_name'])
            ->where('user_id', $target->id)
            ->orderBy('id')
            ->get();

        return [
            'user_id' => $target->id,
            'setting' => $target->account_scope_mode ?? ScopeGrantService::MODE_INHERIT,
            'effective_mode' => $this->modes->effectiveMode($target),
            'source' => $this->modes->source($target),
            'role_default' => $this->modes->roleDefault((string) $target->role),
            'is_assignment_role' => $this->modes->effectiveMode($target) === AccountScopeModeResolver::MODE_ASSIGNMENT,
            'grants' => $rows->map(fn (UserScopeGrant $row): array => [
                'level' => $row->level(),
                'id' => (int) ($row->classification_id ?? $row->entity_id ?? $row->distribution_place_id ?? $row->starlink_account_id),
                'label' => match ($row->level()) {
                    'classification' => $row->classification?->name,
                    'entity' => $row->entity?->name,
                    'distribution_place' => $row->distributionPlace?->name,
                    default => $row->starlinkAccount?->account_number,
                },
                'sublabel' => $row->level() === 'account' ? $row->starlinkAccount?->account_name : null,
            ])->values()->all(),
        ];
    }

    private function mayManage(Request $request): bool
    {
        $actor = $this->actor($request);

        return $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    private function failFor(InvalidArgumentException $e): JsonResponse
    {
        $code = $e->getMessage();

        return $this->fail($code, match ($code) {
            'permission_denied' => 403,
            'reference_not_found' => 404,
            'assignment_role_scope' => 409,
            default => 422,
        });
    }

    private function fail(string $code, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __('platform.access.'.$code)], $status);
    }
}
