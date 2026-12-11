<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Owner-run, one-time linkage of the two legacy agreements, never a provider
 * plan change or a price import. A reviewed digest and explicit price versions
 * are required to apply. Missing supplier baselines are reported, not invented.
 */
final readonly class LegacyCommercialPlanBackfill
{
    public const ACTION = 'account.legacy_commercial_plan_linked';

    public function __construct(private AuditLogger $audit, private AccountCommercialPlanHistory $history) {}

    /** @param array{100gb?:int,unlimited?:int} $priceIds */
    public function run(array $priceIds = [], bool $apply = false, ?string $expectedDigest = null): array
    {
        if ($apply && (! isset($priceIds['100gb'], $priceIds['unlimited']) || $expectedDigest === null)) {
            throw new RuntimeException('legacy_link_review_required');
        }

        return DB::transaction(function () use ($priceIds, $apply, $expectedDigest): array {
            // Completion holds account before catalog/price. Use the same order
            // for this owner-run batch so a concurrent completion cannot form
            // a catalog -> account / account -> catalog deadlock.
            $lockedAccounts = $apply ? StarlinkAccount::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id') : null;
            $targets = [];
            foreach (['100gb' => 6500, 'unlimited' => 13000] as $package => $sellMinor) {
                $planQuery = CommercialPlan::query()->where('key', 'legacy-'.$package);
                $plan = ($apply ? $planQuery->lockForUpdate() : $planQuery)->first();
                if ($plan === null || $plan->status !== CommercialPlan::STATUS_ACTIVE || $plan->archived_at !== null
                    || $plan->configuration_kind !== CommercialPlan::KIND_FIXED
                    || $plan->is_unlimited !== ($package === 'unlimited')
                    || ($package === '100gb' && $plan->data_allowance_gb !== 100)) {
                    throw new RuntimeException('legacy_link_invalid_plan:'.$package);
                }
                $prices = $plan->prices()->where('currency', 'USD')->where('effective_from', '<=', now());
                if (isset($priceIds[$package])) {
                    // Explicit historic versions are valid frozen agreements.
                    $prices->whereKey($priceIds[$package]);
                } else {
                    $prices->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()));
                }
                $found = ($apply ? $prices->lockForUpdate() : $prices)->get();
                $price = $found->count() === 1 ? $found->first() : null;
                if ($price === null || (int) $price->minor_unit_exponent !== 2
                    || (int) $price->sell_price_minor !== $sellMinor || $price->billing_cycle !== 'monthly') {
                    throw new RuntimeException('legacy_link_invalid_price:'.$package);
                }
                $currentQuery = $plan->prices()->where('currency', 'USD')->where('effective_from', '<=', now())
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()));
                $current = ($apply ? $currentQuery->lockForUpdate() : $currentQuery)->get();
                $baseline = $current->count() === 1 ? $current->first()->supplier_price_minor : null;
                $targets[$package] = [
                    'plan_id' => (int) $plan->id, 'plan_key' => $plan->key, 'price_id' => (int) $price->id,
                    'sell_price_minor' => $sellMinor, 'currency' => 'USD',
                    'supplier_baseline_missing' => $baseline === null || (int) $baseline <= 0,
                ];
            }

            $query = StarlinkAccount::query()->orderBy('id');
            $accounts = $lockedAccounts ?? $query->get()->keyBy('id');
            // Fetch the census once, not several queries per account. Apply uses
            // current locking reads, avoiding a stale MySQL repeatable-read snapshot.
            $priceQuery = CommercialPlanPrice::query();
            $boundPrices = ($apply ? $priceQuery->lockForUpdate() : $priceQuery)->get()->keyBy('id');
            $readingQuery = AccountProviderPlanReading::query();
            $readings = ($apply ? $readingQuery->lockForUpdate() : $readingQuery)->get()->keyBy('starlink_account_id');
            $activationQuery = IntakeActivationJob::query()->whereNotNull('active_slot');
            $activationIds = ($apply ? $activationQuery->lockForUpdate() : $activationQuery)->pluck('starlink_account_id')->filter()->flip()->all();
            $executionQuery = IntakePlanChangeExecution::query()->whereNotNull('active_slot')->whereIn('state', [
                IntakePlanChangeExecution::STATE_CLAIMED, IntakePlanChangeExecution::STATE_VERIFICATION_UNKNOWN,
                IntakePlanChangeExecution::STATE_SCHEDULED,
            ]);
            $executions = ($apply ? $executionQuery->lockForUpdate() : $executionQuery)->get(['starlink_account_id', 'account_number']);
            $executionIds = $executions->pluck('starlink_account_id')->filter()->flip()->all();
            $executionNumbers = $executions->pluck('account_number')->flip()->all();
            $pendingQuery = IntakeSubmission::query()->where('command', 'plan_change')
                ->where('status', IntakeSubmission::STATUS_PENDING)->where('identifier_type', 'account_number');
            $pendingNumbers = ($apply ? $pendingQuery->lockForUpdate() : $pendingQuery)->pluck('identifier_value')->flip()->all();
            $rows = [];
            foreach ($accounts as $account) {
                $legacy = StoredPlan::of($account);
                $account->setRelation('commercialPlanPrice', $boundPrices->get($account->commercial_plan_price_id));
                $active = isset($activationIds[$account->id]) || isset($executionIds[$account->id])
                    || isset($executionNumbers[$account->account_number]) || isset($pendingNumbers[$account->account_number]);
                $state = $this->state($account, $legacy, $active, $readings->get($account->id));
                $rows[] = [
                    'account_id' => (int) $account->id, 'account_number' => (string) $account->account_number,
                    'state' => $state, 'legacy_package' => $legacy->package, 'source' => $legacy->source,
                    // Evidence is part of the digest: a changed input requires a new review.
                    'financial_value_amount' => $account->getRawOriginal('financial_value_amount'),
                    'package_snapshot' => $account->getRawOriginal('package'),
                    // The free signal is evidence too: a device flipped free (or un-freed)
                    // between review and apply changes what its next invoice owes, even
                    // though the link itself is unchanged. Fold it into the digest so that
                    // flip forces a fresh review rather than slipping through silently.
                    'financial_status' => $account->getRawOriginal('financial_status'),
                    'before' => $account->only(StarlinkAccount::CATEGORY_COMMERCIAL),
                    'target' => $state === 'candidate' ? $targets[$legacy->package] : null,
                ];
            }
            $digest = hash('sha256', json_encode([$targets, $rows], JSON_THROW_ON_ERROR));
            if ($apply && ! hash_equals($digest, (string) $expectedDigest)) {
                throw new RuntimeException('legacy_link_review_changed');
            }
            $written = 0;
            $batchId = (string) Str::uuid();
            // This runs as an artisan CLI with no authenticated User, so the audit
            // actor is null. Record the OS account and host that ran the apply, so a
            // money-writing batch still says who performed it — the one thing the
            // null actor would otherwise drop. Not a secret, so it is not deny-listed.
            $ranBy = (function_exists('posix_geteuid') && function_exists('posix_getpwuid')
                ? (posix_getpwuid(posix_geteuid())['name'] ?? null)
                : null) ?? (get_current_user() ?: null);
            $ranOn = gethostname() ?: null;
            if ($apply) {
                foreach ($rows as $row) {
                    if ($row['state'] !== 'candidate') {
                        continue;
                    }
                    $account = $accounts->get($row['account_id']);
                    $after = [
                        'commercial_plan_id' => $row['target']['plan_id'],
                        'commercial_plan_price_id' => $row['target']['price_id'],
                        'commercial_price_quote_id' => null,
                    ];
                    // No observer-driven workflows, provider writes, or financial changes.
                    $planBefore = AccountCommercialPlanHistory::stateOf($account);
                    $account->forceFill($after)->saveQuietly();
                    $this->history->record($account, $planBefore, AccountCommercialPlanHistory::SOURCE_LEGACY_BACKFILL, $batchId);
                    $this->audit->record('accounts', self::ACTION, AuditEvent::RESULT_SUCCESS, null,
                        'starlink_account', (string) $account->id, [
                            'batch_id' => $batchId, 'review_digest' => $digest,
                            'before' => $row['before'], 'after' => $after,
                            'source' => $row['source'], 'legacy_package' => $row['legacy_package'],
                            'ran_by_os_user' => $ranBy, 'ran_on_host' => $ranOn,
                        ]);
                    // AuditLogger normally fails open. This financial backfill must
                    // roll back the entire batch if its durable audit was not saved.
                    $event = AuditEvent::query()->where('action', self::ACTION)
                        ->where('target_type', 'starlink_account')->where('target_id', (string) $account->id)
                        ->latest('id')->first();
                    if (($event?->metadata['batch_id'] ?? null) !== $batchId) {
                        throw new RuntimeException('legacy_link_audit_failed');
                    }
                    $written++;
                }
            }

            return ['mode' => $apply ? 'apply' : 'dry_run', 'digest' => $digest, 'targets' => $targets,
                'counts' => array_count_values(array_column($rows, 'state')), 'written' => $written, 'rows' => $rows];
        });
    }

    private function state(StarlinkAccount $account, StoredPlan $legacy, bool $active, ?AccountProviderPlanReading $reading): string
    {
        if ($account->commercial_price_quote_id !== null) {
            return 'existing_quote';
        }
        if ($account->commercial_plan_id !== null || $account->commercial_plan_price_id !== null) {
            $price = $account->commercialPlanPrice;

            return $account->commercial_plan_id !== null && $price !== null
                && (int) $price->commercial_plan_id === (int) $account->commercial_plan_id
                ? 'already_linked' : 'inconsistent_binding';
        }
        // Manual completion did not authorize a catalog price. Never bind
        // these rows from provider-derived money without a separate review.
        if ($account->manual_package_confirmed_at !== null) {
            return 'review_manual_package';
        }
        if ($legacy->package === null) {
            return 'unknown_legacy';
        }
        $snapshot = mb_strtolower(trim((string) $account->package));
        if ($snapshot !== '' && $snapshot !== $legacy->package) {
            return 'conflicting_package';
        }
        if ($active) {
            return 'active_workflow';
        }
        if ($reading !== null) {
            // Only the known legacy provider IDs prove a compatible legacy line.
            // Unknown/priority products and missing IDs are review cases, never guesses.
            $provider = ProviderPlanValue::classify($reading->product_id, null);
            $providerPackage = $provider->isTrustedForProviderWrite() ? $provider->package() : null;
            if ($providerPackage === null) {
                return 'provider_not_comparable';
            }
            if ($providerPackage !== $legacy->package) {
                return 'provider_conflict';
            }
        }

        // An account with no recorded financial value, identified only by its
        // `package` text, is NOT auto-linked (owner, 2026-11-07): linking it
        // would start billing it at the plan's standard price where nothing
        // priced it before. It is held here for a separate, deliberate review,
        // never written by `--apply`. A candidate derived from an exact
        // `financial_value_amount` (65/130 → the plan's own sell) is unaffected:
        // its price does not move, which is the whole point of the link.
        if ($legacy->source === StoredPlan::PACKAGE_SNAPSHOT) {
            return 'review_no_financial_value';
        }

        return 'candidate';
    }
}
