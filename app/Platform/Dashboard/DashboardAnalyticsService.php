<?php

declare(strict_types=1);

namespace App\Platform\Dashboard;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\Analytics\InventoryAnalytics;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\StarlinkIntake\Services\Analytics\ActivationAnalytics;
use App\Modules\StarlinkIntake\Services\Analytics\IntakeConfigurationHealth;
use App\Modules\StarlinkIntake\Services\Analytics\RequestAnalyticsScope;
use App\Modules\StarlinkIntake\Services\Analytics\RequestAnalyticsScopeResolver;
use App\Modules\StarlinkIntake\Services\Analytics\RequestBreakdownAnalytics;
use App\Modules\StarlinkIntake\Services\Analytics\RequestOperationsAnalytics;
use App\Modules\StarlinkIntake\Services\Analytics\RequestWorkflowAnalytics;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use Carbon\CarbonImmutable;

/**
 * The home dashboard: which sections this person gets, and what is in them.
 *
 * Every section is decided by the authority that already guards the matching
 * page, and a section the person may not have is ABSENT from the response —
 * never present and hidden by React:
 *
 *   inventory    `AccountScopeResolver`                 (the accounts page)
 *   operations,
 *   requests     `RequestAnalyticsScopeResolver`        (the Request Center views)
 *   approvals    a supervised Classification, or admin  (the approval buttons)
 *   activations  admin, or `activations.process`       (Billing's view)
 *   finance      `ProviderBillingAuthorizer::viewScopeFor()` (the ledger page)
 *   health       admin
 *
 * Nothing here writes. Opening the dashboard changes no row, counter or
 * snapshot anywhere.
 */
final readonly class DashboardAnalyticsService
{
    private const TOP_ENTITIES = 10;

    public function __construct(
        private RequestAnalyticsScopeResolver $requestScopes,
        private RequestOperationsAnalytics $operations,
        private RequestWorkflowAnalytics $workflow,
        private RequestBreakdownAnalytics $breakdowns,
        private ActivationAnalytics $activations,
        private InventoryAnalytics $inventory,
        private IntakeConfigurationHealth $health,
        private ProviderBillingAuthorizer $providerBilling,
        private ProviderBillingLedger $ledger,
        private RequestCenterService $centre,
    ) {}

    /** @return array<string,mixed> */
    public function for(User $user, AnalyticsPeriod $period, CarbonImmutable $now): array
    {
        $isAdmin = ! $user->isDisabled() && $user->isAdmin();
        $requests = $this->requestScopes->for($user);
        $inventory = $this->inventory->summarize($user);
        $financeScope = $user->isDisabled() ? null : $this->providerBilling->viewScopeFor($user);
        $seesActivations = $isAdmin || $this->centre->billingContext($user);

        $out = [
            'generated_at' => $now->toIso8601String(),
            'period' => $period->toArray(),
            'scope' => $this->scope($isAdmin, $requests, $inventory !== null, $seesActivations, $financeScope !== null),
        ];

        if ($inventory !== null) {
            $out['inventory'] = $inventory;
        }

        if ($requests !== null) {
            $out['operations'] = $this->operations->operations($requests, $period)
                + ['trend' => $this->operations->dailyTrend($requests, $period)];
            $out['requests'] = [
                'outcomes' => $this->operations->outcomes($requests, $period),
                'filed_by_type' => $this->operations->filedByType($requests, $period),
                'performance' => $this->workflow->performance($requests, $period, $now),
                'conversions' => $this->workflow->conversions($requests, $period),
            ];
            if ($requests->includesApprovals) {
                $out['approvals'] = $this->workflow->approvals($requests, $period, $now);
            }
        }

        if ($seesActivations) {
            $out['activations'] = $this->activations->summarize($period, $now);
        }

        if ($financeScope !== null) {
            /*
             * The same preset, on the provider-billing business calendar.
             * `paid_on` is a Europe/Istanbul day; asking the ledger for the
             * application timezone's days would put the first hours of a local
             * day — and of a local month — under the previous one, and the
             * dashboard would disagree with the ledger page's own days.
             */
            $zone = ProviderBillingBusinessTime::zone();
            $out['finance'] = $this->ledger->periodSummary($financeScope, AnalyticsPeriod::fromKey($period->key, $now, $zone)->days())
                + ['timezone' => $zone];
        }

        $breakdowns = $this->breakdowns($user, $period, $requests, $inventory !== null);
        if ($breakdowns !== []) {
            $out['breakdowns'] = $breakdowns;
        }

        if ($isAdmin) {
            $out['health'] = $this->health->summarize() + [
                'accounts_without_classification' => $this->inventory->withoutClassification($user),
            ];
        }

        $out['sections'] = array_values(array_intersect(
            ['inventory', 'operations', 'requests', 'approvals', 'activations', 'finance', 'breakdowns', 'health'],
            array_keys($out),
        ));

        return $out;
    }

    /**
     * What the numbers cover, for the page to say so.
     *
     * Classification names only where the person already works inside those
     * Classifications on the web — a Supervisor's one, an Operator's set.
     *
     * @return array{kind:string,classifications:list<array{id:int,name:string}>}
     */
    private function scope(bool $isAdmin, ?RequestAnalyticsScope $requests, bool $inventory, bool $activations, bool $finance): array
    {
        if ($isAdmin || $requests !== null) {
            return $this->describeRequestScope($requests ?? new RequestAnalyticsScope(global: true));
        }

        $kind = match (true) {
            $inventory => 'accounts',
            $activations => 'activations',
            $finance => 'finance',
            default => 'none',
        };

        return ['kind' => $kind, 'classifications' => []];
    }

    /**
     * What a request scope covers, in the words the dashboard uses — also the
     * drill-down page's and the workbook's, so all three name one scope alike.
     *
     * @return array{kind:string,classifications:list<array{id:int,name:string}>}
     */
    public function describeRequestScope(RequestAnalyticsScope $requests): array
    {
        $kind = match (true) {
            $requests->global => 'global',
            $requests->supervisedClassificationId !== null && count($requests->classificationIds) === 1 => 'classification',
            $requests->classificationIds !== [] => 'classifications',
            default => 'own',
        };

        $ids = $requests->global ? [] : $requests->classificationIds;

        return ['kind' => $kind, 'classifications' => $this->named(Classification::class, $ids)];
    }

    /**
     * Per-Classification and per-Entity rows, where there is more than one.
     *
     * Classifications are broken down for an administrator and for an Operator
     * serving several; a Supervisor has exactly one, so a breakdown would be a
     * single row repeating the totals. Account counts join the request counts
     * only for a person who may see accounts.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function breakdowns(User $user, AnalyticsPeriod $period, ?RequestAnalyticsScope $requests, bool $inventory): array
    {
        $out = [];

        $wantsClassifications = $requests !== null && ($requests->global || count($requests->classificationIds) > 1);
        if ($wantsClassifications) {
            $rows = $this->merge(
                $this->breakdowns->byClassification($requests, $period),
                $inventory ? $this->inventory->byHierarchy($user, 'classification_id') : [],
            );
            $out['by_classification'] = $this->withNames(Classification::class, $rows);
        }

        if ($requests !== null || $inventory) {
            $requestRows = $requests === null ? [] : $this->breakdowns->byEntity($requests, $period, self::TOP_ENTITIES);
            $accountRows = $inventory ? $this->inventory->byHierarchy($user, 'entity_id') : [];
            if ($accountRows !== []) {
                uasort($accountRows, fn (array $a, array $b): int => $b['accounts'] <=> $a['accounts']);
                $accountRows = array_slice($accountRows, 0, self::TOP_ENTITIES, true);
            }
            $rows = $this->merge($requestRows, $accountRows);
            if (count($rows) > 1) {
                $out['by_entity'] = $this->withNames(Entity::class, $rows);
            }
        }

        return $out;
    }

    /**
     * @param  array<int,array<string,int>>  $requestRows
     * @param  array<int,array<string,int>>  $accountRows
     * @return array<int,array<string,int>>
     */
    private function merge(array $requestRows, array $accountRows): array
    {
        $rows = [];
        foreach (array_unique([...array_keys($accountRows), ...array_keys($requestRows)]) as $id) {
            $rows[$id] = ($accountRows[$id] ?? []) + ($requestRows[$id] ?? []);
        }

        return $rows;
    }

    /**
     * @param  class-string<Classification|Entity>  $model
     * @param  array<int,array<string,int>>  $rows
     * @return list<array<string,mixed>>
     */
    private function withNames(string $model, array $rows): array
    {
        $names = $model::query()->whereIn('id', array_keys($rows))->pluck('name', 'id');

        $out = [];
        foreach ($rows as $id => $row) {
            $out[] = ['id' => (int) $id, 'name' => (string) ($names[$id] ?? '')] + $row;
        }

        return $out;
    }

    /**
     * @param  class-string<Classification>  $model
     * @param  list<int>  $ids
     * @return list<array{id:int,name:string}>
     */
    private function named(string $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $model::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }
}
