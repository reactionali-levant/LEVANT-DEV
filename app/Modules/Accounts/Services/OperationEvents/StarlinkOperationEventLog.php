<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads «سجل عمليات Starlink» for one person.
 *
 * ## Who may read, and which rows
 *
 * `starlink-operations.audit.view`, asked here and nowhere else. Then the
 * person's WEBSITE account scope, because this is a website page: the
 * Extension rule lets an employee operate every account, and it does not let
 * whoever reads this page see every account. An unrestricted reader sees every
 * row, including the ones no LEVANT account matched; a restricted reader sees
 * the rows of accounts inside their scope and none of the unmatched ones,
 * which could be anybody's.
 *
 * ## What a row shows
 *
 * Identifiers, the two people, the values, the codes — projected, never the
 * model. A plan observation's values are LEVANT's financial amounts (65 / 130),
 * so they are shown only to a sensitive-field reader, the same decision the
 * sync's own reply makes.
 *
 * ## Which time
 *
 * `occurred_at` — when the operation HAPPENED, as the recorder decided it —
 * is the time shown, the time `from` / `to` filter on and the order of the
 * page, so an operation the Extension's outbox delivered two hours late sits
 * at the hour it was done. `received_at` is when LEVANT got it, and
 * `occurred_at_source` says which the first one is (`client`, `server`, or
 * `received` when the client's time could not be trusted); the details
 * drawer shows both, plus what the client said, so a delayed delivery or a
 * wrong clock can be diagnosed without being confused with the operation.
 */
final readonly class StarlinkOperationEventLog
{
    public const MAX_PER_PAGE = 100;

    public function __construct(
        private PlatformPermissionService $permissions,
        private AccountScopeResolver $scope,
        private AccountScopeModeResolver $modes,
        private AccountCapabilities $capabilities,
    ) {}

    public function mayRead(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::STARLINK_OPERATIONS_AUDIT_VIEW);
    }

    /**
     * @param  array{from?:string,to?:string,account_number?:string,serial?:string,user_id?:int,operation?:string,result?:string,source?:string}  $filters
     * @return array{items:list<array<string,mixed>>,meta:array{page:int,per_page:int,total:int,last_page:int}}
     */
    public function page(User $reader, array $filters, int $page, int $perPage): array
    {
        $query = $this->filtered($this->visible($reader), $filters)
            ->with(['performer:id,name', 'observer:id,name'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        /** @var LengthAwarePaginator<int,Event> $paginated */
        $paginated = $query->paginate(perPage: min(max($perPage, 1), self::MAX_PER_PAGE), page: max($page, 1));
        $sensitive = $this->capabilities->canViewSensitive($reader);

        return [
            'items' => array_values(array_map(
                fn (Event $event): array => $this->row($event, $sensitive),
                $paginated->items(),
            )),
            'meta' => [
                'page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ];
    }

    /**
     * The people who appear on rows this reader may see, for the employee
     * filter. Names only.
     *
     * @return list<array{id:int,name:string}>
     */
    public function actors(User $reader): array
    {
        $visible = $this->visible($reader);
        $ids = (clone $visible)->whereNotNull('performed_by_user_id')->distinct()->pluck('performed_by_user_id')
            ->merge((clone $visible)->whereNotNull('observed_by_user_id')->distinct()->pluck('observed_by_user_id'))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        return User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])
            ->map(static fn (User $user): array => ['id' => (int) $user->id, 'name' => (string) $user->name])
            ->values()
            ->all();
    }

    /** @return Builder<Event> */
    private function visible(User $reader): Builder
    {
        $query = Event::query();
        if ($this->modes->isUnrestricted($reader)) {
            return $query;
        }

        return $query->whereIn(
            'starlink_account_id',
            $this->scope->apply(StarlinkAccount::query(), $reader)->select('starlink_accounts.id'),
        );
    }

    /**
     * @param  Builder<Event>  $query
     * @param  array<string,mixed>  $filters
     * @return Builder<Event>
     */
    private function filtered(Builder $query, array $filters): Builder
    {
        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', $this->instant((string) $filters['from'], endOfDay: false));
        }
        if (isset($filters['to'])) {
            $query->where('occurred_at', '<=', $this->instant((string) $filters['to'], endOfDay: true));
        }
        if (isset($filters['account_number'])) {
            // Exact: `271` is never `M271`.
            $query->where('account_number', trim((string) $filters['account_number']));
        }
        if (isset($filters['serial'])) {
            $query->where('serial_number', strtoupper(trim((string) $filters['serial'])));
        }
        if (isset($filters['user_id'])) {
            $id = (int) $filters['user_id'];
            $query->where(static fn (Builder $q) => $q->where('performed_by_user_id', $id)->orWhere('observed_by_user_id', $id));
        }
        foreach (['operation', 'result', 'source'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, (string) $filters[$column]);
            }
        }

        return $query;
    }

    /** A bare date is the whole day; a date and time is that minute. In the application timezone. */
    private function instant(string $value, bool $endOfDay): CarbonImmutable
    {
        $instant = CarbonImmutable::parse($value, config('app.timezone'));
        if (strlen(trim($value)) === 10) {
            return $endOfDay ? $instant->endOfDay() : $instant->startOfDay();
        }

        return $endOfDay ? $instant->endOfMinute() : $instant;
    }

    /** @return array<string,mixed> */
    private function row(Event $event, bool $sensitive): array
    {
        $valuesHidden = $event->operation === Event::OP_EXTERNAL_PLAN_CHANGE && ! $sensitive;

        return [
            'id' => (int) $event->id,
            'occurred_at' => $event->occurred_at->toIso8601String(),
            'occurred_at_source' => $event->occurred_at_source,
            'received_at' => $event->created_at?->toIso8601String(),
            // Already ISO-8601 in UTC; any year, which a Date object reads as is.
            'client_occurred_at' => $event->client_occurred_at,
            'operation' => $event->operation,
            // Made outside LEVANT and found by a sync: the page says the
            // performer is unknown and names the observer as who DETECTED
            // it — never as who did it.
            'external_change' => in_array($event->operation, Event::EXTERNAL_OPERATIONS, true),
            // Starlink's state as a sync READ it: nobody changed anything, and
            // the observer is who read it — never "changed outside LEVANT".
            'provider_reading' => in_array($event->operation, Event::PROVIDER_READINGS, true),
            'source' => $event->source,
            'result' => $event->result,
            'account_number' => $event->account_number,
            'account_name' => $event->account_name,
            'serial_number' => $event->serial_number,
            'service_line_id' => $event->service_line_id,
            'acc_number' => $event->acc_number,
            'performed_by' => $event->performer === null ? null : ['id' => (int) $event->performer->id, 'name' => (string) $event->performer->name],
            'observed_by' => $event->observer === null ? null : ['id' => (int) $event->observer->id, 'name' => (string) $event->observer->name],
            'previous_value' => $valuesHidden ? null : $event->previous_value,
            'new_value' => $valuesHidden ? null : $event->new_value,
            'values_hidden' => $valuesHidden,
            'product_id' => $event->product_id,
            'error_code' => $event->error_code,
            'extension_version' => $event->extension_version,
            'correlation_id' => $event->correlation_id,
            'details' => is_array($event->details) ? $event->details : [],
        ];
    }
}
