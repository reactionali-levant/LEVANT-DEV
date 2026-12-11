<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Change an account's commercial plan from its edit form.
 *
 * A LEVANT record, not a Starlink change: nothing is written to the provider
 * (automated writes stay off; Starlink is changed by hand, then synced). It
 * sets the plan LEVANT bills from, so it is held to the money-writing bar the
 * reviewed sync recovery set (`AccountCapabilities::canChangeCommercialPlan()`,
 * asked again on every write): the account is in the actor's scope (the
 * controller resolves it), and the actor may edit accounts, see financial
 * fields on the unrestricted projection and holds `starlink-plans.manage` —
 * EXPLICIT_ONLY, granted to a named person. The route is behind `2fa.fresh:15`.
 *
 * Fixed plans only, at the plan's CURRENT USD price, which the caller must
 * confirm by id (the price it was shown); a price that moved, or an account
 * whose plan moved since the warning, is refused whole (compare-and-set under
 * the account row lock — `updated_at` has only second precision). An account a
 * data-block quote prices, or one a plan-change request, an execution or an
 * activation holds, is left to that flow.
 *
 * Effective now — the immediate change the team lead ruled takes the new
 * price at once — and recorded in the plan history from this instant, so a
 * month that closed before it keeps the plan it was on. Never backdated.
 */
final readonly class AccountCommercialPlanChange
{
    public const CURRENCY = 'USD';

    public function __construct(
        private AccountCapabilities $capabilities,
        private PlanPricingService $pricing,
        private AccountCommercialPlanHistory $history,
        private AuditLogger $audit,
    ) {}

    public function mayChange(?User $actor): bool
    {
        return $this->capabilities->canChangeCommercialPlan($actor);
    }

    /**
     * Fixed plans an account may be moved to, each at its current USD price.
     *
     * @return list<array{plan_id:int,plan_name:string,price_id:int,sell_price:string,currency:string,supplier_baseline_set:bool}>
     */
    public function options(): array
    {
        $out = [];
        foreach (CommercialPlan::query()->active()->where('configuration_kind', CommercialPlan::KIND_FIXED)->orderBy('sort_order')->orderBy('name_ar')->get() as $plan) {
            $price = $this->pricing->currentPrice($plan, self::CURRENCY);
            if ($price === null || (int) $price->minor_unit_exponent !== 2) {
                continue;
            }
            $out[] = self::describe($plan, $price);
        }

        return $out;
    }

    /**
     * The target plan and price the change would write, or the refusal — the
     * checks `apply()` repeats under the lock.
     *
     * @return array{plan:CommercialPlan,price:CommercialPlanPrice}
     */
    public function target(StarlinkAccount $account, int $planId, bool $lock = false): array
    {
        $this->assertChangeable($account, $lock);
        ['plan' => $plan, 'price' => $price] = $this->plan($planId, $lock);
        if ((int) $account->commercial_plan_id === (int) $plan->id) {
            throw new InvalidArgumentException('account_plan_unchanged');
        }

        return ['plan' => $plan, 'price' => $price];
    }

    /**
     * A plan an account may be moved to, at its current USD price — the half
     * of `target()` that does not depend on the account (a bulk change asks it
     * once, before its rows).
     *
     * @return array{plan:CommercialPlan,price:CommercialPlanPrice}
     *
     * @throws InvalidArgumentException commercial_plan_unavailable
     */
    public function plan(int $planId, bool $lock = false): array
    {
        $query = CommercialPlan::query()->whereKey($planId);
        $plan = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($plan === null || ! $plan->isActive() || $plan->configuration_kind !== CommercialPlan::KIND_FIXED) {
            throw new InvalidArgumentException('commercial_plan_unavailable');
        }
        $price = $this->pricing->currentPrice($plan, self::CURRENCY);
        if ($price === null || (int) $price->minor_unit_exponent !== 2) {
            throw new InvalidArgumentException('commercial_plan_unavailable');
        }

        return ['plan' => $plan, 'price' => $price];
    }

    /**
     * @param  array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int}  $expected  the plan fields the warning was drawn from
     * @param  string  $channel  the edit form's one row, or a bulk change of several (the history's source and the audit's channel)
     */
    public function apply(User $actor, int $accountId, int $planId, int $confirmedPriceId, array $expected, string $channel = AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT): StarlinkAccount
    {
        if (! $this->mayChange($actor)) {
            $this->refuse($actor, $accountId, 'permission_denied');
        }

        try {
            return $this->applyLocked($actor, $accountId, $planId, $confirmedPriceId, $expected, $channel);
        } catch (InvalidArgumentException $e) {
            // Written after the rollback, so the refusal survives it.
            $this->refuse($actor, $accountId, $e->getMessage());
        }
    }

    /**
     * Record a refused change and refuse it. Also the controller's answer for
     * an account outside the actor's scope, so a probe of another branch's
     * account leaves the same trace as any other refusal.
     */
    public function refuse(User $actor, int $accountId, string $reason): never
    {
        $this->audit->denied('accounts', 'account.commercial_plan_change_denied', $actor, ['account_id' => $accountId, 'reason' => $reason]);

        throw new InvalidArgumentException($reason);
    }

    /** @param  array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int}  $expected */
    private function applyLocked(User $actor, int $accountId, int $planId, int $confirmedPriceId, array $expected, string $channel): StarlinkAccount
    {
        if (! in_array($channel, [AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT, AccountCommercialPlanHistory::SOURCE_ACCOUNT_BULK_EDIT], true)) {
            throw new InvalidArgumentException('invalid_plan_change_channel');
        }

        return DB::transaction(function () use ($actor, $accountId, $planId, $confirmedPriceId, $expected, $channel): StarlinkAccount {
            $account = StarlinkAccount::query()->whereKey($accountId)->lockForUpdate()->first();
            if ($account === null) {
                throw new InvalidArgumentException('account_not_found');
            }
            $before = AccountCommercialPlanHistory::stateOf($account);
            if ($before !== $expected) {
                throw new InvalidArgumentException('account_plan_change_stale');
            }
            ['plan' => $plan, 'price' => $price] = $this->target($account, $planId, true);
            if ((int) $price->id !== $confirmedPriceId) {
                throw new InvalidArgumentException('account_plan_change_stale');
            }

            $account->forceFill([
                'commercial_plan_id' => $plan->id,
                'commercial_plan_price_id' => $price->id,
                // One frozen price per account: a fixed plan's version, never beside a quote.
                'commercial_price_quote_id' => null,
                'updated_by_user_id' => $actor->id,
            ])->save();
            $this->history->record($account, $before, $channel, null, $actor);

            $this->audit->success('accounts', 'account.commercial_plan_set_from_edit', $actor, [
                'account_id' => $account->id,
                'account_number' => $account->account_number,
                'previous_plan_id' => $before['commercial_plan_id'],
                'previous_price_id' => $before['commercial_plan_price_id'],
                'previous_quote_id' => $before['commercial_price_quote_id'],
                'plan_id' => $plan->id,
                'price_id' => $price->id,
                // The operator's word that this is the plan, never a provider read.
                'verification' => 'operator_confirmed',
                'channel' => $channel,
            ]);

            return $account;
        });
    }

    /** @return array{plan_id:int,plan_name:string,price_id:int,sell_price:string,currency:string,supplier_baseline_set:bool} */
    public static function describe(CommercialPlan $plan, CommercialPlanPrice $price): array
    {
        return [
            'plan_id' => (int) $plan->id,
            'plan_name' => (string) $plan->name_ar,
            'price_id' => (int) $price->id,
            'sell_price' => $price->sellPriceDecimal(),
            'currency' => (string) $price->currency,
            'supplier_baseline_set' => $price->supplier_price_minor !== null && (int) $price->supplier_price_minor > 0,
        ];
    }

    /** Who else owns this account's plan right now — the holds the sync binding takes too. */
    private function assertChangeable(StarlinkAccount $account, bool $lock): void
    {
        $current = $account->commercial_plan_id === null ? null : CommercialPlan::query()->find($account->commercial_plan_id);
        if ($account->commercial_price_quote_id !== null
            || ($current !== null && $current->configuration_kind !== CommercialPlan::KIND_FIXED)) {
            throw new InvalidArgumentException('account_plan_configuration_owned');
        }

        $job = $account->activeActivationJob();
        $submission = IntakeSubmission::query()->where('command', 'plan_change')->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('identifier_type', 'account_number')->where('identifier_value', (string) $account->account_number);
        // An execution still in flight holds the account: granted (a write may
        // be on its way), scheduled for the next cycle, or of unknown outcome —
        // the set `PlanChangeExecutionService` itself treats as in flight. Not
        // `active_slot`: every state but a refusal keeps it
        // (`intake_plan_exec_slot_chk`), so a change verified long ago would
        // hold the account for ever.
        $execution = IntakePlanChangeExecution::query()->where('starlink_account_id', $account->id)
            ->whereIn('state', [IntakePlanChangeExecution::STATE_CLAIMED, IntakePlanChangeExecution::STATE_VERIFICATION_UNKNOWN, IntakePlanChangeExecution::STATE_SCHEDULED]);
        if ($account->reserved_at !== null
            || ($lock ? $job->lockForUpdate() : $job)->exists()
            || ($lock ? $submission->lockForUpdate() : $submission)->exists()
            || ($lock ? $execution->lockForUpdate() : $execution)->exists()) {
            throw new InvalidArgumentException('account_plan_change_busy');
        }
    }
}
