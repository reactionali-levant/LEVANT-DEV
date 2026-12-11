<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\Plans\LegacyCommercialPlanBackfill;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class LegacyCommercialPlanBackfillTest extends TestCase
{
    use RefreshDatabase;

    private array $prices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LegacyPlansCatalogSeeder::class);
        foreach (['100gb', 'unlimited'] as $package) {
            $this->prices[$package] = CommercialPlan::where('key', 'legacy-'.$package)->firstOrFail()->prices()->firstOrFail()->id;
        }
    }

    private function account(string $number, ?string $amount = '65', ?string $package = '100gb'): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['financial_value_amount' => $amount, 'package' => $package])->saveQuietly();

        return $account->fresh();
    }

    private function service(): LegacyCommercialPlanBackfill
    {
        return app(LegacyCommercialPlanBackfill::class);
    }

    private function apply(): array
    {
        $preview = $this->service()->run($this->prices);

        return $this->service()->run($this->prices, true, $preview['digest']);
    }

    public function test_manually_confirmed_legacy_packages_are_not_given_an_unapproved_catalog_price(): void
    {
        $account = $this->account('MANUAL-LEGACY', '65', 'unlimited');
        $account->forceFill(['manual_package_confirmed_at' => now()])->saveQuietly();
        $report = $this->apply();
        $this->assertSame(['review_manual_package' => 1], $report['counts']);
        $this->assertSame(0, $report['written']);
        $this->assertNull($account->fresh()->commercial_plan_id);
        $this->assertNull($account->fresh()->commercial_plan_price_id);
        $this->assertSame('65.00', $account->fresh()->financial_value_amount);
    }

    public function test_default_dry_run_is_read_only_and_warns_about_missing_supplier_baselines(): void
    {
        $account = $this->account('1001');
        $before = $account->getAttributes();
        $audits = AuditEvent::count();
        $report = $this->service()->run();
        $this->assertSame(['candidate' => 1], $report['counts']);
        $this->assertTrue($report['targets']['100gb']['supplier_baseline_missing']);
        $this->assertSame($this->prices['100gb'], $report['targets']['100gb']['price_id']);
        $this->assertSame(0, $report['written']);
        $this->assertSame($before, $account->fresh()->getAttributes());
        $this->assertSame($audits, AuditEvent::count());
        $this->artisan('accounts:backfill-legacy-plans', ['--json' => true])->assertSuccessful();
    }

    public function test_links_both_actual_legacy_plans_and_preserves_every_other_business_field(): void
    {
        $a = $this->account('1001');
        $b = $this->account('1002', '130', 'unlimited');
        $b->forceFill(['financial_status' => 'مجاني', 'notes' => 'keep me'])->saveQuietly();
        $before = $b->fresh()->getAttributes();
        $report = $this->apply();
        $this->assertSame(2, $report['written']);
        foreach ([$a, $b] as $account) {
            $fresh = $account->fresh();
            $this->assertSame($this->prices[$fresh->package], (int) $fresh->commercial_plan_price_id);
            $this->assertSame((int) $fresh->commercialPlanPrice->commercial_plan_id, (int) $fresh->commercial_plan_id);
        }
        $after = $b->fresh()->getAttributes();
        foreach (array_diff(array_keys($before), [...StarlinkAccount::CATEGORY_COMMERCIAL, 'updated_at']) as $field) {
            $this->assertSame($before[$field], $after[$field], $field.' changed');
        }
        $this->assertSame(2, AuditEvent::where('action', LegacyCommercialPlanBackfill::ACTION)->count());
        $event = AuditEvent::where('action', LegacyCommercialPlanBackfill::ACTION)->firstOrFail();
        $this->assertNull($event->metadata['before']['commercial_plan_id']);
        $this->assertSame((int) $a->fresh()->commercial_plan_id, $event->metadata['after']['commercial_plan_id']);
        $again = $this->apply();
        $this->assertSame(0, $again['written']);
        $this->assertSame(['already_linked' => 2], $again['counts']);
        $this->assertSame(2, AuditEvent::where('action', LegacyCommercialPlanBackfill::ACTION)->count());
        // A first link is recorded with the no-plan state it replaced, and a
        // re-run that links nothing records nothing.
        $this->assertSame(['prior_state', 'legacy_backfill', 'prior_state', 'legacy_backfill'], AccountCommercialPlanPeriod::query()->orderBy('starlink_account_id')->orderBy('id')->pluck('source')->all());
    }

    public function test_unknown_amount_and_package_only_rows_are_held_while_exact_amounts_link(): void
    {
        // New boundary (owner, 2026-11-07): an account identified only by its
        // `package` text, with NO recorded financial value, is held for review
        // rather than auto-linked, because linking would start billing it at the
        // standard price. It replaces the old rule that linked that fallback.
        $this->account('1001', '95', '100gb');          // amount present but not 65/130 → unknown
        $this->account('1002', '65', 'unlimited');       // amount says 100gb, package says unlimited → conflict
        $held = $this->account('1003', null, '100gb');   // no amount, package only → held for review
        $this->account('1004', null, null);              // nothing to go on → unknown
        $control = $this->account('1005', '65', '100gb'); // exact amount = sell → links (positive control)
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(2, $report['counts']['unknown_legacy']);
        $this->assertSame(1, $report['counts']['conflicting_package']);
        $this->assertSame(1, $report['counts']['review_no_financial_value']);
        $this->assertNull($held->fresh()->commercial_plan_price_id, 'a package-only row must not be auto-linked');
        $this->assertSame($this->prices['100gb'], (int) $control->fresh()->commercial_plan_price_id);
    }

    public function test_prelinked_and_incomplete_bindings_are_never_overwritten(): void
    {
        $a = $this->account('1001');
        $a->forceFill(['commercial_plan_price_id' => $this->prices['unlimited']])->saveQuietly();
        $b = $this->account('1002');
        $price = CommercialPlanPrice::findOrFail($this->prices['unlimited']);
        $b->forceFill(['commercial_plan_id' => $price->commercial_plan_id, 'commercial_plan_price_id' => $price->id])->saveQuietly();
        $c = $this->account('1003'); // Positive control: exclusions do not block clean accounts.
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(1, $report['counts']['inconsistent_binding']);
        $this->assertSame(1, $report['counts']['already_linked']);
        $this->assertSame($price->id, (int) $a->fresh()->commercial_plan_price_id);
        $this->assertNull($a->fresh()->commercial_plan_id);
        $this->assertSame($price->id, (int) $b->fresh()->commercial_plan_price_id);
        $this->assertSame($this->prices['100gb'], (int) $c->fresh()->commercial_plan_price_id);
    }

    public function test_provider_disagreement_or_unknown_reading_is_quarantined(): void
    {
        $known = ProviderPlanValue::knownProductIds();
        $unlimited = array_search(ProviderPlanValue::UNLIMITED, $known, true);
        $hundred = array_search(ProviderPlanValue::ONE_HUNDRED_GB, $known, true);
        foreach (['1001' => $unlimited, '1002' => null, '1003' => $hundred] as $number => $product) {
            $account = $this->account((string) $number);
            $reading = new AccountProviderPlanReading;
            $reading->forceFill(['starlink_account_id' => $account->id, 'product_id' => $product,
                'service_line_id' => 'line-'.$number, 'observed_at' => now()])->save();
        }
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(1, $report['counts']['provider_conflict']);
        $this->assertSame(1, $report['counts']['provider_not_comparable']);
    }

    public function test_pending_plan_change_is_not_touched(): void
    {
        $account = $this->account('1001');
        $this->account('1002');
        IntakeSubmission::create(['reference' => 'LINK-TEST', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_PENDING, 'payload' => []]);
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(1, $report['counts']['active_workflow']);
        $this->assertNull($account->fresh()->commercial_plan_id);
    }

    public function test_changed_evidence_invalidates_review_and_writes_nothing(): void
    {
        $account = $this->account('1001');
        $preview = $this->service()->run($this->prices);
        $account->forceFill(['financial_value_amount' => '130', 'package' => 'unlimited'])->saveQuietly();
        try {
            $this->service()->run($this->prices, true, $preview['digest']);
            $this->fail('Stale review accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('legacy_link_review_changed', $e->getMessage());
        }
        $this->assertNull($account->fresh()->commercial_plan_id);
        $this->assertSame(0, AuditEvent::where('action', LegacyCommercialPlanBackfill::ACTION)->count());
    }

    public function test_missing_review_and_explicit_prices_refuse_apply(): void
    {
        $account = $this->account('1001');
        $this->artisan('accounts:backfill-legacy-plans', ['--apply' => true])->assertFailed();
        $this->assertNull($account->fresh()->commercial_plan_id);
    }

    public function test_wrong_plan_price_and_repriced_legacy_offer_are_rejected(): void
    {
        $account = $this->account('1001');
        try {
            $this->service()->run(['100gb' => $this->prices['unlimited']]);
            $this->fail('Wrong plan price accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('legacy_link_invalid_price:100gb', $e->getMessage());
        }
        // Direct DB fixture deliberately bypasses the immutable-price model.
        DB::table('commercial_plan_prices')->where('id', $this->prices['100gb'])->update(['sell_price_minor' => 9000]);
        try {
            $this->service()->run();
            $this->fail('Repricing accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('legacy_link_invalid_price:100gb', $e->getMessage());
        }
        $this->assertNull($account->fresh()->commercial_plan_id);
    }

    public function test_unresolved_executions_are_excluded_but_verified_history_is_not(): void
    {
        foreach (['claimed', 'verification_unknown', 'scheduled', 'verified'] as $i => $state) {
            $account = $this->account((string) (2000 + $i));
            $submission = IntakeSubmission::create(['reference' => 'LINK-EXEC-'.$i, 'command' => 'plan_change',
                'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
                'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE, 'payload' => []]);
            DB::table('intake_plan_change_executions')->insert([
                'public_id' => (string) Str::uuid(),
                'correlation_id' => (string) Str::uuid(),
                'submission_id' => $submission->id, 'submission_reference' => $submission->reference,
                'command_revision' => 1, 'current_package' => 'unlimited', 'target_package' => '100gb',
                'starlink_account_id' => $account->id, 'account_number' => $account->account_number,
                'state' => $state, 'active_slot' => 1, 'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(2),
            ]);
        }
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(3, $report['counts']['active_workflow']);
        $this->assertNotNull(StarlinkAccount::where('account_number', '2003')->firstOrFail()->commercial_plan_id);
    }

    public function test_lookalike_provider_id_is_not_trusted(): void
    {
        $account = $this->account('1001');
        $this->account('1002');
        $known = array_search(ProviderPlanValue::ONE_HUNDRED_GB, ProviderPlanValue::knownProductIds(), true);
        $reading = new AccountProviderPlanReading;
        $reading->forceFill(['starlink_account_id' => $account->id, 'product_id' => ' '.$known.' ',
            'service_line_id' => 'line', 'observed_at' => now()])->save();
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(1, $report['counts']['provider_not_comparable']);
        $this->assertNull($account->fresh()->commercial_plan_id);
    }

    public function test_selected_historical_sell_version_uses_current_baseline_warning_only(): void
    {
        $account = $this->account('1001');
        $old = CommercialPlanPrice::findOrFail($this->prices['100gb']);
        $old->forceFill(['effective_to' => now()->subDay()])->save();
        CommercialPlanPrice::create(['commercial_plan_id' => $old->commercial_plan_id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 9000, 'supplier_price_minor' => 5000,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subDay(), 'effective_to' => null]);
        $report = $this->apply();
        $this->assertFalse($report['targets']['100gb']['supplier_baseline_missing']);
        $this->assertSame($old->id, (int) $account->fresh()->commercial_plan_price_id);
        $this->assertSame(6500, (int) $account->fresh()->commercialPlanPrice->sell_price_minor);
    }

    public function test_second_audit_failure_rolls_back_every_link_and_first_audit(): void
    {
        $first = $this->account('1001');
        $second = $this->account('1002');
        $preview = $this->service()->run($this->prices);
        $real = app(AuditLogger::class);
        $logger = Mockery::mock(AuditLogger::class);
        $call = 0;
        $logger->shouldReceive('record')->twice()->andReturnUsing(function (...$args) use ($real, &$call): void {
            if (++$call === 1) {
                $real->record(...$args);
            }
        });
        try {
            (new LegacyCommercialPlanBackfill($logger, new AccountCommercialPlanHistory($logger)))->run($this->prices, true, $preview['digest']);
            $this->fail('Partially audited batch accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('legacy_link_audit_failed', $e->getMessage());
        }
        $this->assertNull($first->fresh()->commercial_plan_id);
        $this->assertNull($second->fresh()->commercial_plan_id);
        $this->assertSame(0, AuditEvent::where('action', LegacyCommercialPlanBackfill::ACTION)->count());
    }

    public function test_existing_quote_is_preserved_even_on_a_legacy_shaped_account(): void
    {
        $account = $this->account('1001');
        $this->account('1002');
        $planId = CommercialPlanPrice::findOrFail($this->prices['100gb'])->commercial_plan_id;
        $configurationId = DB::table('commercial_plan_configurations')->insertGetId([
            'commercial_plan_id' => $planId, 'blocks_key' => '50:1', 'block_quantities' => '{"50":1}', 'total_data_gb' => 50,
        ]);
        $quoteId = DB::table('commercial_price_quotes')->insertGetId([
            'commercial_plan_id' => $planId, 'commercial_plan_configuration_id' => $configurationId,
            'direction' => 'new_activation', 'block_quantities' => '{"50":1}', 'total_data_gb' => 50,
            'currency' => 'USD', 'minor_unit_exponent' => 2, 'pricing_basis' => 'fixed',
            'components' => '[]', 'final_sell_price_minor' => 6500, 'name_snapshot' => 'Configuration',
        ]);
        $account->forceFill(['commercial_price_quote_id' => $quoteId])->saveQuietly();
        $report = $this->apply();
        $this->assertSame(1, $report['written']);
        $this->assertSame(1, $report['counts']['existing_quote']);
        $this->assertSame($quoteId, (int) $account->fresh()->commercial_price_quote_id);
        $this->assertNull($account->fresh()->commercial_plan_id);
    }

    public function test_cli_apply_uses_reviewed_prices_and_digest(): void
    {
        $account = $this->account('1001');
        $preview = $this->service()->run($this->prices);
        $this->artisan('accounts:backfill-legacy-plans', ['--apply' => true, '--json' => true,
            '--price-100gb' => (string) $this->prices['100gb'],
            '--price-unlimited' => (string) $this->prices['unlimited'],
            '--expected-digest' => $preview['digest']])->assertSuccessful();
        $this->assertSame($this->prices['100gb'], (int) $account->fresh()->commercial_plan_price_id);
    }

    public function test_inactive_existing_plan_is_rejected_without_creating_a_replacement(): void
    {
        CommercialPlan::where('key', 'legacy-100gb')->update(['status' => CommercialPlan::STATUS_DISABLED]);
        $this->expectExceptionMessage('legacy_link_invalid_plan:100gb');
        $this->service()->run();
    }

    public function test_failed_durable_audit_rolls_back_the_link(): void
    {
        $account = $this->account('1001');
        $preview = $this->service()->run($this->prices);
        $logger = Mockery::mock(AuditLogger::class);
        $logger->shouldReceive('record')->once()->andReturnNull();
        try {
            (new LegacyCommercialPlanBackfill($logger, new AccountCommercialPlanHistory($logger)))->run($this->prices, true, $preview['digest']);
            $this->fail('Unaudited link accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('legacy_link_audit_failed', $e->getMessage());
        }
        $this->assertNull($account->fresh()->commercial_plan_id);
    }
}
