<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Versioned pricing. A revision NEVER overwrites a figure: it closes the open
 * version at the new one's start and inserts a new open version, so every
 * historical reference keeps its price. At most one open version exists per
 * (plan, currency), and periods never overlap. Money is parsed from decimal
 * strings to integer minor units through `MinorUnits` — never float.
 */
final readonly class PlanPricingService
{
    private const MODULE = 'accounts';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /**
     * Open a new price version for a plan+currency, closing the current one.
     *
     * `sell_price`, `cost` and `tax` are decimal strings in the currency's MAJOR
     * unit (e.g. '45.00'), converted here to integer minor units — NOT raw minor
     * values, despite the columns' `_minor` names.
     *
     * @param  array{currency:string,sell_price:string,supplier_price?:?string,cost?:?string,billing_cycle?:string,fees?:?array,tax_rate_bp?:?int,tax?:?string,effective_from?:?Carbon}  $input
     */
    public function addPriceVersion(User $actor, CommercialPlan $plan, array $input): CommercialPlanPrice
    {
        $this->authorize($actor, 'price_versioned', ['plan_id' => $plan->id]);

        $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw PlanCatalogException::code('price_currency_required');
        }
        $exponent = MinorUnits::exponentFor($currency);
        $sellMinor = $this->toMinor($input['sell_price'] ?? null, $exponent, 'price_sell_invalid');
        if ($sellMinor < 0) {
            throw PlanCatalogException::code('price_sell_negative');
        }
        $costMinor = isset($input['cost']) && $input['cost'] !== null
            ? $this->toMinor($input['cost'], $exponent, 'price_cost_invalid') : null;
        if ($costMinor !== null && $costMinor < 0) {
            throw PlanCatalogException::code('price_cost_negative');
        }
        // «سعر المورد الأساسي» B — the supplier's regular price for the plan, the
        // baseline the month-end invoice divides A by. Optional and owner-entered
        // (never guessed), and DISTINCT from `cost_minor` (internal cost), which
        // keeps its own meaning. A new version with the same sell + this baseline
        // is how an existing plan gains B without changing its agreed sell.
        $supplierMinor = isset($input['supplier_price']) && $input['supplier_price'] !== null
            ? $this->toMinor($input['supplier_price'], $exponent, 'price_supplier_invalid') : null;
        if ($supplierMinor !== null && $supplierMinor < 0) {
            throw PlanCatalogException::code('price_supplier_negative');
        }
        $taxMinor = isset($input['tax']) && $input['tax'] !== null
            ? $this->toMinor($input['tax'], $exponent, 'price_tax_invalid') : null;
        if ($taxMinor !== null && $taxMinor < 0) {
            throw PlanCatalogException::code('price_tax_negative');
        }
        $taxRateBp = $input['tax_rate_bp'] ?? null;
        // A rate is integer basis points — never a fractional rate that the
        // unsigned-integer column would round (13 for 12.5) or a non-numeric string.
        if ($taxRateBp !== null && (! is_int($taxRateBp) || $taxRateBp < 0 || $taxRateBp > 10000)) {
            throw PlanCatalogException::code('price_tax_rate_invalid');
        }
        $billingCycle = (string) ($input['billing_cycle'] ?? 'monthly');
        // A short slug, not free text — keeps a garbage or numeric value out of
        // the column without inventing a fixed business vocabulary here.
        if (! preg_match('/^[a-z][a-z0-9_]{0,15}$/', $billingCycle)) {
            throw PlanCatalogException::code('price_billing_cycle_invalid');
        }
        $from = $input['effective_from'] ?? Carbon::now();

        try {
            // Retry (the repo's first-writer convention): two concurrent first-ever
            // writers for one (plan, currency) lock an empty range and can deadlock
            // on MySQL rather than hit the unique index. The loser retries, sees the
            // winner's open row, and either closes it or raises `price_overlap`.
            $price = DB::transaction(function () use ($plan, $currency, $exponent, $sellMinor, $supplierMinor, $costMinor, $taxMinor, $taxRateBp, $billingCycle, $input, $from): CommercialPlanPrice {
                // Lock this plan+currency's open version, if any, and close it at the
                // new start — so two concurrent writers cannot both leave one open.
                $open = CommercialPlanPrice::query()
                    ->where('commercial_plan_id', $plan->id)
                    ->where('currency', $currency)
                    ->whereNull('effective_to')
                    ->lockForUpdate()
                    ->orderByDesc('effective_from')
                    ->first();

                if ($open !== null) {
                    if ($from->lessThanOrEqualTo($open->effective_from)) {
                        // A new version must start AFTER the one it supersedes.
                        throw PlanCatalogException::code('price_overlap');
                    }
                    $open->effective_to = $from;
                    $open->save();
                }

                $price = new CommercialPlanPrice;
                $price->fill([
                    'commercial_plan_id' => $plan->id,
                    'currency' => $currency,
                    'minor_unit_exponent' => $exponent,
                    'sell_price_minor' => $sellMinor,
                    'supplier_price_minor' => $supplierMinor,
                    'cost_minor' => $costMinor,
                    'billing_cycle' => $billingCycle,
                    'fees' => $input['fees'] ?? null,
                    'tax_rate_bp' => $taxRateBp,
                    'tax_minor' => $taxMinor,
                    'effective_from' => $from,
                    'effective_to' => null,
                ]);
                $price->save();

                return $price;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The DB holds at most one OPEN version per (plan, currency). Two
            // concurrent first-ever writers each find no open row to lock and
            // both try to insert one; the index rejects the loser. Report it as
            // a conflict — never leave two open prices for one plan+currency.
            throw PlanCatalogException::code('price_open_conflict');
        }

        // Record the versioned amounts, not just ids: the supplier baseline (B)
        // now re-prices every new month-end ratio row for accounts on this plan,
        // so a baseline change must be visible in the forensic trail. Prices are
        // not secrets; the AuditLogger deny-list covers credentials only.
        $this->audit->success(self::MODULE, 'plan.price_versioned', $actor, [
            'plan_id' => $plan->id,
            'price_id' => $price->id,
            'currency' => $currency,
            'sell_price_minor' => $sellMinor,
            'supplier_price_minor' => $supplierMinor,
            'cost_minor' => $costMinor,
        ]);

        return $price;
    }

    /** The price in force for a plan+currency at an instant, or null. */
    public function currentPrice(CommercialPlan $plan, string $currency, ?Carbon $at = null): ?CommercialPlanPrice
    {
        $at ??= Carbon::now();

        return CommercialPlanPrice::query()
            ->where('commercial_plan_id', $plan->id)
            ->where('currency', strtoupper($currency))
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->first();
    }

    private function toMinor(mixed $decimal, int $exponent, string $code): int
    {
        if (! is_string($decimal) && ! is_int($decimal)) {
            throw PlanCatalogException::code($code);
        }
        try {
            return MinorUnits::toMinor((string) $decimal, $exponent);
        } catch (\InvalidArgumentException) {
            throw PlanCatalogException::code($code);
        }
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
