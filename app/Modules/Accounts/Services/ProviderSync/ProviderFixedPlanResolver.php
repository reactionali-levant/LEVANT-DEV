<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Exact reviewed signatures, independent of both GB totals and write SKUs. */
final class ProviderFixedPlanResolver
{
    public function __construct(private readonly ProviderCurrentCycleUpgradeProof $upgrades, private readonly ProviderUpgradeReview $reviews) {}

    /**
     * `$account` lets a line mid-change with one-off blocks be bound NOW when
     * the recorded operation proves an upgrade applied to this cycle
     * (ProviderCurrentCycleUpgradeProof); without it, or without that proof,
     * such a line is held.
     */
    public function resolve(ProviderSnapshot $snapshot, bool $lock = false, ?StarlinkAccount $account = null): array
    {
        $held = $this->evidenceRefusal($snapshot);
        if ($held !== null) {
            return $this->result('held', $held);
        }
        $signature = $this->signature($snapshot);
        if ($signature === null) {
            return $this->result('unknown', 'incomplete_signature');
        }
        // A pool's reserved blocks are what renews NEXT; they are the line's
        // plan only once this cycle's recurring blocks are the same. While a
        // monthly change is in progress the reserved configuration is not
        // bound — not as a scheduled change applied early, and not on equal
        // capacity a one-off purchase may explain (ProviderDataBlockCycle).
        $proof = null;
        $review = null;
        if ($signature['family'] !== 'subscription') {
            $cycle = ProviderDataBlockCycle::fromCurrentCycle($snapshot->dataPool['current_cycle'] ?? null, $snapshot->observedAt);
            $refusal = $cycle->refusalAgainst($signature['recurring_blocks']);
            if ($refusal !== null && $refusal[1] === ProviderDataBlockCycle::UNCONFIRMED && $account !== null) {
                // The owner's ruling (2026-11-11): an upgrade the employee's own
                // recorded operation proves was applied to THIS cycle binds now.
                $proof = $this->upgrades->eventFor($account, $snapshot->serviceLineId, $cycle,
                    self::unitsOf($signature['recurring_blocks']), $snapshot->observedAt);
                $review = $proof === null ? $this->reviews->find($account, $snapshot) : null;
                $refusal = $proof === null && $review === null ? $refusal : null;
            }
            if ($refusal !== null) {
                return $this->result($refusal[0], $refusal[1]);
            }
        }

        $match = $this->resolveSignature($signature, $snapshot->observedAt, $lock);

        if ($review !== null && $match['state'] === 'matched') {
            if ((int) $review->commercial_plan_id !== $match['plan_id']) {
                return $this->result('held', 'current_cycle_change_unconfirmed');
            }

            return ['reason' => 'current_cycle_upgrade_reviewed', 'proof_review_id' => (string) $review->id] + $match;
        }

        return $proof === null || $match['state'] !== 'matched' ? $match
            : ['reason' => 'current_cycle_upgrade_proven', 'proof_event_id' => (string) $proof->event_uuid] + $match;
    }

    /** Candidate only: NEVER an automatic match or a write authorization. */
    public function reviewCandidate(ProviderSnapshot $snapshot, bool $lock = false): ?array
    {
        if ($this->evidenceRefusal($snapshot) !== null) {
            return null;
        }
        $signature = $this->signature($snapshot);
        if ($signature === null || $signature['family'] === 'subscription') {
            return null;
        }
        $cycle = ProviderDataBlockCycle::fromCurrentCycle($snapshot->dataPool['current_cycle'] ?? null, $snapshot->observedAt);
        $refusal = $cycle->refusalAgainst($signature['recurring_blocks']);
        if (($refusal[1] ?? null) !== ProviderDataBlockCycle::UNCONFIRMED) {
            return null;
        }
        // A person supplies intent, not missing capacity: require the exact
        // per-SKU increase in this cycle, independently of the reserved total.
        $reserved = self::unitsOf($signature['recurring_blocks']);
        $delta = [];
        foreach (array_unique([...array_keys($reserved), ...array_keys($cycle->recurring)]) as $id) {
            $n = ($reserved[$id] ?? 0) - ($cycle->recurring[$id] ?? 0);
            if ($n < 0) {
                return null;
            }
            if ($n > 0) {
                $delta[$id] = $n;
            }
        }
        ksort($delta);
        if ($delta === [] || $delta !== $cycle->oneTime) {
            return null;
        }
        $match = $this->resolveSignature($signature, $snapshot->observedAt, $lock);

        return $match['state'] === 'matched' ? $match : null;
    }

    /**
     * Reserved units per product, the shape the upgrade proof compares.
     *
     * @param  list<array{product_id: string, units: int}>  $blocks
     * @return array<string,int>
     */
    public static function unitsOf(array $blocks): array
    {
        $units = [];
        foreach ($blocks as $block) {
            $units[$block['product_id']] = ($units[$block['product_id']] ?? 0) + $block['units'];
        }

        return $units;
    }

    /**
     * The reviewed row a canonical signature names, as observed at
     * `$observedAt` — the matching half of resolve(), after its evidence
     * gates. Shared with the read-only binding report, so the report matches
     * a signature by exactly the binding's rule.
     *
     * @param  array{base_product_id: string, family: string, recurring_blocks: list<array<string,mixed>>}  $signature
     */
    public function resolveSignature(array $signature, CarbonImmutable $observedAt, bool $lock = false): array
    {
        $matches = self::matchingMaps(self::candidateMaps($signature['base_product_id'], $lock), $signature);
        // Duplicate evidence is ambiguous even when one row is disabled. An
        // operator must remove ambiguity explicitly, not select the first row.
        if ($matches->count() > 1) {
            return $this->result('ambiguous', 'duplicate_signature');
        }
        $map = $matches->first();
        if ($map === null) {
            return $this->result('unmatched', 'signature_not_reviewed');
        }
        $now = CarbonImmutable::now();
        if (! $map->isUsableAt($now, $observedAt)) {
            return $this->result('held', 'mapping_not_active');
        }
        $plans = CommercialPlan::query()->whereKey($map->commercial_plan_id);
        $plan = ($lock ? $plans->lockForUpdate() : $plans)->first();
        $prices = CommercialPlanPrice::query()->whereKey($map->commercial_plan_price_id);
        $price = ($lock ? $prices->lockForUpdate() : $prices)->first();
        $held = self::targetRefusal($map, $plan, $price, $observedAt, $now);
        if ($held !== null) {
            return $this->result('held', $held);
        }

        return $this->result('matched', 'exact_reviewed_signature') + [
            'mapping_id' => (int) $map->id, 'plan_id' => (int) $plan->id,
            'price_id' => (int) $price->id, 'plan_name' => $plan->name_ar,
        ];
    }

    /**
     * Every reviewed row a signature on `$baseProductId` could name, found by
     * the database's own comparison of the base product, so a row its
     * collation folds into that signature is counted rather than missed.
     *
     * @return Collection<int, ProviderFixedPlanReadMap>
     */
    public static function candidateMaps(string $baseProductId, bool $lock = false): Collection
    {
        $query = ProviderFixedPlanReadMap::query()->where('base_product_id', $baseProductId)->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * The candidates a canonical signature names — the ONE match rule. Every
     * matching row counts, whatever its state or plan: more than one is
     * ambiguous to the binding, and the plans page shows each of them as a
     * duplicate by this same rule rather than one of them as recognised.
     *
     * @param  Collection<int, ProviderFixedPlanReadMap>  $candidates
     * @param  array{base_product_id: string, family: string, recurring_blocks: list<array<string,mixed>>}  $signature
     * @return Collection<int, ProviderFixedPlanReadMap>
     */
    public static function matchingMaps(Collection $candidates, array $signature): Collection
    {
        return $candidates->filter(fn (ProviderFixedPlanReadMap $map): bool => $map->family === $signature['family']
            && self::canonicalBlocks($map->recurring_blocks) === $signature['recurring_blocks'])->values();
    }

    public function evidenceRefusal(ProviderSnapshot $snapshot): ?string
    {
        if ($snapshot->extensionVersion === null || ! preg_match('/^\d+\.\d+\.\d+$/D', $snapshot->extensionVersion)
            || version_compare($snapshot->extensionVersion, '0.20.0', '<')) {
            return 'extension_evidence_too_old';
        }
        $now = CarbonImmutable::now();
        if ($snapshot->observedAt === null || $snapshot->observedAt->isAfter($now)
            || $snapshot->observedAt->lessThan($now->subMinutes(5))) {
            return 'observation_not_fresh';
        }
        $sub = $snapshot->subscription;
        if ($sub === null || $snapshot->readFailed('service_line') || $snapshot->readFailed('account')) {
            return 'subscription_unreadable';
        }
        foreach (['active', 'is_suspended', 'is_paused'] as $key) {
            if (! is_bool($sub[$key] ?? null)) {
                return 'subscription_state_unreadable';
            }
        }
        if (($sub['standby_reported'] ?? false) !== true || ($sub['is_standby'] ?? null) !== false
            || ($sub['is_standby_pending'] ?? null) !== false) {
            return 'standby_unsettled';
        }
        foreach (['delayed_product_id', 'delayed_data_pool_id'] as $key) {
            if (! array_key_exists($key, $sub) || $sub[$key] !== null) {
                return 'scheduled_change_or_unknown';
            }
        }

        return null;
    }

    public function signature(ProviderSnapshot $snapshot): ?array
    {
        $sub = $snapshot->subscription;
        $base = $sub['product_id'] ?? null;
        if (! is_string($base) || $base === '' || ! $snapshot->dataPoolReported
            || ! array_key_exists('data_pool_id', $sub ?? [])) {
            return null;
        }
        if ($sub['data_pool_id'] === null) {
            // A pool is identified by its current/delayed ID, not the consumption
            // flag: real ordinary subscriptions also report consumeFromPool=true
            // with both IDs explicitly null (reactivation.js's captured line).
            // Preserve that flag as read; require explicit absent pool evidence
            // and let only an exact reviewed subscription-family map authorize
            // the binding. Missing reads or a scheduled pool remain unknown.
            return $snapshot->dataPool === null
                && array_key_exists('delayed_data_pool_id', $sub) && $sub['delayed_data_pool_id'] === null
                ? ['base_product_id' => $base, 'family' => 'subscription', 'recurring_blocks' => []] : null;
        }
        $pool = $snapshot->dataPool;
        if (! $snapshot->dataPoolReadable() || $pool['data_pool_id'] !== $sub['data_pool_id']
            || $pool['base_product_id'] !== $base || ! is_string($pool['data_product_type']) || $pool['data_product_type'] === '') {
            return null;
        }
        $blocks = self::canonicalBlocks($pool['recurring'] ?? null);

        return $blocks === null ? null : ['base_product_id' => $base, 'family' => $pool['data_product_type'], 'recurring_blocks' => $blocks];
    }

    /**
     * Why a usable row's target cannot bind a read observed at `$observedAt`,
     * judged at `$now` — or null. The ONE rule: the binding holds on it, and
     * the plans page reports a row it refuses as needing re-provisioning, so
     * the two can never disagree about a price version that was closed.
     */
    public static function targetRefusal(ProviderFixedPlanReadMap $map, ?CommercialPlan $plan, ?CommercialPlanPrice $price, CarbonImmutable $observedAt, CarbonImmutable $now): ?string
    {
        if ($plan === null || $plan->status !== CommercialPlan::STATUS_ACTIVE || $plan->archived_at !== null
            || $plan->configuration_kind !== CommercialPlan::KIND_FIXED) {
            return 'target_not_active_fixed_plan';
        }
        if ($price === null || (int) $price->commercial_plan_id !== (int) $plan->id
            || ! preg_match('/^[A-Z]{3}$/D', (string) $map->approved_currency)
            || $price->currency !== $map->approved_currency || $price->effective_from === null
            || $price->effective_from->greaterThan($observedAt) || $price->effective_from->greaterThan($now)
            || ($price->effective_to !== null && ($price->effective_to->lessThanOrEqualTo($now) || $price->effective_to->lessThanOrEqualTo($observedAt)))) {
            return 'approved_price_invalid';
        }

        return null;
    }

    /** Explicit zero reservations contribute no blocks; unknown counts never mean zero. */
    public static function canonicalBlocks(mixed $blocks): ?array
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return null;
        }
        $result = [];
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['product_id'] ?? null) || $block['product_id'] === ''
                || ! is_int($block['units'] ?? null) || $block['units'] < 0) {
                return null;
            }
            if ($block['units'] === 0) {
                continue;
            }
            if (! is_int($block['unit_bytes'] ?? null) || $block['unit_bytes'] < 1 || isset($result[$block['product_id']])) {
                return null;
            }
            $result[$block['product_id']] = ['product_id' => $block['product_id'], 'units' => $block['units'], 'unit_bytes' => $block['unit_bytes']];
        }
        ksort($result);

        return array_values($result);
    }

    private function result(string $state, string $reason): array
    {
        return ['state' => $state, 'reason' => $reason];
    }
}
