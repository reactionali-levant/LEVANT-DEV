<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning as Provisioning;
use App\Modules\Accounts\Services\Plans\FixedPlanReadSignatureManifest as Manifest;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The reviewed read-signature catalogue: what the manifest provisions, and —
 * because a row here re-binds an account's billed plan once the fixed-plan
 * mode is live — what it must never do: invent a price, pick between two
 * price versions, overwrite or duplicate a reviewed row, or write without a
 * review digest and a reviewer who may manage plans.
 */
final class FixedPlanReadMapProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $reviewer;

    /** @var array<string, CommercialPlanPrice> plan key => its current price */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        $this->reviewer = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($this->reviewer->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        $this->reviewer = $this->reviewer->fresh();
        foreach ([
            'legacy-unlimited' => [null, true, 13000, null],
            'legacy-100gb' => [100, false, 6500, null],
            'localpriority50' => [50, false, 6500, 5000],
            'localpriority100' => [100, false, 9000, 7100],
            'localpriority500' => [500, false, 18000, 13100],
            'globalpriority50' => [50, false, 38000, 28300],
        ] as $key => [$gb, $unlimited, $sell, $supplier]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb,
                'is_unlimited' => $unlimited, 'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier,
                'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth()]);
        }
        // The sizes Starlink's blocks force (Local 150–450, Global 100–450),
        // as the catalogue sells them.
        foreach (Manifest::entries() as $entry) {
            if (! in_array($entry['evidence'], [Manifest::FORCED, Manifest::OPERATIONAL_POLICY], true)) {
                continue;
            }
            $gb = $entry['plan']['data_allowance_gb'];
            $plan = CommercialPlan::forceCreate(['key' => $entry['plan']['key'], 'name_ar' => $entry['plan']['key'], 'data_allowance_gb' => $gb,
                'is_unlimited' => false, 'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$entry['plan']['key']] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => 4000 + $gb * 50, 'supplier_price_minor' => 3000 + $gb * 40,
                'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth()]);
        }
    }

    public function test_the_manifest_is_unambiguous_and_agrees_with_what_the_server_already_knows(): void
    {
        $entries = Manifest::entries();
        $signatures = array_map(fn (array $entry): string => json_encode($entry['signature'], JSON_THROW_ON_ERROR), $entries);
        $this->assertSame(count($signatures), count(array_unique($signatures)), 'one signature, one plan — a duplicate is ambiguous to the resolver');

        foreach ($entries as $entry) {
            $base = $entry['signature']['base_product_id'];
            $recognized = ProviderDataBlockProducts::recognized($base);
            if ($entry['signature']['family'] === Manifest::FAMILY_SUBSCRIPTION) {
                $this->assertNull($recognized, $base.' is a Priority product, never a Roam tier');
                $this->assertSame([], $entry['signature']['recurring_blocks']);

                continue;
            }
            // A Priority row: its base is a recognised base, the pool type is
            // that family's, and each block is that family's block of the size
            // its bytes say — so a typo cannot provision a signature no read
            // could ever produce.
            $this->assertSame(ProviderDataBlockProducts::ROLE_BASE, $recognized['role'] ?? null, $base);
            $this->assertSame($recognized['data_type'], $entry['signature']['family']);
            $total = 0;
            foreach ($entry['signature']['recurring_blocks'] as $block) {
                $facts = ProviderDataBlockProducts::recognized($block['product_id']);
                $this->assertSame(ProviderDataBlockProducts::ROLE_BLOCK, $facts['role'] ?? null, $block['product_id']);
                $this->assertSame($recognized['family'], $facts['family']);
                $this->assertSame($facts['size_gb'] * 1_000_000_000, $block['unit_bytes']);
                $total += $block['units'] * $facts['size_gb'];
            }
            $this->assertSame($entry['plan']['data_allowance_gb'], $total, 'the configuration is the plan\'s allowance');
        }

        // Every id the write allow-list already trusts is mapped, to its tier.
        $tiers = [ProviderPlanValue::UNLIMITED => 'legacy-unlimited', ProviderPlanValue::ONE_HUNDRED_GB => 'legacy-100gb'];
        $byProduct = collect($entries)->keyBy(fn (array $entry): string => $entry['signature']['base_product_id']);
        foreach (ProviderPlanValue::knownProductIds() as $productId => $amount) {
            $this->assertSame($tiers[$amount], $byProduct[$productId]['plan']['key'] ?? null, $productId);
        }
        $unmapped = array_column(Manifest::unmapped(), 'product_id');
        $this->assertSame([], array_intersect($unmapped, $byProduct->keys()->all()), 'a product is either mapped or deliberately not');
    }

    /**
     * 2026-11-11: a Priority size is mapped when it was SEEN, or when Starlink's
     * two blocks (50 GB, 500 GB; 0–40 of each) reach it ONE way only. A size
     * two combinations reach is listed for review and never provisioned — it
     * used to be the rule for everything unseen, 150 GB included.
     */
    public function test_a_forced_size_is_mapped_and_a_size_two_combinations_reach_is_left_for_review(): void
    {
        $entries = collect(Manifest::entries());
        $forced = $entries->where('evidence', Manifest::FORCED);
        $this->assertSame(['globalpriority100', 'globalpriority150', 'globalpriority200', 'globalpriority250', 'globalpriority300', 'globalpriority350',
            'globalpriority400', 'globalpriority450', 'localpriority150', 'localpriority200', 'localpriority250', 'localpriority300',
            'localpriority350', 'localpriority400', 'localpriority450'], $forced->pluck('plan.key')->sort()->values()->all());
        foreach ($forced as $entry) {
            // Only the 50 GB block, as many as the allowance needs; no line seen.
            $this->assertCount(1, $entry['signature']['recurring_blocks'], $entry['plan']['key']);
            $this->assertSame(intdiv($entry['plan']['data_allowance_gb'], 50), $entry['signature']['recurring_blocks'][0]['units']);
            $this->assertStringEndsWith('-50gb-data-block', $entry['signature']['recurring_blocks'][0]['product_id']);
            $this->assertSame(0, $entry['lines_seen']);
        }
        $this->assertSame(['localpriority50', 'localpriority100', 'localpriority500', 'globalpriority50'],
            $entries->where('evidence', Manifest::SEEN)->filter(fn (array $e): bool => $e['signature']['family'] !== Manifest::FAMILY_SUBSCRIPTION)->pluck('plan.key')->values()->all(),
            'a seen configuration keeps its evidence');

        $review = collect(Manifest::unconfirmed())->keyBy('plan_key');
        $this->assertEqualsCanonicalizing(['localpriority500', 'localpriority1tb', 'localpriority1500', 'localpriority2tb', 'localpriority2500',
            'localpriority3000', 'localpriority3500', 'localpriority4000', 'localpriority4500', 'globalpriority500', 'globalpriority1000',
            'globalpriority1500', 'globalpriority2000', 'globalpriority2500', 'globalpriority3000', 'globalpriority3500', 'globalpriority4000',
            'globalpriority4500'], $review->keys()->all());
        // Seen as one 500 GB block: only the ten-block way is left to decide.
        $this->assertSame(['other_configuration_unseen', ['10 × cy-consumer-local-priority-50gb-data-block']],
            [$review['localpriority500']['reason'], $review['localpriority500']['configurations']]);
        // 1 TB: two blocks, one and ten, or twenty — at different supplier costs.
        $this->assertSame('other_configuration_unseen', $review['localpriority1tb']['reason']);
        $this->assertEqualsCanonicalizing(['10 × cy-consumer-local-priority-50gb-data-block + 1 × cy-consumer-local-priority-500gb-data-block',
            '20 × cy-consumer-local-priority-50gb-data-block'], $review['localpriority1tb']['configurations']);
        // Existing enumeration bound is unchanged; the approved pure-500 shape is no longer open.
        $this->assertCount(4, $review['globalpriority4500']['configurations']);
        foreach ($review as $key => $plan) {
            if ($key !== 'localpriority500') {
                $this->assertTrue($entries->contains('plan.key', $key), $key.' has an owner-approved exact shape, not all alternatives');
            }
        }
    }

    public function test_owner_policy_maps_only_exact_large_blocks_in_both_families_without_inventing_prices(): void
    {
        $entries = collect(Manifest::entries());
        $policy = $entries->where('evidence', Manifest::OPERATIONAL_POLICY);
        $this->assertCount(17, $policy); // Local500 retains its observed evidence.
        foreach ($policy as $entry) {
            $this->assertSame(0, $entry['lines_seen']);
            $this->assertCount(1, $entry['signature']['recurring_blocks']);
            $block = $entry['signature']['recurring_blocks'][0];
            $this->assertSame(500_000_000_000, $block['unit_bytes']);
            $this->assertSame(intdiv($entry['plan']['data_allowance_gb'], 500), $block['units']);
            $this->assertArrayNotHasKey('sell_price_minor', $entry['plan']);
        }
        $this->assertCount(8, $policy->where('signature.family', 'Land'));
        $this->assertCount(9, $policy->where('signature.family', 'Ocean'));
        $this->assertFalse($entries->contains('plan.data_allowance_gb', 550));
        $this->assertSame(Manifest::SEEN, $entries->firstWhere('plan.key', 'localpriority500')['evidence']);
    }

    public function test_a_dry_run_resolves_every_signature_to_its_plans_current_price_and_writes_nothing(): void
    {
        $result = $this->provisioning()->run();

        $this->assertSame('dry_run', $result['mode']);
        $this->assertSame([Provisioning::READY => count(Manifest::entries())], $result['counts']);
        $this->assertSame(0, ProviderFixedPlanReadMap::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', Provisioning::ACTION)->count());
        foreach ($result['rows'] as $row) {
            $this->assertSame($this->prices[$row['plan_key']]->id, $row['price_id'], 'the price is the plan\'s current version, read — never restated');
            $this->assertSame($this->prices[$row['plan_key']]->sell_price_minor, $row['sell_price_minor']);
        }
        $legacy = collect($result['rows'])->firstWhere('plan_key', 'legacy-unlimited');
        $this->assertTrue($legacy['supplier_baseline_missing'], 'a missing supplier baseline is reported, not invented');
        $this->assertEqualsCanonicalizing(
            ['us-consumer-subscription-mini-roam-300', 'lk-consumer-subscription-mini-roam', 'sv-consumer-subscription-roam-mini-0526',
                'us-consumer-subscription-roam-mini-increased-0526', 'cy-consumer-subscription-standby-mode-0526',
                'cy-consumer-subscription-standby-mode', 'tl-consumer-subscription-standby-mode', 'ye-standby-mode'],
            array_column($result['unmapped'], 'product_id'),
        );
        $this->assertSame($result['digest'], $this->provisioning()->run()['digest'], 'an unchanged catalogue reviews to the same digest');
    }

    public function test_apply_provisions_reviewed_rows_the_resolver_then_matches_exactly(): void
    {
        $digest = $this->provisioning()->run()['digest'];
        $applied = $this->provisioning()->run($this->reviewer, true, $digest);

        $this->assertSame(count(Manifest::entries()), $applied['written']);
        $map = ProviderFixedPlanReadMap::query()->where('base_product_id', 'ar-consumer-subscription-rv')->sole();
        $this->assertTrue($map->enabled);
        $this->assertSame($this->reviewer->id, $map->reviewed_by_user_id);
        $this->assertSame('USD', $map->approved_currency);
        $this->assertSame([], $map->recurring_blocks);
        $this->assertSame(count(Manifest::entries()), AuditEvent::query()->where('action', Provisioning::ACTION)->count());
        $this->assertSame($this->reviewer->id, (int) AuditEvent::query()->where('action', Provisioning::ACTION)
            ->where('target_id', (string) $map->id)->sole()->actor_user_id, 'the reviewer is the audit actor, not only metadata');

        // A row binds reads observed from its review on, never one before it.
        $this->assertSame('held', $this->resolve($this->roamSnapshot('ar-consumer-subscription-rv'))['state']);
        $this->travel(10)->seconds();
        // A country-prefixed Roam id binds the tier the id names…
        $this->assertMatches('legacy-unlimited', $this->roamSnapshot('ar-consumer-subscription-rv'));
        $this->assertMatches('legacy-100gb', $this->roamSnapshot('us-consumer-subscription-mini-roam-100-0526'));
        // …and a Priority line its exact block configuration.
        $this->assertMatches('localpriority100', $this->prioritySnapshot([['cy-consumer-local-priority-50gb-data-block', 2, 50_000_000_000]]));
        $this->assertMatches('localpriority500', $this->prioritySnapshot([['cy-consumer-local-priority-500gb-data-block', 1, 500_000_000_000]]));
        $this->assertMatches('localpriority50', $this->prioritySnapshot([
            ['cy-consumer-local-priority-50gb-data-block', 1, 50_000_000_000],
            ['cy-consumer-local-priority-500gb-data-block', 0, 500_000_000_000],
        ]), 'an explicit zero reservation is no block');
        $this->assertMatches('globalpriority50', $this->prioritySnapshot([['cy-consumer-global-priority-50gb-data-block', 1, 50_000_000_000]],
            'cy-consumer-global-priority-terminal-access-fee', 'Ocean'));

        // 150 GB used to be held here as "not seen" — but Starlink's blocks
        // reach it one way only, 3 × 50 GB (2026-11-11), so it is that plan.
        $this->assertMatches('localpriority150', $this->prioritySnapshot([['cy-consumer-local-priority-50gb-data-block', 3, 50_000_000_000]]),
            'a size only one combination reaches');
        // Still nothing is inferred where a total names two configurations
        // (1 TB as 20 × 50 GB remains unapproved), a missing tier has no plan, and
        // Standby is no plan.
        foreach ([
            $this->prioritySnapshot([['cy-consumer-local-priority-50gb-data-block', 20, 50_000_000_000]]),
            $this->prioritySnapshot([['cy-consumer-local-priority-50gb-data-block', 1, 53_687_091_200]]),
            $this->prioritySnapshot([['cy-consumer-local-priority-50gb-data-block', 1, 50_000_000_000]], self::LOCAL_BASE, 'Ocean'),
            $this->roamSnapshot('us-consumer-subscription-mini-roam-300'),
            $this->roamSnapshot('cy-consumer-subscription-standby-mode-0526'),
        ] as $unseen) {
            $this->assertSame('unmatched', $this->resolve($unseen)['state']);
        }
    }

    public function test_a_second_run_is_a_no_op_and_never_duplicates_a_signature(): void
    {
        $this->provisioning()->run($this->reviewer, true, $this->provisioning()->run()['digest']);
        $again = $this->provisioning()->run();

        $this->assertSame([Provisioning::EXISTING_SAME => count(Manifest::entries())], $again['counts']);
        $this->assertSame(0, $this->provisioning()->run($this->reviewer, true, $again['digest'])['written']);
        $this->assertSame(count(Manifest::entries()), ProviderFixedPlanReadMap::query()->count());
    }

    public function test_apply_refuses_without_review_a_changed_review_or_an_unauthorised_reviewer(): void
    {
        $digest = $this->provisioning()->run()['digest'];
        foreach ([[null, $digest], [$this->reviewer, null]] as [$reviewer, $expected]) {
            $this->assertRefused('read_map_review_required', fn () => $this->provisioning()->run($reviewer, true, $expected));
        }
        $this->assertRefused('read_map_reviewer_not_authorized', fn () => $this->provisioning()->run(User::factory()->create(), true, $digest));

        // A price version that moves after the review changes what would be
        // bound, so the reviewed digest no longer applies.
        $this->prices['localpriority50']->forceFill(['effective_to' => now()])->saveQuietly();
        CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->prices['localpriority50']->commercial_plan_id,
            'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 7000, 'supplier_price_minor' => 5000,
            'billing_cycle' => 'monthly', 'effective_from' => now()]);
        $this->assertRefused('read_map_review_changed', fn () => $this->provisioning()->run($this->reviewer, true, $digest));
        $this->assertSame(0, ProviderFixedPlanReadMap::query()->count());

        // Control: the same reviewer with a fresh review applies.
        $this->assertSame(count(Manifest::entries()), $this->provisioning()->run($this->reviewer, true, $this->provisioning()->run()['digest'])['written']);
    }

    public function test_a_price_revision_holds_the_rows_until_a_new_review_re_points_them(): void
    {
        $this->provisioning()->run($this->reviewer, true, $this->provisioning()->run()['digest']);
        $old = $this->prices['legacy-unlimited'];
        $map = ProviderFixedPlanReadMap::query()->where('base_product_id', 'ar-consumer-subscription-rv')->sole();
        $validFrom = $map->valid_from;

        // The owner revises the price: the old version closes, a new one opens.
        $old->forceFill(['effective_to' => now()])->saveQuietly();
        $new = CommercialPlanPrice::query()->create(['commercial_plan_id' => $old->commercial_plan_id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 14000, 'billing_cycle' => 'monthly', 'effective_from' => now()]);
        $this->travel(10)->seconds();
        $this->assertSame('held', $this->resolve($this->roamSnapshot('ar-consumer-subscription-rv'))['state'], 'a closed version binds nothing');

        $review = $this->provisioning()->run();
        $row = collect($review['rows'])->firstWhere('signature.base_product_id', 'ar-consumer-subscription-rv');
        $this->assertSame([Provisioning::EXISTING_PRICE_SUPERSEDED, $old->id, $new->id], [$row['state'], $row['existing_price_id'], $row['price_id']]);
        $this->assertSame(30, $review['counts'][Provisioning::EXISTING_PRICE_SUPERSEDED], 'every Unlimited signature, and only those');

        $applied = $this->provisioning()->run($this->reviewer, true, $review['digest']);
        $this->assertSame(30, $applied['written']);
        $this->assertSame(1, ProviderFixedPlanReadMap::query()->where('base_product_id', 'ar-consumer-subscription-rv')->count(), 're-pointed, never doubled');
        $map->refresh();
        $this->assertSame([$new->id, true], [$map->commercial_plan_price_id, $map->valid_from->equalTo($validFrom)]);
        $audit = AuditEvent::query()->where('action', Provisioning::ACTION)->where('target_id', (string) $map->id)->latest('id')->first();
        $this->assertSame([$old->id, $new->id], [$audit->metadata['previous_price_id'], $audit->metadata['price_id']]);
        $this->assertSame($new->id, $this->resolve($this->roamSnapshot('ar-consumer-subscription-rv'))['price_id']);
        $this->assertSame(0, $this->provisioning()->run()['counts'][Provisioning::EXISTING_PRICE_SUPERSEDED] ?? 0);
    }

    public function test_a_version_already_scheduled_to_close_is_named_in_the_review(): void
    {
        $this->prices['localpriority500']->forceFill(['effective_to' => now()->addWeek()])->saveQuietly();

        $row = collect($this->provisioning()->run()['rows'])->firstWhere('plan_key', 'localpriority500');
        $this->assertSame(Provisioning::READY, $row['state']);
        $this->assertSame(now()->addWeek()->toISOString(), $row['price_effective_to']);
        $this->assertNull(collect($this->provisioning()->run()['rows'])->firstWhere('plan_key', 'localpriority50')['price_effective_to']);
    }

    public function test_a_row_it_cannot_resolve_is_reported_and_left_out_while_the_rest_apply(): void
    {
        CommercialPlan::query()->where('key', 'globalpriority50')->update(['key' => 'renamed']);
        CommercialPlan::query()->where('key', 'localpriority100')->update(['data_allowance_gb' => 150]);
        CommercialPlan::query()->where('key', 'localpriority500')->update(['status' => 'draft']);
        // No current version (closed, the next not yet effective): the
        // provisioning binds no price it would have to pick or guess.
        $this->prices['localpriority50']->forceFill(['effective_to' => now()->subMinute()])->saveQuietly();
        CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->prices['localpriority50']->commercial_plan_id,
            'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 6600, 'billing_cycle' => 'monthly',
            'effective_from' => now()->addDay()]);

        $result = $this->provisioning()->run();
        $states = collect($result['rows'])->mapWithKeys(fn (array $row): array => [$row['plan_key'] => $row['state']]);
        $this->assertSame(Provisioning::PLAN_MISSING, $states['globalpriority50']);
        $this->assertSame(Provisioning::PLAN_SHAPE_MISMATCH, $states['localpriority100']);
        $this->assertSame(Provisioning::PLAN_NOT_ACTIVE, $states['localpriority500']);
        $this->assertSame(Provisioning::PRICE_UNRESOLVED, $states['localpriority50']);
        $this->assertSame(Provisioning::READY, $states['legacy-unlimited']);

        $applied = $this->provisioning()->run($this->reviewer, true, $result['digest']);
        $this->assertSame(count(Manifest::entries()) - 4, $applied['written']);
        // None of the four refused; the forced sizes beside them still apply.
        $local = ProviderFixedPlanReadMap::query()->where('base_product_id', self::LOCAL_BASE)->get();
        $this->assertNotContains($this->prices['localpriority50']->commercial_plan_id, $local->pluck('commercial_plan_id'));
        $this->assertNotContains($this->prices['localpriority100']->commercial_plan_id, $local->pluck('commercial_plan_id'));
        $this->assertNotContains($this->prices['localpriority500']->commercial_plan_id, $local->pluck('commercial_plan_id'));
        $this->assertContains($this->prices['localpriority150']->commercial_plan_id, $local->pluck('commercial_plan_id'));
    }

    public function test_an_existing_row_for_a_signature_is_never_overwritten_or_doubled(): void
    {
        $other = CommercialPlan::forceCreate(['key' => 'someone-else', 'name_ar' => 'x', 'data_allowance_gb' => 50,
            'is_unlimited' => false, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $otherPrice = CommercialPlanPrice::query()->create(['commercial_plan_id' => $other->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 1, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
        $conflict = $this->existingMap('ar-consumer-subscription-rv', $other->id, $otherPrice->id, true);
        $disabled = $this->existingMap('cy-consumer-subscription-roam-100', $this->prices['legacy-100gb']->commercial_plan_id, $this->prices['legacy-100gb']->id, false);
        // Enabled, but its review is dated in the future: the resolver holds it,
        // so provisioning must not call it provisioned either.
        $future = $this->existingMap('de-consumer-subscription-roam-100-0526', $this->prices['legacy-100gb']->commercial_plan_id, $this->prices['legacy-100gb']->id, true);
        $future->forceFill(['reviewed_at' => now()->addDay()])->save();

        $result = $this->provisioning()->run();
        $byProduct = collect($result['rows'])->keyBy(fn (array $row): string => $row['signature']['base_product_id']);
        $this->assertSame(Provisioning::EXISTING_CONFLICT, $byProduct['ar-consumer-subscription-rv']['state']);
        $this->assertSame([$conflict->id], $byProduct['ar-consumer-subscription-rv']['existing_map_ids']);
        $this->assertSame(Provisioning::EXISTING_INACTIVE, $byProduct['cy-consumer-subscription-roam-100']['state'], 'a switched-off row is not "provisioned"');
        $this->assertSame(Provisioning::EXISTING_INACTIVE, $byProduct['de-consumer-subscription-roam-100-0526']['state']);
        $this->assertSame('mapping_not_active', $this->resolve($this->roamSnapshot('de-consumer-subscription-roam-100-0526'))['reason']);

        $this->provisioning()->run($this->reviewer, true, $result['digest']);
        $this->assertSame(1, ProviderFixedPlanReadMap::query()->where('base_product_id', 'ar-consumer-subscription-rv')->count());
        $this->assertSame($other->id, $conflict->fresh()->commercial_plan_id);
        $this->assertFalse($disabled->fresh()->enabled, 'a disabled row is never re-enabled by provisioning');
        $this->assertSame(1, ProviderFixedPlanReadMap::query()->where('base_product_id', 'cy-consumer-subscription-roam-100')->count());
    }

    public function test_a_lost_audit_row_rolls_the_whole_run_back(): void
    {
        $digest = $this->provisioning()->run()['digest'];
        $this->app->instance(AuditLogger::class, new class extends AuditLogger
        {
            public function __construct() {}

            public function record(string $module, string $action, string $result, ?User $actor = null, ?string $targetType = null, ?string $targetId = null, array $metadata = []): void {}
        });

        $this->assertRefused('read_map_audit_failed', fn () => $this->provisioning()->run($this->reviewer, true, $digest));
        $this->assertSame(0, ProviderFixedPlanReadMap::query()->count());
    }

    public function test_the_command_dry_runs_by_default_and_applies_only_a_reviewed_digest(): void
    {
        $this->artisan('accounts:provision-fixed-plan-read-maps')->expectsOutputToContain('Dry run: nothing was written.')
            // What is left for a person is said, by plan, every run.
            ->expectsOutputToContain('For review, not provisioned: localpriority1tb (1000 GB, other_configuration_unseen)')
            ->assertSuccessful();
        $this->assertSame(0, ProviderFixedPlanReadMap::query()->count());
        $this->artisan('accounts:provision-fixed-plan-read-maps', ['--apply' => true, '--reviewer' => $this->reviewer->id])->assertFailed();
        $this->artisan('accounts:provision-fixed-plan-read-maps', ['--apply' => true, '--expected-digest' => 'x', '--reviewer' => 999999])->assertFailed();
        $this->assertSame(0, ProviderFixedPlanReadMap::query()->count());

        $digest = $this->provisioning()->run()['digest'];
        $this->artisan('accounts:provision-fixed-plan-read-maps', ['--apply' => true, '--expected-digest' => $digest, '--reviewer' => $this->reviewer->id])
            ->expectsOutputToContain('Provisioned '.count(Manifest::entries()).' signature(s).')->assertSuccessful();
    }

    private const LOCAL_BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private function provisioning(): Provisioning
    {
        return app(Provisioning::class);
    }

    private function assertMatches(string $planKey, array $payload, string $message = ''): void
    {
        $match = $this->resolve($payload);
        $this->assertSame('matched', $match['state'], $message ?: $planKey);
        $this->assertSame($this->prices[$planKey]->commercial_plan_id, $match['plan_id'], $message ?: $planKey);
        $this->assertSame($this->prices[$planKey]->id, $match['price_id']);
    }

    private function assertRefused(string $code, callable $run): void
    {
        try {
            $run();
            $this->fail('expected '.$code);
        } catch (RuntimeException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function resolve(array $payload): array
    {
        return app(ProviderFixedPlanResolver::class)->resolve(ProviderSnapshot::fromValidated($payload));
    }

    private function existingMap(string $product, int $planId, int $priceId, bool $enabled): ProviderFixedPlanReadMap
    {
        $map = new ProviderFixedPlanReadMap;
        $map->forceFill(['base_product_id' => $product, 'family' => 'subscription', 'recurring_blocks' => [],
            'commercial_plan_id' => $planId, 'commercial_plan_price_id' => $priceId, 'approved_currency' => 'USD',
            'enabled' => $enabled, 'reviewed_by_user_id' => $this->reviewer->id, 'reviewed_at' => now()->subDay(),
            'valid_from' => now()->subDay()])->save();

        return $map;
    }

    private function roamSnapshot(string $productId): array
    {
        return $this->payload($productId, null, false, null);
    }

    /**
     * A Priority read at the steady state: this cycle renews exactly the
     * reserved blocks, which is when a signature names the line's plan.
     *
     * @param  list<array{0:string,1:int,2:int}>  $blocks
     */
    private function prioritySnapshot(array $blocks, string $base = self::LOCAL_BASE, string $family = 'Land'): array
    {
        return $this->payload($base, 'DP-1', true, ['data_pool_id' => 'DP-1', 'base_product_id' => $base, 'data_product_type' => $family,
            'recurring' => array_map(fn (array $b): array => ['product_id' => $b[0], 'units' => $b[1], 'unit_bytes' => $b[2]], $blocks),
            'current_cycle' => array_values(array_map(fn (array $b): array => ['product_id' => $b[0], 'count' => $b[1], 'bytes' => $b[1] * $b[2], 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()],
                array_filter($blocks, fn (array $b): bool => $b[1] > 0)))]);
    }

    private function payload(string $productId, ?string $poolId, bool $fromPool, ?array $pool): array
    {
        return ['client_operation_id' => '11111111-1111-4111-8111-111111111111', 'extension_version' => '0.20.0',
            'observed_at' => now()->subSeconds(5)->toISOString(),
            'account' => ['provider_account_reference' => 'ACC-1'],
            'service_line' => ['service_line_id' => 'LINE', 'account_reference_id' => 'ACC-1', 'subscription' => [
                'active' => true, 'is_suspended' => false, 'is_paused' => false, 'product_id' => $productId,
                'subscription_reference_id' => 'SUB', 'data_pool_id' => $poolId, 'consume_from_pool' => $fromPool,
                'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'is_standby' => false, 'is_standby_pending' => false]],
            'data_pool' => $pool];
    }
}
