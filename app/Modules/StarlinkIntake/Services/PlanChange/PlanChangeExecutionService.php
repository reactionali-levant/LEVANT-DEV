<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\DataBlockConfigurationBlocks;
use App\Modules\Accounts\Services\Plans\DataBlockProductFamily;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use App\Modules\StarlinkIntake\Exceptions\PlanChangeExecutionRefused;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\PlanChangeCommand;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONE authority on whether a «تغيير الباقة» write may be sent to Starlink.
 *
 * The Extension used to decide with a key in the browser's own storage — read,
 * then write, per tab. Two tabs both read nothing, both passed their
 * preflight and both sent the change; another browser, machine or Operator
 * never saw the key at all. Every browser now asks HERE, immediately before
 * the write, and only a granted claim sends it.
 *
 * ## The claim
 *
 * The request is found by its reference AND the account the page's evidence
 * names (resolved by the caller exactly as account-context resolves it), then
 * LOCKED, then decided — the decision's read view post-dates the lock, so a
 * completion, a conversion, a rejection or another claim that committed
 * while this one waited is what it sees. Under the lock: still a pending
 * `plan_change`, still Operator-actionable (approved, not with the supplier),
 * no outcome staged, at the revision the employee confirmed, still filed
 * against this account, and still the move the employee confirmed. A client's
 * pair and revision are EXPECTATIONS compared with the row, never written.
 * Then no other execution may hold the request (`active_slot`, unique): the
 * row lock serialises claims, and the index is the last word.
 *
 * Before any of it, the current product must be an id LEVANT knows as the
 * confirmed package. A known target uses the same id-based rule; a newly
 * captured target may proceed only when the request names a published plan,
 * that exact product is explicitly mapped for the account and direction, and
 * the request timing remains enabled. The fresh line read must also offer that
 * exact product/timing before the Extension asks for this grant. Catalog
 * capture or admin mapping alone never authorizes a write.
 *
 * ## What the result may do
 *
 * Only the claimant reports, and only forward: a definite refusal releases the
 * request (`refused`, slot freed) so a deliberate new attempt may claim it;
 * a verified change is final; an unknown result holds the request for good —
 * only a READ (the Extension's follow-up, or a live sync under the
 * execution's correlation that shows the target) may still turn it verified.
 * Nothing here ever lets a lease lapse into a second write. The first turn to
 * verified, on either path, queues the request's Data Entry follow-up in the
 * same transaction (`PlanChangeDataEntryFollowUp`, 2026-10-22).
 *
 * Lock order: request row, then execution row — the claim; account row, then
 * execution row — the report and the sync's confirmation (the sync already
 * holds the account). The report takes the account first because a verified
 * report writes the Data Entry item, whose key reaches the account: taken the
 * other way round, a report and a sync proving the same change deadlocked
 * (`MySqlPlanChangeDataEntryConcurrencyTest`). No path takes them the other
 * way round.
 */
final readonly class PlanChangeExecutionService
{
    public const NOT_CLAIMABLE = 'plan_change_not_claimable';

    public const EXECUTION_EXISTS = 'plan_change_execution_exists';

    public const NOT_FOUND = 'plan_change_execution_not_found';

    public const STATE_CONFLICT = 'state_conflict';

    public const PRODUCT_NOT_TRUSTED = 'provider_product_not_trusted';

    /** Automated plan-change writes are turned off at the master kill-switch. */
    public const AUTOMATION_DISABLED = 'plan_change_automation_disabled';

    public const OUTCOMES = [Execution::STATE_VERIFIED, Execution::STATE_REFUSED, Execution::STATE_VERIFICATION_UNKNOWN, Execution::STATE_SCHEDULED];

    public function __construct(
        private AuditLogger $audit,
        private PlanChangeDataEntryFollowUp $dataEntry,
        private CommercialCatalogQuery $commercialPlans,
        private PlanChangeIntentResolver $intents,
        private OperationsAuthorizer $operations,
        private AccountCapabilities $capabilities,
        private AccountCommercialPlanHistory $history,
    ) {}

    /**
     * Grant ONE provider write for the request, or refuse with nothing written.
     *
     * @throws PlanChangeExecutionRefused
     */
    public function claim(
        User $actor,
        StarlinkAccount $account,
        string $reference,
        int $expectedRevision,
        ?string $expectedCurrent,
        ?string $expectedTarget,
        string $currentProductId,
        string $targetProductId,
        ?string $currentProductDescription = null,
        ?string $targetProductDescription = null,
        string $serviceLineId = '',
        string $subscriptionReferenceId = '',
        ?int $expectedCurrentPlanId = null,
        ?int $expectedTargetPlanId = null,
        array $eligibility = [],
    ): Execution {
        if (! $this->operations->mayOperate($actor) || ! $this->operations->canSee($actor, (int) $account->id) || $this->capabilities->isRestricted($actor)) {
            throw $this->refuse($actor, null, self::NOT_CLAIMABLE, 'not_authorized');
        }
        // The master kill-switch, BEFORE either branch: no grant of any kind —
        // legacy or dynamic, immediate or next-cycle, fixed plan or data block —
        // while automated plan-change writes are off. This is the ONE grant a
        // write needs (see the class docblock), so refusing here is the whole
        // server-side guarantee that no NEW or PENDING claim becomes a write.
        // A grant already issued is unaffected: `report()` and the sync still
        // record the real outcome of a write that already left. Requests stay
        // fileable, approvable and completable by hand regardless.
        if (! DynamicPlans::automatedPlanChangeEnabled()) {
            throw $this->refuse($actor, null, self::AUTOMATION_DISABLED, 'automated_plan_change_disabled');
        }
        if ($expectedCurrentPlanId !== null || $expectedTargetPlanId !== null) {
            return $this->claimCommercial($actor, $account, $reference, $expectedRevision,
                $expectedCurrentPlanId, $expectedTargetPlanId, $currentProductId, $targetProductId,
                $serviceLineId, $subscriptionReferenceId, $eligibility);
        }
        $current = ProviderPlanValue::classify($currentProductId, $currentProductDescription);
        $target = ProviderPlanValue::classify($targetProductId, $targetProductDescription);
        $untrusted = ! $current->isTrustedForProviderWrite() || $current->package() !== $expectedCurrent ? 'current_product' : null;
        if ($untrusted !== null) {
            // Which product, and how LEVANT knew it — recognised from Starlink's
            // words, or not a plan at all — for whoever reads why.
            [$id, $classification] = $untrusted === 'current_product' ? [$currentProductId, $current] : [$targetProductId, $target];
            throw $this->refuse($actor, null, self::PRODUCT_NOT_TRUSTED, $untrusted, [
                'product_id' => $id,
                'product_source' => $classification->source,
                'product_package' => $classification->package(),
            ]);
        }

        // Chosen before the transaction, by the reference AND this account's
        // number: a reference on another account is the same answer as none.
        $candidateId = IntakeSubmission::query()
            ->where('reference', $reference)
            ->where('identifier_type', 'account_number')
            ->where('identifier_value', (string) $account->account_number)
            ->value('id');
        if ($candidateId === null) {
            throw $this->refuse($actor, null, self::NOT_CLAIMABLE, 'not_found');
        }
        if ($target->isTrustedForProviderWrite() && $target->package() !== $expectedTarget) {
            throw $this->refuse($actor, $candidateId, self::PRODUCT_NOT_TRUSTED, 'target_product', [
                'product_id' => $targetProductId,
                'product_source' => $target->source,
                'product_package' => $target->package(),
            ]);
        }
        if (! $target->isTrustedForProviderWrite()) {
            $payload = IntakeSubmission::query()->whereKey($candidateId)->first()?->payload;
            $selection = is_array($payload) ? ($payload['commercial_selection'] ?? null) : null;
            if (! is_array($selection)) {
                throw $this->refuse($actor, $candidateId, self::PRODUCT_NOT_TRUSTED, 'target_product', [
                    'product_id' => $targetProductId,
                    'product_source' => $target->source,
                    'product_package' => $target->package(),
                ]);
            }
        }

        try {
            return DB::transaction(function () use ($actor, $account, $candidateId, $reference, $expectedRevision, $expectedCurrent, $expectedTarget, $currentProductId, $targetProductId, $serviceLineId, $subscriptionReferenceId): Execution {
                $locked = IntakeSubmission::query()->whereKey($candidateId)->lockForUpdate()->first();
                $refusal = $this->claimRefusal($locked, $account, $reference, $expectedRevision, $expectedCurrent, $expectedTarget, $targetProductId);
                $target = ProviderPlanValue::classify($targetProductId, null);
                if ($refusal === null && ! $target->isTrustedForProviderWrite()) {
                    $selection = is_array($locked?->payload) ? ($locked->payload['commercial_selection'] ?? null) : null;
                    $planId = is_array($selection) ? filter_var($selection['plan_id'] ?? null, FILTER_VALIDATE_INT) : false;
                    $plan = $planId === false || $planId === null ? null : CommercialPlan::query()->find((int) $planId);
                    if ($plan === null || ! $this->selectionMapsProduct($plan, $targetProductId, (string) $account->account_number)) {
                        $refusal = 'provider_product_not_mapped';
                    }
                }
                if ($refusal !== null) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, $refusal);
                }
                /** @var IntakeSubmission $locked */
                $holding = Execution::query()
                    ->where('submission_id', $locked->id)
                    ->where('active_slot', 1)
                    ->lockForUpdate()
                    ->first();
                if ($holding !== null) {
                    // Claimed, verified, or a write nobody could confirm: the
                    // request is spoken for, and the hold says how.
                    throw new PlanChangeExecutionRefused(self::EXECUTION_EXISTS, (string) $holding->hold());
                }

                $now = now();
                $execution = new Execution;
                $execution->forceFill([
                    'public_id' => (string) Str::uuid(),
                    'correlation_id' => (string) Str::uuid(),
                    'submission_id' => $locked->id,
                    'submission_reference' => (string) $locked->reference,
                    'command_revision' => (int) $locked->command_revision,
                    'current_package' => $expectedCurrent,
                    'target_package' => $expectedTarget,
                    'target_product_id' => $targetProductId,
                    'current_product_id' => $currentProductId,
                    'service_line_id' => $serviceLineId,
                    'subscription_reference_id' => $subscriptionReferenceId,
                    'starlink_account_id' => $account->getKey(),
                    'account_number' => (string) $account->account_number,
                    'executed_by_user_id' => $actor->getKey(),
                    'state' => Execution::STATE_CLAIMED,
                    'active_slot' => 1,
                    'claimed_at' => $now,
                    'lease_expires_at' => $now->copy()->addSeconds(Execution::LEASE_SECONDS),
                ])->save();

                $this->audit->success('starlink-intake', 'intake.plan_change.execution_claimed', $actor, [
                    'execution_id' => $execution->public_id,
                    'submission_id' => $locked->id,
                    'command_revision' => (int) $locked->command_revision,
                    'account_id' => $account->getKey(),
                    'current_package' => $expectedCurrent,
                    'target_package' => $expectedTarget,
                    'current_product_id' => $currentProductId,
                    'target_product_id' => $targetProductId,
                ]);

                return $execution;
            }, 3);
        } catch (PlanChangeExecutionRefused $refused) {
            throw $this->refuse($actor, $candidateId, $refused->codeName, $refused->reason);
        } catch (UniqueConstraintViolationException) {
            // Another claim took the request between this one's check and
            // its insert — only possible past the row lock, and still one.
            throw $this->refuse($actor, $candidateId, self::EXECUTION_EXISTS, 'in_progress');
        }
    }

    /** The commercial branch keeps provider SKUs as evidence, never requester choices. */
    private function claimCommercial(User $actor, StarlinkAccount $account, string $reference, int $revision,
        ?int $currentPlanId, ?int $targetPlanId, string $currentSku, string $targetSku,
        string $lineId, string $subscriptionId, array $eligibility): Execution
    {
        // The same plan twice is a change of a data-block plan's monthly
        // blocks, or nothing: the request's own intent says which, under the
        // lock below.
        if (! config('accounts.dynamic_plans_enabled') || ! $currentPlanId || ! $targetPlanId) {
            throw $this->refuse($actor, null, self::NOT_CLAIMABLE, 'commercial_identity_invalid');
        }
        try {
            return DB::transaction(function () use ($actor, $account, $reference, $revision, $currentPlanId, $targetPlanId, $currentSku, $targetSku, $lineId, $subscriptionId, $eligibility): Execution {
                $account = StarlinkAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                $submission = IntakeSubmission::query()->where('reference', $reference)
                    ->where('identifier_type', 'account_number')->where('identifier_value', (string) $account->account_number)
                    ->lockForUpdate()->first();
                // Lock trust rows BEFORE isOperatorActionable() opens a plain
                // repeatable-read snapshot through its supplier-handoff check.
                // All later catalog queries must see the approval/mapping that
                // these current reads locked, including a concurrent revocation.
                $plans = CommercialPlan::query()->whereIn('id', [$currentPlanId, $targetPlanId])->sharedLock()->get()->keyBy('id');
                $products = ProviderProduct::query()->whereIn('product_id', [$currentSku, $targetSku])->sharedLock()->get();
                CommercialPlanProductMap::query()->whereIn('provider_product_id', $products->pluck('id'))->sharedLock()->get();
                $intent = PlanChangeIntent::fromPayload($submission?->payload);
                if ($submission === null || $submission->command !== PlanChangeCommand::KEY
                    || $submission->status !== IntakeSubmission::STATUS_PENDING || ! $submission->isOperatorActionable()
                    || (int) $submission->command_revision !== $revision || $intent === null || ! $intent->isCommercial()
                    || $intent->currentPlanId !== $currentPlanId || $intent->targetPlanId !== $targetPlanId) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'request_changed');
                }
                $selection = $submission->payload['commercial_selection'] ?? null;
                // A data-block plan on either side, or a data-block selection,
                // is written only through its own grant, and only while its
                // flag is on (owner, 2026-10-31). The payloads are read from
                // Starlink's own page code and have never been sent: off, this
                // is refused, named and audited exactly as before.
                if (CustomerPlanSelection::isConfiguration($selection)
                    || $plans->contains(fn (CommercialPlan $plan): bool => $plan->hasDataBlocks())) {
                    if (! DynamicPlans::dataBlockWritesEnabled()) {
                        throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'configurable_execution_unproven');
                    }

                    return $this->grantDataBlocks($actor, $account, $submission, $intent, $plans, $selection, $revision,
                        $currentSku, $targetSku, $lineId, $subscriptionId, $eligibility);
                }
                if ($intent->isConfigurationChange()) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'request_changed');
                }
                $target = $plans->get($targetPlanId);
                $price = is_array($selection) ? CommercialPlanPrice::query()->whereKey($selection['price_id'] ?? 0)->first() : null;
                $timing = is_array($selection) ? ($selection['plan_change_timing'] ?? null) : null;
                if ($target === null || $target->status !== CommercialPlan::STATUS_ACTIVE || ! $target->visible_in_plan_change
                    || ! is_array($selection) || ($selection['plan_id'] ?? null) !== $targetPlanId
                    || $price === null || (int) $price->commercial_plan_id !== $targetPlanId
                    || $price->currency !== 'USD' || ($selection['currency'] ?? null) !== 'USD'
                    || (int) $price->minor_unit_exponent !== ($selection['minor_unit_exponent'] ?? null)
                    || (int) $price->sell_price_minor !== ($selection['sell_price_minor'] ?? null)
                    || ! in_array($timing, ['immediate', 'next_cycle'], true)
                    || ($timing === 'immediate' && ! $target->plan_change_immediate_enabled)
                    || ($timing === 'next_cycle' && (! $target->plan_change_next_cycle_enabled || ! config('accounts.dynamic_plan_scheduled_writes_enabled')))) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'commercial_selection_changed');
                }
                if ($currentSku === $targetSku || $lineId === '' || $subscriptionId === ''
                    || $this->intents->currentCommercialPlan($account)?->id !== $currentPlanId
                    || $this->commercialPlans->planForProduct($currentSku, (string) $account->account_number)?->id !== $currentPlanId
                    || ! $this->selectionMapsProduct($target, $targetSku, (string) $account->account_number)) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'provider_identity_changed');
                }
                $reading = AccountProviderPlanReading::query()->find($account->id);
                if ($reading !== null && ($reading->product_id !== $currentSku || $reading->service_line_id !== $lineId
                    || $reading->subscription_reference_id !== $subscriptionId)) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'service_line_changed');
                }
                if (! $this->freshEligibility($eligibility, $timing)) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'provider_eligibility_changed');
                }
                if (IntakeCompletionDraft::query()->where('submission_id', $submission->id)->lockForUpdate()->exists()) {
                    throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'draft_staged');
                }
                $holding = Execution::query()->where('submission_id', $submission->id)->where('active_slot', 1)->lockForUpdate()->first();
                if ($holding !== null) {
                    throw new PlanChangeExecutionRefused(self::EXECUTION_EXISTS, (string) $holding->hold());
                }
                $execution = new Execution;
                $execution->forceFill([
                    'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
                    'submission_id' => $submission->id, 'submission_reference' => $submission->reference,
                    'command_revision' => $revision, 'current_package' => null, 'target_package' => null,
                    'current_plan_id' => $currentPlanId, 'target_plan_id' => $targetPlanId,
                    'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
                    'commercial_selection' => $selection, 'intent_snapshot' => $intent->payload(),
                    'provider_eligibility' => $eligibility,
                    'service_line_id' => $lineId, 'subscription_reference_id' => $subscriptionId,
                    'starlink_account_id' => $account->id, 'account_number' => (string) $account->account_number,
                    'executed_by_user_id' => $actor->id, 'state' => Execution::STATE_CLAIMED, 'active_slot' => 1,
                    'claimed_at' => now(), 'lease_expires_at' => now()->addSeconds(Execution::LEASE_SECONDS),
                ])->save();
                $this->audit->success('starlink-intake', 'intake.plan_change.execution_claimed', $actor, [
                    'execution_id' => $execution->public_id, 'submission_id' => $submission->id,
                    'current_plan_id' => $currentPlanId, 'target_plan_id' => $targetPlanId,
                    'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
                ]);

                return $execution;
            }, 3);
        } catch (PlanChangeExecutionRefused $e) {
            throw $this->refuse($actor, null, $e->codeName, $e->reason);
        } catch (UniqueConstraintViolationException) {
            throw $this->refuse($actor, null, self::EXECUTION_EXISTS, 'in_progress');
        }
    }

    /**
     * The data-block grant, inside the claim's transaction with the account,
     * the request and the catalogue rows already locked.
     *
     *   data_block_switch     a line on a FIXED plan to a data-block
     *                         configuration; the line has no pool
     *   data_block_recurring  the same data-block plan, another configuration:
     *                         from the one LEVANT and Starlink agree the line is
     *                         on, next cycle only, nothing already scheduled
     *
     * Leaving a data-block plan, or one data-block plan for another, is not
     * built and is refused by name: what an immediate change does to the
     * unused balance is Starlink's to prove first.
     *
     * The blocks granted are the configuration's (its frozen quote), each
     * size named by the target plan's block rule — never the client's.
     *
     * @param  Collection<int,CommercialPlan>  $plans
     * @param  array<string,mixed>  $selection
     * @param  array<string,mixed>  $eligibility
     */
    private function grantDataBlocks(User $actor, StarlinkAccount $account, IntakeSubmission $submission, PlanChangeIntent $intent,
        Collection $plans, mixed $selection, int $revision, string $currentSku, string $targetSku,
        string $lineId, string $subscriptionId, array $eligibility): Execution
    {
        // The flag is global; the accounts it reaches are named
        // (`PLANS_DATA_BLOCK_WRITES_ACCOUNTS`) — an unproven payload goes to
        // the line the owner chose for its validation, and nowhere else.
        if (! DynamicPlans::dataBlockWritesEnabledFor((string) $account->account_number)) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_block_account_not_allowed');
        }
        $current = $plans->get($intent->currentPlanId);
        $target = $plans->get($intent->targetPlanId);
        $kind = $intent->isConfigurationChange() ? Execution::KIND_DATA_BLOCK_RECURRING : Execution::KIND_DATA_BLOCK_SWITCH;
        if ($current === null || $target === null || ! $target->hasDataBlocks()
            || ($kind === Execution::KIND_DATA_BLOCK_SWITCH && $current->hasDataBlocks())) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_block_transition_unsupported');
        }

        // The request's frozen configuration, exactly as it was filed.
        $timing = is_array($selection) ? ($selection['plan_change_timing'] ?? null) : null;
        $quote = is_array($selection) ? CommercialPriceQuote::query()->whereKey($selection['quote_id'] ?? 0)->sharedLock()->first() : null;
        if ($quote === null || (int) $quote->commercial_plan_id !== (int) $target->id || $quote->direction !== CommercialPlan::DIRECTION_PLAN_CHANGE
            || (int) $quote->commercial_plan_configuration_id !== ($selection['configuration_id'] ?? null)
            || $quote->currency !== 'USD' || ($selection['currency'] ?? null) !== 'USD'
            || (int) $quote->final_sell_price_minor !== ($selection['sell_price_minor'] ?? null)
            || ($kind === Execution::KIND_DATA_BLOCK_RECURRING && (int) $quote->commercial_plan_configuration_id !== $intent->targetConfigurationId)
            || ! (CommercialPlanConfiguration::query()->whereKey($quote->commercial_plan_configuration_id)->where('commercial_plan_id', $target->id)
                ->first()?->isPublishedFor(CommercialPlan::DIRECTION_PLAN_CHANGE) ?? false)
            || $target->status !== CommercialPlan::STATUS_ACTIVE || ! $target->visible_in_plan_change
            || ! in_array($timing, ['immediate', 'next_cycle'], true)
            || ($kind === Execution::KIND_DATA_BLOCK_RECURRING && $timing !== 'next_cycle')
            || ($timing === 'immediate' && ! $target->plan_change_immediate_enabled)
            || ($timing === 'next_cycle' && (! $target->plan_change_next_cycle_enabled || ! config('accounts.dynamic_plan_scheduled_writes_enabled')))) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'commercial_selection_changed');
        }

        // The line is on the plan the request was filed from, and the target
        // product is the target plan's base (a switch) or the same base (blocks).
        $number = (string) $account->account_number;
        if ($currentSku === '' || $targetSku === '' || $lineId === '' || $subscriptionId === ''
            || $this->intents->currentCommercialPlan($account)?->id !== $current->id
            || $this->commercialPlans->planForProduct($currentSku, $number)?->id !== $current->id
            || $this->commercialPlans->planForProduct($targetSku, $number)?->id !== $target->id
            || ($kind === Execution::KIND_DATA_BLOCK_RECURRING) !== ($currentSku === $targetSku)) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'provider_identity_changed');
        }
        $reading = AccountProviderPlanReading::query()->find($account->id);
        if ($reading === null || $reading->product_id !== $currentSku || $reading->service_line_id !== $lineId
            || $reading->subscription_reference_id !== $subscriptionId) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'service_line_changed');
        }

        // The pool: none for a switch; for a change of blocks, the one the last
        // clean sync read, renewing exactly the configuration LEVANT sold and
        // with nothing already scheduled.
        $pool = AccountProviderDataPoolReading::query()->find($account->id);
        $claimedPool = $eligibility['data_pool_id'] ?? null;
        if ($kind === Execution::KIND_DATA_BLOCK_SWITCH) {
            if (! array_key_exists('data_pool_id', $eligibility) || $claimedPool !== null || ($pool !== null && $pool->data_pool_id !== null)) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_pool_present');
            }
            // "No pool" is LEVANT's own reading of the line (a 0.16.0+ sync
            // records one), never the page's null alone.
            if ($pool === null) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_pool_unread');
            }
        } else {
            $sold = $this->intents->currentConfiguration($account, $current);
            if ($pool === null || $pool->data_pool_id === null || ! is_string($claimedPool) || $claimedPool !== $pool->data_pool_id) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_pool_changed');
            }
            if ($sold === null || (int) $sold->commercial_plan_configuration_id !== $intent->currentConfigurationId) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'current_configuration_changed');
            }
            // The one rule for this cycle (ProviderDataBlockCycle), judged at
            // the reading's own time: a change may start only from a cycle
            // whose blocks are all typed and dated, whose expired blocks are
            // left out, and whose recurring ones ARE the reserved
            // configuration. A change in progress is `data_block_change_pending`;
            // a cycle that cannot be judged is refused by its own reason.
            $refusal = ProviderDataBlockCycle::fromCurrentCycle($pool->current_blocks, $pool->observed_at)
                ->refusalAgainstUnits($pool->recurringUnits());
            if ($refusal !== null) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, $refusal[0] === 'held' ? 'data_block_change_pending' : $refusal[1]);
            }
        }

        $blocks = $this->grantedBlocks($target, $quote, $kind, $targetSku);
        if (! $this->freshEligibility($eligibility, $timing)) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'provider_eligibility_changed');
        }
        if (IntakeCompletionDraft::query()->where('submission_id', $submission->id)->lockForUpdate()->exists()) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'draft_staged');
        }
        $holding = Execution::query()->where('submission_id', $submission->id)->where('active_slot', 1)->lockForUpdate()->first();
        if ($holding !== null) {
            throw new PlanChangeExecutionRefused(self::EXECUTION_EXISTS, (string) $holding->hold());
        }
        // One data-block write in flight per ACCOUNT, whatever request it
        // serves: the pool reading every check above rests on is the last
        // sync's, and nothing syncs after a scheduled write — a second request
        // would be judged on the line as it was before the first.
        $inFlight = Execution::query()->where('starlink_account_id', $account->id)->whereNotNull('execution_kind')
            ->whereIn('state', [Execution::STATE_CLAIMED, Execution::STATE_VERIFICATION_UNKNOWN, Execution::STATE_SCHEDULED])
            ->lockForUpdate()->exists();
        if ($inFlight) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'data_block_execution_open');
        }

        $execution = new Execution;
        $execution->forceFill([
            'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'submission_reference' => $submission->reference,
            'command_revision' => $revision, 'current_package' => null, 'target_package' => null,
            'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
            'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
            'commercial_selection' => $selection, 'intent_snapshot' => $intent->payload(),
            'provider_eligibility' => $eligibility,
            'execution_kind' => $kind, 'target_blocks' => $blocks,
            'commercial_price_quote_id' => $quote->id,
            'data_pool_id' => $kind === Execution::KIND_DATA_BLOCK_RECURRING ? $pool?->data_pool_id : null,
            'service_line_id' => $lineId, 'subscription_reference_id' => $subscriptionId,
            'starlink_account_id' => $account->id, 'account_number' => $number,
            'executed_by_user_id' => $actor->id, 'state' => Execution::STATE_CLAIMED, 'active_slot' => 1,
            'claimed_at' => now(), 'lease_expires_at' => now()->addSeconds(Execution::LEASE_SECONDS),
        ])->save();
        $this->audit->success('starlink-intake', 'intake.plan_change.execution_claimed', $actor, [
            'execution_id' => $execution->public_id, 'submission_id' => $submission->id,
            'execution_kind' => $kind, 'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
            'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
            'quote_id' => $quote->id, 'target_blocks' => $blocks,
            'account_id' => $account->id, 'service_line_id' => $lineId, 'timing' => $timing,
            'data_pool_id' => $kind === Execution::KIND_DATA_BLOCK_RECURRING ? $pool?->data_pool_id : null,
        ]);

        return $execution;
    }

    /**
     * The blocks a data-block execution may write: the configuration's, each
     * size named by the target plan's approved block (zeros kept for a change
     * of blocks, which re-states the whole set). A size sold without a
     * product to name it is refused: nothing is guessed.
     *
     * @return list<array{product_id:string,count:int}>
     */
    private function grantedBlocks(CommercialPlan $target, CommercialPriceQuote $quote, string $kind, string $baseSku): array
    {
        // Starlink takes no Priority line without a recurring block: a frozen
        // configuration with none is refused by name, whatever its rules said
        // when it was quoted.
        if (array_sum(array_map('intval', (array) $quote->block_quantities)) < 1) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'configuration_has_no_block');
        }
        $blocks = DataBlockConfigurationBlocks::of($target, (array) $quote->block_quantities, $kind === Execution::KIND_DATA_BLOCK_RECURRING);
        if ($blocks === null || ! collect($blocks)->contains(fn (array $b): bool => $b['count'] > 0)) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'block_product_unmapped');
        }
        // Every block the plan names belongs with the base this write is
        // for: its region and its Priority family (DataBlockProductFamily) —
        // decided here, never left to the Extension's read of the catalogue.
        $base = ProviderProduct::query()->where('product_id', $baseSku)->get();
        if ($base->count() !== 1) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'provider_identity_changed');
        }
        foreach (DataBlockProductFamily::blocksOf($target) as $block) {
            $refusal = DataBlockProductFamily::blockMismatch($block, $base->first());
            if ($refusal !== null) {
                throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, $refusal);
            }
        }
        // A grant the Extension would not write is refused here, before it
        // exists: a granted execution nobody reports holds the request.
        if (! DataBlockConfigurationBlocks::withinProviderLimits($blocks)) {
            throw new PlanChangeExecutionRefused(self::NOT_CLAIMABLE, 'block_quantity_unsupported');
        }

        return $blocks;
    }

    private function freshEligibility(array $evidence, string $timing): bool
    {
        try {
            $observed = Carbon::parse($evidence['observed_at'] ?? '');
        } catch (\Throwable) {
            return false;
        }

        return isset($evidence['observed_at']) && $observed->betweenIncluded(now()->subSeconds(120), now()->addSeconds(30))
            && ($evidence['timing'] ?? null) === $timing
            && ($evidence['active'] ?? null) === true && ($evidence['is_paused'] ?? null) === false
            && ($evidence['is_suspended'] ?? null) === false
            && array_key_exists('pending_product_id', $evidence) && $evidence['pending_product_id'] === null
            && array_key_exists('delayed_product_id', $evidence) && $evidence['delayed_product_id'] === null
            && array_key_exists('effective_at', $evidence)
            && ($timing === 'immediate' ? $evidence['effective_at'] === null : is_string($evidence['effective_at']) && strtotime($evidence['effective_at']) > now()->timestamp);
    }

    /**
     * Why this request may not be executed for this account now, or null.
     * Every refusal shares one public code; the precise reason is audited.
     */
    private function claimRefusal(
        ?IntakeSubmission $submission,
        StarlinkAccount $account,
        string $reference,
        int $expectedRevision,
        string $expectedCurrent,
        string $expectedTarget,
        string $targetProductId,
    ): ?string {
        if ($submission === null || $submission->reference !== $reference) {
            return 'not_found';
        }
        if ($submission->identifier_type !== 'account_number' || (string) $submission->identifier_value !== (string) $account->account_number) {
            return 'wrong_account';
        }
        if ($submission->command !== PlanChangeCommand::KEY) {
            return 'not_plan_change';
        }
        if ($submission->status !== IntakeSubmission::STATUS_PENDING) {
            return 'not_pending';
        }
        if (! $submission->isOperatorActionable()) {
            return 'not_actionable';
        }
        if ((int) $submission->command_revision !== $expectedRevision) {
            return 'stale';
        }
        $intent = PlanChangeIntent::fromPayload($submission->payload);
        if ($intent === null || $intent->currentPackage !== $expectedCurrent || $intent->targetPackage !== $expectedTarget) {
            return 'pair_changed';
        }

        $selection = is_array($submission->payload) ? ($submission->payload['commercial_selection'] ?? null) : null;
        if (is_array($selection)) {
            // Draft-era commercial requests used a legacy pair and did not
            // bind a durable commercial execution identity. Require a newly
            // reviewed ID-based request after enabling the dynamic flow.
            if (config('accounts.dynamic_plans_enabled')) {
                return 'commercial_identity_required';
            }
            $planId = filter_var($selection['plan_id'] ?? null, FILTER_VALIDATE_INT);
            $timing = $selection['plan_change_timing'] ?? null;
            $plan = $planId === false || $planId === null ? null : CommercialPlan::query()->find((int) $planId);
            $package = $plan?->is_unlimited ? 'unlimited' : ($plan?->data_allowance_gb === 100 ? '100gb' : null);
            if ($plan === null
                || $plan->status !== CommercialPlan::STATUS_ACTIVE
                || ! $plan->visible_in_plan_change
                || $package !== $expectedTarget
                || ! in_array($timing, ['immediate', 'next_cycle'], true)
                || ($timing === 'immediate' && ! $plan->plan_change_immediate_enabled)
                || ($timing === 'next_cycle' && ! $plan->plan_change_next_cycle_enabled)
                || ($timing === 'next_cycle' && ! config('accounts.dynamic_plan_scheduled_writes_enabled'))
            || ! $this->selectionMapsProduct($plan, $targetProductId, (string) $account->account_number)) {
                return 'commercial_selection_changed';
            }
        } elseif (! ProviderPlanValue::classify($targetProductId, null)->isTrustedForProviderWrite()
            || ProviderPlanValue::classify($targetProductId, null)->package() !== $expectedTarget) {
            return 'target_product_not_trusted';
        }
        if (IntakeCompletionDraft::query()->where('submission_id', $submission->id)->lockForUpdate()->exists()) {
            // An Operator is finishing the request; the change and its
            // completion would be two answers to one question.
            return 'draft_staged';
        }

        return null;
    }

    /** The exact selected plan must still map to the exact product on this account. */
    private function selectionMapsProduct(CommercialPlan $plan, string $productId, string $accountNumber): bool
    {
        if (config('accounts.dynamic_plans_enabled') && $this->commercialPlans->planForProduct($productId, $accountNumber)?->id !== $plan->id) {
            return false;
        }
        $products = ProviderProduct::query()
            ->where('product_id', $productId)
            ->where('product_type', ProviderProduct::TYPE_SUBSCRIPTION_PLAN)
            ->where('is_standby', false)
            ->get();
        if ($products->count() !== 1) {
            return false;
        }
        foreach ($products as $product) {
            $mapping = $this->commercialPlans->providerMappingFor($plan, 'plan_change', $product->region_code, $accountNumber);
            if ($mapping !== null && $mapping->provider_product_id === $product->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The claimant says what Starlink answered. Forward only: a definite
     * refusal releases the request; verified is final; unknown holds it, and
     * only a read may still turn it verified. Never a downgrade.
     *
     * @param  list<string>  $providerErrorCodes
     *
     * @throws PlanChangeExecutionRefused
     */
    public function report(User $actor, string $publicId, string $outcome, ?int $httpStatus, array $providerErrorCodes): Execution
    {
        if (! $this->operations->mayOperate($actor)) {
            throw $this->refuse($actor, null, self::NOT_FOUND, 'not_authorized');
        }
        $found = Execution::query()
            ->where('public_id', strtolower($publicId))
            ->where('executed_by_user_id', $actor->getKey())
            ->first(['id', 'starlink_account_id']);
        $id = $found?->id;
        if ($id === null || ! in_array($outcome, self::OUTCOMES, true)) {
            // Unknown, somebody else's, and malformed are one answer.
            throw $this->refuse($actor, null, self::NOT_FOUND, 'not_found');
        }

        try {
            $accountId = $found->starlink_account_id;

            return DB::transaction(function () use ($actor, $id, $accountId, $outcome, $httpStatus, $providerErrorCodes): Execution {
                // The account before the execution, as the sync takes them
                // (see the class's lock order).
                if ($accountId !== null) {
                    StarlinkAccount::query()->whereKey($accountId)->lockForUpdate()->first();
                }
                /** @var Execution $execution */
                $execution = Execution::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $from = $execution->state;
                $to = $this->next($from, $outcome);
                if ($to === null) {
                    throw new PlanChangeExecutionRefused(self::STATE_CONFLICT, $from.'_to_'.$outcome);
                }
                // A data-block execution is verified by a sync that reads THIS
                // cycle's blocks (`confirmDataBlocksFromLiveSync`), never by the
                // claimant's word: that would re-price the account on a read
                // nobody else sees. The Extension reports `verification_unknown`
                // and syncs under the correlation at once.
                if ($execution->isDataBlock() && $to === Execution::STATE_VERIFIED && $from !== Execution::STATE_VERIFIED) {
                    throw new PlanChangeExecutionRefused(self::STATE_CONFLICT, 'data_block_verified_by_sync_only');
                }

                // What Starlink answered is recorded with the transition it
                // caused, once; a repeat changes nothing, the evidence included.
                $fill = ['reported_at' => $execution->reported_at ?? now()];
                if ($to !== $from) {
                    $fill['provider_http_status'] = $httpStatus;
                    $fill['provider_error_codes'] = $providerErrorCodes === [] ? null : $providerErrorCodes;
                    $fill['state'] = $to;
                    $fill['active_slot'] = $to === Execution::STATE_REFUSED ? null : 1;
                    if ($to === Execution::STATE_VERIFIED) {
                        $fill['verified_at'] = now();
                        $fill['verified_via'] = Execution::VERIFIED_BY_CLIENT;
                    }
                }
                $execution->forceFill($fill)->save();
                // Verified by THIS report: the workbook's follow-up, with the
                // transition, once — a repeat leaves the state where it was.
                if ($to !== $from && $to === Execution::STATE_VERIFIED) {
                    $this->applyCommercialSelection($execution, $actor);
                    $this->dataEntry->queue($execution);
                }

                $this->audit->success('starlink-intake', 'intake.plan_change.execution_reported', $actor, [
                    'execution_id' => $execution->public_id,
                    'submission_id' => $execution->submission_id,
                    'reported' => $outcome,
                    'from' => $from,
                    'to' => $to,
                    'http_status' => $httpStatus,
                    'execution_kind' => $execution->execution_kind,
                ]);

                return $execution;
            }, 3);
        } catch (PlanChangeExecutionRefused $refused) {
            throw $this->refuse($actor, null, $refused->codeName, $refused->reason);
        }
    }

    /**
     * Where a report takes an execution, or null when it may not.
     *
     *   claimed               → verified | refused | verification_unknown
     *   verification_unknown  → verified (a later read proved it); stays on unknown
     *   verified              → stays verified, whatever arrives late
     *   refused               → stays refused on a repeat; nothing else
     */
    private function next(string $from, string $outcome): ?string
    {
        return match ($from) {
            Execution::STATE_CLAIMED => $outcome,
            Execution::STATE_SCHEDULED => $outcome === Execution::STATE_VERIFICATION_UNKNOWN ? Execution::STATE_SCHEDULED : null,
            Execution::STATE_VERIFICATION_UNKNOWN => match ($outcome) {
                Execution::STATE_VERIFIED, Execution::STATE_VERIFICATION_UNKNOWN => $outcome,
                default => null,
            },
            Execution::STATE_VERIFIED => $outcome === Execution::STATE_REFUSED ? null : Execution::STATE_VERIFIED,
            Execution::STATE_REFUSED => $outcome === Execution::STATE_REFUSED ? Execution::STATE_REFUSED : null,
            default => null,
        };
    }

    /**
     * A LIVE, clean sync under an execution's correlation, by its claimant, of
     * its account, reading the line ACTIVE on the target package, is the
     * proof a lost or unconfirmed answer was waiting for. Called inside the
     * sync's transaction, which already holds the account. Reads only what
     * the sync was told; never a write to Starlink.
     */
    public function confirmFromLiveSync(StarlinkAccount $account, User $actor, ?string $correlationId, ?string $livePackage, ?string $liveProductId, ?string $serviceLineId, ?string $subscriptionReferenceId, bool $active, ?CarbonInterface $observedAt = null, bool $pendingRead = false): void
    {
        if (! $active || $liveProductId === null) {
            return;
        }
        // A data-block execution is proven by its blocks, never by the product
        // alone: a change of monthly blocks keeps the line's product, so the
        // first sync after it was scheduled would "prove" it otherwise.
        $scheduled = Execution::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereNull('execution_kind')
            ->where('state', Execution::STATE_SCHEDULED)
            ->where('target_product_id', $liveProductId)
            ->where('service_line_id', $serviceLineId)
            ->where('subscription_reference_id', $subscriptionReferenceId)
            ->lockForUpdate()
            ->get();
        if ($scheduled->count() === 1 && $this->syncProofFresh($scheduled->first(), $observedAt, $pendingRead)) {
            $this->verifyFromSync($scheduled->first(), $actor, Execution::STATE_SCHEDULED);

            return;
        }
        if ($correlationId === null) {
            return;
        }
        $execution = Execution::query()
            ->where('correlation_id', strtolower($correlationId))
            ->where('starlink_account_id', $account->getKey())
            ->where('executed_by_user_id', $actor->getKey())
            ->whereNull('execution_kind')
            ->lockForUpdate()
            ->first();
        if ($execution === null
            || ! in_array($execution->state, [Execution::STATE_CLAIMED, Execution::STATE_VERIFICATION_UNKNOWN], true)
            || $execution->service_line_id !== $serviceLineId
            || $execution->subscription_reference_id !== $subscriptionReferenceId
            || ! $this->syncProofFresh($execution, $observedAt, $pendingRead)
            || ($execution->target_product_id !== null
                ? $execution->target_product_id !== $liveProductId
                : $execution->target_package !== $livePackage)) {
            return;
        }

        $this->verifyFromSync($execution, $actor, $execution->state);
    }

    /**
     * A data-block execution a LIVE, clean sync proves, from the line's pool:
     * the configuration's blocks are what THIS cycle holds (a change of blocks
     * renews from the next cycle, so its reserved blocks alone are only
     * scheduled), on the target base, on the same line and subscription, read
     * after the claim. Scheduled executions of any claimant, and an unproven
     * one under this sync's correlation, by its claimant. Inside the sync's
     * transaction, which already holds the account. Reads only.
     *
     * @param  array{data_pool_id:?string,read_error:?string,current_cycle:list<array<string,mixed>>}|null  $pool
     */
    public function confirmDataBlocksFromLiveSync(StarlinkAccount $account, User $actor, ?string $correlationId, ?string $liveProductId,
        ?string $serviceLineId, ?string $subscriptionReferenceId, bool $active, ?array $pool, ?CarbonInterface $observedAt): void
    {
        if (! $active || $liveProductId === null || $pool === null || ($pool['read_error'] ?? null) !== null || ($pool['data_pool_id'] ?? null) === null) {
            return;
        }
        $candidates = Execution::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereNotNull('execution_kind')
            ->where('target_product_id', $liveProductId)
            ->where('service_line_id', $serviceLineId)
            ->where('subscription_reference_id', $subscriptionReferenceId)
            ->where(fn ($q) => $q->where('state', Execution::STATE_SCHEDULED)
                ->orWhere(fn ($q) => $q->whereIn('state', [Execution::STATE_CLAIMED, Execution::STATE_VERIFICATION_UNKNOWN])
                    ->where('correlation_id', strtolower((string) $correlationId))
                    ->where('executed_by_user_id', $actor->getKey())))
            ->lockForUpdate()
            ->get();
        // The grant keeps one data-block execution in flight per account, so
        // more than one here is a state nothing should produce: nothing is
        // guessed between them.
        if ($candidates->count() !== 1) {
            return;
        }
        $execution = $candidates->first();
        // This cycle's RecurringPerBillingCycle blocks, by the one rule and at
        // the read's own time: a OneTimePurchase of the same SKU is never this
        // cycle's configuration, an expired block is no part of it, and a read
        // with no time, an unknown type or an undated block proves nothing.
        $cycle = ProviderDataBlockCycle::fromCurrentCycle($pool['current_cycle'] ?? null, $observedAt);
        if ($cycle->undecidable !== null) {
            return;
        }
        $thisCycle = $cycle->recurring;
        $target = [];
        foreach ((array) $execution->target_blocks as $block) {
            if ((int) ($block['count'] ?? 0) > 0) {
                $target[(string) $block['product_id']] = (int) $block['count'];
            }
        }
        ksort($target);
        if ($target === [] || $thisCycle !== $target || $observedAt === null || $observedAt->lessThan($execution->claimed_at)
            || ! $observedAt->betweenIncluded(now()->subSeconds(120), now()->addSeconds(30))
            || ($execution->data_pool_id !== null && $execution->data_pool_id !== $pool['data_pool_id'])) {
            return;
        }

        $this->verifyFromSync($execution, $actor, $execution->state);
    }

    private function syncProofFresh(Execution $execution, ?CarbonInterface $observedAt, bool $pendingRead): bool
    {
        return $execution->target_plan_id === null || ($pendingRead && $observedAt !== null
            && $observedAt->greaterThanOrEqualTo($execution->claimed_at)
            && $observedAt->betweenIncluded(now()->subSeconds(120), now()->addSeconds(30)));
    }

    private function verifyFromSync(Execution $execution, User $actor, string $from): void
    {
        $execution->forceFill([
            'state' => Execution::STATE_VERIFIED,
            'active_slot' => 1,
            'verified_at' => now(),
            'verified_via' => Execution::VERIFIED_BY_PROVIDER_SYNC,
        ])->save();
        // The proof the report never brought owes the workbook the same
        // follow-up, inside the sync's transaction.
        $this->applyCommercialSelection($execution, $actor);
        $this->dataEntry->queue($execution);

        $this->audit->success('starlink-intake', 'intake.plan_change.execution_verified_by_sync', $actor, [
            'execution_id' => $execution->public_id,
            'submission_id' => $execution->submission_id,
            'from' => $from,
        ]);
    }

    /** Applying an approved request changes future customer pricing only. */
    private function applyCommercialSelection(Execution $execution, User $actor): void
    {
        if ($execution->target_plan_id === null || $execution->starlink_account_id === null) {
            return;
        }
        if ($execution->isDataBlock()) {
            $this->applyQuote($execution, $actor);

            return;
        }
        $selection = $execution->commercial_selection;
        $price = is_array($selection) ? CommercialPlanPrice::query()->find($selection['price_id'] ?? 0) : null;
        if ($price === null || (int) $price->commercial_plan_id !== $execution->target_plan_id
            || $price->currency !== 'USD' || ($selection['currency'] ?? null) !== 'USD'
            || (int) $price->sell_price_minor !== ($selection['sell_price_minor'] ?? null)) {
            throw new \LogicException('Verified commercial execution lost its immutable price snapshot.');
        }
        $account = StarlinkAccount::query()->find($execution->starlink_account_id);
        if ($account !== null) {
            // An account is billed from ONE frozen price: a fixed plan's version
            // or a configuration's quote, never both — a quote left behind
            // would keep billing the old configuration.
            $planBefore = AccountCommercialPlanHistory::stateOf($account);
            $account->forceFill([
                'commercial_plan_id' => $execution->target_plan_id,
                'commercial_plan_price_id' => $price->id,
                'commercial_price_quote_id' => null,
            ])->saveQuietly();
            $this->history->record($account, $planBefore, AccountCommercialPlanHistory::SOURCE_PLAN_CHANGE_EXECUTION, (string) $execution->public_id, $actor);
            $this->audit->success('accounts', 'account.commercial_plan_applied', $actor, [
                'account_id' => $account->id, 'execution_id' => $execution->public_id,
                'plan_id' => $execution->target_plan_id, 'price_id' => $price->id,
            ]);
        }
    }

    /**
     * A verified data-block execution prices the account's FUTURE invoices at
     * its frozen quote — the configuration's final price — exactly as a New
     * Activation's quote does; issued invoices keep theirs (DECISIONS,
     * 2026-10-31).
     */
    private function applyQuote(Execution $execution, User $actor): void
    {
        $quote = CommercialPriceQuote::query()->find($execution->commercial_price_quote_id);
        if ($quote === null || (int) $quote->commercial_plan_id !== $execution->target_plan_id) {
            throw new \LogicException('Verified data-block execution lost its frozen quote.');
        }
        $account = StarlinkAccount::query()->find($execution->starlink_account_id);
        if ($account !== null) {
            $before = [
                'previous_plan_id' => $account->commercial_plan_id,
                'previous_price_id' => $account->commercial_plan_price_id,
                'previous_quote_id' => $account->commercial_price_quote_id,
            ];
            // One frozen price per account: the quote, never beside a fixed
            // plan's version.
            $planBefore = AccountCommercialPlanHistory::stateOf($account);
            $account->forceFill([
                'commercial_plan_id' => $execution->target_plan_id,
                'commercial_plan_price_id' => null,
                'commercial_price_quote_id' => $quote->id,
            ])->saveQuietly();
            $this->history->record($account, $planBefore, AccountCommercialPlanHistory::SOURCE_PLAN_CHANGE_EXECUTION, (string) $execution->public_id, $actor);
            $this->audit->success('accounts', 'account.commercial_plan_applied', $actor, [
                'account_id' => $account->id, 'execution_id' => $execution->public_id,
                'plan_id' => $execution->target_plan_id, 'quote_id' => $quote->id,
            ] + $before);
        }
    }

    /**
     * What holds this request for provider execution right now — `in_progress`,
     * `unresolved`, `verified` — or null when nothing does. For the panel.
     */
    public function holdFor(int $submissionId): ?string
    {
        $holding = Execution::query()->where('submission_id', $submissionId)->where('active_slot', 1)->first();

        return $holding?->hold();
    }

    /**
     * The VERIFIED execution that proves this request's plan change happened, at
     * the request's CURRENT revision, or null. The one canonical "is there
     * evidence?" predicate: the Hermes agent's completion gate and the
     * plan-change diagnostics both ask it, so "verified at this revision" is
     * defined once. Revision-scoped, so a conversion since the execution leaves
     * no evidence; `verified` is terminal in `next()`, so it cannot regress.
     */
    public function verifiedFor(IntakeSubmission $submission): ?Execution
    {
        return Execution::query()
            ->where('submission_id', $submission->getKey())
            ->where('command_revision', (int) $submission->command_revision)
            ->where('state', Execution::STATE_VERIFIED)
            ->first();
    }

    /** @param array<string,mixed> $detail */
    private function refuse(User $actor, ?int $submissionId, string $code, string $reason, array $detail = []): PlanChangeExecutionRefused
    {
        $this->audit->denied('starlink-intake', 'intake.plan_change.execution_denied', $actor, [
            'submission_id' => $submissionId,
            'code' => $code,
            'reason' => $reason,
            ...$detail,
        ]);

        return new PlanChangeExecutionRefused($code, $reason);
    }
}
