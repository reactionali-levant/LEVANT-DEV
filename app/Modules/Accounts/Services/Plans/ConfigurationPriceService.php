<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialBlockPrice;
use App\Modules\Accounts\Models\CommercialConfigurationPrice;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Versioned selling prices for data blocks and for whole configurations, with
 * exactly `PlanPricingService`'s rules: a revision closes the open version at
 * the new one's start and inserts a new one, at most one open version exists
 * per key (the DB's generated `open_key` holds that against concurrent first
 * writers), and money arrives as a MAJOR-unit decimal string converted through
 * `MinorUnits`, never a float.
 *
 * These are LEVANT's selling prices, entered by an administrator. Nothing here
 * reads, copies or defaults to a provider price, and there is no cost or tax
 * column to fill: what a configuration costs LEVANT stays with the supplier
 * ledger.
 */
final readonly class ConfigurationPriceService
{
    private const MODULE = 'accounts';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /**
     * LEVANT's price for ONE block of a size on a `component` plan.
     *
     * @param  array{block_size_gb:int,currency:string,unit_sell_price:string,effective_from?:?Carbon}  $input
     */
    public function addBlockPriceVersion(User $actor, CommercialPlan $plan, array $input): CommercialBlockPrice
    {
        $size = $input['block_size_gb'] ?? null;
        $this->authorize($actor, 'block_price_versioned', ['plan_id' => $plan->id, 'block_size_gb' => is_int($size) ? $size : null]);

        [$currency, $exponent] = $this->currency($input['currency'] ?? null);
        $unitMinor = $this->sellMinor($input['unit_sell_price'] ?? null, $exponent);
        $from = $input['effective_from'] ?? Carbon::now();

        /** @var CommercialBlockPrice $price */
        $price = $this->openVersion(
            lock: function () use ($plan, $size): void {
                $locked = $this->lockedPlan($plan);
                if (! is_int($size) || ! CommercialPlanBlockRule::query()->where('commercial_plan_id', $locked->id)->where('block_size_gb', $size)->exists()) {
                    throw PlanCatalogException::code('block_price_size_unknown');
                }
            },
            open: fn (): Builder => CommercialBlockPrice::query()
                ->where('commercial_plan_id', $plan->id)
                ->where('block_size_gb', $size)
                ->where('currency', $currency),
            make: fn (): Model => new CommercialBlockPrice([
                'commercial_plan_id' => $plan->id,
                'block_size_gb' => $size,
                'currency' => $currency,
                'minor_unit_exponent' => $exponent,
                'unit_sell_price_minor' => $unitMinor,
                'effective_from' => $from,
                'effective_to' => null,
            ]),
            from: $from,
        );

        $this->audit->success(self::MODULE, 'plan.block_price_versioned', $actor, [
            'plan_id' => $plan->id, 'block_size_gb' => $size, 'price_id' => $price->id, 'currency' => $currency,
        ]);

        return $price;
    }

    /**
     * A configuration's fixed FINAL price. On a `component` plan it replaces the
     * formula for this configuration; it is never added to it.
     *
     * @param  array{currency:string,sell_price:string,effective_from?:?Carbon}  $input
     */
    public function addConfigurationPriceVersion(User $actor, CommercialPlanConfiguration $configuration, array $input): CommercialConfigurationPrice
    {
        $this->authorize($actor, 'configuration_price_versioned', [
            'plan_id' => $configuration->commercial_plan_id, 'configuration_id' => $configuration->id,
        ]);

        [$currency, $exponent] = $this->currency($input['currency'] ?? null);
        $sellMinor = $this->sellMinor($input['sell_price'] ?? null, $exponent);
        $from = $input['effective_from'] ?? Carbon::now();

        /** @var CommercialConfigurationPrice $price */
        $price = $this->openVersion(
            lock: function () use ($configuration): void {
                $this->lockedPlan(CommercialPlan::query()->findOrFail($configuration->commercial_plan_id));
            },
            open: fn (): Builder => CommercialConfigurationPrice::query()
                ->where('commercial_plan_configuration_id', $configuration->id)
                ->where('currency', $currency),
            make: fn (): Model => new CommercialConfigurationPrice([
                'commercial_plan_configuration_id' => $configuration->id,
                'currency' => $currency,
                'minor_unit_exponent' => $exponent,
                'sell_price_minor' => $sellMinor,
                'effective_from' => $from,
                'effective_to' => null,
            ]),
            from: $from,
        );

        $this->audit->success(self::MODULE, 'plan.configuration_price_versioned', $actor, [
            'plan_id' => $configuration->commercial_plan_id, 'configuration_id' => $configuration->id,
            'price_id' => $price->id, 'currency' => $currency,
        ]);

        return $price;
    }

    /**
     * Close the open version at `from` and insert the new one, in one
     * transaction — retried, like `PlanPricingService`, because two first-ever
     * writers lock an empty range and can deadlock on MySQL instead of meeting
     * at the unique index.
     *
     * @param  \Closure():void  $lock  locks the owning plan and checks the target
     * @param  \Closure():Builder  $open  the versions of this key
     * @param  \Closure():Model  $make  the new, unsaved version
     */
    private function openVersion(\Closure $lock, \Closure $open, \Closure $make, Carbon $from): Model
    {
        try {
            return DB::transaction(function () use ($lock, $open, $make, $from): Model {
                $lock();
                $current = $open()->whereNull('effective_to')->lockForUpdate()->orderByDesc('effective_from')->first();
                if ($current !== null) {
                    if ($from->lessThanOrEqualTo($current->effective_from)) {
                        throw PlanCatalogException::code('price_overlap');
                    }
                    $current->effective_to = $from;
                    $current->save();
                }
                $price = $make();
                $price->save();

                return $price;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw PlanCatalogException::code('price_open_conflict');
        }
    }

    /** @return array{0:string,1:int} */
    private function currency(mixed $currency): array
    {
        $currency = strtoupper(trim(is_string($currency) ? $currency : ''));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw PlanCatalogException::code('price_currency_required');
        }

        return [$currency, MinorUnits::exponentFor($currency)];
    }

    private function sellMinor(mixed $decimal, int $exponent): int
    {
        if (! is_string($decimal) && ! is_int($decimal)) {
            throw PlanCatalogException::code('price_sell_invalid');
        }
        try {
            $minor = MinorUnits::toMinor((string) $decimal, $exponent);
        } catch (\InvalidArgumentException) {
            throw PlanCatalogException::code('price_sell_invalid');
        }
        if ($minor < 0) {
            throw PlanCatalogException::code('price_sell_negative');
        }

        return $minor;
    }

    private function lockedPlan(CommercialPlan $plan): CommercialPlan
    {
        $locked = CommercialPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
        if ($locked->isArchived()) {
            throw PlanCatalogException::code('plan_archived');
        }
        if (! $locked->hasDataBlocks()) {
            throw PlanCatalogException::code('configuration_plan_not_configurable');
        }

        return $locked;
    }

    /** @param array<string,mixed> $meta */
    private function authorize(User $actor, string $action, array $meta = []): void
    {
        if (! $this->permissions->allows($actor, PlatformPermissionService::PLANS_MANAGE)) {
            $this->audit->denied(self::MODULE, 'plan.'.$action, $actor, $meta);
            throw PlanCatalogException::forbidden();
        }
    }
}
