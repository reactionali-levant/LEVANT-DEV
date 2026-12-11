<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBinding;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ProviderFixedPlanBindingTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private StarlinkAccount $account;

    private CommercialPlan $plan;

    private CommercialPlanPrice $price;

    private ProviderFixedPlanReadMap $map;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['accounts.provider_fixed_plan_sync_mode' => 'live']);
        $this->actor = User::factory()->create();
        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1820', 'service_status' => 'فعال', 'acc_number' => 'ACC-1']);
        $this->account->forceFill(['financial_value_amount' => '65.00', 'package' => '100gb', 'updated_at' => now()->subMinute()])->saveQuietly();
        $this->account->refresh();
        $this->plan = new CommercialPlan;
        $this->plan->forceFill(['key' => 'reviewed-local-500', 'name_ar' => 'محلي 500', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $this->price = CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 18000, 'effective_from' => now()->subDay()]);
        $this->map = new ProviderFixedPlanReadMap;
        $this->map->forceFill(['base_product_id' => 'BASE', 'family' => 'LocalPriority', 'recurring_blocks' => $this->blocks(),
            'commercial_plan_id' => $this->plan->id, 'commercial_plan_price_id' => $this->price->id, 'approved_currency' => 'USD',
            'enabled' => true, 'reviewed_by_user_id' => $this->actor->id, 'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay()])->save();
    }

    public function test_live_binds_only_commercial_fields_and_audits_provenance(): void
    {
        $before = $this->account->getAttributes();
        $result = $this->apply();
        $this->assertTrue($result['applied']);
        $this->account->refresh();
        $this->assertSame($this->plan->id, $this->account->commercial_plan_id);
        $this->assertSame($this->price->id, $this->account->commercial_plan_price_id);
        $this->assertNull($this->account->commercial_price_quote_id);
        foreach (['package', 'financial_value_amount', 'service_status', 'allocation_status'] as $field) {
            $this->assertSame($before[$field] ?? null, $this->account->getAttributes()[$field] ?? null);
        }
        $this->assertDatabaseHas('audit_events', ['action' => 'account.fixed_plan_bound_from_provider_read', 'result' => 'success']);
        $this->assertSame(1, CommercialPlanPrice::query()->count());
        // Recorded as plan history, effective from the bind; what it replaced
        // (no plan) is kept so a month before it is not billed on this plan.
        $periods = AccountCommercialPlanPeriod::query()->where('starlink_account_id', $this->account->id)->orderBy('id')->get();
        $this->assertSame([['prior_state', null], ['provider_sync', $this->price->id]], $periods->map(fn (AccountCommercialPlanPeriod $p): array => [$p->source, $p->commercial_plan_price_id])->all());
        $this->assertNotNull($periods[1]->source_reference, 'the sync operation is named');
    }

    public function test_a_plan_set_by_hand_that_starlink_does_not_read_is_bound_back_and_both_stay_in_history(): void
    {
        // The edit form moved LEVANT to another plan a minute before this read;
        // Starlink still reads the reviewed plan. What the edit form's warning
        // says happens: the next clean live read binds it back.
        $other = new CommercialPlan;
        $other->forceFill(['key' => 'set-by-hand', 'name_ar' => 'باقة يدوية', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $otherPrice = CommercialPlanPrice::query()->create(['commercial_plan_id' => $other->id, 'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 9000, 'effective_from' => now()->subDay()]);
        DB::transaction(function () use ($other, $otherPrice): void {
            $locked = StarlinkAccount::query()->whereKey($this->account->id)->lockForUpdate()->firstOrFail();
            $before = AccountCommercialPlanHistory::stateOf($locked);
            $locked->forceFill(['commercial_plan_id' => $other->id, 'commercial_plan_price_id' => $otherPrice->id])->saveQuietly();
            app(AccountCommercialPlanHistory::class)->record($locked, $before, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        });
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['updated_at' => now()->subMinute()]);

        $result = $this->apply();

        $this->assertTrue($result['applied']);
        $this->assertSame($this->price->id, $this->account->fresh()->commercial_plan_price_id);
        $this->assertSame([['prior_state', null], ['account_edit', $otherPrice->id], ['provider_sync', $this->price->id]],
            AccountCommercialPlanPeriod::query()->orderBy('id')->get()->map(fn (AccountCommercialPlanPeriod $p): array => [$p->source, $p->commercial_plan_price_id])->all());
    }

    public function test_off_invalid_and_shadow_modes_cannot_write(): void
    {
        foreach (['off', 'typo', 'shadow'] as $mode) {
            config(['accounts.provider_fixed_plan_sync_mode' => $mode]);
            $result = $this->apply();
            $this->assertFalse($result['applied']);
            $this->assertSame($mode === 'shadow' ? 'shadow' : 'disabled', $result['state']);
            $this->assertNull($this->account->fresh()->commercial_plan_id);
        }
        config(['accounts.provider_fixed_plan_sync_mode' => 'live']);
        $this->assertSame('shadow', $this->apply(mode: 'shadow')['state']);
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->count(), 'a sync that wrote no plan records no history');
    }

    public function test_same_plan_keeps_even_closed_frozen_price_and_later_retry_is_idempotent(): void
    {
        $this->price->forceFill(['effective_to' => now()->subHour()])->save();
        $new = CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->plan->id, 'currency' => 'USD', 'sell_price_minor' => 19000, 'effective_from' => now()->subHour()]);
        $this->map->forceFill(['commercial_plan_price_id' => $new->id])->save();
        $this->account->forceFill(['commercial_plan_id' => $this->plan->id, 'commercial_plan_price_id' => $this->price->id, 'updated_at' => now()->subMinute()])->saveQuietly();
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['updated_at' => now()->subMinute()]);
        $this->assertSame('existing_price_preserved', $this->apply()['reason']);
        $this->assertSame($this->price->id, $this->account->fresh()->commercial_plan_price_id);
        $this->assertSame('unchanged', $this->apply()['state']);
    }

    public function test_manual_edit_after_observation_and_same_timestamp_are_held(): void
    {
        foreach ([now()->subSeconds(5), now()->subSeconds(10)] as $time) {
            $this->account->forceFill(['updated_at' => $time])->saveQuietly();
            $this->assertSame('account_changed_after_observation', $this->apply()['reason']);
        }
    }

    public function test_lock_rechecks_inventory_and_manual_edit_races(): void
    {
        $original = $this->account->getAttributes();
        $this->account->forceFill(['service_status' => 'جاهز للتفعيل', 'updated_at' => now()->subMinute()])->saveQuietly();
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['updated_at' => now()->subMinute()]);
        $this->assertSame('account_changed', $this->apply(original: $original)['reason']);
        $this->assertSame('activation_or_inventory_owned', $this->apply()['reason']);
        $this->assertNull($this->account->fresh()->commercial_plan_id);
    }

    public function test_newer_and_equal_conflicting_read_and_identity_switch_are_held(): void
    {
        $reading = new AccountProviderPlanReading;
        $reading->forceFill(['starlink_account_id' => $this->account->id, 'product_id' => 'OTHER', 'service_line_id' => 'LINE', 'subscription_reference_id' => 'SUB', 'observed_at' => now()->subSeconds(9)])->save();
        $this->assertSame('newer_provider_read', $this->apply()['reason']);
        $reading->forceFill(['observed_at' => now()->subSeconds(10)])->save();
        $this->assertSame('equal_time_conflicting_read', $this->apply()['reason']);
        $reading->forceFill(['service_line_id' => 'OTHER', 'observed_at' => now()->subMinute()])->save();
        $this->assertSame('provider_identity_switched', $this->apply()['reason']);
    }

    public function test_equal_pool_time_with_different_recurring_bytes_is_held(): void
    {
        $reading = new AccountProviderDataPoolReading;
        $reading->forceFill(['starlink_account_id' => $this->account->id, 'service_line_id' => 'LINE', 'subscription_reference_id' => 'SUB',
            'data_pool_id' => 'POOL', 'base_product_id' => 'BASE', 'data_product_type' => 'LocalPriority',
            'recurring_blocks' => [['product_id' => 'BLOCK', 'units' => 1, 'unit_bytes' => 50]], 'observed_at' => now()->subSeconds(10)])->save();
        $this->assertSame('equal_time_conflicting_read', $this->apply()['reason']);
    }

    public function test_read_mapping_does_not_grant_a_write_product_mapping(): void
    {
        $this->assertSame('matched', $this->resolve()['state']);
        $this->assertDatabaseMissing('commercial_plan_provider_map', ['provider_product_id' => 'BASE']);
        $this->assertFalse(config('accounts.automated_plan_change_enabled'));
    }

    public function test_exact_signature_ignores_current_cycle_amounts_names_and_usage(): void
    {
        // The signature is still the reserved blocks only: this cycle's
        // prorated bytes, the usage limit and the words never match a plan.
        // What this cycle contributes since 2026-11-10 is a GATE, not an input:
        // its recurring blocks, by type and count, must be the reserved ones
        // (ProviderFixedPlanCycleTest).
        $data = $this->payload();
        $data['data_pool']['usage_limit_bytes'] = 1;
        $data['data_pool']['current_cycle'] = [['product_id' => 'BLOCK', 'count' => 1, 'bytes' => 1, 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()]];
        $data['service_line']['subscription']['product_description'] = 'Misleading 50 GB';
        $this->assertSame('matched', $this->resolve($data)['state']);
        $data['data_pool']['recurring'][0]['unit_bytes'] = 50;
        $this->assertSame('unmatched', $this->resolve($data)['state']);
    }

    public function test_unknown_malformed_and_ambiguous_signatures_never_bind(): void
    {
        $data = $this->payload();
        unset($data['data_pool']['recurring']);
        $this->assertSame('unknown', $this->resolve($data)['state']);
        $data = $this->payload();
        $data['data_pool']['recurring'][] = $data['data_pool']['recurring'][0];
        $this->assertSame('unknown', $this->resolve($data)['state']);
        $data = $this->payload();
        $data['data_pool']['data_pool_id'] = 'ANOTHER';
        $this->assertSame('unknown', $this->resolve($data)['state']);
        $this->map->replicate()->save();
        $this->assertSame('ambiguous', $this->resolve()['state']);
        $this->assertFalse($this->apply()['applied']);
    }

    public function test_disabled_unreviewed_wrong_currency_expired_and_nonfixed_maps_are_held(): void
    {
        foreach ([['enabled' => false], ['reviewed_at' => null], ['approved_currency' => 'EUR'], ['valid_to' => now()->subSecond()]] as $change) {
            $original = $this->map->getAttributes();
            $this->map->forceFill($change)->save();
            $this->assertSame('held', $this->resolve()['state']);
            DB::table('provider_fixed_plan_read_maps')->where('id', $this->map->id)->update($original);
            $this->map->refresh();
        }
        $this->plan->forceFill(['configuration_kind' => 'data_blocks'])->save();
        $this->assertSame('target_not_active_fixed_plan', $this->resolve()['reason']);
    }

    public function test_old_extension_future_stale_scheduled_and_standby_are_held(): void
    {
        foreach ([['extension_version' => '0.19.0'], ['observed_at' => now()->addSecond()->toISOString()], ['observed_at' => now()->subMinutes(6)->toISOString()]] as $change) {
            $this->assertSame('held', $this->resolve(array_replace($this->payload(), $change))['state']);
        }
        foreach (['delayed_product_id' => 'FUTURE', 'delayed_data_pool_id' => 'FUTURE', 'is_standby' => true, 'is_standby_pending' => null] as $key => $value) {
            $data = $this->payload();
            $data['service_line']['subscription'][$key] = $value;
            $this->assertSame('held', $this->resolve($data)['state']);
        }
    }

    public function test_explicit_absent_pool_matches_only_an_exact_ordinary_fixed_sku(): void
    {
        $this->map->forceFill(['family' => 'subscription', 'recurring_blocks' => []])->save();
        $data = $this->payload();
        $data['data_pool'] = null;
        $data['service_line']['subscription']['data_pool_id'] = null;
        $data['service_line']['subscription']['consume_from_pool'] = false;
        $this->assertSame('matched', $this->resolve($data)['state']);
        unset($data['data_pool']);
        $this->assertSame('unknown', $this->resolve($data)['state']);
    }

    public function test_explicit_no_pool_evidence_does_not_depend_on_the_consumption_flag(): void
    {
        $this->map->forceFill(['family' => 'subscription', 'recurring_blocks' => []])->save();
        foreach ([false, true, null, 'missing'] as $flag) {
            $data = $this->payload();
            $data['data_pool'] = null;
            $data['service_line']['subscription']['data_pool_id'] = null;
            if ($flag === 'missing') {
                unset($data['service_line']['subscription']['consume_from_pool']);
            } else {
                $data['service_line']['subscription']['consume_from_pool'] = $flag;
            }
            $this->account->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null, 'updated_at' => now()->subMinute()])->saveQuietly();
            $result = $this->apply($data);
            $this->assertTrue($result['applied'], json_encode($flag).': '.($result['reason'] ?? ''));
            $this->assertSame($this->plan->id, $this->account->fresh()->commercial_plan_id);
            $this->assertSame($this->price->id, $this->account->fresh()->commercial_plan_price_id);
        }
    }

    public function test_no_pool_flag_relaxation_never_replaces_explicit_evidence_or_a_reviewed_signature(): void
    {
        $this->map->forceFill(['family' => 'subscription', 'recurring_blocks' => []])->save();
        $plain = $this->payload();
        $plain['data_pool'] = null;
        $plain['service_line']['subscription']['data_pool_id'] = null;
        $plain['service_line']['subscription']['consume_from_pool'] = true;
        foreach (['section_missing', 'current_id_missing', 'delayed_id_missing', 'current_pool', 'delayed_pool', 'pool_section', 'unreviewed_sku', 'priority_sku'] as $case) {
            $data = $plain;
            switch ($case) {
                case 'section_missing': unset($data['data_pool']);
                    break;
                case 'current_id_missing': unset($data['service_line']['subscription']['data_pool_id']);
                    break;
                case 'delayed_id_missing': unset($data['service_line']['subscription']['delayed_data_pool_id']);
                    break;
                case 'current_pool': $data['service_line']['subscription']['data_pool_id'] = 'POOL';
                    break;
                case 'delayed_pool': $data['service_line']['subscription']['delayed_data_pool_id'] = 'POOL';
                    break;
                case 'pool_section': $data['data_pool'] = $this->payload()['data_pool'];
                    break;
                case 'unreviewed_sku': $data['service_line']['subscription']['product_id'] = 'UNKNOWN';
                    break;
                case 'priority_sku': $data['service_line']['subscription']['product_id'] = 'cy-consumer-local-priority-terminal-access-fee';
                    break;
            }
            $this->assertFalse($this->apply($data)['applied'], $case);
            $this->assertNull($this->account->fresh()->commercial_plan_id, $case);
        }
        // Control: neither a missing map nor a blanket refusal may make the negatives pass.
        $this->assertTrue($this->apply($plain)['applied']);
    }

    public function test_pending_request_owns_plan_even_before_approval(): void
    {
        IntakeSubmission::query()->create(['reference' => 'FP-1', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => (string) $this->account->account_number,
            'sender_telegram_id' => '500', 'status' => 'pending', 'approval_status' => 'pending']);
        $this->assertSame('plan_change_owned', $this->apply()['reason']);
        $this->assertNull($this->account->fresh()->commercial_plan_id);
    }

    public function test_existing_configuration_and_reserved_accounts_are_not_rebound(): void
    {
        $other = $this->plan->replicate();
        $other->forceFill(['key' => 'configured', 'configuration_kind' => 'data_blocks'])->save();
        $this->account->forceFill(['commercial_plan_id' => $other->id])->saveQuietly();
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['updated_at' => now()->subMinute()]);
        $this->assertSame('configuration_owned', $this->apply()['reason']);
        $this->account->forceFill(['commercial_plan_id' => null, 'reserved_at' => now()->subHour()])->saveQuietly();
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['updated_at' => now()->subMinute()]);
        $this->assertSame('activation_or_inventory_owned', $this->apply()['reason']);
    }

    public function test_price_must_belong_to_exact_target_and_be_current(): void
    {
        $other = $this->plan->replicate();
        $other->forceFill(['key' => 'other-fixed'])->save();
        $this->map->forceFill(['commercial_plan_id' => $other->id])->save();
        $this->assertSame('approved_price_invalid', $this->resolve()['reason']);
        $this->map->forceFill(['commercial_plan_id' => $this->plan->id])->save();
        $this->price->forceFill(['effective_to' => now()->subSecond()])->save();
        $this->assertSame('approved_price_invalid', $this->resolve()['reason']);
    }

    public function test_unreadable_subscription_state_and_missing_schedule_evidence_are_held(): void
    {
        foreach (['active', 'is_suspended', 'is_paused', 'delayed_product_id', 'delayed_data_pool_id'] as $key) {
            $data = $this->payload();
            unset($data['service_line']['subscription'][$key]);
            $this->assertSame('held', $this->resolve($data)['state']);
        }
        $this->assertArrayNotHasKey('sell_price_minor', $this->resolve());
    }

    public function test_same_total_bytes_with_different_block_skus_never_selects_the_other_plan(): void
    {
        $other = $this->plan->replicate();
        $other->forceFill(['key' => 'same-gb-other', 'name_ar' => 'خطة مختلفة بنفس السعة'])->save();
        $price = CommercialPlanPrice::query()->create(['commercial_plan_id' => $other->id, 'currency' => 'USD', 'sell_price_minor' => 20000, 'effective_from' => now()->subDay()]);
        $map = $this->map->replicate();
        $map->forceFill(['commercial_plan_id' => $other->id, 'commercial_plan_price_id' => $price->id,
            'recurring_blocks' => [['product_id' => 'OTHER-BLOCK', 'units' => 10, 'unit_bytes' => 50]]])->save();
        $this->assertSame($this->plan->id, $this->resolve()['plan_id']);
        $data = $this->payload();
        $data['data_pool']['recurring'] = [['product_id' => 'OTHER-BLOCK', 'units' => 10, 'unit_bytes' => 50]];
        $data['data_pool']['current_cycle'] = [['product_id' => 'OTHER-BLOCK', 'count' => 10, 'bytes' => 500, 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()]];
        $this->assertSame($other->id, $this->resolve($data)['plan_id']);
        $data['data_pool']['recurring'][0]['product_id'] = 'UNKNOWN-SAME-CAPACITY';
        $data['data_pool']['current_cycle'][0]['product_id'] = 'UNKNOWN-SAME-CAPACITY';
        $this->assertSame('unmatched', $this->resolve($data)['state']);
    }

    public function test_corroborated_account_still_requires_database_line_and_subscription_identity(): void
    {
        foreach (['database_mismatch', 'line_mismatch', 'missing_account', 'missing_line', 'missing_subscription'] as $case) {
            $data = $this->payload();
            if ($case === 'database_mismatch') {
                $data['account']['provider_account_reference'] = 'ACC-OTHER';
                $data['service_line']['account_reference_id'] = 'ACC-OTHER';
            } elseif ($case === 'line_mismatch') {
                $data['service_line']['account_reference_id'] = 'ACC-OTHER';
            } elseif ($case === 'missing_account') {
                $data['account']['provider_account_reference'] = null;
            } elseif ($case === 'missing_line') {
                $data['service_line']['service_line_id'] = null;
            } else {
                unset($data['service_line']['subscription']['subscription_reference_id']);
            }
            $result = $this->apply($data);
            $this->assertSame('identity_unproven', $result['reason'], $case);
            $this->assertFalse($result['applied'], $case);
            $this->assertNull($this->account->fresh()->commercial_plan_id, $case);
            $this->assertNull($this->account->fresh()->commercial_plan_price_id, $case);
        }
        $this->assertTrue($this->apply()['applied']);
        $this->assertSame($this->plan->id, $this->account->fresh()->commercial_plan_id);
        $this->assertSame($this->price->id, $this->account->fresh()->commercial_plan_price_id);
    }

    private function apply(?array $data = null, string $mode = 'live', ?array $original = null): array
    {
        $this->account->refresh();

        return DB::transaction(fn () => app(ProviderFixedPlanBinding::class)->apply($this->account, ProviderSnapshot::fromValidated($data ?? $this->payload()), $this->actor, $mode, $original ?? $this->account->getAttributes()));
    }

    private function resolve(?array $data = null): array
    {
        return app(ProviderFixedPlanResolver::class)->resolve(ProviderSnapshot::fromValidated($data ?? $this->payload()));
    }

    private function blocks(): array
    {
        return [['product_id' => 'BLOCK', 'units' => 1, 'unit_bytes' => 500_000_000_000]];
    }

    private function payload(): array
    {
        return ['client_operation_id' => '11111111-1111-4111-8111-111111111111', 'extension_version' => '0.20.0', 'observed_at' => now()->subSeconds(10)->toISOString(),
            'account' => ['provider_account_reference' => 'ACC-1'],
            'service_line' => ['service_line_id' => 'LINE', 'account_reference_id' => 'ACC-1', 'subscription' => [
                'active' => true, 'is_suspended' => false, 'is_paused' => false, 'product_id' => 'BASE', 'subscription_reference_id' => 'SUB', 'data_pool_id' => 'POOL', 'consume_from_pool' => true,
                'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'is_standby' => false, 'is_standby_pending' => false]],
            // The steady state: this cycle renews exactly what is reserved
            // (ProviderDataBlockCycle) — an empty cycle beside reserved blocks
            // is a monthly change in progress, which binds nothing.
            'data_pool' => ['data_pool_id' => 'POOL', 'base_product_id' => 'BASE', 'data_product_type' => 'LocalPriority', 'recurring' => $this->blocks(),
                'current_cycle' => [['product_id' => 'BLOCK', 'count' => 1, 'bytes' => 500_000_000_000, 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()]]]];
    }
}
