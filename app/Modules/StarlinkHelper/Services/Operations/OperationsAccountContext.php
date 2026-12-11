<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\DataBlockConfigurationBlocks;
use App\Modules\Accounts\Services\Plans\DataBlockConfigurationComparison;
use App\Modules\Accounts\Services\Plans\DataBlockProductFamily;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\Accounts\Services\ProviderSync\ProviderConvergence;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\AccountPlanSellPrice;
use App\Modules\Accounts\ValueObjects\DeviceIdentityComparison;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\PlanChangeCommand;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\PlanChange\LegacyManualCommercialSelection;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use Carbon\CarbonImmutable;

/**
 * What the Extension's LEVANT panel may show about the account a Starlink
 * page's evidence names. Reads only.
 *
 * ## Operating is not being told
 *
 * The account NUMBER is the one the signed-in company login already names —
 * `ahmadsyria271` is `271` — so it is returned to anybody who may operate the
 * account, exactly as provider sync returns it. Everything LEVANT HOLDS about
 * the account is a different question: it is shown only inside the person's
 * WEBSITE scope (`OperationsAuthorizer::canSee`), because the Extension rule
 * lets an employee operate every account, not read everybody's records.
 *
 * Inside it, the website's own projection applies: a Sender or Supervisor
 * gets only fields of the restricted projection, and the financial block
 * needs `starlink-accounts.sensitive-fields.view` and the full projection —
 * the same decision as the website and the lookup card.
 *
 * No hierarchy names, notes, `ameen_code` or allocation internals: the panel
 * sits inside a third party's page, and none of them is needed to operate it.
 *
 * ## A matched account is not a synchronized one
 *
 * Starlink's live line is the truth for the plan it is on now; LEVANT's
 * answer is its linked commercial plan, independently of the latest provider
 * reading and catalog rollout flag. Unlinked accounts keep the `StoredPlan`
 * legacy fallback (synced financial value, else activation snapshot), so the panel can compare the two
 * and say when LEVANT needs a sync. It used to return `package` — the
 * activation workflow's snapshot, which nothing refreshes — and the panel
 * showed the open package for an account Starlink had on 100 GB while
 * calling it matched. The comparison runs on full-projection readers only:
 * the stored plan is read off the financial value, which the restricted
 * projection never carries.
 *
 * The device is another part of the same question (`device_comparison`): the
 * account is FOUND from one positive identifier, and LEVANT may still hold a
 * stale KIT or UT beside it.
 *
 * ## «متزامن» is Provider Sync's own verdict
 *
 * The plan and the device were once ALL the panel's «متزامن» meant, while a
 * sync wrote nine columns: Starlink Active against LEVANT's `إيقاف مؤقت`, plan
 * and device agreeing, read as synchronized. When the page sends the snapshot
 * it read (`provider_snapshot`), `convergence` is `ProviderConvergence`'s
 * answer — every provider-backed column, decided by the sync's interpreter,
 * reconciler and writer without writing. Full-projection readers only, like
 * the device: the stored values are the website's, and a restricted reader
 * is not told even whether they differ.
 */
final readonly class OperationsAccountContext
{
    public function __construct(
        private OperationsAuthorizer $authorizer,
        private AccountCapabilities $capabilities,
        private PlanChangeExecutionService $executions,
        private ProviderConvergence $convergence,
        private CommercialCatalogQuery $commercialPlans,
        private DataBlockConfigurationComparison $dataBlocks,
        private ProviderFixedPlanComparison $fixedPlans,
    ) {}

    /**
     * `$live` is the page's own device evidence — what the request already
     * resolved the account from — compared, never trusted, against what LEVANT
     * stored (`DeviceIdentityComparison`).
     *
     * @return array{account_number: string, details: array<string,mixed>|null}
     */
    public function describe(User $user, StarlinkAccount $account, ?ProviderDeviceIdentity $live = null, ?ProviderSnapshot $snapshot = null): array
    {
        if (! $this->authorizer->canSee($user, (int) $account->getKey())) {
            return ['account_number' => (string) $account->account_number, 'details' => null];
        }

        // Every field below is on the restricted projection too
        // (AccountCapabilities::RESTRICTED_FIELDS), except the ones gated on
        // the full one.
        $full = ! $this->capabilities->isRestricted($user);

        // Resolve the fixed-plan projection ONCE for this render: convergence
        // (below) and the fixed_plan_match section both need it, and describe()
        // issues the read-map/plan/price SELECTs. describe() is null without a
        // full projection and returns null cheaply when not applicable.
        $fixedPlan = $full ? $this->fixedPlans->describe($account, $snapshot) : null;

        return [
            'account_number' => (string) $account->account_number,
            'details' => [
                'account_name' => $account->account_name,
                'service_status' => $account->service_status,
                'plan' => $full ? $this->storedPlan($account) : null,
                'payment_due_date' => $account->payment_due_date?->toDateString(),
                'last_synced_at' => $full ? ProviderSyncRun::lastCleanLiveSyncAt((int) $account->getKey())?->toIso8601String() : null,
                'financial' => $full && $this->capabilities->canViewSensitive($user) ? [
                    'status' => $account->financial_status,
                    'plan_sell_price' => AccountPlanSellPrice::of($account),
                    'value_amount' => $account->financial_value_amount === null ? null : (string) $account->financial_value_amount,
                    'billing_account' => $account->billing_account,
                ] : null,
                'open_plan_change' => $full ? $this->openPlanChange($account) : null,
                // Resolved is not synchronized: LEVANT's serial, KIT and UT
                // beside Starlink's, field by field. The stored values are
                // the website's full projection, so a restricted reader gets
                // none — not even whether they differ.
                'device_comparison' => $full ? DeviceIdentityComparison::of($account, $live ?? new ProviderDeviceIdentity)->toArray() : null,
                // Every provider-backed column, as a sync would decide it.
                // Null without a snapshot (an older Extension): unknown, never
                // "synced" by default.
                'convergence' => $full && $snapshot !== null
                    ? $this->convergence->evaluate($snapshot, $account, CarbonImmutable::now(), $fixedPlan)->toArray($this->capabilities->canViewSensitive($user))
                    : null,
                // A Priority line's blocks beside the configuration LEVANT sold
                // it — shown for a person to reconcile, never corrected. Fixed
                // agreements without a quote use fixed_plan_match instead.
                'data_blocks' => $full ? $this->dataBlockComparison($account, $snapshot) : null,
                ...($full && ProviderFixedPlanComparison::applicable($account)
                    ? ['fixed_plan_match' => $fixedPlan] : []),
            ],
        ];
    }

    /**
     * From the page's own read when it asked the pool question (0.16.0), else
     * from the last clean sync's reading. A pool the page could not read is
     * "unread", never "no blocks".
     *
     * @return array<string,mixed>|null
     */
    private function dataBlockComparison(StarlinkAccount $account, ?ProviderSnapshot $snapshot): ?array
    {
        if (! config('accounts.dynamic_plans_enabled')) {
            return null;
        }
        // A fixed agreement intentionally has no dynamic quote. Calling the
        // quote-only comparison here would label its provider blocks as a
        // missing configuration even when the fixed plan is correct (M2073).
        // The independent fixed_plan_match projection owns that agreement's
        // known, unknown and differing states, including while binding is off.
        // Keep quoted, unlinked and invalid references on the existing path;
        // this panel-only boundary must not suppress the legacy audit report.
        if ($account->commercial_price_quote_id === null && $account->commercial_plan_id !== null
            && CommercialPlan::query()->whereKey($account->commercial_plan_id)->value('configuration_kind') === CommercialPlan::KIND_FIXED) {
            return null;
        }
        $subscription = $snapshot?->subscription;
        if (! is_array($subscription) || ! array_key_exists('data_pool_id', $subscription)) {
            return $this->dataBlocks->fromReading($account);
        }
        $poolId = $subscription['data_pool_id'] ?? null;
        $pool = $snapshot->dataPool;
        if ($poolId !== null && (! $snapshot->dataPoolReadable() || $pool['data_pool_id'] !== $poolId)) {
            return $this->dataBlocks->compare($account, null);
        }

        return $this->dataBlocks->compare($account, [
            'data_pool_id' => $poolId,
            'base_product_id' => $poolId === null ? null : $pool['base_product_id'],
            'recurring' => $poolId === null ? [] : $pool['recurring'],
            'current_cycle' => $poolId === null ? [] : $pool['current_cycle'],
            'observed_at' => $snapshot->observedAt?->toISOString(),
        ]);
    }

    private function storedPlan(StarlinkAccount $account): array
    {
        if ($account->commercial_plan_id === null) {
            return StoredPlan::of($account)->toArray();
        }
        // The account's commercial agreement is not the latest provider read.
        // Turning off catalog selection must not hide an existing agreement.
        $plan = CommercialPlan::query()->find($account->commercial_plan_id);

        // A linked account's package is its PLAN's, read the way
        // PlanChangeIntentResolver reads it: what LEVANT bills, and what a
        // Standby reactivation restores. Its legacy amount is not (sync no
        // longer writes it once price-linked — isLegacyAmountPreserved — and
        // a plan change moves the plan, not the amount), so a package read
        // from the amount would bring a line back on the plan it left. A plan
        // that is neither legacy package (a Priority plan) names none:
        // unknown, which the reactivation refuses, never a guess.
        return [
            'package' => LegacyManualCommercialSelection::packageOf($plan),
            'source' => StoredPlan::COMMERCIAL_PLAN,
            'commercial_plan_id' => (int) $account->commercial_plan_id,
            'commercial_plan_name' => $plan?->name_ar,
        ];
    }

    /**
     * The plan the live Starlink line is on, from the product the page read —
     * through the same mapping a live sync writes with. Null when the page
     * sent no product; `package` null when LEVANT does not sell it.
     *
     * `product_id` echoes the product this answer names (null when only a
     * description was sent), so the Extension's plan change binds LEVANT's
     * package to the line's own product from LEVANT's answer — not from what
     * it remembers asking (0.10.7).
     *
     * `source` says how the package is known (`ProviderPlanClassification`,
     * 0.10.8): `known_product_id` is the only one a provider write may act on;
     * `description` is shown and compared, never written to.
     *
     * @return array{product_id: ?string, package: ?string, source: string}|null
     */
    public function providerPlan(?string $productId, ?string $productDescription, ?StarlinkAccount $account = null, ?User $reader = null): ?array
    {
        if (trim((string) $productId) === '' && trim((string) $productDescription) === '') {
            return null;
        }

        $result = [
            'product_id' => trim((string) $productId) === '' ? null : $productId,
            ...ProviderPlanValue::classify($productId, $productDescription)->toArray(),
        ];
        if (config('accounts.dynamic_plans_enabled') && $account !== null && $productId !== null && $this->mayReadCommercialPlan($reader, $account)) {
            $commercial = $this->commercialPlans->planForProduct($productId, (string) $account->account_number);
            if ($commercial !== null) {
                $result['commercial_plan_id'] = (int) $commercial->id;
                $result['commercial_plan_name'] = $commercial->name_ar;
                if ($result['source'] !== 'known_product_id') {
                    $result['source'] = 'commercial_mapping';
                }
            }
        }

        return $result;
    }

    /**
     * Which LEVANT package each product Starlink OFFERS the page's line is —
     * the same `ProviderPlanValue` mapping a live sync writes with, so a
     * Standby reactivation restores the package LEVANT recorded through one
     * mapping, never a second one in the client. About the page, like
     * `providerPlan()`: global legacy classification is available to operators;
     * commercial mapping enrichment requires full website visibility. `package` null is a product LEVANT does not sell —
     * Residential, Standby, a fee — never guessed.
     *
     * `source` as for `providerPlan()`: a target named only by its
     * description is shown, never written to (0.10.8).
     *
     * @param  list<array{product_id:string,product_description:?string}>  $offered
     * @return list<array{product_id:string,package:?string,source:string}>
     */
    public function offeredPlans(array $offered, ?StarlinkAccount $account = null, ?User $reader = null): array
    {
        if ($account !== null && ! $this->mayReadCommercialPlan($reader, $account)) {
            $account = null;
        }
        $selectedPlanId = null;
        $open = null;
        if ($account !== null) {
            $open = $this->openPlanChange($account);
            $selectedPlanId = filter_var($open['commercial_selection']['plan_id'] ?? null, FILTER_VALIDATE_INT);
        }

        return array_map(function (array $product) use ($selectedPlanId, $account, $open): array {
            $classification = ProviderPlanValue::classify($product['product_id'], $product['product_description']);
            $result = ['product_id' => $product['product_id'], ...$classification->toArray()];
            if ($selectedPlanId === false || $selectedPlanId === null || $account === null) {
                return $result;
            }

            $captured = ProviderProduct::query()->where('product_id', $product['product_id'])->first();
            $plan = CommercialPlan::query()->find((int) $selectedPlanId);
            $mapping = $captured === null || $plan === null ? null : $this->commercialPlans
                ->providerMappingFor($plan, 'plan_change', $captured->region_code, (string) $account->account_number);
            if ($mapping === null || $mapping->provider_product_id !== $captured->id || $plan === null || ! $captured->servesPlan($plan)) {
                return $result;
            }
            $intent = PlanChangeIntent::fromPayload($open);
            $package = $intent?->isCommercial() ? null : ($plan?->is_unlimited ? 'unlimited' : ($plan?->data_allowance_gb === 100 ? '100gb' : null));
            $request = $open;
            $timing = $request['commercial_selection']['plan_change_timing'] ?? null;
            $timingEnabled = $timing === 'immediate' ? (bool) $plan?->plan_change_immediate_enabled
                : ($timing === 'next_cycle' ? (bool) $plan?->plan_change_next_cycle_enabled : false);
            $scheduledAllowed = $timing !== 'next_cycle' || config('accounts.dynamic_plan_scheduled_writes_enabled');
            // A change to or from a data-block plan is offered as a write only
            // where the request carries `data_blocks` (2026-10-31) — the write
            // flag on for this account, and a kind the claim grants. Otherwise
            // the claim refuses it, and the panel must not draw a button the
            // server will refuse (leaving Priority among them).
            $current = $intent?->currentPlanId === null ? null : CommercialPlan::query()->find($intent->currentPlanId);
            $dataBlocks = $plan?->hasDataBlocks() || $current?->hasDataBlocks();
            if ($plan !== null && (! $dataBlocks || isset($open['data_blocks'])) && $plan->status === CommercialPlan::STATUS_ACTIVE && $plan->visible_in_plan_change
                && $timingEnabled && $scheduledAllowed && (($intent?->isCommercial() && config('accounts.dynamic_plans_enabled') && $intent->targetPlanId === $plan->id)
                    || ($package !== null && $package === ($request['target_package'] ?? null)))) {
                $result['package'] = $package;
                $result['source'] = 'commercial_mapping';
                $result['commercial_plan_id'] = (int) $plan->id;
            }

            return $result;
        }, $offered);
    }

    /**
     * What a data-block request asks of the line, for the worker to check its
     * read against: the kind, the configuration's blocks by product
     * (`DataBlockConfigurationBlocks`, the claim's own answer) and, for a
     * change of monthly blocks, the ones LEVANT holds it on now. Null for a
     * request that is not one, or whose blocks cannot all be named.
     *
     * @return array{data_blocks: array<string,mixed>}|null
     */
    private function dataBlockRequest(StarlinkAccount $account, PlanChangeIntent $intent, mixed $selection): ?array
    {
        // Only where the claim could grant it: the write flag on for THIS
        // account. Off, an Extension is told nothing it could act on, and
        // refuses the request exactly as 0.16.0 did.
        if (! CustomerPlanSelection::isConfiguration($selection) || ! $intent->isCommercial()
            || ! DynamicPlans::dataBlockWritesEnabledFor((string) $account->account_number)) {
            return null;
        }
        $quote = CommercialPriceQuote::query()->find($selection['quote_id'] ?? 0);
        $plan = CommercialPlan::query()->find($intent->targetPlanId);
        if ($quote === null || $plan === null || (int) $quote->commercial_plan_id !== (int) $plan->id) {
            return null;
        }
        $recurring = $intent->isConfigurationChange();
        $target = DataBlockConfigurationBlocks::of($plan, (array) $quote->block_quantities, $recurring);
        if ($target === null || ! DataBlockConfigurationBlocks::withinProviderLimits($target) || ! self::blocksFitBases($plan)) {
            return null;
        }
        if (! $recurring) {
            // A switch starts from a FIXED plan; from Priority is not built.
            $from = CommercialPlan::query()->find($intent->currentPlanId);

            return $from === null || $from->hasDataBlocks() ? null : ['data_blocks' => ['kind' => 'switch', 'target' => $target]];
        }
        // What LEVANT holds the line on now: the account's own quote.
        $sold = $account->commercial_price_quote_id === null ? null : CommercialPriceQuote::query()->find($account->commercial_price_quote_id);
        $current = $sold === null || (int) $sold->commercial_plan_id !== (int) $plan->id ? null : DataBlockConfigurationBlocks::of($plan, (array) $sold->block_quantities, true);

        return $current === null || ! DataBlockConfigurationBlocks::withinProviderLimits($current) ? null
            : ['data_blocks' => ['kind' => 'recurring', 'target' => $target, 'current' => $current]];
    }

    /** Whether every block the plan names belongs with every base it maps — what the claim checks against the line's own base. */
    private static function blocksFitBases(CommercialPlan $plan): bool
    {
        $bases = DataBlockProductFamily::basesOf($plan);
        foreach (DataBlockProductFamily::blocksOf($plan) as $block) {
            foreach ($bases as $base) {
                if (DataBlockProductFamily::blockMismatch($block, $base) !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    private function mayReadCommercialPlan(?User $reader, StarlinkAccount $account): bool
    {
        // Account-specific mappings and LEVANT names are stored company data,
        // unlike the global legacy classification of the page's raw SKU.
        return $reader !== null && $this->authorizer->canSee($reader, (int) $account->id)
            && ! $this->capabilities->isRestricted($reader);
    }

    /**
     * The «تغيير الباقة» request an Operator could act on for this account
     * now, newest first, with the pair it was filed for — so the panel can
     * say when Starlink no longer shows the package the request was built on.
     * Read only; the request is never touched from here.
     *
     * `execution` says whether Starlink was already asked to make it
     * (`PlanChangeExecutionService`): `in_progress`, `unresolved`, `scheduled`,
     * `verified`, or null — so the panel
     * offers the change only while nothing holds the request. The claim
     * decides again under the lock; this is what to draw.
     *
     * `revision` is the request's `command_revision` — what the Extension's
     * claim must name, so a request converted since cannot be executed on an
     * older reading of it.
     *
     * @return array{reference: string, current_package: string, target_package: string, revision: int, execution: ?string}|null
     */
    private function openPlanChange(StarlinkAccount $account): ?array
    {
        $requests = IntakeSubmission::query()
            ->where('command', PlanChangeCommand::KEY)
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('identifier_type', 'account_number')
            ->where('identifier_value', (string) $account->account_number)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($requests as $request) {
            $intent = PlanChangeIntent::fromPayload($request->payload);
            if ($intent !== null && (! $intent->isCommercial() || config('accounts.dynamic_plans_enabled')) && $request->isOperatorActionable()) {
                $selection = is_array($request->payload) ? ($request->payload['commercial_selection'] ?? null) : null;

                return ['reference' => (string) $request->reference] + $intent->payload()
                    + (is_array($selection) ? ['commercial_selection' => ['plan_id' => (int) ($selection['plan_id'] ?? 0), 'plan_change_timing' => $selection['plan_change_timing'] ?? null]
                        + (CustomerPlanSelection::isConfiguration($selection) ? ['configuration_id' => (int) $selection['configuration_id']] : [])] : [])
                    + ($this->dataBlockRequest($account, $intent, $selection) ?? [])
                    + ['revision' => (int) $request->command_revision, 'execution' => $this->executions->holdFor((int) $request->id),
                        // The master kill-switch, echoed so the panel draws the
                        // request as "complete by hand" and never offers an
                        // automated write the claim would refuse. The claim
                        // re-decides this under the lock; this is only what to
                        // draw. Off, a request is still shown and workable by hand.
                        'automated_execution_enabled' => DynamicPlans::automatedPlanChangeEnabled()];
            }
        }

        return null;
    }
}
