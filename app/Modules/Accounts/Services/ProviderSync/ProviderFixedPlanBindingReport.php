<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle;
use Carbon\CarbonImmutable;

/**
 * What `PROVIDER_FIXED_PLAN_SYNC_MODE=live` would re-bind across the estate —
 * read-only, for the owner's review between `shadow` and `live`.
 *
 * Each account's signature is rebuilt from the readings a clean live sync
 * recorded (`account_provider_plan_readings` + `…_data_pool_readings`, kept
 * while the mode is armed or the catalogue is on), then matched with the
 * binding's own rule (`ProviderFixedPlanResolver::resolveSignature()`) as a
 * FRESH read of that configuration would be matched now — not as a replay of
 * the recorded read, whose time may predate today's rows and prices. The
 * account-side holds `ProviderFixedPlanBinding::apply()` decides from LEVANT's
 * own rows are mirrored: a quote or a non-fixed plan owns the account, and a
 * frozen price that is not its plan's is never "already bound".
 *
 * What it cannot replay — freshness, an activation or a request holding the
 * line, a manual edit after the read, and the complete explicit absence
 * evidence of the original snapshot — is the last sync's own answer, shown beside each
 * row (`last_binding`). So `would_rebind` means "the reviewed catalogue names
 * another plan for what this line was last read on"; whether a sync binds it
 * is still that sync's decision. Nothing is written, locked or audited.
 */
final class ProviderFixedPlanBindingReport
{
    public const WOULD_REBIND = 'would_rebind';

    /** No plan yet: a live bind starts billing it at the mapped price. */
    public const WOULD_BIND_UNLINKED = 'would_bind_unlinked';

    public const ALREADY_BOUND = 'already_bound';

    /** A quote or a non-fixed plan prices it; the binding never re-binds a configuration account. */
    public const CONFIGURATION_OWNED = 'configuration_owned';

    /** Linked to the mapped plan, but its frozen price is not that plan's: the binding holds it. */
    public const BINDING_INVALID = 'binding_invalid';

    public const UNMATCHED_SIGNATURE = 'unmatched_signature';

    public const AMBIGUOUS_SIGNATURE = 'ambiguous_signature';

    /** A row matches but is not usable now (disabled, outside its window, target or price invalid). */
    public const MAPPING_HELD = 'mapping_held';

    /** The readings do not describe one line, read once, completely. */
    public const INCOMPLETE_READING = 'incomplete_reading';

    /** A monthly change is reserved for the next cycle and nothing one-off was bought: not yet the line's plan. */
    public const PENDING_NEXT_CYCLE = 'pending_next_cycle';

    /** A monthly change is reserved AND one-off blocks were bought this cycle: an upgrade now, or a top-up beside a scheduled change — a person decides. */
    public const CHANGE_NEEDS_REVIEW = 'current_cycle_change_needs_review';

    /** @var array<string, array<string,mixed>> one resolution per distinct signature */
    private array $resolved = [];

    public function __construct(
        private readonly ProviderFixedPlanResolver $resolver,
        private readonly ProviderCurrentCycleUpgradeProof $upgrades,
    ) {}

    /** @return array{generated_at: string, mode: string, counts: array<string,int>, transitions: list<array<string,mixed>>, unmatched_signatures: list<array<string,mixed>>, linked_without_reading: int, rows: list<array<string,mixed>>} */
    public function build(): array
    {
        $this->resolved = [];
        $now = CarbonImmutable::now();
        $plans = AccountProviderPlanReading::query()->get()->keyBy('starlink_account_id');
        $pools = AccountProviderDataPoolReading::query()->get()->keyBy('starlink_account_id');
        $accounts = StarlinkAccount::query()
            ->whereIn('id', AccountProviderPlanReading::query()->select('starlink_account_id'))
            ->orderBy('id')
            ->get(['id', 'account_number', 'commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id', 'financial_value_amount']);
        $catalogue = $this->catalogue($accounts);
        $bindings = $this->lastBindings();

        $rows = [];
        foreach ($accounts as $account) {
            $rows[] = $this->row($account, $plans->get($account->id), $pools->get($account->id), $bindings[(int) $account->id] ?? null, $catalogue, $now);
        }

        return [
            'generated_at' => $now->toISOString(),
            'mode' => ProviderFixedPlanComparison::mode(),
            'counts' => array_count_values(array_column($rows, 'verdict')),
            'transitions' => $this->transitions($rows),
            'unmatched_signatures' => $this->unmatched($rows),
            'linked_without_reading' => StarlinkAccount::query()->whereNotNull('commercial_plan_id')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('account_provider_plan_readings')
                    ->whereColumn('account_provider_plan_readings.starlink_account_id', 'starlink_accounts.id'))
                ->count(),
            'rows' => $rows,
        ];
    }

    /**
     * The same row for one account — what the reviewed catalogue names for
     * the line as it was last read — or null when no clean live sync recorded
     * a reading for it. For the account edit's warning; `last_binding` is not
     * looked up.
     *
     * @return array<string,mixed>|null
     */
    public function forAccount(StarlinkAccount $account): ?array
    {
        $plan = AccountProviderPlanReading::query()->find($account->id);
        if ($plan === null) {
            return null;
        }
        $this->resolved = [];

        return $this->row($account, $plan, AccountProviderDataPoolReading::query()->find($account->id), null, $this->catalogue([$account]), CarbonImmutable::now());
    }

    /**
     * @param  array{plans: array<int,CommercialPlan>, prices: array<int,CommercialPlanPrice>}  $catalogue
     * @return array<string,mixed>
     */
    private function row(StarlinkAccount $account, AccountProviderPlanReading $plan, ?AccountProviderDataPoolReading $pool, ?array $binding, array $catalogue, CarbonImmutable $now): array
    {
        $signature = $this->signature($plan, $pool);
        $legacy = $account->getRawOriginal('financial_value_amount');
        $currentPlan = $catalogue['plans'][(int) $account->commercial_plan_id] ?? null;
        $currentPrice = $catalogue['prices'][(int) $account->commercial_plan_price_id] ?? null;
        $row = [
            'account_id' => (int) $account->id,
            'account_number' => (string) $account->account_number,
            'observed_at' => $plan->observed_at->toISOString(),
            'signature' => $signature,
            'current_plan_id' => $account->commercial_plan_id === null ? null : (int) $account->commercial_plan_id,
            'current_plan_key' => $currentPlan?->key,
            'current_price_id' => $account->commercial_plan_price_id === null ? null : (int) $account->commercial_plan_price_id,
            'current_sell_minor' => $currentPrice === null ? null : (int) $currentPrice->sell_price_minor,
            // Spelled as the writer stores it (SQLite hands back `130`, MySQL `130.00`).
            'legacy_amount' => $legacy === null || trim((string) $legacy) === '' ? null
                : MoneyCents::toDecimalString(MoneyCents::fromDecimalString((string) $legacy)),
            'mapped_plan_id' => null, 'mapped_plan_key' => null, 'mapped_price_id' => null, 'mapped_sell_minor' => null,
            // What the reserved configuration would name once this cycle
            // renews it — shown for a line mid-change, never bound from here.
            'pending_plan_key' => null,
            'pending_signature_unmatched' => false,
            'resolution' => null,
            'last_binding' => $binding,
        ];
        if ($signature === null) {
            return ['verdict' => self::INCOMPLETE_READING] + $row;
        }
        // The binding's own gate (ProviderFixedPlanResolver::resolve): a pool's
        // reserved blocks are the plan only once this cycle renews them.
        if ($signature['family'] !== 'subscription') {
            $read = ProviderDataBlockCycle::fromCurrentCycle($pool->current_blocks, CarbonImmutable::instance($pool->observed_at));
            $cycle = $read->refusalAgainst($signature['recurring_blocks']);
            // An upgrade the recorded operation proves applied to this cycle is
            // bound now (the binding's own rule), so it is no review case.
            if ($cycle !== null && $cycle[1] === ProviderDataBlockCycle::UNCONFIRMED) {
                $units = ProviderFixedPlanResolver::unitsOf($signature['recurring_blocks']);
                if ($this->upgrades->eventFor($account, $plan->service_line_id, $read, $units, $pool->observed_at) !== null) {
                    $cycle = null;
                }
            }
            if ($cycle !== null) {
                $row['resolution'] = ['state' => $cycle[0], 'reason' => $cycle[1]];
                $verdict = match ($cycle[1]) {
                    ProviderDataBlockCycle::PENDING => self::PENDING_NEXT_CYCLE,
                    ProviderDataBlockCycle::UNCONFIRMED => self::CHANGE_NEEDS_REVIEW,
                    default => self::INCOMPLETE_READING,
                };
                if ($verdict !== self::INCOMPLETE_READING) {
                    // Only a real mid-change names what the reservation would
                    // bind — and one no reviewed row names is listed as a gap
                    // now, before the renewal it is waiting for.
                    $pending = $this->resolve($signature, $now);
                    $row['pending_plan_key'] = $pending['state'] === 'matched' ? $pending['plan_key'] : null;
                    $row['pending_signature_unmatched'] = $pending['state'] === 'unmatched';
                }

                return ['verdict' => $verdict] + $row;
            }
        }
        $match = $this->resolve($signature, $now);
        $row['resolution'] = ['state' => $match['state'], 'reason' => $match['reason']];
        if ($match['state'] !== 'matched') {
            return ['verdict' => match ($match['state']) {
                'unmatched' => self::UNMATCHED_SIGNATURE,
                'ambiguous' => self::AMBIGUOUS_SIGNATURE,
                default => self::MAPPING_HELD,
            }] + $row;
        }
        $row = [
            'mapped_plan_id' => $match['plan_id'], 'mapped_plan_key' => $match['plan_key'],
            'mapped_price_id' => $match['price_id'], 'mapped_sell_minor' => $match['sell_minor'],
        ] + $row;

        // The account-side holds apply() takes from LEVANT's own rows, in its order.
        return ['verdict' => match (true) {
            $account->commercial_price_quote_id !== null => self::CONFIGURATION_OWNED,
            $account->commercial_plan_id === null => self::WOULD_BIND_UNLINKED,
            $currentPlan === null || $currentPlan->configuration_kind !== CommercialPlan::KIND_FIXED => self::CONFIGURATION_OWNED,
            (int) $account->commercial_plan_id !== $match['plan_id'] => self::WOULD_REBIND,
            $currentPrice === null || (int) $currentPrice->commercial_plan_id !== $match['plan_id'] => self::BINDING_INVALID,
            default => self::ALREADY_BOUND,
        }] + $row;
    }

    /**
     * Reviewed signatures repeat across the estate (a few dozen for thousands
     * of lines), so each is resolved once per report.
     *
     * @param  array{base_product_id: string, family: string, recurring_blocks: list<array<string,mixed>>}  $signature
     * @return array<string,mixed>
     */
    private function resolve(array $signature, CarbonImmutable $now): array
    {
        $key = json_encode($signature, JSON_THROW_ON_ERROR);
        if (! array_key_exists($key, $this->resolved)) {
            $match = $this->resolver->resolveSignature($signature, $now);
            if ($match['state'] === 'matched') {
                $match['plan_key'] = CommercialPlan::query()->whereKey($match['plan_id'])->value('key');
                $match['sell_minor'] = (int) CommercialPlanPrice::query()->whereKey($match['price_id'])->value('sell_price_minor');
            }
            $this->resolved[$key] = $match;
        }

        return $this->resolved[$key];
    }

    /**
     * The signature a fresh read of the recorded line would carry — the shape
     * `ProviderFixedPlanResolver::signature()` builds from a snapshot. Null
     * when the two readings are not of one line read at one moment (a pool
     * read that failed leaves an older pool reading beside a newer product
     * reading), the product is unknown, or the pool was never recorded (an
     * absent pool reading is not "no pool").
     *
     * @return array{base_product_id: string, family: string, recurring_blocks: list<array<string,mixed>>}|null
     */
    private function signature(AccountProviderPlanReading $plan, ?AccountProviderDataPoolReading $pool): ?array
    {
        if ($pool === null || ! is_string($plan->product_id) || $plan->product_id === ''
            || $pool->service_line_id !== $plan->service_line_id
            || $pool->subscription_reference_id !== $plan->subscription_reference_id
            || ! $pool->observed_at->equalTo($plan->observed_at)) {
            return null;
        }
        if ($pool->data_pool_id === null) {
            return ['base_product_id' => $plan->product_id, 'family' => 'subscription', 'recurring_blocks' => []];
        }
        $blocks = ProviderFixedPlanResolver::canonicalBlocks($pool->recurring_blocks);
        if ($blocks === null || $pool->base_product_id !== $plan->product_id
            || ! is_string($pool->data_product_type) || $pool->data_product_type === '') {
            return null;
        }

        return ['base_product_id' => $plan->product_id, 'family' => $pool->data_product_type, 'recurring_blocks' => $blocks];
    }

    /**
     * Each account's latest completed sync that EVALUATED a binding — a
     * `fixed_plan_binding` other than off mode's `disabled` marker — newest
     * first, so a later run that evaluated nothing never hides the answer.
     * `sync_mode` is the provider sync's mode, not the fixed-plan mode.
     *
     * @return array<int, array{state: ?string, reason: ?string, sync_mode: string, completed_at: ?string}>
     */
    private function lastBindings(): array
    {
        $out = [];
        $runs = ProviderSyncRun::query()
            ->where('status', ProviderSyncRun::STATUS_COMPLETED)
            ->whereNotNull('starlink_account_id')
            ->where('result', 'like', '%fixed_plan_binding%')
            ->select(['id', 'starlink_account_id', 'mode', 'result', 'completed_at'])
            ->lazyByIdDesc(500);
        foreach ($runs as $run) {
            $account = (int) $run->starlink_account_id;
            $binding = $run->result['fixed_plan_binding'] ?? null;
            if (isset($out[$account]) || ! is_array($binding) || ($binding['state'] ?? null) === 'disabled') {
                continue;
            }
            $out[$account] = [
                'state' => $binding['state'] ?? null,
                'reason' => $binding['reason'] ?? null,
                'sync_mode' => (string) $run->mode,
                'completed_at' => $run->completed_at?->toISOString(),
            ];
        }

        return $out;
    }

    /**
     * @param  iterable<StarlinkAccount>  $accounts
     * @return array{plans: array<int,CommercialPlan>, prices: array<int,CommercialPlanPrice>}
     */
    private function catalogue(iterable $accounts): array
    {
        $planIds = [];
        $priceIds = [];
        foreach ($accounts as $account) {
            $planIds[(int) $account->commercial_plan_id] = true;
            $priceIds[(int) $account->commercial_plan_price_id] = true;
        }

        return [
            'plans' => CommercialPlan::query()->whereIn('id', array_keys($planIds))->get(['id', 'key', 'configuration_kind'])->keyBy('id')->all(),
            'prices' => CommercialPlanPrice::query()->whereIn('id', array_keys($priceIds))->get(['id', 'commercial_plan_id', 'sell_price_minor'])->keyBy('id')->all(),
        ];
    }

    /**
     * From-plan → to-plan, with what each side bills, for every account a
     * live sync would move.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function transitions(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! in_array($row['verdict'], [self::WOULD_REBIND, self::WOULD_BIND_UNLINKED], true)) {
                continue;
            }
            $key = json_encode([$row['current_plan_key'], $row['current_sell_minor'], $row['mapped_plan_key'], $row['mapped_sell_minor']], JSON_THROW_ON_ERROR);
            $out[$key] ??= [
                'from_plan_key' => $row['current_plan_key'], 'from_sell_minor' => $row['current_sell_minor'],
                'to_plan_key' => $row['mapped_plan_key'], 'to_sell_minor' => $row['mapped_sell_minor'],
                'count' => 0, 'accounts' => [],
            ];
            $out[$key]['count']++;
            $out[$key]['accounts'][] = $row['account_number'];
        }
        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_values($out);
    }

    /**
     * Configurations seen and named by no reviewed row — including one a
     * line is changing TO — what the manifest would have to add, with how
     * often each was read.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function unmatched(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($row['verdict'] !== self::UNMATCHED_SIGNATURE && ! $row['pending_signature_unmatched']) {
                continue;
            }
            $key = json_encode($row['signature'], JSON_THROW_ON_ERROR);
            $out[$key] ??= ['signature' => $row['signature'], 'count' => 0, 'example_account' => $row['account_number']];
            $out[$key]['count']++;
        }
        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_values($out);
    }
}
