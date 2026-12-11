<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The reviewed provisioning of `provider_fixed_plan_read_maps` from
 * `FixedPlanReadSignatureManifest` — the "explicitly authorized reviewed
 * operator action" the fixed-plan rollout requires (OPERATIONS). Owner-run,
 * never a provider write, an account write or a price edit.
 *
 * A dry run resolves every manifest signature to its plan and that plan's one
 * current USD price version, says what applying would do, and returns a
 * digest over all of it. Apply needs that digest and a reviewer who may
 * manage plans: anything that moved since the review — a price version, a
 * plan, an existing row — changes the digest and refuses the whole run. The
 * reviewer is recorded, not authenticated: an artisan run has no session, so
 * the OS account and host that ran it are recorded beside the reviewer.
 *
 * Apply creates `ready` rows and re-points `existing_price_superseded` ones.
 * A row is tied to one price version (the binding never infers a price), so
 * a price revision of its plan holds every line it names until a new review
 * moves it to the plan's new current version; this is that review. Anything
 * else already provisioned is left alone: a row for another plan is a
 * conflict it never overwrites, and a disabled one is never re-enabled —
 * the resolver reads two rows for one signature as ambiguous, so a second
 * row would switch that signature off rather than correct it.
 *
 * Each written row is audited, and the run rolls back if an audit row was
 * not saved: AuditLogger fails open, and a binding catalogue nobody can trace
 * must not exist.
 */
final readonly class FixedPlanReadMapProvisioning
{
    public const ACTION = 'plan.fixed_read_map_provisioned';

    public const READY = 'ready';

    public const EXISTING_SAME = 'existing_same';

    /** The same plan, but its price version is no longer the plan's current one: apply re-points it. */
    public const EXISTING_PRICE_SUPERSEDED = 'existing_price_superseded';

    public const EXISTING_CONFLICT = 'existing_conflict';

    /** The same plan, but disabled, unreviewed or out of its window: reported, never re-enabled. */
    public const EXISTING_INACTIVE = 'existing_inactive';

    public const PLAN_MISSING = 'plan_missing';

    public const PLAN_SHAPE_MISMATCH = 'plan_shape_mismatch';

    public const PLAN_NOT_ACTIVE = 'plan_not_active';

    public const PRICE_UNRESOLVED = 'price_unresolved';

    private const WRITES = [self::READY, self::EXISTING_PRICE_SUPERSEDED];

    public function __construct(private AuditLogger $audit, private PlatformPermissionService $permissions) {}

    /** @return array{mode: string, digest: string, counts: array<string,int>, written: int, rows: list<array<string,mixed>>, unmapped: list<array<string,mixed>>, unconfirmed: list<array<string,mixed>>} */
    public function run(?User $reviewer = null, bool $apply = false, ?string $expectedDigest = null): array
    {
        if ($apply && ($reviewer === null || $expectedDigest === null)) {
            throw new RuntimeException('read_map_review_required');
        }
        if ($apply && ! $this->permissions->allows($reviewer, PlatformPermissionService::PLANS_MANAGE)) {
            throw new RuntimeException('read_map_reviewer_not_authorized');
        }
        $entries = FixedPlanReadSignatureManifest::entries();

        return DB::transaction(function () use ($reviewer, $apply, $expectedDigest, $entries): array {
            $now = CarbonImmutable::now();
            // Maps, then plans, then prices: the order the sync's binding takes
            // them in after its account lock, so this cannot deadlock with it.
            $mapQuery = ProviderFixedPlanReadMap::query()->orderBy('id');
            $maps = ($apply ? $mapQuery->lockForUpdate() : $mapQuery)->get();
            $keys = array_values(array_unique(array_map(static fn (array $entry): string => $entry['plan']['key'], $entries)));
            $planQuery = CommercialPlan::query()->whereIn('key', $keys)->orderBy('id');
            $plans = ($apply ? $planQuery->lockForUpdate() : $planQuery)->get()->keyBy('key');
            $priceQuery = CommercialPlanPrice::query()->whereIn('commercial_plan_id', $plans->pluck('id'))->orderBy('id');
            $prices = ($apply ? $priceQuery->lockForUpdate() : $priceQuery)->get()->groupBy('commercial_plan_id');

            $rows = [];
            foreach ($entries as $entry) {
                $rows[] = $this->row($entry, $plans, $prices, $apply, $now);
            }
            $digest = hash('sha256', json_encode([
                'rows' => $rows,
                'existing' => $maps->map(static fn (ProviderFixedPlanReadMap $map): array => $map->only([
                    'id', 'base_product_id', 'family', 'recurring_blocks', 'commercial_plan_id',
                    'commercial_plan_price_id', 'approved_currency', 'enabled', 'reviewed_by_user_id',
                    'reviewed_at', 'valid_from', 'valid_to',
                ]))->values()->all(),
            ], JSON_THROW_ON_ERROR));
            if ($apply && ! hash_equals($digest, (string) $expectedDigest)) {
                throw new RuntimeException('read_map_review_changed');
            }

            $written = 0;
            if ($apply) {
                $batchId = (string) Str::uuid();
                $ranBy = (function_exists('posix_geteuid') && function_exists('posix_getpwuid')
                    ? (posix_getpwuid(posix_geteuid())['name'] ?? null)
                    : null) ?? (get_current_user() ?: null);
                foreach ($rows as $row) {
                    if (! in_array($row['state'], self::WRITES, true)) {
                        continue;
                    }
                    $review = [
                        'commercial_plan_price_id' => $row['price_id'],
                        'approved_currency' => $row['currency'],
                        'reviewed_by_user_id' => $reviewer->id,
                        'reviewed_at' => $now,
                    ];
                    if ($row['state'] === self::READY) {
                        $map = new ProviderFixedPlanReadMap;
                        $map->forceFill($review + [
                            'base_product_id' => $row['signature']['base_product_id'],
                            'family' => $row['signature']['family'],
                            'recurring_blocks' => $row['signature']['recurring_blocks'],
                            'commercial_plan_id' => $row['plan_id'],
                            'enabled' => true,
                            'valid_from' => $now,
                            'valid_to' => null,
                        ])->save();
                    } else {
                        // Its plan, signature and window stand; only the price
                        // version the review just approved replaces the old one.
                        $map = $maps->firstWhere('id', $row['existing_map_ids'][0]);
                        $map->forceFill($review)->save();
                    }
                    $this->audit->record('accounts', self::ACTION, AuditEvent::RESULT_SUCCESS, $reviewer,
                        'provider_fixed_plan_read_map', (string) $map->id, [
                            'batch_id' => $batchId, 'review_digest' => $digest, 'state' => $row['state'],
                            'signature' => $row['signature'], 'plan_id' => $row['plan_id'], 'plan_key' => $row['plan_key'],
                            'price_id' => $row['price_id'], 'previous_price_id' => $row['existing_price_id'],
                            'currency' => $row['currency'], 'lines_seen' => $row['lines_seen'],
                            'ran_by_os_user' => $ranBy, 'ran_on_host' => gethostname() ?: null,
                        ]);
                    $event = AuditEvent::query()->where('action', self::ACTION)
                        ->where('target_type', 'provider_fixed_plan_read_map')->where('target_id', (string) $map->id)
                        ->latest('id')->first();
                    if (($event?->metadata['batch_id'] ?? null) !== $batchId) {
                        throw new RuntimeException('read_map_audit_failed');
                    }
                    $written++;
                }
            }

            return [
                'mode' => $apply ? 'apply' : 'dry_run',
                'digest' => $digest,
                'counts' => array_count_values(array_column($rows, 'state')),
                'written' => $written,
                'rows' => $rows,
                'unmapped' => FixedPlanReadSignatureManifest::unmapped(),
                'unconfirmed' => FixedPlanReadSignatureManifest::unconfirmed(),
            ];
        });
    }

    /**
     * @param  Collection<string,CommercialPlan>  $plans
     * @param  Collection<int,Collection<int,CommercialPlanPrice>>  $prices
     * @return array<string,mixed>
     */
    private function row(array $entry, Collection $plans, Collection $prices, bool $apply, CarbonImmutable $now): array
    {
        $signature = $entry['signature'];
        // The stored form is the resolver's own canonical form, so what is
        // provisioned is byte for byte what a read is compared against.
        $blocks = ProviderFixedPlanResolver::canonicalBlocks($signature['recurring_blocks']);
        if ($blocks === null || count($blocks) !== count($signature['recurring_blocks'])) {
            throw new RuntimeException('read_map_manifest_invalid:'.$signature['base_product_id']);
        }
        $signature['recurring_blocks'] = $blocks;
        $row = [
            'signature' => $signature,
            'plan_key' => $entry['plan']['key'],
            'lines_seen' => $entry['lines_seen'],
            'evidence' => $entry['evidence'],
            'state' => self::READY,
            'plan_id' => null, 'plan_name' => null, 'price_id' => null, 'currency' => null,
            'sell_price_minor' => null, 'supplier_price_minor' => null, 'supplier_baseline_missing' => null,
            'price_effective_to' => null, 'existing_map_ids' => [], 'existing_price_id' => null,
        ];

        $plan = $plans->get($entry['plan']['key']);
        if ($plan === null) {
            return ['state' => self::PLAN_MISSING] + $row;
        }
        $row = ['plan_id' => (int) $plan->id, 'plan_name' => $plan->name_ar] + $row;
        if ($plan->configuration_kind !== CommercialPlan::KIND_FIXED
            || (bool) $plan->is_unlimited !== $entry['plan']['is_unlimited']
            || $plan->data_allowance_gb !== $entry['plan']['data_allowance_gb']) {
            return ['state' => self::PLAN_SHAPE_MISMATCH] + $row;
        }
        if (! $plan->isActive() || $plan->archived_at !== null) {
            return ['state' => self::PLAN_NOT_ACTIVE] + $row;
        }
        // The plan's ONE current USD monthly version. The schema keeps a plan
        // to one open version per currency, so "none current" — closed, or
        // the next not yet in effect — is the case this refuses.
        $current = ($prices->get($plan->id) ?? collect())->filter(fn (CommercialPlanPrice $price): bool => $price->currency === 'USD'
            && $price->effective_from !== null && $price->effective_from->lessThanOrEqualTo($now)
            && ($price->effective_to === null || $price->effective_to->greaterThan($now)))->values();
        $price = $current->count() === 1 ? $current->first() : null;
        if ($price === null || (int) $price->minor_unit_exponent !== 2 || $price->billing_cycle !== 'monthly') {
            return ['state' => self::PRICE_UNRESOLVED] + $row;
        }
        $row = [
            'price_id' => (int) $price->id, 'currency' => $price->currency,
            'sell_price_minor' => (int) $price->sell_price_minor,
            'supplier_price_minor' => $price->supplier_price_minor === null ? null : (int) $price->supplier_price_minor,
            // Reported, not blocking: a binding needs the sell price; the month
            // invoice needs the supplier baseline too, and names it if absent.
            'supplier_baseline_missing' => $price->supplier_price_minor === null || (int) $price->supplier_price_minor <= 0,
            // A version already scheduled to close holds its lines from that
            // day until a new review re-points the row; the review sees when.
            'price_effective_to' => $price->effective_to?->toISOString(),
        ] + $row;

        // Found the way the resolver finds candidates — by the database's own
        // comparison of the base product — so a row that collation folds into
        // this signature is never missed and doubled.
        $query = ProviderFixedPlanReadMap::query()->where('base_product_id', $signature['base_product_id'])->orderBy('id');
        $existing = ($apply ? $query->lockForUpdate() : $query)->get()
            ->filter(fn (ProviderFixedPlanReadMap $map): bool => $map->family === $signature['family']
                && ProviderFixedPlanResolver::canonicalBlocks($map->recurring_blocks) === $blocks)->values();
        if ($existing->isEmpty()) {
            return $row;
        }
        $row['existing_map_ids'] = $existing->map(fn (ProviderFixedPlanReadMap $map): int => (int) $map->id)->all();
        $only = $existing->count() === 1 ? $existing->first() : null;
        if ($only === null || (int) $only->commercial_plan_id !== (int) $plan->id) {
            return ['state' => self::EXISTING_CONFLICT] + $row;
        }
        $row['existing_price_id'] = (int) $only->commercial_plan_price_id;
        // A row somebody switched off is a decision this command does not
        // reverse; it says so instead of calling the signature provisioned.
        if (! $only->isUsableAt($now, $now)) {
            return ['state' => self::EXISTING_INACTIVE] + $row;
        }

        return ['state' => (int) $only->commercial_plan_price_id === (int) $price->id && $only->approved_currency === $price->currency
            ? self::EXISTING_SAME : self::EXISTING_PRICE_SUPERSEDED] + $row;
    }
}
