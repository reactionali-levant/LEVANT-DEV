<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestStatusPresenter;
use App\Platform\Dashboard\AnalyticsPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The rows behind one operation card on the dashboard.
 *
 * Built on `RequestOperationsAnalytics::operationRows()` — the query the card's
 * count is a GROUP BY of — and on nothing else, so the page, the card and both
 * Excel files cannot disagree about which requests an operation type holds for
 * one person and one period. The scope arrives already resolved by
 * `RequestAnalyticsScopeResolver`; nothing a client sends reaches it.
 *
 * Every row is an allow-list, like the Request Center's projections. Two rules
 * that are easy to break:
 *
 *  - **The executor is the recorded actor, or nobody.** It is
 *    `status_updated_by_user_id` — who moved the request to `done`. When that
 *    is null (an Operator with no linked user, a historical row) the row says
 *    so; it is never filled in from the owning Operator, who may not be the
 *    person who did it.
 *  - **A Sender is never shown who did the work.** A Sender's scope is their
 *    own requests, and «طلباتي» deliberately names no Operator, Supervisor or
 *    Billing identity (`RequestCenterProjector::forSender`). Their rows carry
 *    no executor at all, and `shows_executor` tells the page so, rather than
 *    printing «غير مسجل» over a name that was recorded.
 */
final readonly class RequestOperationDrilldown
{
    public const PER_PAGE = 25;

    public function __construct(
        private RequestOperationsAnalytics $operations,
        private RequestStatusPresenter $presenter,
    ) {}

    /** @return list<string> the closed list a `type` parameter is checked against */
    public function types(): array
    {
        return $this->operations->types();
    }

    public function showsExecutor(RequestAnalyticsScope $scope): bool
    {
        return $scope->kind() !== RequestAnalyticsScope::KIND_OWN;
    }

    /**
     * Newest completion first; `id` breaks a tie so a page boundary is stable.
     * A null type is every operation of the period — the dashboard workbook's
     * «العمليات» sheet, which is the six cards' rows together.
     *
     * @return Builder<IntakeSubmission>
     */
    public function query(RequestAnalyticsScope $scope, AnalyticsPeriod $period, ?string $type): Builder
    {
        $rows = $type === null
            ? $this->operations->operationsQuery($scope, $period)
            : $this->operations->operationRows($scope, $period, $type);

        return $rows
            ->with([
                ...IntakeSubmission::hierarchyEagerLoad(),
                'statusUpdatedBy:id,name',
                'activatedActivationJob.account:id,account_number',
            ])
            ->orderByDesc('status_updated_at')
            ->orderByDesc('id');
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int,devices:int,page:int,per_page:int,last_page:int,shows_executor:bool}
     */
    public function page(RequestAnalyticsScope $scope, AnalyticsPeriod $period, string $type, int $page): array
    {
        $showsExecutor = $this->showsExecutor($scope);
        $paginator = $this->query($scope, $period, $type)->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'items' => array_map(fn (IntakeSubmission $s): array => $this->row($s, $showsExecutor), $paginator->items()),
            'total' => $paginator->total(),
            'devices' => $this->devices($scope, $period, $type),
            'page' => $paginator->currentPage(),
            'per_page' => self::PER_PAGE,
            'last_page' => $paginator->lastPage(),
            'shows_executor' => $showsExecutor,
        ];
    }

    /** Distinct devices among these rows — the card's second figure, from the same rows. */
    public function devices(RequestAnalyticsScope $scope, AnalyticsPeriod $period, string $type): int
    {
        // A subquery rather than a two-column COUNT(DISTINCT), which SQLite
        // does not have — the same shape `operations()` counts devices with.
        return DB::query()
            ->fromSub(
                $this->operations->operationRows($scope, $period, $type)
                    ->toBase()
                    ->select(['identifier_type', 'identifier_value'])
                    ->distinct(),
                'operation_devices',
            )
            ->count();
    }

    /** @return array<string,mixed> */
    public function row(IntakeSubmission $submission, bool $showsExecutor): array
    {
        $hierarchy = $submission->hierarchySnapshot();
        $display = $this->presenter->display($submission);

        $row = [
            'reference' => $submission->reference,
            'type' => $submission->command,
            'identifier_type' => $submission->identifier_type,
            'identifier_value' => $submission->identifier_value,
            'account_number' => $this->accountNumber($submission),
            'completed_at' => $submission->status_updated_at?->toIso8601String(),
            'classification' => $hierarchy['classification'],
            'entity' => $hierarchy['entity'],
            'distribution_place' => $hierarchy['distribution_place'],
            'hierarchy_resolved' => $hierarchy['resolved'],
            'final_state' => $display['label'],
            'final_state_tone' => $display['tone'],
        ];
        if ($showsExecutor) {
            $row['executor'] = $submission->statusUpdatedBy?->name;
        }

        return $row;
    }

    /**
     * The operational number: what the request was filed against, or — for a
     * New Activation, filed against a serial — the account it activated.
     */
    private function accountNumber(IntakeSubmission $submission): ?string
    {
        if ($submission->identifier_type === 'account_number') {
            return $submission->identifier_value;
        }

        return $submission->activatedActivationJob?->account?->account_number;
    }
}
