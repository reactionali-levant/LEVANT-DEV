<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Platform\Auth\Models\UserTwoFactor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * The plans page names how the provider SYNC recognises each plan (reviewed
 * read signatures) apart from the LEGACY write mapping. Until 2026-11-12 one
 * badge read only the legacy mapping, which cannot hold a Priority fixed plan,
 * so a plan the sync binds daily read «غير مربوطة بمنتج Starlink», and a plan
 * whose pinned price a new version closed — which the sync then holds — read
 * exactly like a healthy one.
 */
final class PlanSyncRecognitionApiTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    /** @var array<string, CommercialPlan> */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        foreach ([
            'legacy-unlimited' => [null, true, 13000], 'legacy-100gb' => [100, false, 6500],
            'localpriority50' => [50, false, 6500], 'localpriority100' => [100, false, 9000],
            'localpriority500' => [500, false, 18000], 'globalpriority50' => [50, false, 38000],
        ] as $key => [$gb, $unlimited, $sell]) {
            $this->plans[$key] = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb,
                'is_unlimited' => $unlimited, 'configuration_kind' => 'fixed', 'status' => 'active']);
            CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->plans[$key]->id,
                'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 100,
                'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth()]);
        }
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $provisioning->run($this->planManager(), true, $provisioning->run()['digest']);
    }

    public function test_a_priority_plan_the_sync_recognises_is_not_reported_as_unmapped(): void
    {
        $plan = $this->planOnPage('localpriority50');

        $this->assertSame([], $plan['mappings'], 'the legacy write mapping cannot hold a Priority fixed plan');
        $this->assertSame('not_applicable', $plan['sync_recognition']['legacy_write_mapping']);
        $this->assertGreaterThan(0, $plan['sync_recognition']['active_count']);
        $this->assertSame(0, $plan['sync_recognition']['needs_update_count']);
        $row = $plan['sync_recognition']['read_maps'][0];
        $this->assertSame('cy-consumer-local-priority-terminal-access-fee', $row['base_product_id']);
        $this->assertSame([['product_id' => 'cy-consumer-local-priority-50gb-data-block', 'units' => 1, 'unit_bytes' => 50_000_000_000]], $row['blocks']);
        $this->assertSame(6500, $row['price_sell_minor']);
        $this->assertSame('active', $row['state']);
    }

    public function test_a_new_price_version_marks_its_pinned_signatures_for_update_exactly_as_the_binding_holds_them(): void
    {
        $plan = $this->plans['localpriority50'];
        $this->travel(1)->minutes();
        app(PlanPricingService::class)->addPriceVersion($this->planManager(), $plan, ['currency' => 'USD', 'sell_price' => '70.00', 'supplier_price' => '1.00']);
        $this->travel(1)->minutes();

        $shown = $this->planOnPage('localpriority50')['sync_recognition'];
        $this->assertSame(0, $shown['active_count']);
        $this->assertSame(count($shown['read_maps']), $shown['needs_update_count']);
        $this->assertSame(['price_needs_update'], array_values(array_unique(array_column($shown['read_maps'], 'state'))));

        // The binding refuses the very same rows, for the very same reason.
        $map = ProviderFixedPlanReadMap::query()->findOrFail($shown['read_maps'][0]['id']);
        $held = app(ProviderFixedPlanResolver::class)->resolveSignature(['base_product_id' => $map->base_product_id,
            'family' => $map->family, 'recurring_blocks' => ProviderFixedPlanResolver::canonicalBlocks($map->recurring_blocks)], CarbonImmutable::now());
        $this->assertSame(['held', 'approved_price_invalid'], [$held['state'], $held['reason']]);

        // Control: another plan, untouched, still binds.
        $this->assertSame('active', $this->planOnPage('localpriority100')['sync_recognition']['read_maps'][0]['state']);
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_a_disabled_signature_is_shown_inactive_not_active(): void
    {
        ProviderFixedPlanReadMap::query()->where('commercial_plan_id', $this->plans['localpriority500']->id)->update(['enabled' => false]);

        $shown = $this->planOnPage('localpriority500')['sync_recognition'];
        $this->assertSame(0, $shown['active_count']);
        $this->assertSame(0, $shown['needs_update_count']);
        $this->assertSame(['inactive'], array_values(array_unique(array_column($shown['read_maps'], 'state'))));
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_a_disabled_duplicate_makes_the_signature_ambiguous_exactly_as_the_binding_reads_it(): void
    {
        $original = $this->firstRow('localpriority50');
        $this->assertSame('active', $original['state'], 'precondition: a unique signature binds');
        $copy = ProviderFixedPlanReadMap::query()->findOrFail($original['id'])->replicate();
        $copy->enabled = false;
        $copy->save();

        $shown = $this->planOnPage('localpriority50')['sync_recognition'];
        $rows = collect($shown['read_maps'])->keyBy('id');
        // The resolver counts the disabled copy before it asks whether a row
        // is usable, so BOTH rows are ambiguous — not one active, one inactive.
        $this->assertSame('duplicate_signature', $rows[$original['id']]['state']);
        $this->assertSame('duplicate_signature', $rows[$copy->id]['state']);
        $this->assertSame([$copy->id], $rows[$original['id']]['duplicate_of']);
        $this->assertSame([$original['id']], $rows[$copy->id]['duplicate_of']);
        $this->assertSame(0, $shown['active_count']);
        $this->assertSame(2, $shown['duplicate_count']);
        $this->assertSame(['ambiguous', 'duplicate_signature'], $this->bindingVerdict($original['id']));
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_a_duplicate_on_another_plan_is_shown_on_both_plans_and_in_a_single_plan_answer(): void
    {
        $original = $this->firstRow('localpriority50');
        $other = $this->plans['localpriority100'];
        $copy = ProviderFixedPlanReadMap::query()->findOrFail($original['id'])->replicate();
        $copy->commercial_plan_id = $other->id;
        $copy->commercial_plan_price_id = $other->prices()->value('id');
        $copy->save();

        // Alone on its plan the copy would bind: enabled, reviewed, a current
        // price of ITS plan. Only the duplicate stops it.
        $this->assertSame(['duplicate_signature'], $this->statesOf('localpriority50', $original['id']));
        $this->assertSame(['duplicate_signature'], $this->statesOf('localpriority100', $copy->id));
        $this->assertSame([$copy->id], collect($this->planOnPage('localpriority50')['sync_recognition']['read_maps'])->firstWhere('id', $original['id'])['duplicate_of']);

        // forPlan() loads one plan's rows; the duplicate lives on another plan.
        $answer = $this->patchJson("/api/accounts/commercial-plans/{$this->plans['localpriority50']->id}", ['name_ar' => 'Local Priority 50'])->assertOk();
        $row = collect($answer->json('plan.sync_recognition.read_maps'))->firstWhere('id', $original['id']);
        $this->assertSame('duplicate_signature', $row['state']);
        $this->assertSame(['ambiguous', 'duplicate_signature'], $this->bindingVerdict($copy->id));
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_every_unique_provisioned_signature_is_active_and_agrees_with_the_binding(): void
    {
        foreach (array_keys($this->plans) as $key) {
            $shown = $this->planOnPage($key)['sync_recognition'];
            $this->assertNotEmpty($shown['read_maps'], "{$key} has signatures");
            $this->assertSame(['active'], array_values(array_unique(array_column($shown['read_maps'], 'state'))), $key);
            $this->assertSame(0, $shown['duplicate_count'], $key);
            $this->assertSame([[]], array_values(array_unique(array_column($shown['read_maps'], 'duplicate_of'), SORT_REGULAR)), $key);
        }
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_stored_blocks_the_binding_cannot_read_are_never_shown_as_recognised(): void
    {
        $row = $this->firstRow('localpriority100');
        ProviderFixedPlanReadMap::query()->whereKey($row['id'])->update(['recurring_blocks' => json_encode([['product_id' => 'x', 'units' => -1]])]);

        $shown = collect($this->planOnPage('localpriority100')['sync_recognition']['read_maps'])->firstWhere('id', $row['id']);
        $this->assertSame('signature_unreadable', $shown['state']);
        $this->assertSame([], $shown['blocks']);
        $this->assertPageAgreesWithTheBinding();
    }

    public function test_the_legacy_write_mapping_is_reported_as_its_own_fact(): void
    {
        $unlimited = $this->planOnPage('legacy-unlimited')['sync_recognition'];
        $this->assertGreaterThan(0, $unlimited['active_count']);
        $this->assertSame('absent', $unlimited['legacy_write_mapping'], 'a subscription plan could hold one, so its absence is said plainly');

        $product = $this->classifiedProduct('cy-consumer-subscription-mini-mobile-regional-increased-0526');
        CommercialPlanProductMap::create(['commercial_plan_id' => $this->plans['legacy-unlimited']->id, 'provider_product_id' => $product->id,
            'region_code' => 'CY', 'direction' => CommercialPlanProductMap::DIRECTION_BOTH]);
        $this->assertSame('present', $this->planOnPage('legacy-unlimited')['sync_recognition']['legacy_write_mapping']);

        $bare = CommercialPlan::forceCreate(['key' => 'no-signature', 'name_ar' => 'بلا توقيع', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $none = $this->planOnPage($bare->key)['sync_recognition'];
        $this->assertSame([], $none['read_maps']);
        $this->assertSame(0, $none['active_count']);
        $this->assertSame('absent', $none['legacy_write_mapping'], 'nothing is guessed from a name');
    }

    public function test_a_write_answer_carries_the_same_recognition_as_the_page(): void
    {
        $plan = $this->plans['localpriority100'];
        $page = $this->planOnPage('localpriority100')['sync_recognition'];

        $answer = $this->patchJson("/api/accounts/commercial-plans/{$plan->id}", ['name_ar' => 'Local Priority 100'])->assertOk();

        $this->assertSame($page, $answer->json('plan.sync_recognition'));
    }

    public function test_the_recognition_is_never_shown_to_someone_without_the_plans_permission(): void
    {
        $this->authenticate(User::factory()->create());

        $this->getJson('/api/accounts/commercial-plans')->assertForbidden()->assertJsonMissingPath('plans');
    }

    /**
     * Every row on the page says what the binding would do with a line read
     * on that row's own signature: the page and the resolver cannot disagree.
     */
    private function assertPageAgreesWithTheBinding(): void
    {
        $expected = [
            'active' => ['matched', 'exact_reviewed_signature'], 'duplicate_signature' => ['ambiguous', 'duplicate_signature'],
            'inactive' => ['held', 'mapping_not_active'], 'price_needs_update' => ['held', 'approved_price_invalid'],
            'target_not_bindable' => ['held', 'target_not_active_fixed_plan'], 'signature_unreadable' => null,
        ];
        $plans = $this->authenticate($this->planManager())->getJson('/api/accounts/commercial-plans')->assertOk()->json('plans');
        $checked = 0;
        foreach ($plans as $plan) {
            foreach ($plan['sync_recognition']['read_maps'] as $row) {
                $this->assertSame($expected[$row['state']], $this->bindingVerdict($row['id']), "row {$row['id']} on {$plan['key']}");
                if ($row['state'] === 'active') {
                    $this->assertSame($row['id'], $this->bindingResult($row['id'])['mapping_id'], 'the binding picks this very row');
                }
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    /** @return array{0: string, 1: string}|null null when the row's blocks form no signature a read could carry */
    private function bindingVerdict(int $mapId): ?array
    {
        $result = $this->bindingResult($mapId);

        return $result === null ? null : [$result['state'], $result['reason']];
    }

    /** @return array<string, mixed>|null */
    private function bindingResult(int $mapId): ?array
    {
        $map = ProviderFixedPlanReadMap::query()->findOrFail($mapId);
        $blocks = ProviderFixedPlanResolver::canonicalBlocks($map->recurring_blocks);

        return $blocks === null ? null : app(ProviderFixedPlanResolver::class)->resolveSignature(
            ['base_product_id' => $map->base_product_id, 'family' => $map->family, 'recurring_blocks' => $blocks], CarbonImmutable::now());
    }

    /** @return array<string, mixed> */
    private function firstRow(string $key): array
    {
        return $this->planOnPage($key)['sync_recognition']['read_maps'][0];
    }

    /** @return list<string> */
    private function statesOf(string $key, int $mapId): array
    {
        return array_column(array_filter($this->planOnPage($key)['sync_recognition']['read_maps'], fn (array $row): bool => $row['id'] === $mapId), 'state');
    }

    /** @return array<string, mixed> */
    private function planOnPage(string $key): array
    {
        $plans = $this->authenticate($this->planManager())->getJson('/api/accounts/commercial-plans')->assertOk()->json('plans');
        foreach ($plans as $plan) {
            if ($plan['key'] === $key) {
                return $plan;
            }
        }
        $this->fail("plan {$key} not on the page");
    }

    private function authenticate(User $user): self
    {
        if (! UserTwoFactor::query()->where('user_id', $user->id)->exists()) {
            $factor = new UserTwoFactor;
            $factor->user_id = $user->id;
            $factor->secret = 'test-secret';
            $factor->confirmed_at = now();
            $factor->save();
        }
        $this->actingAs($user)->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost']);

        return $this;
    }
}
