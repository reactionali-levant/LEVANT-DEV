<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Http\Requests\StoreStarlinkAccountRequest;
use App\Modules\Accounts\Http\Requests\UpdateStarlinkAccountRequest;
use App\Modules\Accounts\Http\Resources\StarlinkAccountResource;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\AccountListFilters;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\NaturalAccountNumberOrder;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The unified account API. One table, one controller, one page behind it.
 *
 * Every read goes through AccountScopeResolver; every write goes through
 * UnifiedAccountService, which owns the per-field permission checks. This
 * controller stays thin: validate shape, delegate, map error codes.
 */
final class StarlinkAccountController extends Controller
{
    /** Service error code => HTTP status. Mirrors .claude/rules/api-contract.md. */
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'account_outside_scope' => 403,
        'hierarchy_outside_scope' => 403,
        'classification_not_found' => 404,
        'entity_not_found' => 404,
        'distribution_place_not_found' => 404,
        'target_not_found' => 404,
        'reference_not_found' => 404,
    ];

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AccountScopeResolver $resolver,
        private readonly AccountCapabilities $capabilities,
        private readonly UnifiedAccountService $accounts,
        private readonly AccountExportService $exports,
        private readonly AccountListFilters $filters,
        private readonly AccountCommercialPlanChange $planChange,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $actor = $this->actor($request);
        $validated = $request->validate([
            // A filter this person's projection cannot read is refused by name.
            ...$this->filters->rulesFor($actor),
            // The sort key is validated against the actor's own allowlist, so a
            // hidden column cannot be used to order the table either.
            'sort' => ['nullable', Rule::in($this->capabilities->sortableFor($actor))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $query = $this->applyFilters($this->resolver->apply($this->baseQuery(), $actor), $validated, $actor);

        $page = $this->applySort($query, $validated['sort'] ?? null, $validated['direction'] ?? 'asc')
            ->paginate((int) ($validated['per_page'] ?? 25))
            ->withQueryString();

        return response()->json([
            'items' => StarlinkAccountResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * Shared by the list and the export so a downloaded file always matches
     * what the operator was looking at. `$validated` has been through
     * `AccountListFilters::rulesFor()`, so every predicate here is one this
     * person may ask.
     *
     * @param  Builder<StarlinkAccount>  $query
     * @param  array<string,mixed>  $validated
     * @return Builder<StarlinkAccount>
     */
    private function applyFilters(Builder $query, array $validated, User $actor): Builder
    {
        $query
            ->search($validated['search'] ?? null, $this->filters->searchesPendingNames($actor))
            ->when($validated['commercial_plan_id'] ?? null, fn (Builder $q, int $id) => $q->where('commercial_plan_id', $id))
            ->when($validated['classification_id'] ?? null, fn (Builder $q, int $id) => $q->where('classification_id', $id))
            ->when($validated['entity_id'] ?? null, fn (Builder $q, int $id) => $q->where('entity_id', $id))
            ->when($validated['distribution_place_id'] ?? null, fn (Builder $q, int $id) => $q->where('distribution_place_id', $id))
            ->when($validated['allocation_status'] ?? null, fn (Builder $q, string $v) => $q->where('allocation_status', $v))
            ->when($validated['availability_status'] ?? null, fn (Builder $q, string $v) => $q->where('availability_status', $v))
            ->when($validated['device_type'] ?? null, fn (Builder $q, string $v) => $q->where('device_type', $v))
            ->when($validated['service_status'] ?? null, fn (Builder $q, string $v) => $q->where('service_status', $v))
            ->when($validated['type'] ?? null, fn (Builder $q, string $v) => $q->where('type', $v))
            ->when($validated['origin'] ?? null, fn (Builder $q, string $v) => $q->where('origin', $v))
            // Present AND set: `is_active=` arrives as null, which used to read
            // as false and narrow to archived rows — a predicate supplied by an
            // empty value, and one `prohibited` lets through.
            ->when(($validated['is_active'] ?? null) !== null, fn (Builder $q) => $q->where('is_active', (bool) $validated['is_active']))
            ->when($validated['has_notes'] ?? null, fn (Builder $q) => $q->whereNotNull('notes')->where('notes', '<>', ''))
            ->when($validated['has_row_color'] ?? null, fn (Builder $q) => $q->whereNotNull('row_color'))
            ->when($validated['has_unresolved_hierarchy'] ?? null, fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
                ->whereNotNull('pending_classification_hash')
                ->orWhereNotNull('pending_entity_hash')
                ->orWhereNotNull('pending_distribution_place_hash')))
            ->when(($validated['has_active_job'] ?? null) !== null, fn (Builder $q) => $validated['has_active_job']
                ? $q->whereHas('activeActivationJob')
                : $q->whereDoesntHave('activeActivationJob'))
            ->when($validated['missing_inventory_data'] ?? false, fn (Builder $q) => $q->where(fn (Builder $n) => $n
                ->whereNull('device_type')->orWhereNull('classification_id')->orWhereNull('allocation_order')))
            ->when($validated['missing_classification'] ?? false, fn (Builder $q) => $q->whereNull('classification_id'))
            ->when($validated['missing_allocation_order'] ?? false, fn (Builder $q) => $q->whereNull('allocation_order'))
            ->when($validated['missing_device_type'] ?? false, fn (Builder $q) => $q->whereNull('device_type'))
            ->when($validated['pending_classification_key'] ?? null, fn (Builder $q, string $hash) => $q->where('pending_classification_hash', $hash))
            // Operational dimensions Levant Link also filtered on.
            ->when($validated['ownership_type'] ?? null, fn (Builder $q, string $v) => $q->whereRaw('TRIM(ownership_type) = ?', [$v]))
            ->when($validated['payment_due_date'] ?? null, fn (Builder $q, string $v) => $q->whereDate('payment_due_date', $v))
            ->when($validated['payment_date'] ?? null, fn (Builder $q, string $v) => $q->whereRaw('TRIM(payment_date) = ?', [$v]));

        // Filtering on a sensitive column is itself a sensitive operation: a
        // person without the full projection's sensitive fields is refused the
        // key by `rulesFor()`. It used to be skipped here instead — which
        // answered every row in scope, and asked `canViewSensitive()` alone, so
        // a sender or supervisor holding the grant filtered on a field their
        // projection never carries.
        $query->when($validated['financial_status'] ?? null, fn (Builder $q, string $v) => $q->where('financial_status', $v));

        return $query;
    }

    public function export(Request $request): mixed
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $actor = $this->actor($request);
        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['xlsx', 'csv'])],
            ...$this->filters->rulesFor($actor),
        ]);

        $query = $this->applyFilters(StarlinkAccount::query(), $validated, $actor);
        $format = $validated['format'] ?? 'xlsx';

        try {
            $result = $this->exports->export($actor, $query, $format);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), self::ERROR_STATUS[$e->getMessage()] ?? 422);
        }

        /*
         * The type is declared, not sniffed.
         *
         * `response()->download()` otherwise derives Content-Type from the
         * file's CONTENTS, and the export is written to `tempnam()` with no
         * extension — so what the browser is told depends on the host's magic
         * database rather than on what we wrote. An XLSX is a ZIP container,
         * and a host whose libmagic stops short of the OOXML signature answers
         * `application/zip`; a desktop saves by the filename and opens by
         * extension, but a phone or an in-app browser dispatches on the
         * declared type and hands the user a zip.
         *
         * Investigated after a supervisor reported a downloaded file behaving
         * differently on mobile: on this environment the sniffer happens to get
         * it right, so this is not a proven reproduction of that report — it
         * removes the environment dependency that could produce it.
         */
        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => $format === 'csv'
                ? 'text/csv; charset=UTF-8'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $account = $this->resolver->apply($this->baseQuery(), $this->actor($request))
            ->whereKey($id)->first();
        if ($account === null) {
            return $this->fail('account_not_found', 404);
        }

        return response()->json([
            'account' => (new StarlinkAccountResource($account))->resolve($request),
        ]);
    }

    public function filters(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $actor = $this->actor($request);
        $scoped = fn (): Builder => $this->resolver->apply(StarlinkAccount::query(), $actor);

        $columns = $this->capabilities->columnOrder($actor);
        $offers = static fn (string $column): bool => in_array($column, $columns, true);
        $allowedFilters = $this->filters->allowedFor($actor);
        $bulkOperations = $this->capabilities->bulkOperationsFor($actor);

        return response()->json([
            'capabilities' => $this->capabilities->forUser($actor),
            // The bulk edits this person may start, and how many rows one may
            // name. Empty: the table draws no selection at all.
            'bulk_operations' => $bulkOperations,
            'bulk_max_rows' => AccountBulkOperation::MAX_ROWS,
            // The plans a bulk plan change may set, at their current USD
            // price — only for somebody offered it (the one-row change's list).
            'bulk_plan_options' => in_array(AccountBulkOperation::PLAN, $bulkOperations, true) ? $this->planChange->options() : [],
            // The filter keys this person may supply; any other is refused.
            'filters' => $allowedFilters,
            /*
             | What each export format can actually deliver, sent so the client
             | never has to guess and never starts a download that will
             | predictably fail.
             |
             | Server-supplied on purpose: these are measured operational
             | ceilings, and a hard-coded copy in the frontend would drift the
             | moment either is retuned. They are also plain integers — a limit
             | is not authority, so nothing here needs guarding.
             */
            'export_limits' => [
                'csv' => (int) config('accounts.export.csv_max_rows'),
                'xlsx' => (int) config('accounts.export.xlsx_max_rows'),
            ],
            'visible_columns' => $this->capabilities->visibleColumns($actor),
            // The table's column sequence is decided here, not in the client, so
            // Levant Link parity is a server contract a test can assert.
            'column_order' => $this->capabilities->columnOrder($actor),
            'mandatory_columns' => $this->capabilities->mandatoryColumns(),
            'sortable_columns' => $this->capabilities->sortableFor($actor),
            /*
             | Filter options follow the columns.
             |
             | These were sent to everybody, so a classification supervisor
             | received the whole allocation vocabulary for columns its rows do
             | not carry. `financial_statuses` below already had the right shape
             | — an empty list when the viewer may not see it — and the rest did
             | not.
             |
             | Empty rather than absent: the key stays in the contract so the
             | client reads a list it can render nothing from, instead of
             | branching on a missing property.
             */
            'commercial_plans' => $offers('package') ? CommercialPlan::query()
                ->whereIn('id', $scoped()->select('commercial_plan_id')->whereNotNull('commercial_plan_id'))
                ->orderBy('name_ar')->get(['id', 'name_ar'])->map(fn (CommercialPlan $plan): array => ['id' => $plan->id, 'name_ar' => $plan->name_ar])->all() : [],
            'service_statuses' => $offers('service_status') ? $this->distinct($scoped(), 'service_status') : [],
            'types' => $this->distinct($scoped(), 'type'),
            'origins' => $offers('origin') ? $this->distinct($scoped(), 'origin') : [],
            // Trimmed, because the filter compares TRIM(column): an option kept
            // with the stored padding would be a choice that matches nothing.
            'ownership_types' => $this->distinctTrimmed($scoped(), 'ownership_type'),
            'payment_due_dates' => $this->distinctDates($scoped(), 'payment_due_date'),
            // The billing day as stored (`'18'`).
            'payment_dates' => $this->distinctTrimmed($scoped(), 'payment_date'),
            'device_types' => $offers('device_type') ? array_column(DeviceType::cases(), 'value') : [],
            'allocation_statuses' => $offers('allocation_status') ? array_column(AllocationStatus::cases(), 'value') : [],
            'availability_statuses' => $offers('availability_status') ? array_column(AvailabilityStatus::cases(), 'value') : [],
            'financial_statuses' => in_array('financial_status', $allowedFilters, true)
                ? $this->distinct($scoped(), 'financial_status')
                : [],
        ]);
    }

    public function store(StoreStarlinkAccountRequest $request): JsonResponse
    {
        try {
            $account = $this->accounts->create($this->actor($request), $request->validated());
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json([
            'account' => (new StarlinkAccountResource($account->fresh($this->relations())))->resolve($request),
        ], 201);
    }

    public function update(UpdateStarlinkAccountRequest $request, int $id): JsonResponse
    {
        $account = $this->findInScope($request, $id);
        if ($account === null) {
            return $this->fail('account_not_found', 404);
        }

        try {
            // One call, one transaction. Which of the three domains this edit
            // touches — location, service status, ordinary columns — is a domain
            // decision, and it is taken there so the whole edit commits or none
            // of it does. See UnifiedAccountService::applyEdit().
            $account = $this->accounts->applyEdit($this->actor($request), $account, $request->validated());
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json([
            'account' => (new StarlinkAccountResource($account->fresh($this->relations())))->resolve($request),
        ]);
    }

    public function updateAvailability(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'availability_status' => ['required', Rule::in(array_column(AvailabilityStatus::cases(), 'value'))],
        ]);

        return $this->quick($request, $id, fn (User $actor, StarlinkAccount $account) => $this->accounts
            ->setAvailability($actor, $account, AvailabilityStatus::from($data['availability_status'])));
    }

    public function updateServiceStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'service_status' => ['present', 'nullable', 'string', 'max:120'],
        ]);

        return $this->quick($request, $id, fn (User $actor, StarlinkAccount $account) => $this->accounts
            ->setServiceStatus($actor, $account, $data['service_status']));
    }

    public function updateNotes(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'notes' => ['present', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->quick($request, $id, fn (User $actor, StarlinkAccount $account) => $this->accounts
            ->setNotes($actor, $account, $data['notes']));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->findInScope($request, $id);
        if ($account === null) {
            return $this->fail('account_not_found', 404);
        }

        try {
            $this->accounts->delete($this->actor($request), $account);
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        $survivor = StarlinkAccount::query()->find($id);

        return response()->json([
            'outcome' => $survivor === null ? 'deleted' : 'archived',
        ]);
    }

    /** @param callable(User, StarlinkAccount): StarlinkAccount $mutate */
    private function quick(Request $request, int $id, callable $mutate): JsonResponse
    {
        $account = $this->findInScope($request, $id);
        if ($account === null) {
            return $this->fail('account_not_found', 404);
        }

        try {
            $updated = $mutate($this->actor($request), $account);
        } catch (InvalidArgumentException $e) {
            return $this->failFromService($e);
        }

        return response()->json([
            'account' => (new StarlinkAccountResource($updated->fresh($this->relations())))->resolve($request),
        ]);
    }

    private function findInScope(Request $request, int $id): ?StarlinkAccount
    {
        if (! $this->canView($request)) {
            return null;
        }

        return $this->resolver->apply(StarlinkAccount::query(), $this->actor($request))->whereKey($id)->first();
    }

    /** @return Builder<StarlinkAccount> */
    private function baseQuery(): Builder
    {
        return StarlinkAccount::query()->with($this->relations());
    }

    /**
     * Orders the list.
     *
     * With no sort requested this reproduces Levant Link's fixed order —
     * standard accounts before mini, each in natural numeric order — so the
     * first screen an employee sees reads the way it always has. LL wrote that
     * as `CAST(... AS UNSIGNED)`, which is MySQL-only; sorting by digit count
     * and then lexicographically gives the same result on both drivers without
     * a numeric cast.
     *
     * A requested sort has already been checked against the actor's allowlist by
     * the validator; `sortExpression` maps the key to a column, so no column
     * name from the request ever reaches SQL.
     *
     * @param  Builder<StarlinkAccount>  $query
     * @return Builder<StarlinkAccount>
     */
    private function applySort(Builder $query, ?string $sort, string $direction): Builder
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';

        if ($sort === null) {
            return $this->applyNaturalAccountNumberOrder($query);
        }

        $expression = $this->capabilities->sortExpression($sort);
        if ($expression === null) {
            return $this->applyNaturalAccountNumberOrder($query);
        }

        // Hierarchy sorts order by the name the cell shows. Left joins so rows
        // with no hierarchy still appear rather than being filtered out, and an
        // explicit select so the joins cannot add columns to the model.
        if (str_contains($expression, '.')) {
            $query
                ->select('starlink_accounts.*')
                ->leftJoin('entities', 'entities.id', '=', 'starlink_accounts.entity_id')
                ->leftJoin('classifications', 'classifications.id', '=', 'starlink_accounts.classification_id')
                ->leftJoin('distribution_places', 'distribution_places.id', '=', 'starlink_accounts.distribution_place_id');
        }

        return $query->orderBy($expression, $direction)
            // A stable tiebreak, so page 2 cannot repeat a row from page 1 when
            // many rows share the sorted value.
            ->orderBy('starlink_accounts.id');
    }

    /**
     * @param  Builder<StarlinkAccount>  $query
     * @return Builder<StarlinkAccount>
     */
    private function applyNaturalAccountNumberOrder(Builder $query): Builder
    {
        // Extracted when the sender device list became a second caller. A
        // second copy of this SQL is how two screens showing the same accounts
        // end up disagreeing about which one is first.
        return NaturalAccountNumberOrder::apply($query);
    }

    /** @return list<string> */
    private function relations(): array
    {
        return [
            'commercialPlan:id,key,name_ar,configuration_kind',
            'commercialPriceQuote:id,commercial_plan_id,name_snapshot,final_sell_price_minor,currency,minor_unit_exponent',
            'commercialPlanPrice:id,commercial_plan_id,sell_price_minor,currency,minor_unit_exponent',
            'classificationRecord:id,name,is_active',
            'entityRecord:id,name,is_active',
            'distributionPlaceRecord:id,name,is_active',
            'classification:id,name',
            'activeActivationJob.submission:id,reference',
            'providerServiceSchedule',
        ];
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

    /**
     * @param  Builder<StarlinkAccount>  $query
     * @return list<string>
     */
    private function distinct(Builder $query, string $column): array
    {
        return $query->whereNotNull($column)->where($column, '<>', '')
            ->select($column)->distinct()->orderBy($column)->pluck($column)
            ->map(fn ($value): string => (string) $value)->values()->all();
    }

    /**
     * Distinct values as the TRIM() filter compares them. `sort()` compares
     * numeric strings as numbers, so billing days read 2, 10, 18 — not the
     * column's text order 10, 18, 2.
     *
     * @param  Builder<StarlinkAccount>  $query
     * @return list<string>
     */
    private function distinctTrimmed(Builder $query, string $column): array
    {
        return collect($this->distinct($query, $column))
            ->map(fn (string $value): string => trim($value))
            ->filter(fn (string $value): bool => $value !== '')
            ->unique()->sort()->values()->all();
    }

    /**
     * Distinct date values as `Y-m-d`, for the due-date filter Levant Link also
     * offered as a picklist.
     *
     * @param  Builder<StarlinkAccount>  $query
     * @return list<string>
     */
    private function distinctDates(Builder $query, string $column): array
    {
        return $query->whereNotNull($column)
            ->select($column)->distinct()->orderBy($column)->pluck($column)
            ->map(fn ($value): string => $value instanceof \DateTimeInterface
                ? $value->format('Y-m-d')
                : (string) $value)
            ->unique()->values()->all();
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
