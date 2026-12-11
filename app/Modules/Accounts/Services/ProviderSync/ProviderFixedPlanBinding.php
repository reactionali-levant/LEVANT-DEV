<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Opt-in commercial binding, never a provider write or a legacy-money edit. */
final readonly class ProviderFixedPlanBinding
{
    public function __construct(private ProviderFixedPlanResolver $resolver, private AuditLogger $audit, private ProviderUpgradeReview $reviews, private AccountCommercialPlanHistory $history) {}

    /** Caller owns reconciliation, authorization and the account-first transaction. */
    public function apply(StarlinkAccount $account, ProviderSnapshot $snapshot, User $actor, string $mode, array $originalState): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Fixed-plan binding requires the provider sync account-lock transaction.');
        }
        $configured = ProviderSyncMode::from(config('accounts.provider_fixed_plan_sync_mode'));
        if ($configured === ProviderSyncMode::OFF || ProviderSyncMode::from($mode) === ProviderSyncMode::OFF) {
            return $this->result('disabled', 'fixed_plan_sync_disabled');
        }
        $fresh = StarlinkAccount::query()->whereKey($account->id)->lockForUpdate()->first();
        if ($fresh === null || $fresh->getAttributes() !== $originalState) {
            return $this->result('held', 'account_changed');
        }
        if ($snapshot->observedAt !== null && ! $snapshot->observedAt->isAfter(now())
            && ! $snapshot->observedAt->isBefore(now()->subMinutes(5))
            && $snapshot->subscription !== null && ! $snapshot->readFailed('service_line') && ! $snapshot->readFailed('account')
            && $snapshot->providerAccountReference !== null && $fresh->acc_number === $snapshot->providerAccountReference
            && $snapshot->serviceLineAccountReference === $snapshot->providerAccountReference
            && ! empty($snapshot->subscription['subscription_reference_id'])
            && $snapshot->serviceLineId !== null && $this->readingRefusal($fresh, $snapshot) === null) {
            $this->reviews->invalidateConflicts($fresh, $snapshot);
        }
        $match = $this->resolver->resolve($snapshot, true, $fresh);
        $needsReview = ($match['reason'] ?? null) === 'current_cycle_change_unconfirmed';
        if ($needsReview) {
            $candidate = $this->resolver->reviewCandidate($snapshot, true);
            if ($candidate !== null) {
                $match = $candidate;
            }
        }
        if ($match['state'] !== 'matched') {
            return $this->result($match['state'], $match['reason'], $match);
        }
        // observed_at is client-supplied, not proof of chronology. It can only
        // make this conservative gate refuse, never authorize provider writes.
        if ($fresh->updated_at === null || $fresh->updated_at->greaterThanOrEqualTo($snapshot->observedAt)
            || ($fresh->manual_package_confirmed_at !== null && $fresh->manual_package_confirmed_at->greaterThanOrEqualTo($snapshot->observedAt))) {
            return $this->result('held', 'account_changed_after_observation', $match);
        }
        if ($snapshot->serviceLineId === null || $snapshot->providerAccountReference === null
            || $snapshot->serviceLineAccountReference !== $snapshot->providerAccountReference
            || $fresh->acc_number !== $snapshot->providerAccountReference
            || empty($snapshot->subscription['subscription_reference_id'])) {
            return $this->result('held', 'identity_unproven', $match);
        }
        if ($fresh->commercial_price_quote_id !== null) {
            return $this->result('held', 'configuration_owned', $match);
        }
        $currentPlan = $fresh->commercial_plan_id === null ? null
            : CommercialPlan::query()->whereKey($fresh->commercial_plan_id)->lockForUpdate()->first();
        if ($fresh->commercial_plan_id !== null && ($currentPlan === null || $currentPlan->configuration_kind !== CommercialPlan::KIND_FIXED)) {
            return $this->result('held', 'configuration_owned', $match);
        }
        // Inspect the original inventory state, before a provider status write
        // could turn a ready inventory row into an apparently live account.
        if (! in_array(ServiceStatus::match($fresh->service_status), [ServiceStatus::Active, ServiceStatus::Suspended, ServiceStatus::ActivatedByEntity], true)
            || ($originalState['allocation_status'] ?? null) === 'reserved' || $fresh->reserved_at !== null
            || $fresh->activeActivationJob()->lockForUpdate()->first() !== null) {
            return $this->result('held', 'activation_or_inventory_owned', $match);
        }
        if (IntakeSubmission::query()->where('command', 'plan_change')->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('identifier_type', 'account_number')->where('identifier_value', (string) $fresh->account_number)->lockForUpdate()->first() !== null
            || $this->executionOwns($fresh, $snapshot)) {
            return $this->result('held', 'plan_change_owned', $match);
        }
        $readingRefusal = $this->readingRefusal($fresh, $snapshot);
        if ($readingRefusal !== null) {
            return $this->result('held', $readingRefusal, $match);
        }
        if ($needsReview) {
            if ((int) $fresh->commercial_plan_id === $match['plan_id']) {
                $frozen = CommercialPlanPrice::query()->whereKey($fresh->commercial_plan_price_id)->lockForUpdate()->first();
                if ($frozen === null || (int) $frozen->commercial_plan_id !== $match['plan_id']) {
                    return $this->result('held', 'existing_price_binding_invalid');
                }
                $match['price_id'] = (int) $frozen->id;
            }
            $result = $this->result('held', 'current_cycle_change_unconfirmed');
            // A stale read or shadow run is not a recovery offer.
            if (! $this->reviews->mayReview($actor, $fresh) || $configured !== ProviderSyncMode::LIVE || $mode !== ProviderSyncMode::LIVE
                || $snapshot->observedAt->isBefore(now()->subMinutes(5)) || $snapshot->observedAt->isAfter(now()->addSeconds(30))
            ) {
                return $result;
            }
            if (! $this->reviews->accepts($actor, $fresh, $snapshot, $match)) {
                return $result + ['review_confirmation' => $this->reviews->challenge($actor, $fresh, $snapshot, $match), '_review_match' => $match];
            }
            $match['reason'] = 'current_cycle_upgrade_reviewed';
        }
        if ((int) $fresh->commercial_plan_id === $match['plan_id']) {
            $frozen = CommercialPlanPrice::query()->whereKey($fresh->commercial_plan_price_id)->lockForUpdate()->first();
            // Even a closed historic price is the customer's frozen agreement.
            // Matching a plan must never silently upgrade its price version.
            if ($frozen === null || (int) $frozen->commercial_plan_id !== $match['plan_id']) {
                return $this->result('held', 'existing_price_binding_invalid', $match);
            }

            if ($needsReview) {
                $id = $this->reviews->record($actor, $fresh, $snapshot, $match);
                $this->audit->success('accounts', 'account.fixed_plan_upgrade_reviewed', $actor, [
                    'account_id' => $fresh->id, 'proof_review_id' => (string) $id,
                    'sync_operation_id' => $snapshot->clientOperationId, 'evidence_digest' => $snapshot->evidenceDigest(),
                    'service_line_id' => $snapshot->serviceLineId, 'plan_id' => $match['plan_id'], 'price_id' => $match['price_id'],
                    'verification' => 'explicit_human_confirmation',
                ]);

                return $this->result('unchanged', 'current_cycle_upgrade_reviewed', $match);
            }

            return $this->result('unchanged', 'existing_price_preserved', $match);
        }
        if ($configured !== ProviderSyncMode::LIVE || $mode !== ProviderSyncMode::LIVE) {
            return $this->result('shadow', 'would_bind_fixed_plan', $match);
        }
        $before = $fresh->only(['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id']);
        $fields = ['commercial_plan_id' => $match['plan_id'], 'commercial_plan_price_id' => $match['price_id'], 'commercial_price_quote_id' => null];
        $fresh->forceFill($fields)->saveQuietly();
        // Effective from when LEVANT bound it, never the client-supplied read time.
        $this->history->record($fresh, $before, AccountCommercialPlanHistory::SOURCE_PROVIDER_SYNC, $snapshot->clientOperationId, $actor);
        if ($needsReview) {
            $match['proof_review_id'] = (string) $this->reviews->record($actor, $fresh, $snapshot, $match);
        }
        // Keep the caller's model aligned for the provider writer and response.
        $account->setRawAttributes($fresh->getAttributes(), true);
        $this->audit->success('accounts', 'account.fixed_plan_bound_from_provider_read', $actor, [
            'account_id' => $fresh->id, 'sync_operation_id' => $snapshot->clientOperationId,
            'mapping_id' => $match['mapping_id'], 'previous' => $before, 'binding' => $fields,
            'observed_at' => $snapshot->observedAt->toISOString(), 'evidence_digest' => $snapshot->digest(),
            'extension_version' => $snapshot->extensionVersion, 'service_line_id' => $snapshot->serviceLineId,
            'subscription_reference_id' => $snapshot->subscription['subscription_reference_id'],
            'verification' => isset($match['proof_review_id']) ? 'reviewed_read_signature+explicit_human_confirmation' : (isset($match['proof_event_id']) ? 'reviewed_read_signature+current_cycle_operation' : 'reviewed_read_signature'),
            ...(isset($match['proof_review_id']) ? ['proof_review_id' => $match['proof_review_id']] : []),
            ...(isset($match['proof_event_id']) ? ['proof_event_id' => $match['proof_event_id']] : []),
        ]);

        return ['applied' => true, 'state' => 'applied', 'reason' => in_array($match['reason'], ['current_cycle_upgrade_proven', 'current_cycle_upgrade_reviewed'], true) ? $match['reason'] : 'exact_reviewed_signature', 'match' => $match, 'changes' => array_keys(array_filter($fields, static fn ($value, $field): bool => $before[$field] !== $value, ARRAY_FILTER_USE_BOTH))];
    }

    /** Refresh offer state only after the ordinary sync's field writes. */
    public function refreshReviewOffer(User $actor, StarlinkAccount $account, ProviderSnapshot $snapshot, array $binding): array
    {
        if (($binding['reason'] ?? null) === 'current_cycle_upgrade_reviewed') {
            // Other provider fields in this same sync may also have changed.
            DB::table('provider_upgrade_reviews')->where('starlink_account_id', $account->id)
                ->where('sync_operation_id', $snapshot->clientOperationId)
                ->update(['account_revision' => $this->reviews->revision($account->fresh())]);
        }
        if (isset($binding['_review_match'], $binding['review_confirmation'])) {
            $fresh = $account->fresh();
            if ($fresh !== null && $this->reviews->mayReview($actor, $fresh)) {
                $binding['review_confirmation'] = $this->reviews->challenge($actor, $fresh, $snapshot, $binding['_review_match']);
            } else {
                unset($binding['review_confirmation']);
            }
        }

        return $binding;
    }

    /** The binding a linked line reports while the mode is off — apply()'s own off-guard shape. */
    public function disabledState(): array
    {
        return $this->result('disabled', 'fixed_plan_sync_disabled');
    }

    /** Independent from other refusal reasons: recorders must preserve this guard too. */
    public function readingRefusal(StarlinkAccount $account, ProviderSnapshot $snapshot): ?string
    {
        $sub = $snapshot->subscription ?? [];
        $plan = AccountProviderPlanReading::query()->whereKey($account->id)->lockForUpdate()->first();
        $pool = AccountProviderDataPoolReading::query()->whereKey($account->id)->lockForUpdate()->first();
        foreach ([$plan, $pool] as $reading) {
            if ($reading === null) {
                continue;
            }
            if ($reading->service_line_id !== $snapshot->serviceLineId
                || $reading->subscription_reference_id !== ($sub['subscription_reference_id'] ?? null)) {
                return 'provider_identity_switched';
            }
            if ($reading->observed_at->greaterThan($snapshot->observedAt)) {
                return 'newer_provider_read';
            }
        }
        if ($plan !== null && $plan->observed_at->equalTo($snapshot->observedAt) && $plan->product_id !== ($sub['product_id'] ?? null)) {
            return 'equal_time_conflicting_read';
        }
        if ($pool !== null && $pool->observed_at->equalTo($snapshot->observedAt)) {
            $signature = $this->resolver->signature($snapshot);
            if ($signature === null || $pool->data_pool_id !== ($sub['data_pool_id'] ?? null)
                || ($sub['data_pool_id'] !== null && ($pool->base_product_id !== $signature['base_product_id']
                    || $pool->data_product_type !== $signature['family']
                    || ProviderFixedPlanResolver::canonicalBlocks($pool->recurring_blocks) !== $signature['recurring_blocks']))) {
                return 'equal_time_conflicting_read';
            }
        }

        return null;
    }

    /**
     * Whether a plan change LEVANT executed still owns this line's binding.
     *
     * Every execution but a refusal keeps `active_slot` = 1 — it holds its
     * REQUEST (`intake_plan_exec_slot_chk`) — a verified one included. The
     * binding used to hold on that slot, so one completed automated change
     * left the account unbound by every later sync, for ever: a plan changed
     * by hand on Starlink afterwards never reached LEVANT. The slot still
     * selects the rows, and their locks; the state decides.
     *
     * Anything not verified — granted (a write may be on its way), scheduled
     * for the next cycle, of unknown outcome, or a state this code does not
     * know — owns the line: LEVANT does not yet know where the change left it.
     *
     * A verified execution is finished and already applied. It owns the line
     * only against a reading not taken after it was verified, which may not
     * have seen the change. `verified_at` is stored to the second, so only a
     * reading at least a second later is after it. A verification that did
     * not touch the account (a package-only change) has no other guard here:
     * the account's own "changed after the read" check sees nothing.
     */
    private function executionOwns(StarlinkAccount $account, ProviderSnapshot $snapshot): bool
    {
        $executions = IntakePlanChangeExecution::query()->where('starlink_account_id', $account->id)->where('active_slot', 1)
            ->lockForUpdate()->get(['id', 'state', 'verified_at']);
        foreach ($executions as $execution) {
            if ($execution->state !== IntakePlanChangeExecution::STATE_VERIFIED
                || $execution->verified_at === null || $snapshot->observedAt === null
                || $snapshot->observedAt->lessThan(CarbonImmutable::instance($execution->verified_at)->addSecond())) {
                return true;
            }
        }

        return false;
    }

    private function result(string $state, string $reason, ?array $match = null): array
    {
        return ['applied' => false, 'state' => $state, 'reason' => $reason, 'match' => $match, 'changes' => []];
    }
}
