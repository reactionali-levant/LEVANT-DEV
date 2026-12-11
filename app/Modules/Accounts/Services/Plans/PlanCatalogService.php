<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates commercial plans and moves them through their lifecycle
 * (draft → active → disabled, and archived). The ONLY writer of a plan's
 * `status`/`archived_at`. Every mutation checks `starlink-plans.manage`,
 * runs in a transaction, and writes an audit row.
 *
 * It does not price a plan or map it to a provider product — those are
 * `PlanPricingService` and `PlanProviderMappingService`.
 */
final readonly class PlanCatalogService
{
    private const MODULE = 'accounts';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /** @param array{key:string,name_ar:string,description?:?string,data_allowance_gb?:?int,is_unlimited?:bool,visible_in_new_activation?:bool,visible_in_plan_change?:bool,plan_change_immediate_enabled?:bool,plan_change_next_cycle_enabled?:bool,sort_order?:int,service_type?:?string,eligibility?:?array} $attributes */
    public function createPlan(User $actor, array $attributes): CommercialPlan
    {
        $this->authorize($actor, 'created', ['key' => is_string($attributes['key'] ?? null) ? $attributes['key'] : null]);

        $key = trim((string) ($attributes['key'] ?? ''));
        if ($key === '' || ! preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $key)) {
            throw PlanCatalogException::code('plan_key_invalid');
        }
        if (trim((string) ($attributes['name_ar'] ?? '')) === '') {
            throw PlanCatalogException::code('plan_name_required');
        }
        $kind = (string) ($attributes['configuration_kind'] ?? CommercialPlan::KIND_FIXED);
        if (! in_array($kind, [CommercialPlan::KIND_FIXED, CommercialPlan::KIND_DATA_BLOCKS], true)) {
            throw PlanCatalogException::code('plan_configuration_kind_invalid');
        }
        // The dynamic catalog is hidden by default (owner 2026-11-07): no NEW
        // data-block parent plan may be created while it is off, not just via
        // the UI (which hides the control) but on the API too — the gap the
        // review found. Fixed plans are unaffected; existing data-block plans,
        // their configurations and the requests filed against them are
        // untouched, and flipping the flag restores creation. Checked AFTER
        // authorize so a forbidden actor gets the forbidden answer rather than
        // learning the feature state, and mirrors `createConfiguration`'s gate.
        if ($kind === CommercialPlan::KIND_DATA_BLOCKS && ! DynamicPlans::enabled()) {
            throw PlanCatalogException::code('plan_data_blocks_disabled');
        }
        $blockFields = $this->blockFields($kind, $attributes, $attributes);

        try {
            $plan = DB::transaction(function () use ($attributes, $key, $kind, $blockFields): CommercialPlan {
                $plan = new CommercialPlan;
                $plan->fill([
                    'key' => $key,
                    'name_ar' => trim((string) $attributes['name_ar']),
                    'description' => $attributes['description'] ?? null,
                    'data_allowance_gb' => $attributes['data_allowance_gb'] ?? null,
                    'is_unlimited' => (bool) ($attributes['is_unlimited'] ?? false),
                    'visible_in_new_activation' => (bool) ($attributes['visible_in_new_activation'] ?? false),
                    'visible_in_plan_change' => (bool) ($attributes['visible_in_plan_change'] ?? false),
                    'plan_change_immediate_enabled' => (bool) ($attributes['plan_change_immediate_enabled'] ?? true),
                    'plan_change_next_cycle_enabled' => (bool) ($attributes['plan_change_next_cycle_enabled'] ?? false),
                    'sort_order' => (int) ($attributes['sort_order'] ?? 0),
                    'service_type' => $attributes['service_type'] ?? null,
                    'eligibility' => $attributes['eligibility'] ?? null,
                    'configuration_kind' => $kind,
                    ...$blockFields,
                ]);
                // A new plan is always a draft until an authorised admin activates it.
                $plan->forceFill(['status' => CommercialPlan::STATUS_DRAFT, 'archived_at' => null])->save();

                return $plan;
            });
        } catch (UniqueConstraintViolationException) {
            // `key` is the only unique column on the table.
            throw PlanCatalogException::code('plan_key_taken');
        }

        $this->audit->success(self::MODULE, 'plan.created', $actor, ['plan_id' => $plan->id, 'key' => $plan->key]);

        return $plan;
    }

    /** Edit descriptive fields and visibility. Never the status; never the key of an archived plan. */
    public function updatePlan(User $actor, CommercialPlan $plan, array $attributes): CommercialPlan
    {
        $this->authorize($actor, 'updated', ['plan_id' => $plan->id]);

        $changed = DB::transaction(function () use ($plan, $attributes): array {
            // Re-read under lock: the status/archival can move between the
            // caller's read and here.
            $locked = CommercialPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($locked->isArchived()) {
                throw PlanCatalogException::code('plan_archived');
            }
            // A plan's kind is fixed at creation: requests, quotes and invoices
            // filed against it must keep meaning what they meant.
            if (array_key_exists('configuration_kind', $attributes) && $attributes['configuration_kind'] !== $locked->configuration_kind) {
                throw PlanCatalogException::code('plan_configuration_kind_immutable');
            }
            $locked->fill($this->blockFields($locked->configuration_kind, $attributes, $locked->only(['pricing_method', 'min_total_blocks', 'data_allowance_gb', 'is_unlimited'])));
            foreach ([
                'name_ar', 'description', 'data_allowance_gb', 'is_unlimited',
                'visible_in_new_activation', 'visible_in_plan_change', 'sort_order',
                'service_type', 'eligibility', 'plan_change_immediate_enabled', 'plan_change_next_cycle_enabled',
            ] as $field) {
                if (array_key_exists($field, $attributes)) {
                    $locked->{$field} = $attributes[$field];
                }
            }
            $changed = array_keys($locked->getDirty());
            $locked->save();

            return $changed;
        });

        // Record WHICH fields changed, so "who changed Unlimited's allowance" is answerable.
        $this->audit->success(self::MODULE, 'plan.updated', $actor, ['plan_id' => $plan->id, 'fields' => $changed]);

        return $plan->refresh();
    }

    public function activate(User $actor, CommercialPlan $plan): CommercialPlan
    {
        return $this->transition($actor, $plan, CommercialPlan::STATUS_ACTIVE, 'activated', function (CommercialPlan $p): void {
            if ($p->isArchived()) {
                throw PlanCatalogException::code('plan_archived');
            }
        });
    }

    public function disable(User $actor, CommercialPlan $plan): CommercialPlan
    {
        return $this->transition($actor, $plan, CommercialPlan::STATUS_DISABLED, 'disabled', function (CommercialPlan $p): void {
            if ($p->isArchived()) {
                throw PlanCatalogException::code('plan_archived');
            }
        });
    }

    /** Safe retirement: never a destructive delete. A referenced plan still resolves. */
    public function archive(User $actor, CommercialPlan $plan): CommercialPlan
    {
        return $this->transition($actor, $plan, CommercialPlan::STATUS_ARCHIVED, 'archived', function (CommercialPlan $p): void {
            // Already archived: don't rewrite archived_at (it would move the
            // retirement timestamp on a second call).
            if ($p->isArchived()) {
                throw PlanCatalogException::code('plan_archived');
            }
            $p->forceFill(['archived_at' => Carbon::now()]);
        });
    }

    private function transition(User $actor, CommercialPlan $plan, string $status, string $action, \Closure $guard): CommercialPlan
    {
        $this->authorize($actor, $action, ['plan_id' => $plan->id]);

        DB::transaction(function () use ($plan, $status, $guard): void {
            // Re-read under lock so the guard runs against the CURRENT row, not a
            // stale instance — otherwise a plan archived by another manager could
            // be activated from an old in-memory copy, leaving status=active with
            // archived_at still set.
            $locked = CommercialPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $guard($locked);
            $locked->forceFill(['status' => $status])->save();
        });

        $this->audit->success(self::MODULE, 'plan.'.$action, $actor, ['plan_id' => $plan->id, 'status' => $status]);

        return $plan->refresh();
    }

    /**
     * The `data_blocks` fields, validated against the plan's kind. A fixed plan
     * carries none of them; a `data_blocks` plan carries a pricing method and a
     * minimum, and no allowance of its own — its data is its configuration's
     * blocks, so a plan-level allowance or "unlimited" would describe a product
     * that is not the one sold.
     *
     * @param  array<string,mixed>  $attributes  the fields this call sets
     * @param  array<string,mixed>  $current  the values the plan keeps otherwise
     * @return array{pricing_method?:string,min_total_blocks?:?int} the validated block fields; none for a fixed plan
     */
    private function blockFields(string $kind, array $attributes, array $current): array
    {
        $method = array_key_exists('pricing_method', $attributes) ? $attributes['pricing_method'] : ($current['pricing_method'] ?? null);
        $minimum = array_key_exists('min_total_blocks', $attributes) ? $attributes['min_total_blocks'] : ($current['min_total_blocks'] ?? null);
        $allowance = array_key_exists('data_allowance_gb', $attributes) ? $attributes['data_allowance_gb'] : ($current['data_allowance_gb'] ?? null);
        $unlimited = (bool) (array_key_exists('is_unlimited', $attributes) ? $attributes['is_unlimited'] : ($current['is_unlimited'] ?? false));

        if ($kind === CommercialPlan::KIND_FIXED) {
            if ($method !== null || $minimum !== null) {
                throw PlanCatalogException::code('plan_block_fields_not_applicable');
            }

            return [];
        }

        if (! in_array($method, [CommercialPlan::PRICING_FIXED, CommercialPlan::PRICING_COMPONENT], true)) {
            throw PlanCatalogException::code('plan_pricing_method_invalid');
        }
        // At least one: Starlink takes no Priority line without a recurring
        // block, so a minimum of 0 would publish a configuration it refuses.
        if ($minimum !== null && (! is_int($minimum) || $minimum < 1 || $minimum > 10000)) {
            throw PlanCatalogException::code('plan_min_total_blocks_invalid');
        }
        if ($allowance !== null || $unlimited) {
            throw PlanCatalogException::code('plan_data_blocks_allowance_invalid');
        }

        return ['pricing_method' => $method, 'min_total_blocks' => $minimum];
    }

    /**
     * A denial records the SAME action name as the success would (so an audit
     * filter catches both) plus whatever target id the attempt names.
     *
     * @param  array<string,mixed>  $meta
     */
    private function authorize(User $actor, string $action, array $meta = []): void
    {
        if (! $this->permissions->allows($actor, PlatformPermissionService::PLANS_MANAGE)) {
            $this->audit->denied(self::MODULE, 'plan.'.$action, $actor, $meta);
            throw PlanCatalogException::forbidden();
        }
    }
}
