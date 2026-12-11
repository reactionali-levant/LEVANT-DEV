<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\Accounts\Services\ProviderSync\ProviderConvergence;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkHelper\Http\Requests\SyncProviderSnapshotRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

final class ProviderFixedPlanSyncIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private User $actor;

    private StarlinkAccount $target;

    private CommercialPlan $fixed;

    private CommercialPlanPrice $price;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['accounts.dynamic_plans_enabled' => false, 'accounts.provider_fixed_plan_sync_mode' => 'live']);
        Http::preventStrayRequests();
        $this->bindFakeSyncAccess();
        $this->actor = User::factory()->admin()->create();
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT,
            'acc_number' => self::ACC, 'service_status' => 'فعال', 'financial_value_amount' => '777.00',
            'account_name' => 'CUSTOMER NAME', 'package' => '100gb', 'updated_at' => now()->subMinute(),
        ]);
        $this->fixed = new CommercialPlan;
        $this->fixed->forceFill(['key' => 'reviewed-fixed-test', 'name_ar' => 'محلي ثابت', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $this->price = CommercialPlanPrice::query()->create([
            'commercial_plan_id' => $this->fixed->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 18000, 'effective_from' => now()->subDay(),
        ]);
        $map = new ProviderFixedPlanReadMap;
        $map->forceFill([
            'base_product_id' => self::UNLIMITED, 'family' => 'subscription', 'recurring_blocks' => [],
            'commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id,
            'approved_currency' => 'USD', 'enabled' => true, 'reviewed_by_user_id' => $this->actor->id,
            'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay(),
        ])->save();
    }

    public function test_real_sync_applies_atomic_pair_without_raw_money_and_replays_once(): void
    {
        $snapshot = $this->freshSnapshot();
        $this->assertTrue(Validator::make($this->payloadForFixed(), SyncProviderSnapshotRequest::evidenceRules())->passes());
        $result = $this->sync($this->actor, $snapshot);
        $this->assertTrue($result->applied);
        $this->assertSame('applied', $result->fixedPlanBinding['state']);
        $this->assertSame($this->fixed->id, $this->target->fresh()->commercial_plan_id);
        $this->assertSame($this->price->id, $this->target->fresh()->commercial_plan_price_id);
        $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount);
        $this->assertSame('100gb', $this->target->fresh()->package);
        $this->assertNotContains('financial_value_amount', array_column($result->changes, 'field'));
        $this->assertNotNull(AccountProviderPlanReading::query()->find($this->target->id), 'read evidence works without the dynamic offer flag');
        $this->assertNotNull(AccountProviderDataPoolReading::query()->find($this->target->id));
        $replay = $this->sync($this->actor, $snapshot);
        $this->assertTrue($replay->replayed);
        $this->assertSame($result->fixedPlanBinding, $replay->fixedPlanBinding);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count());
        $this->assertEqualsCanonicalizing(['state', 'reason', 'applied'], array_keys($result->toArray()['fixed_plan_binding']));
    }

    public function test_shadow_proposes_without_binding_and_live_provider_mode_cannot_override_fixed_shadow(): void
    {
        foreach ([['live', 'shadow'], ['shadow', 'live']] as [$provider, $fixed]) {
            config(['accounts.provider_fixed_plan_sync_mode' => $fixed]);
            // Any basic sync writes from an earlier iteration must not masquerade as a manual edit.
            DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()->subMinute()]);
            $result = $this->sync($this->actor, $this->freshSnapshot(), $provider);
            $this->assertSame('shadow', $result->fixedPlanBinding['state']);
            $this->assertFalse($result->fixedPlanBinding['applied']);
            $this->assertNull($this->target->fresh()->commercial_plan_id);
            $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount);
        }
    }

    public function test_unknown_manual_edit_and_inventory_do_not_bind(): void
    {
        $unknown = $this->payloadForFixed();
        $unknown['service_line']['subscription']['product_id'] = 'cy-unreviewed-subscription';
        $this->assertSame('unmatched', $this->sync($this->actor, ProviderSnapshot::fromValidated($unknown))->fixedPlanBinding['state']);
        $this->assertNull($this->target->fresh()->commercial_plan_id);

        DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()]);
        $this->assertSame('account_changed_after_observation', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
        DB::table('starlink_accounts')->where('id', $this->target->id)->update(['service_status' => 'جاهز للتفعيل', 'updated_at' => now()->subMinute()]);
        $this->assertSame('activation_or_inventory_owned', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
        $this->assertNull($this->target->fresh()->commercial_plan_id);
        $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount);
    }

    public function test_identity_mismatch_refuses_whole_sync_before_commercial_binding(): void
    {
        $other = $this->payloadForFixed();
        $other['service_line']['terminal'] = ['dish_serial_number' => '4PBA000000000ZZ', 'kit_number' => 'KIT00000000ZZZZ', 'user_terminal_id' => 'ffffffff-ffffffff-ffffffff'];
        $result = $this->sync($this->actor, ProviderSnapshot::fromValidated($other));
        $this->assertFalse($result->applied);
        $this->assertNull($result->fixedPlanBinding);
        $this->assertNull($this->target->fresh()->commercial_plan_id);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count());
    }

    public function test_fixed_comparison_uses_reviewed_identity_not_legacy_amount(): void
    {
        $this->target->forceFill(['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id])->saveQuietly();
        $before = $this->target->fresh()->getAttributes();
        $snapshot = $this->freshSnapshot();
        $display = app(ProviderFixedPlanComparison::class)->describe($this->target, $snapshot);
        $this->assertSame('same', $display['comparison']);
        $this->assertArrayNotHasKey('price_id', $display);
        $result = app(ProviderConvergence::class)->evaluate($snapshot, $this->target, now()->toImmutable());
        $this->assertSame('same', $result->fields['commercial_plan_id']['state']);
        $this->assertArrayNotHasKey('financial_value_amount', $result->fields);
        $this->assertSame($before, $this->target->fresh()->getAttributes());
        // The linked commercial plan serializes under its OWN key, never 'plan'
        // (which belongs to the legacy money comparison): in live mode the money
        // field is dropped, so 'plan' is absent and the commercial id is here.
        $serialized = $result->toArray(false)['fields'];
        $this->assertSame((string) $this->fixed->id, $serialized['commercial_plan']['provider']);
        $this->assertArrayNotHasKey('plan', $serialized);
    }

    public function test_off_mode_leaves_a_price_linked_accounts_legacy_amount_and_the_panel_agrees(): void
    {
        // The boundary moved (M2903). It used to be "off writes the money for
        // every account, so the panel must show it": a live sync in off mode
        // rewrote a LINKED account's financial_value_amount from the reading
        // (130 for Unlimited) while its commercial plan stayed Roam 100 GB —
        // money and plan diverged, and the invoice, which bills a price-linked
        // account from its price version, ignored the new number anyway. Now a
        // price-linked account keeps its amount in every mode, and the panel
        // hides the field on that same gate, so it never offers a repair the
        // sync no longer makes.
        config(['accounts.provider_fixed_plan_sync_mode' => 'off']);
        $this->target->forceFill(['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id])->saveQuietly();
        $this->assertTrue(ProviderFixedPlanComparison::isLegacyAmountPreserved($this->target->fresh()));

        $offPanel = app(ProviderConvergence::class)->evaluate($this->freshSnapshot(), $this->target->fresh(), now()->toImmutable());
        $this->assertArrayNotHasKey('financial_value_amount', $offPanel->fields, 'a price-linked account offers no money repair');
        $this->assertArrayHasKey('commercial_plan_id', $offPanel->fields, 'it still carries its commercial comparison');
        $this->assertArrayNotHasKey('plan', $offPanel->toArray(false)['fields']);

        $result = $this->sync($this->actor, $this->freshSnapshot());
        $this->assertTrue($result->toArray()['success']);
        $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount, 'the reading\'s 130 must not replace the linked account\'s amount');
        $this->assertNotContains('financial_value_amount', array_column($result->changes, 'field'));
        $this->assertSame($this->price->id, $this->target->fresh()->commercial_plan_price_id, 'off mode binds nothing');
        $this->assertSame('disabled', $result->fixedPlanBinding['state']);

        // Control: a plan id with NO price is not what the invoice bills from,
        // so the sync still keeps that account's amount current, and the
        // panel's money comparison — on its own `plan` key beside
        // `commercial_plan`, never collapsed into it — still shows it.
        $this->target->forceFill(['commercial_plan_price_id' => null, 'financial_value_amount' => '777.00'])->saveQuietly();
        $this->assertFalse(ProviderFixedPlanComparison::isLegacyAmountPreserved($this->target->fresh()));
        $planOnlyPanel = app(ProviderConvergence::class)->evaluate($this->freshSnapshot(), $this->target->fresh(), now()->toImmutable());
        $serialized = $planOnlyPanel->toArray(false)['fields'];
        $this->assertArrayHasKey('plan', $serialized, 'the legacy money comparison keeps the plan key');
        $this->assertArrayHasKey('commercial_plan', $serialized, 'the commercial comparison has its own key');
        $this->assertSame((string) $this->fixed->id, $serialized['commercial_plan']['provider']);
        $this->assertNotSame((string) $this->fixed->id, $serialized['plan']['provider'], 'the commercial id must not overwrite the money field');
        $this->assertSame('different', $planOnlyPanel->fields['financial_value_amount']['state']);
        $this->sync($this->actor, $this->freshSnapshot());
        $this->assertSame('130.00', (string) $this->target->fresh()->financial_value_amount);

        // Control: an account with no plan at all is billed from its amount,
        // and the sync writes the reading's value exactly as before.
        $this->target->forceFill(['commercial_plan_id' => null, 'financial_value_amount' => '65.00'])->saveQuietly();
        $unlinked = $this->sync($this->actor, $this->freshSnapshot());
        $this->assertSame('130.00', (string) $this->target->fresh()->financial_value_amount);
        $this->assertContains('financial_value_amount', array_column($unlinked->changes, 'field'));

        // Armed, every account keeps its amount — linked or not.
        config(['accounts.provider_fixed_plan_sync_mode' => 'live']);
        $this->target->forceFill(['financial_value_amount' => '65.00'])->saveQuietly();
        $this->assertTrue(ProviderFixedPlanComparison::isLegacyAmountPreserved($this->target->fresh()));
        $armedPanel = app(ProviderConvergence::class)->evaluate($this->freshSnapshot(), $this->target->fresh(), now()->toImmutable());
        $this->assertArrayNotHasKey('financial_value_amount', $armedPanel->fields);
    }

    public function test_a_quote_link_preserves_the_legacy_amount_like_a_price_link(): void
    {
        // A data-block account is billed from its frozen quote; the gate reads
        // the column, so an unsaved row is enough to pin both price links.
        config(['accounts.provider_fixed_plan_sync_mode' => 'off']);
        $quoted = (new StarlinkAccount)->forceFill(['commercial_plan_id' => 1, 'commercial_price_quote_id' => 9]);
        $priced = (new StarlinkAccount)->forceFill(['commercial_plan_id' => 1, 'commercial_plan_price_id' => 9]);
        $planOnly = (new StarlinkAccount)->forceFill(['commercial_plan_id' => 1]);
        $this->assertTrue(ProviderFixedPlanComparison::isLegacyAmountPreserved($quoted));
        $this->assertTrue(ProviderFixedPlanComparison::isLegacyAmountPreserved($priced));
        $this->assertFalse(ProviderFixedPlanComparison::isLegacyAmountPreserved($planOnly));
        $this->assertFalse(ProviderFixedPlanComparison::isLegacyAmountPreserved(new StarlinkAccount));
        config(['accounts.provider_fixed_plan_sync_mode' => 'shadow']);
        $this->assertTrue(ProviderFixedPlanComparison::isLegacyAmountPreserved(new StarlinkAccount));
    }

    public function test_missing_or_stale_mapping_never_rescues_from_stored_plan_and_off_preserves_legacy_response(): void
    {
        config(['accounts.provider_fixed_plan_sync_mode' => 'off']);
        $this->assertNull(app(ProviderFixedPlanComparison::class)->describe($this->target, $this->freshSnapshot()));
        $this->assertArrayNotHasKey('fixed_plan_binding', $this->sync($this->actor, $this->freshSnapshot())->toArray());
        $this->target->forceFill(['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id])->saveQuietly();
        $payload = $this->payloadForFixed();
        $payload['observed_at'] = now()->subMinutes(6)->toISOString();
        $display = app(ProviderFixedPlanComparison::class)->describe($this->target, ProviderSnapshot::fromValidated($payload));
        $this->assertSame('held', $display['state']);
        $this->assertSame('unknown', $display['comparison']);
        $this->assertNull($display['commercial_plan_id']);
    }

    public function test_refused_identity_and_equal_time_conflicts_stay_refused_on_new_operation_ids(): void
    {
        $reading = new AccountProviderPlanReading;
        $reading->forceFill([
            'starlink_account_id' => $this->target->id, 'product_id' => self::UNLIMITED,
            'service_line_id' => 'SL-OLD-80', 'subscription_reference_id' => 'SUB-1234',
            'observed_at' => now()->subMinute(),
        ])->save();
        foreach ([1, 2] as $attempt) {
            DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()->subMinute()]);
            $this->assertSame('provider_identity_switched', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
            $this->assertSame('SL-OLD-80', $reading->fresh()->service_line_id);
            $this->assertNull($this->target->fresh()->commercial_plan_id);
        }
        $reading->forceFill(['service_line_id' => 'SL-623000-80', 'product_id' => 'cy-other-product', 'observed_at' => now()->subSeconds(10)])->save();
        foreach ([1, 2] as $attempt) {
            DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()->subMinute()]);
            $this->assertSame('equal_time_conflicting_read', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
            $this->assertSame('cy-other-product', $reading->fresh()->product_id);
            $this->assertNull($this->target->fresh()->commercial_plan_id);
        }
    }

    public function test_first_inventory_read_holds_and_only_a_new_fresh_observation_can_bind(): void
    {
        DB::table('starlink_accounts')->where('id', $this->target->id)->update(['service_status' => 'جاهز للتفعيل', 'updated_at' => now()->subMinute()]);
        $oldSnapshot = $this->freshSnapshot();
        $first = $this->sync($this->actor, $oldSnapshot);
        $this->assertSame('activation_or_inventory_owned', $first->fixedPlanBinding['reason']);
        $this->assertSame('فعال', $this->target->fresh()->service_status);
        $this->assertNull($this->target->fresh()->commercial_plan_id);
        $this->assertTrue($this->sync($this->actor, $oldSnapshot)->replayed);
        $this->travel(30)->seconds();
        // service_status is the current domain's authority, not retired allocation flags.
        $second = $this->sync($this->actor, $this->freshSnapshot());
        $this->assertSame('applied', $second->fixedPlanBinding['state']);
        $this->assertSame($this->fixed->id, $this->target->fresh()->commercial_plan_id);
    }

    public function test_nested_context_snapshot_from_another_account_is_not_compared(): void
    {
        $payload = $this->payloadForFixed();
        $payload['alias_evidence'] = $this->aliases('ahmadsyria1400@shamstar.site');
        $display = app(ProviderFixedPlanComparison::class)->describe($this->target, ProviderSnapshot::fromValidated($payload));
        $this->assertSame('snapshot_account_mismatch', $display['reason']);
        $this->assertSame('unknown', $display['comparison']);
        $this->assertNull($display['commercial_plan_id']);
    }

    public function test_an_earlier_manual_edit_refusal_cannot_mask_identity_conflict_preservation(): void
    {
        $reading = new AccountProviderPlanReading;
        $reading->forceFill([
            'starlink_account_id' => $this->target->id, 'product_id' => self::UNLIMITED,
            'service_line_id' => 'SL-OLD-80', 'subscription_reference_id' => 'SUB-1234',
            'observed_at' => now()->subMinute(),
        ])->save();
        DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()]);
        $this->assertSame('account_changed_after_observation', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
        $this->assertSame('SL-OLD-80', $reading->fresh()->service_line_id);
        $this->travel(30)->seconds();
        $this->assertSame('provider_identity_switched', $this->sync($this->actor, $this->freshSnapshot())->fixedPlanBinding['reason']);
        $this->assertNull($this->target->fresh()->commercial_plan_id);
    }

    public function test_explicit_zero_reservations_do_not_create_a_different_plan(): void
    {
        $resolver = app(ProviderFixedPlanResolver::class);
        $this->assertSame([
            ['product_id' => 'cy-block-50', 'units' => 1, 'unit_bytes' => 50000000000],
        ], $resolver::canonicalBlocks([
            ['product_id' => 'cy-block-500', 'units' => 0, 'unit_bytes' => 500000000000],
            ['product_id' => 'cy-block-50', 'units' => 1, 'unit_bytes' => 50000000000],
        ]));
        $this->assertNull($resolver::canonicalBlocks([['product_id' => 'cy-block-500', 'units' => null, 'unit_bytes' => 500000000000]]));
    }

    public function test_incomplete_evidence_alone_removes_the_overall_green_agreement(): void
    {
        $snapshot = $this->freshSnapshot();
        $fields = app(ProviderEvidenceInterpreter::class)->interpret($snapshot, now()->toImmutable())->fields;
        unset($fields['financial_value_amount']);
        $this->target->forceFill($fields + ['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id])->saveQuietly();
        $this->target->refresh();
        $convergence = app(ProviderConvergence::class);
        $this->assertSame('synced', $convergence->evaluate($snapshot, $this->target, now()->toImmutable())->state, 'positive control: every fact genuinely agrees');
        $payload = $this->payloadForFixed();
        unset($payload['data_pool']);
        $unknown = $convergence->evaluate(ProviderSnapshot::fromValidated($payload), $this->target, now()->toImmutable());
        $this->assertSame('unknown', $unknown->fields['commercial_plan_id']['state']);
        $this->assertSame('unknown', $unknown->state, 'unknown plan evidence alone must remove green');
    }

    public function test_exact_but_different_identity_is_review_not_a_promise_that_sync_can_repair(): void
    {
        $fields = app(ProviderEvidenceInterpreter::class)->interpret($this->freshSnapshot(), now()->toImmutable())->fields;
        unset($fields['financial_value_amount']);
        $this->target->forceFill($fields)->saveQuietly();
        $this->target->refresh();
        $display = app(ProviderFixedPlanComparison::class)->describe($this->target, $this->freshSnapshot());
        $this->assertSame('different', $display['comparison']);
        $this->assertSame('live', $display['mode']);
        $result = app(ProviderConvergence::class)->evaluate($this->freshSnapshot(), $this->target, now()->toImmutable());
        $this->assertSame('review', $result->fields['commercial_plan_id']['state']);
        $this->assertSame('review', $result->state);
    }

    public function test_off_mode_tells_a_linked_line_its_binding_is_disabled_so_sync_is_never_read_as_a_match(): void
    {
        // M2903: a LIVE sync run with the fixed-plan mode off still writes the
        // provider fields (the money among them) but never evaluates the
        // binding. The result must report the binding DISABLED for any LINKED
        // line, so the extension cannot read an unverified plan as a confirmed
        // match ("LEVANT محدّث بالفعل، لا حاجة لأي تغيير"). The gate is the
        // overlay's own `applicable` (a commercial_plan_id is present), not the
        // plan KIND — keying off kind would make off disagree with armed on
        // dynamic and dangling-plan lines.
        config(['accounts.provider_fixed_plan_sync_mode' => 'off']);
        $this->target->forceFill(['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id])->saveQuietly();
        $this->assertTrue(ProviderFixedPlanComparison::applicable($this->target->fresh()), 'a linked line is applicable while the mode is off');

        $result = $this->sync($this->actor, $this->freshSnapshot())->toArray();
        $this->assertTrue($result['success'], 'the binding state is additional, never a provider retry signal');
        $binding = $result['fixed_plan_binding'] ?? null;
        $this->assertIsArray($binding, 'a linked line must carry a binding state even while the mode is off');
        $this->assertSame('disabled', $binding['state']);
        $this->assertSame('fixed_plan_sync_disabled', $binding['reason']);
        $this->assertFalse($binding['applied']);

        // Control: a line with no LEVANT plan is not applicable, so the key stays
        // absent and a clean sync still reads as up to date — the emission tracks
        // the linked-line gate, not every sync.
        $this->target->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null])->saveQuietly();
        $this->assertFalse(ProviderFixedPlanComparison::applicable($this->target->fresh()), 'a line with no plan is not applicable');
        $this->assertArrayNotHasKey('fixed_plan_binding', $this->sync($this->actor, $this->freshSnapshot())->toArray());
    }

    public function test_verified_commercial_binding_removes_only_the_legacy_plan_unknown_warning(): void
    {
        ProviderFixedPlanReadMap::query()->update(['base_product_id' => 'reviewed-product-outside-legacy-pricing']);
        foreach (['applied', 'unchanged'] as $expectedState) {
            DB::table('starlink_accounts')->where('id', $this->target->id)->update(['updated_at' => now()->subMinute()]);
            $data = $this->payloadForFixed();
            $data['service_line']['subscription']['product_id'] = 'reviewed-product-outside-legacy-pricing';
            $data['service_line']['subscription']['product_description'] = 'Priority fixed plan';
            $data['billing'] = null;
            $snapshot = ProviderSnapshot::fromValidated($data);
            $facts = app(ProviderEvidenceInterpreter::class)->interpret($snapshot, now()->toImmutable());
            $this->assertContains(ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN, $facts->warnings);
            $result = $this->sync($this->actor, $snapshot);
            $this->assertSame($expectedState, $result->fixedPlanBinding['state']);
            $this->assertNotContains(ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN, $result->warnings);
            $this->assertContains(ProviderEvidenceInterpreter::WARN_BILLING_DAY_UNREADABLE, $result->warnings);
            $this->assertSame($this->fixed->id, $this->target->fresh()->commercial_plan_id);
            $this->assertSame($this->price->id, $this->target->fresh()->commercial_plan_price_id);
            $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount);
            $this->assertSame($result->warnings, $this->sync($this->actor, $snapshot)->warnings);
        }
    }

    public function test_unconfirmed_commercial_binding_keeps_the_legacy_plan_unknown_warning(): void
    {
        ProviderFixedPlanReadMap::query()->update(['base_product_id' => 'reviewed-product-outside-legacy-pricing']);
        foreach (['shadow', 'held', 'unmatched', 'unknown', 'disabled'] as $expectedState) {
            config(['accounts.provider_fixed_plan_sync_mode' => $expectedState === 'shadow' ? 'shadow' : ($expectedState === 'disabled' ? 'off' : 'live')]);
            $this->target->forceFill(['commercial_plan_id' => $this->fixed->id, 'commercial_plan_price_id' => $this->price->id, 'updated_at' => now()->subMinute()])->saveQuietly();
            $data = $this->payloadForFixed();
            $data['service_line']['subscription']['product_id'] = $expectedState === 'unmatched' ? 'unreviewed-product' : 'reviewed-product-outside-legacy-pricing';
            $data['service_line']['subscription']['product_description'] = 'Priority fixed plan';
            if ($expectedState === 'shadow') {
                $this->target->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null, 'updated_at' => now()->subMinute()])->saveQuietly();
            } elseif ($expectedState === 'held') {
                unset($data['service_line']['subscription']['subscription_reference_id']);
            } elseif ($expectedState === 'unknown') {
                unset($data['data_pool']);
            }
            $result = $this->sync($this->actor, ProviderSnapshot::fromValidated($data));
            $this->assertSame($expectedState, $result->fixedPlanBinding['state']);
            $this->assertContains(ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN, $result->warnings, $expectedState);
            $this->assertFalse($result->fixedPlanBinding['applied']);
            $this->assertSame('777.00', (string) $this->target->fresh()->financial_value_amount);
        }
    }

    private function freshSnapshot(): ProviderSnapshot
    {
        return ProviderSnapshot::fromValidated($this->payloadForFixed());
    }

    private function payloadForFixed(): array
    {
        $payload = $this->payload(['extension_version' => '0.20.0', 'observed_at' => now()->subSeconds(10)->toISOString(), 'data_pool' => null]);
        $payload['service_line']['subscription'] += [
            'subscription_reference_id' => 'SUB-1234', 'is_standby' => false, 'is_standby_pending' => false,
            'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'data_pool_id' => null, 'consume_from_pool' => false,
        ];

        return $payload;
    }
}
