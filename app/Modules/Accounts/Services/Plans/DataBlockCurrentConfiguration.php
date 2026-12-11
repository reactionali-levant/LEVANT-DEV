<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * The configuration a data-block account is on — when LEVANT and Starlink
 * agree on it, and only then.
 *
 * A change of monthly blocks starts FROM somewhere: the configuration the
 * account was sold (its frozen quote) must be what Starlink's last clean read
 * shows renewing (`DataBlockConfigurationComparison` says `matches`). Anything
 * else — a quote of another plan, a line read on other blocks, a pool nobody
 * has read — is a device the owner reconciles by hand first (2026-10-31), and
 * no quantity change is offered, filed or claimed from it.
 */
final readonly class DataBlockCurrentConfiguration
{
    public function __construct(private DataBlockConfigurationComparison $comparison) {}

    public function confirmed(StarlinkAccount $account, CommercialPlan $plan): ?CommercialPriceQuote
    {
        $quote = $this->fromAccountState($account, $plan);

        return $quote !== null && ($this->comparison->fromReading($account)['state'] ?? null) === DataBlockConfigurationComparison::MATCHES ? $quote : null;
    }

    /**
     * The configuration from LEVANT's OWN stored quote alone — the account's
     * `commercial_price_quote_id` for this plan — WITHOUT requiring a provider
     * pool reading to agree. This is the manual commercial workflow's current
     * configuration: an unread or stale pool neither hides nor blocks the
     * configuration LEVANT sold. The provider-agreement gate stays in
     * `confirmed()` for the automated path.
     */
    public function fromAccountState(StarlinkAccount $account, CommercialPlan $plan): ?CommercialPriceQuote
    {
        if (! $plan->hasDataBlocks() || $account->commercial_price_quote_id === null) {
            return null;
        }
        $quote = CommercialPriceQuote::query()->find($account->commercial_price_quote_id);

        return $quote !== null && (int) $quote->commercial_plan_id === (int) $plan->id ? $quote : null;
    }

    /**
     * The timings a Plan Change may offer for one configuration offer
     * (`configurationOffersAnyRegion()`). Another plan's: its own. The line's
     * own plan's: none without a confirmed current configuration, none for
     * that configuration itself, else the next cycle alone — a change of
     * monthly blocks is never immediate here (owner, 2026-10-31).
     *
     * @param  array<string,mixed>  $offer
     * @return list<string>
     */
    public static function offerTimings(array $offer, CommercialPlan $current, ?int $currentConfigurationId): array
    {
        if ($offer['plan']['id'] !== $current->id) {
            return array_values($offer['timing_options']);
        }
        if ($currentConfigurationId === null || $offer['configuration']['id'] === $currentConfigurationId) {
            return [];
        }

        return in_array('next_cycle', $offer['timing_options'], true) ? ['next_cycle'] : [];
    }
}
