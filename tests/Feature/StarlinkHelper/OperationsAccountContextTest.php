<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Plans\DataBlockPlanFixture;

/**
 * `POST /api/starlink/operations/account-context` — the LEVANT panel's one
 * read: which account a Starlink page's evidence names, and what the reader may
 * be shown about it.
 *
 * The fixture: an employee restricted to the north Classification. South
 * account 201 is operable (the Extension rule) and invisible on the website.
 */
final class OperationsAccountContextTest extends AccessControlTestCase
{
    use DataBlockPlanFixture;

    private const ROUTE = '/api/starlink/operations/account-context';

    private const SERIAL = '4PBA00000201';

    private const PRIORITY_BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const PRIORITY_BLOCK = 'cy-consumer-local-priority-500gb-data-block';

    private const PRIORITY_POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->s1->forceFill([
            'serial_number' => self::SERIAL,
            'account_name' => 'SOUTH CUSTOMER',
            'package' => 'unlimited',
            'payment_due_date' => '2026-10-19',
            'financial_status' => 'مدفوع',
            'financial_value_amount' => '130',
            'billing_account' => 'bg.19',
            'ameen_code' => '00012345',
            'notes' => 'internal note',
        ])->saveQuietly();
        $this->n1->forceFill([
            'account_name' => 'NORTH CUSTOMER',
            'package' => '100gb',
            'payment_due_date' => '2026-10-07',
            'financial_status' => 'مجاني',
            'financial_value_amount' => '65',
            'billing_account' => 'bg.7',
        ])->saveQuietly();

        $this->employee = $this->user(User::ROLE_EMPLOYEE);
        $this->employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        $this->grant($this->employee, ['classification_id' => $this->north->id]);
        $this->employee = $this->employee->fresh();
    }

    public function test_commercial_mapping_names_and_request_binding_stay_inside_full_website_scope(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $plan = CommercialPlan::forceCreate(['key' => 'private-commercial-200', 'name_ar' => 'اسم تجاري خاص',
            'data_allowance_gb' => 200, 'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
        $product = ProviderProduct::forceCreate(['product_id' => 'reviewed-scope-200', 'region_code' => 'CY',
            'product_type' => 'subscription_plan', 'data_allowance_gb' => 200, 'classified_at' => now(), 'classified_by_user_id' => $this->employee->id]);
        CommercialPlanProductMap::create(['commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'CY', 'direction' => 'both']);
        $payload = ['product_id' => $product->product_id, 'offered_products' => [['product_id' => $product->product_id]]];
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $payload)->assertOk()
            ->assertJsonPath('provider_plan.commercial_plan_id', $plan->id);
        $outside = $this->ask($this->employee, $this->evidence('ahmadsyria201') + $payload)->assertOk();
        $outside->assertJsonPath('account.details', null)->assertJsonPath('provider_plan.source', 'unknown')
            ->assertJsonPath('offered_plans.0.source', 'unknown');
        $this->assertArrayNotHasKey('commercial_plan_id', $outside->json('provider_plan'));
        $this->assertStringNotContainsString($plan->name_ar, $outside->getContent());
    }

    public function test_the_stored_commercial_plan_survives_conflicting_or_unknown_provider_readings_and_the_rollout_flag(): void
    {
        $stored = CommercialPlan::forceCreate(['key' => 'stored-fixed', 'name_ar' => 'الباقة الثابتة المسجلة',
            'data_allowance_gb' => 200, 'status' => 'active']);
        $provider = CommercialPlan::forceCreate(['key' => 'provider-fixed', 'name_ar' => 'باقة المزود المختلفة',
            'data_allowance_gb' => 300, 'status' => 'active']);
        $product = ProviderProduct::forceCreate(['product_id' => 'reviewed-provider-fixed', 'region_code' => 'CY',
            'product_type' => 'subscription_plan', 'data_allowance_gb' => 300, 'classified_at' => now(), 'classified_by_user_id' => $this->employee->id]);
        CommercialPlanProductMap::create(['commercial_plan_id' => $provider->id, 'provider_product_id' => $product->id,
            'region_code' => 'CY', 'direction' => 'both']);
        $this->n1->forceFill(['commercial_plan_id' => $stored->id])->saveQuietly();

        foreach ([false, true] as $enabled) {
            config()->set('accounts.dynamic_plans_enabled', $enabled);
            foreach ([now()->subYear(), now()] as $observedAt) {
                foreach ([$product->product_id, null] as $productId) {
                    $row = AccountProviderPlanReading::query()->find($this->n1->id) ?? new AccountProviderPlanReading;
                    $row->forceFill(['starlink_account_id' => $this->n1->id,
                        'product_id' => $productId, 'service_line_id' => 'SL-STORED', 'observed_at' => $observedAt,
                    ])->save();
                    $before = $this->n1->fresh()->getAttributes();
                    $reading = AccountProviderPlanReading::query()->findOrFail($this->n1->id)->getAttributes();
                    $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['product_id' => $product->product_id])
                        ->assertOk()
                        ->assertJsonPath('account.details.plan.commercial_plan_id', $stored->id)
                        ->assertJsonPath('account.details.plan.commercial_plan_name', $stored->name_ar);
                    $this->assertSame($before, $this->n1->fresh()->getAttributes());
                    $this->assertSame($reading, AccountProviderPlanReading::query()->findOrFail($this->n1->id)->getAttributes());
                }
            }
        }
    }

    public function test_an_unlinked_account_keeps_legacy_fallback_without_promoting_a_provider_reading(): void
    {
        $row = new AccountProviderPlanReading;
        $row->forceFill(['starlink_account_id' => $this->n1->id, 'product_id' => 'cy-consumer-subscription-roam-100-0526',
            'service_line_id' => 'SL-UNLINKED', 'observed_at' => now()])->save();

        foreach ([false, true] as $enabled) {
            config()->set('accounts.dynamic_plans_enabled', $enabled);
            $this->ask($this->employee, $this->evidence('ahmadsyria101'))->assertOk()
                ->assertJsonPath('account.details.plan', ['package' => '100gb', 'source' => 'financial_value']);
        }
    }

    public function test_an_account_inside_the_website_scope_is_described(): void
    {
        $this->ask($this->employee, $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.account_number', '101')
            ->assertJsonPath('account.details.account_name', 'NORTH CUSTOMER')
            ->assertJsonPath('account.details.service_status', 'فعال')
            // What LEVANT recorded, said as such — read off the synced
            // financial value (65), never the activation snapshot.
            ->assertJsonPath('account.details.plan', ['package' => '100gb', 'source' => 'financial_value'])
            ->assertJsonPath('account.details.payment_due_date', '2026-10-07')
            ->assertJsonPath('account.details.last_synced_at', null)
            ->assertJsonPath('account.details.open_plan_change', null);
    }

    public function test_an_account_outside_the_website_scope_is_named_and_nothing_else(): void
    {
        $response = $this->ask($this->employee, $this->evidence('ahmadsyria201'))
            ->assertOk()
            ->assertJsonPath('account.account_number', '201')
            ->assertJsonPath('account.details', null);

        foreach (['SOUTH CUSTOMER', 'unlimited', '2026-10-19', 'bg.19', '130', 'شركة الجنوب', 'فرع الجنوب'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), "leaked {$secret}");
        }
    }

    public function test_price_projection_is_frozen_and_sensitive_not_legacy_money(): void
    {
        $plan = CommercialPlan::forceCreate(['key' => 'display-price', 'name_ar' => 'Local 50', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 6500, 'effective_from' => now()->subYear(), 'effective_to' => now()->subDay()]);
        $this->n1->forceFill(['commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id, 'financial_value_amount' => '130'])->save();
        $this->ask($this->employee, $this->evidence('ahmadsyria101'))->assertOk()->assertJsonPath('account.details.financial', null);
        $this->rowOverride($this->employee, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->ask($this->employee->fresh(), $this->evidence('ahmadsyria101'))->assertOk()
            ->assertJsonPath('account.details.financial.plan_sell_price', ['amount' => '65.00', 'currency' => 'USD'])
            ->assertJsonPath('account.details.financial.value_amount', '130.00');
        $this->assertSame('130.00', $this->n1->fresh()->financial_value_amount);
    }

    public function test_the_financial_block_needs_the_sensitive_field_permission(): void
    {
        // The employee role does not carry it.
        $this->assertFalse(app(P::class)->allows($this->employee, P::ACCOUNTS_SENSITIVE_VIEW));
        $this->ask($this->employee, $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.financial', null);

        // A named grant opens it, on the same decision as the website.
        $this->rowOverride($this->employee, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->ask($this->employee->fresh(), $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.financial.status', 'مجاني')
            ->assertJsonPath('account.details.financial.value_amount', '65.00')
            ->assertJsonPath('account.details.financial.billing_account', 'bg.7');
    }

    public function test_an_administrator_sees_everything_and_never_the_internal_fields(): void
    {
        $response = $this->ask($this->user(User::ROLE_ADMIN), $this->evidence('ahmadsyria201'))
            ->assertOk()
            ->assertJsonPath('account.details.account_name', 'SOUTH CUSTOMER')
            ->assertJsonPath('account.details.financial.billing_account', 'bg.19');

        foreach (['00012345', 'internal note', 'شركة الجنوب', 'فرع الجنوب', 'مستودع الجنوب', 'classification', 'entity', 'notes', 'ameen'] as $never) {
            $this->assertStringNotContainsString($never, (string) $response->getContent(), "the panel carries {$never}");
        }
        // `package` was the activation snapshot and is gone: the plan is
        // `plan`, LEVANT's RECORDED one, beside the request that may name it.
        // `convergence` is Provider Sync's verdict on the page's snapshot.
        // `data_blocks` (0.16.0) is a Priority line's blocks beside the
        // configuration LEVANT sold it — null here, a line with none.
        $this->assertSame(['account_name', 'service_status', 'plan', 'payment_due_date', 'last_synced_at', 'financial', 'open_plan_change', 'device_comparison', 'convergence', 'data_blocks'], array_keys($response->json('account.details')));
    }

    /**
     * M2049's shape (2026-10-31): LEVANT holds 100 GB, the line is on Local
     * Priority with one 500 GB block renewing. The full projection shows the
     * two side by side for a person to reconcile; nothing is corrected, and a
     * reader of the restricted projection gets none of it.
     */
    public function test_a_priority_lines_blocks_are_compared_for_the_full_projection_only(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->convergent101();
        $priority = ['service_line' => ['subscription' => [
            'product_id' => 'cy-consumer-local-priority-terminal-access-fee', 'product_description' => 'اشتراك الأولوية المحلية',
            'data_pool_id' => 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5', 'consume_from_pool' => true,
            'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
        ]], 'data_pool' => [
            'data_pool_id' => 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5',
            'base_product_id' => 'cy-consumer-local-priority-terminal-access-fee',
            'recurring' => [['product_id' => 'cy-consumer-local-priority-500gb-data-block', 'units' => 1, 'unit_bytes' => 500_000_000_000]],
            'current_cycle' => [],
        ]];

        $this->ask($this->user(User::ROLE_ADMIN), $this->withSnapshot('ahmadsyria101', $priority))
            ->assertOk()
            ->assertJsonPath('account.details.data_blocks.state', 'differs')
            ->assertJsonPath('account.details.data_blocks.reason', 'levant_has_no_configuration')
            ->assertJsonPath('account.details.data_blocks.provider.family', 'local_priority')
            ->assertJsonPath('account.details.data_blocks.provider.recurring.0.size_gb', 500)
            ->assertJsonPath('account.details.data_blocks.provider.recurring.0.units', 1);
        $this->assertSame('65.00', (string) $this->n1->fresh()->financial_value_amount, 'compared, never corrected');

        // A pool the page could not read is never "no blocks": with nothing
        // sold in LEVANT either, there is simply nothing to compare.
        $unread = $priority;
        $unread['data_pool'] = ['data_pool_id' => 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5', 'read_error' => 'http_503'];
        $this->ask($this->user(User::ROLE_ADMIN), $this->withSnapshot('ahmadsyria101', $unread))
            ->assertOk()
            ->assertJsonPath('account.details.data_blocks', null);

        // With a configuration sold, an unread pool is said as unread.
        ['quote' => $quote] = $this->frozenActivationSelection([500 => 1], productId: 'cy-consumer-local-priority-terminal-access-fee');
        $this->n1->forceFill(['commercial_plan_id' => $quote->commercial_plan_id, 'commercial_price_quote_id' => $quote->id])->saveQuietly();
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->ask($this->user(User::ROLE_ADMIN), $this->withSnapshot('ahmadsyria101', $unread))
            ->assertOk()
            ->assertJsonPath('account.details.data_blocks.state', 'not_comparable')
            ->assertJsonPath('account.details.data_blocks.reason', 'provider_unread');

        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '801'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $this->ask($supervisor->fresh(), $this->withSnapshot('ahmadsyria101', $priority))
            ->assertOk()
            ->assertJsonPath('account.details.account_name', 'NORTH CUSTOMER')
            ->assertJsonPath('account.details.data_blocks', null);
    }

    #[DataProvider('fixedPriorityReadCases')]
    public function test_a_fixed_agreement_never_gets_the_quote_warning_through_the_real_worker_and_panel(string $case, string $state, string $comparison): void
    {
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->convergent101();
        $fixed = $this->fixedPriorityAgreement();
        $body = $this->priorityContextBody();
        $body['provider_snapshot']['data_pool']['recurring'] = [['product_id' => 'cy-consumer-local-priority-50gb-data-block', 'units' => 2, 'unit_bytes' => 50_000_000_000]];
        $body['provider_snapshot']['data_pool']['current_cycle'] = [['product_id' => 'cy-consumer-local-priority-50gb-data-block', 'count' => 2, 'bytes' => 82_100_000_000, 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()]];
        if ($case === 'different') {
            $other = CommercialPlan::forceCreate(['key' => 'another-fixed-agreement', 'name_ar' => 'الباقة الثابتة الأخرى',
                'configuration_kind' => CommercialPlan::KIND_FIXED, 'status' => CommercialPlan::STATUS_ACTIVE]);
            $this->n1->forceFill(['commercial_plan_id' => $other->id, 'commercial_plan_price_id' => null])->saveQuietly();
        } elseif ($case === 'unknown') {
            unset($body['provider_snapshot']['data_pool']['data_product_type']);
        } elseif ($case === 'held') {
            $body['provider_snapshot']['extension_version'] = '0.19.0';
        } elseif ($case === 'unread') {
            $body['provider_snapshot']['data_pool'] = ['data_pool_id' => self::PRIORITY_POOL, 'read_error' => 'http_503'];
        } elseif ($case === 'no_pool') {
            $body['provider_snapshot']['service_line']['subscription']['data_pool_id'] = null;
            $body['provider_snapshot']['service_line']['subscription']['consume_from_pool'] = false;
            $body['provider_snapshot']['data_pool'] = null;
        } elseif ($case === 'stored_reading') {
            AccountProviderDataPoolReading::forceCreate([
                'starlink_account_id' => $this->n1->id, 'data_pool_id' => self::PRIORITY_POOL,
                'base_product_id' => self::PRIORITY_BASE, 'recurring_blocks' => $body['provider_snapshot']['data_pool']['recurring'],
                'current_blocks' => [], 'observed_at' => now(),
            ]);
            unset($body['provider_snapshot']);
        }
        $before = $this->n1->fresh()->getAttributes();
        $audits = DB::table('audit_events')->count();

        foreach (['off', 'shadow', 'live'] as $mode) {
            config(['accounts.provider_fixed_plan_sync_mode' => $mode]);
            $response = $this->ask($this->employee, $body)->assertOk();
            // Use the endpoint's actual JSON, not a hand-assembled panel answer:
            // this bug lived across the server, worker reducer and alert model.
            $rendered = $this->renderAccountContext($response, $body);
            $this->assertNotContains($rendered['copy']['missingConfiguration'], array_column($rendered['panel']['alerts'], 'text'), $case.' / '.$mode);
            $this->assertNotContains($rendered['copy']['blocksDiffer'], array_column($rendered['panel']['alerts'], 'title'), $case.' / '.$mode);
            $response->assertJsonPath('account.details.data_blocks', null)
                ->assertJsonPath('account.details.fixed_plan_match.state', $state)
                ->assertJsonPath('account.details.fixed_plan_match.comparison', $comparison)
                ->assertJsonPath('account.details.fixed_plan_match.mode', $mode);
            $this->assertNull($rendered['response']['account']['details']['data_blocks']);
            $this->assertSame($response->json('account.details.fixed_plan_match'), $rendered['response']['account']['details']['fixed_plan_match']);
            $this->assertSame($before, $this->n1->fresh()->getAttributes(), 'a panel read must not bind or rewrite money');
            $this->assertSame($audits, DB::table('audit_events')->count());
            if ($comparison === 'different') {
                $this->assertSame('mismatch', $rendered['planComparison']['state']);
                $this->assertContains($rendered['copy']['planMismatch'], array_column($rendered['panel']['alerts'], 'title'));
                $this->assertContains($rendered['copy']['fixedMismatch'], array_column($rendered['panel']['alerts'], 'text'));
                $this->assertNotSame('synced', $rendered['panel']['sync']);
            } elseif ($comparison === 'unknown') {
                $this->assertSame('unknown', $rendered['planComparison']['state']);
                $this->assertNotSame('synced', $rendered['panel']['sync'], 'suppressing a quote warning must not invent fixed-plan agreement');
                $this->assertNotSame('ok', $rendered['panel']['tone']);
            } else {
                $this->assertSame($fixed->id, $rendered['planComparison']['live']);
                $this->assertSame('synced', $rendered['planComparison']['state']);
                $this->assertNotContains($rendered['copy']['planMismatch'], array_column($rendered['panel']['alerts'], 'title'));
                $providerRows = array_column($rendered['panel']['provider'], 'value', 'label');
                // M2073's shape: a 100 GB fixed offer renews 2 × 50 GB, while
                // the current cycle is prorated. Both provider facts stay shown.
                $recurring = $providerRows[$rendered['copy']['recurringRow']]['text'];
                $this->assertStringContainsString('2 × ', $recurring);
                $this->assertStringContainsString('50 GB', $recurring);
                $this->assertStringContainsString('82.1 GB', $providerRows[$rendered['copy']['currentCycleRow']]['text']);
                if ($mode !== 'off') {
                    $this->assertSame('synced', $rendered['panel']['sync'], 'a genuine matching fixed agreement must still succeed');
                }
            }
        }
    }

    public static function fixedPriorityReadCases(): array
    {
        return [
            'exact fixed agreement' => ['same', 'matched', 'same'],
            'different fixed agreement' => ['different', 'matched', 'different'],
            'incomplete fixed signature with recurring blocks' => ['unknown', 'unknown', 'unknown'],
            'held older extension with recurring blocks' => ['held', 'held', 'unknown'],
            'unread pool' => ['unread', 'unknown', 'unknown'],
            'explicit no pool' => ['no_pool', 'unmatched', 'unknown'],
            'stored recurring reading without page snapshot' => ['stored_reading', 'unknown', 'unknown'],
        ];
    }

    public function test_real_dynamic_quotes_still_match_or_alert_through_the_worker_and_panel(): void
    {
        $this->convergent101();
        ['quote' => $quote] = $this->frozenActivationSelection([500 => 1], productId: self::PRIORITY_BASE);
        config(['accounts.dynamic_plans_enabled' => true, 'accounts.provider_fixed_plan_sync_mode' => 'off']);
        $plan = CommercialPlan::findOrFail($quote->commercial_plan_id);
        $product = $this->classifiedProduct(self::PRIORITY_BLOCK, ProviderProduct::TYPE_DATA_BLOCK);
        app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $plan, [
            'block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $product->id,
        ]);
        $this->n1->forceFill(['commercial_plan_id' => $plan->id, 'commercial_price_quote_id' => $quote->id])->saveQuietly();
        foreach ([1 => 'matches', 2 => 'differs'] as $units => $state) {
            $body = $this->priorityContextBody($units);
            $response = $this->ask($this->employee, $body)->assertOk()->assertJsonPath('account.details.data_blocks.state', $state)
                ->assertJsonPath('account.details.data_blocks.reason', $units === 1 ? null : 'recurring_blocks_differ');
            $rendered = $this->renderAccountContext($response, $body);
            $this->assertSame($state, $rendered['response']['account']['details']['data_blocks']['state']);
            $this->assertSame($units === 2, in_array($rendered['copy']['blocksDiffer'], array_column($rendered['panel']['alerts'], 'title'), true));
        }

        // A fixed link does not erase a real (inconsistent) quote. The quote's
        // mismatch remains visible until somebody reconciles the record.
        $fixed = CommercialPlan::forceCreate(['key' => 'fixed-with-quote', 'name_ar' => 'ثابت مع عرض مركب', 'configuration_kind' => CommercialPlan::KIND_FIXED]);
        $this->n1->forceFill(['commercial_plan_id' => $fixed->id])->saveQuietly();
        $body = $this->priorityContextBody(2);
        $response = $this->ask($this->employee, $body)->assertOk()->assertJsonPath('account.details.data_blocks.reason', 'recurring_blocks_differ');
        $rendered = $this->renderAccountContext($response, $body);
        $this->assertContains($rendered['copy']['blocksDiffer'], array_column($rendered['panel']['alerts'], 'title'));

        foreach ([$plan->id, null] as $planId) {
            $this->n1->forceFill(['commercial_plan_id' => $planId, 'commercial_price_quote_id' => null])->saveQuietly();
            $response = $this->ask($this->employee, $body)->assertOk()->assertJsonPath('account.details.data_blocks.reason', 'levant_has_no_configuration');
            $rendered = $this->renderAccountContext($response, $body);
            $this->assertContains($rendered['copy']['missingConfiguration'], array_column($rendered['panel']['alerts'], 'text'), 'dynamic or unlinked accounts still need their configuration');
        }
    }

    public function test_only_the_exact_fixed_kind_can_bypass_the_quote_comparison(): void
    {
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->convergent101();
        $fixed = $this->fixedPriorityAgreement();
        $body = $this->priorityContextBody();
        // Database collations may compare these strings as equal. The
        // applicability decision must inspect the actual stored kind instead
        // of widening a malformed record into a fixed agreement.
        try {
            foreach (['FIXED', 'fixed ', 'unknown'] as $kind) {
                DB::table('commercial_plans')->where('id', $fixed->id)->update(['configuration_kind' => $kind]);
                $response = $this->ask($this->employee, $body)->assertOk()
                    ->assertJsonPath('account.details.data_blocks.reason', 'levant_has_no_configuration');
                $rendered = $this->renderAccountContext($response, $body);
                $this->assertContains($rendered['copy']['missingConfiguration'], array_column($rendered['panel']['alerts'], 'text'), $kind);
            }
        } finally {
            DB::table('commercial_plans')->where('id', $fixed->id)->update(['configuration_kind' => CommercialPlan::KIND_FIXED]);
        }
    }

    public function test_missing_plan_or_non_null_missing_quote_references_are_not_exempted_from_the_warning(): void
    {
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->convergent101();
        $this->fixedPriorityAgreement();
        $body = $this->priorityContextBody();
        $original = $this->n1->fresh()->only(['commercial_plan_id', 'commercial_price_quote_id']);
        // The sealed SQLite suite normally enforces these references. Defer
        // only inside this rollback-only transaction to exercise stale rows,
        // restoring the valid references before re-enabling immediate checks.
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $previous = (int) DB::selectOne('PRAGMA defer_foreign_keys')->defer_foreign_keys;
        DB::statement('PRAGMA defer_foreign_keys = ON');
        try {
            foreach ([['commercial_plan_id' => 999999], ['commercial_price_quote_id' => 0]] as $invalid) {
                DB::table('starlink_accounts')->where('id', $this->n1->id)->update(array_replace($original, $invalid));
                $response = $this->ask($this->employee, $body)->assertOk()
                    ->assertJsonPath('account.details.data_blocks.reason', 'levant_has_no_configuration');
                $rendered = $this->renderAccountContext($response, $body);
                $this->assertContains($rendered['copy']['missingConfiguration'], array_column($rendered['panel']['alerts'], 'text'));
            }
        } finally {
            DB::table('starlink_accounts')->where('id', $this->n1->id)->update($original);
            DB::statement('PRAGMA defer_foreign_keys = '.$previous);
        }
    }

    /**
     * A Classification Supervisor who holds the operations permission sees
     * their own branch's accounts — through the restricted projection the
     * website gives them: no last-sync metadata and never the financial block,
     * whatever permission rows say.
     */
    public function test_a_supervisor_gets_the_restricted_projection_inside_their_classification(): void
    {
        config()->set('accounts.dynamic_plans_enabled', false);
        $plan = CommercialPlan::forceCreate(['key' => 'restricted-fixed', 'name_ar' => 'باقة خاصة مخفية',
            'data_allowance_gb' => 200, 'status' => 'active']);
        $this->n1->forceFill(['commercial_plan_id' => $plan->id])->saveQuietly();
        $this->s1->forceFill(['commercial_plan_id' => $plan->id])->saveQuietly();
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '800'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $this->rowOverride($supervisor, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->syncRun($this->n1, 'live', 'completed', 'exact_match', '2026-10-01 09:00:00');
        $supervisor = $supervisor->fresh();

        $this->ask($supervisor, $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.account_name', 'NORTH CUSTOMER')
            ->assertJsonPath('account.details.service_status', 'فعال')
            ->assertJsonPath('account.details.last_synced_at', null)
            ->assertJsonPath('account.details.financial', null)
            // Read off the financial value, which this projection never
            // carries — so no comparison, and no open request either.
            ->assertJsonPath('account.details.plan', null)
            ->assertJsonPath('account.details.open_plan_change', null);

        // Outside their Classification: the number the login names, nothing else.
        $this->ask($supervisor, $this->evidence('ahmadsyria201'))
            ->assertOk()
            ->assertJsonPath('account.details', null);

        // The control: an employee with the same grants gets the full projection.
        $this->rowOverride($this->employee, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->ask($this->employee->fresh(), $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.financial.status', 'مجاني')
            ->assertJsonPath('account.details.plan.commercial_plan_id', $plan->id);
        $this->assertNotNull($this->ask($this->employee->fresh(), $this->evidence('ahmadsyria101'))->json('account.details.last_synced_at'));
    }

    public function test_last_synced_is_the_latest_clean_live_sync_only(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->syncRun($this->n1, 'live', 'completed', 'exact_match', '2026-09-30 10:00:00');
        $this->syncRun($this->n1, 'live', 'completed', 'safe_provider_update', '2026-10-01 09:00:00');
        // None of these brought LEVANT up to date.
        $this->syncRun($this->n1, 'shadow', 'completed', 'exact_match', '2026-10-01 12:00:00');
        $this->syncRun($this->n1, 'live', 'completed', 'physical_device_mismatch', '2026-10-01 13:00:00');
        $this->syncRun($this->n1, 'live', 'failed', 'exact_match', '2026-10-01 14:00:00');
        $this->syncRun($this->n1, 'live', 'processing', null, null);
        // Another account's sync is not this one's.
        $this->syncRun($this->n2, 'live', 'completed', 'exact_match', '2026-10-02 08:00:00');

        $at = $this->ask($admin, $this->evidence('ahmadsyria101'))->assertOk()->json('account.details.last_synced_at');
        $this->assertNotNull($at);
        $this->assertSame('2026-10-01 09:00:00', Carbon::parse($at)->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * LEVANT's RECORDED plan: the synced financial value first, the
     * activation snapshot only when that value is absent, and never a
     * snapshot contradicting a value that is present but unknown.
     */
    public function test_the_stored_plan_is_the_synced_value_first_and_the_snapshot_only_without_one(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $plan = function (?string $amount, ?string $package) use ($admin): mixed {
            $this->n1->forceFill(['financial_value_amount' => $amount, 'package' => $package])->saveQuietly();

            return $this->ask($admin, $this->evidence('ahmadsyria101'))->assertOk()->json('account.details.plan');
        };

        $this->assertSame(['package' => 'unlimited', 'source' => 'financial_value'], $plan('130.00', '100gb'), 'the snapshot outranked the synced value');
        $this->assertSame(['package' => '100gb', 'source' => 'financial_value'], $plan('65', 'unlimited'));
        $this->assertSame(['package' => 'unlimited', 'source' => 'package_snapshot'], $plan(null, 'unlimited'));
        $this->assertSame(['package' => null, 'source' => 'none'], $plan('95.00', '100gb'), 'an unknown value fell through to the snapshot');
        $this->assertSame(['package' => null, 'source' => 'none'], $plan(null, null));
    }

    /**
     * A LINKED account's package is its plan's, never its legacy amount: a
     * sync no longer keeps a price-linked account's amount current, and a
     * Standby reactivation restores `plan.package`. Reading the amount would
     * bring a line whose plan moved to 100 GB back on Unlimited (M2903 held
     * 130 beside Roam 100 GB). A plan that is neither legacy package names
     * none, so the reactivation refuses rather than guesses.
     */
    public function test_a_linked_accounts_stored_package_is_its_plans_not_its_amount(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $hundred = CommercialPlan::forceCreate(['key' => 'legacy-100gb', 'name_ar' => 'Roam - 100 GB',
            'data_allowance_gb' => 100, 'is_unlimited' => false, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $unlimited = CommercialPlan::forceCreate(['key' => 'legacy-unlimited', 'name_ar' => 'غير محدود',
            'data_allowance_gb' => null, 'is_unlimited' => true, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $priority = CommercialPlan::forceCreate(['key' => 'localpriority50', 'name_ar' => 'Local Priority - 50GB',
            'data_allowance_gb' => 50, 'is_unlimited' => false, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $plan = function (CommercialPlan $linked, string $amount) use ($admin): mixed {
            $this->n1->forceFill(['commercial_plan_id' => $linked->id, 'financial_value_amount' => $amount, 'package' => 'unlimited'])->saveQuietly();

            return $this->ask($admin, $this->evidence('ahmadsyria101'))->assertOk()->json('account.details.plan');
        };

        $this->assertSame(['package' => '100gb', 'source' => 'commercial_plan', 'commercial_plan_id' => $hundred->id,
            'commercial_plan_name' => 'Roam - 100 GB'], $plan($hundred, '130.00'), 'the amount outranked the linked plan');
        $this->assertSame('unlimited', $plan($unlimited, '65.00')['package']);
        $this->assertSame(['package' => null, 'source' => 'commercial_plan', 'commercial_plan_id' => $priority->id,
            'commercial_plan_name' => 'Local Priority - 50GB'], $plan($priority, '65.00'), 'a Priority plan was read as a Roam package');

        // Control: unlinked, the same amount is the stored plan again.
        $this->n1->forceFill(['commercial_plan_id' => null, 'financial_value_amount' => '130.00'])->saveQuietly();
        $this->assertSame(['package' => 'unlimited', 'source' => 'financial_value'],
            $this->ask($admin, $this->evidence('ahmadsyria101'))->assertOk()->json('account.details.plan'));
    }

    /**
     * The live line's plan, from the product the page read, through the
     * mapping a live sync writes with — so "synced" means a sync would change
     * nothing. It is about the page, so it is answered for an account outside
     * the website scope too, and says nothing about LEVANT's record there.
     */
    public function test_the_live_plan_is_named_by_the_mapping_a_sync_writes_with(): void
    {
        $live = fn (array $product): mixed => $this->ask($this->employee, $this->evidence('ahmadsyria101') + $product)->assertOk()->json('provider_plan');

        // Each answer names the product it is about: the Extension binds the
        // package to the line's own product from THIS echo (0.10.7) — and how
        // the server knows it (0.10.8): only `known_product_id` is written to.
        $this->assertSame(['product_id' => 'cy-consumer-subscription-roam-100-0526', 'package' => '100gb', 'source' => 'known_product_id'], $live(['product_id' => 'cy-consumer-subscription-roam-100-0526', 'product_description' => 'Roam - 100 GB']));
        $this->assertSame(['product_id' => 'cy-consumer-subscription-mini-mobile-regional-increased-0526', 'package' => 'unlimited', 'source' => 'known_product_id'], $live(['product_id' => 'cy-consumer-subscription-mini-mobile-regional-increased-0526']));
        // Recognised from Starlink's words: shown and compared, never written to.
        $this->assertSame(['product_id' => 'cy-unseen-product', 'package' => 'unlimited', 'source' => 'description'], $live(['product_id' => 'cy-unseen-product', 'product_description' => 'Roam - Unlimited']));
        // Not a plan LEVANT sells: unknown, never guessed.
        $this->assertSame(['product_id' => 'cy-standby-mode', 'package' => null, 'source' => 'unknown'], $live(['product_id' => 'cy-standby-mode', 'product_description' => 'Standby Mode']));
        // A description alone names no product: nothing to bind a package to.
        $this->assertSame(['product_id' => null, 'package' => null, 'source' => 'unknown'], $live(['product_description' => 'Roam Unlimited - 100 GB']));
        // Nothing read, nothing named.
        $this->assertNull($live([]));

        $outside = $this->ask($this->employee, $this->evidence('ahmadsyria201') + ['product_id' => 'cy-consumer-subscription-roam-100-0526'])->assertOk();
        $outside->assertJsonPath('provider_plan.package', '100gb')->assertJsonPath('account.details', null);
        $this->assertStringNotContainsString('unlimited', (string) $outside->getContent(), 'the hidden account\'s plan leaked');
    }

    /**
     * M1696's catalogue (2026-10-04, read only): `gr-` ids no client table
     * knew. The server names each offered product with the ONE mapping a sync
     * writes with — Residential, Standby and the terminal fees are none of
     * LEVANT's two packages — and only when asked.
     */
    public function test_offered_products_are_named_by_the_mapping_a_sync_writes_with(): void
    {
        $offered = [
            ['product_id' => 'gr-consumer-subscription-roam-100-0526', 'product_description' => 'التجوال - 100 غيغابايت'],
            ['product_id' => 'gr-consumer-subscription-mini-mobile-regional-increased-0526', 'product_description' => 'التجوال - غير محدود'],
            ['product_id' => 'gr-consumer-subscription-residential-100-mbps-0526', 'product_description' => 'المنازل بسرعة 100 ميغابت في الثانية'],
            ['product_id' => 'gr-consumer-local-priority-terminal-access-fee', 'product_description' => null],
            ['product_id' => 'gr-standby-mode', 'product_description' => 'وضع الاستعداد'],
        ];

        $response = $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => $offered])->assertOk();

        // The two plan ids M1696 showed are known ids since 0.10.8.
        $this->assertSame([
            ['product_id' => 'gr-consumer-subscription-roam-100-0526', 'package' => '100gb', 'source' => 'known_product_id'],
            ['product_id' => 'gr-consumer-subscription-mini-mobile-regional-increased-0526', 'package' => 'unlimited', 'source' => 'known_product_id'],
            ['product_id' => 'gr-consumer-subscription-residential-100-mbps-0526', 'package' => null, 'source' => 'unknown'],
            ['product_id' => 'gr-consumer-local-priority-terminal-access-fee', 'package' => null, 'source' => 'unknown'],
            ['product_id' => 'gr-standby-mode', 'package' => null, 'source' => 'unknown'],
        ], $response->json('offered_plans'));

        // Not asked, not answered; and bounded.
        $this->assertArrayNotHasKey('offered_plans', $this->ask($this->employee, $this->evidence('ahmadsyria101'))->assertOk()->json());
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => array_fill(0, 25, $offered[0])])
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => [['product_description' => 'x']]])
            ->assertStatus(422);
        // About the page: an account outside the reader's website scope still
        // gets the names, and none of its record.
        $outside = $this->ask($this->employee, $this->evidence('ahmadsyria201') + ['offered_products' => [$offered[1]]])->assertOk();
        $outside->assertJsonPath('offered_plans.0.package', 'unlimited')->assertJsonPath('account.details', null);
    }

    /**
     * The server decides how a product is known (owner, 2026-10-04). A client
     * that could say `known_product_id` — or hang a package on an offered
     * product — could turn Starlink's words into a write target, so every
     * such key is refused by name and an offered product is a closed object.
     */
    public function test_a_client_cannot_say_how_a_product_is_known(): void
    {
        $unseen = ['product_id' => 'gr-consumer-subscription-roam-unlimited-0626', 'product_description' => 'التجوال - غير محدود'];
        foreach (['source' => 'known_product_id', 'plan_source' => 'known_product_id', 'confidence' => 'high', 'trusted_for_provider_write' => true, 'provider_plan' => ['package' => 'unlimited'], 'offered_plans' => []] as $key => $value) {
            $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => [$unseen], $key => $value])
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors([$key], 'errors');
        }
        foreach (['source' => 'known_product_id', 'package' => 'unlimited', 'trusted_for_provider_write' => true, 'name' => 'Roam Unlimited'] as $key => $value) {
            $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => [$unseen + [$key => $value]]])
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors(['offered_products.0.'.$key], 'errors');
        }

        // The control: the same product, as Starlink gave it, is recognised
        // from its words — and stays `description`, whatever was tried above.
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['offered_products' => [$unseen], 'product_id' => $unseen['product_id'], 'product_description' => $unseen['product_description']])
            ->assertOk()
            ->assertJsonPath('offered_plans.0', ['product_id' => $unseen['product_id'], 'package' => 'unlimited', 'source' => 'description'])
            ->assertJsonPath('provider_plan.source', 'description');
    }

    /** The M501 shape: Starlink on 100 GB, LEVANT still holding the open package. */
    public function test_a_live_plan_that_differs_from_the_record_is_reported_as_both_never_merged(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->s1->forceFill(['financial_value_amount' => '130.00', 'package' => 'unlimited'])->saveQuietly();

        $response = $this->ask($admin, $this->evidence('ahmadsyria201') + [
            'product_id' => 'cy-consumer-subscription-roam-100-0526',
            'product_description' => 'Roam - 100 GB',
        ])->assertOk();

        $response->assertJsonPath('provider_plan.package', '100gb')
            ->assertJsonPath('account.details.plan.package', 'unlimited')
            ->assertJsonPath('account.details.financial.value_amount', '130.00');
        // Read only: the record is exactly as it was.
        $this->assertSame('130.00', (string) $this->s1->fresh()->financial_value_amount);
        $this->assertSame('unlimited', $this->s1->fresh()->package);
    }

    public function test_an_actionable_plan_change_request_is_named_with_the_pair_it_was_filed_for(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $open = fn (): mixed => $this->ask($admin, $this->evidence('ahmadsyria101'))->assertOk()->json('account.details.open_plan_change');
        // These cases need distinct references; random four-digit samples can collide.
        $referenceSequence = 1000;
        $request = function (array $columns) use (&$referenceSequence): IntakeSubmission {
            return IntakeSubmission::create($columns + [
                'reference' => 'PLN'.$referenceSequence++,
                'command' => 'plan_change',
                'identifier_type' => 'account_number',
                'identifier_value' => '101',
                'sender_telegram_id' => '880100',
                'status' => IntakeSubmission::STATUS_PENDING,
                'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
                'priority' => 'normal',
                'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
            ]);
        };

        // Not yet anybody's to act on, closed, or another account's: none.
        $request(['approval_status' => IntakeSubmission::APPROVAL_PENDING]);
        $request(['status' => IntakeSubmission::STATUS_DONE]);
        $request(['identifier_value' => '102']);
        $request(['command' => 'fault', 'payload' => ['problem' => 'x']]);
        $this->assertNull($open());

        $actionable = $request([]);
        // `execution` (0.10.5): nothing holds it for Starlink yet.
        // `automated_execution_enabled` (2026-11-07): the master kill-switch,
        // off by default — the panel draws the request as "complete by hand".
        $this->assertSame(['reference' => $actionable->reference, 'current_package' => '100gb', 'target_package' => 'unlimited', 'revision' => 0, 'execution' => null, 'automated_execution_enabled' => false], $open());

        // Turning the switch on echoes through, so the panel may offer the write.
        config()->set('accounts.automated_plan_change_enabled', true);
        $this->assertTrue($open()['automated_execution_enabled']);
        config()->set('accounts.automated_plan_change_enabled', false);

        // Once Starlink was asked to make the change, the panel is told how
        // the request is held — and the request is still the open one.
        $execution = new IntakePlanChangeExecution;
        $execution->forceFill([
            'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $actionable->id, 'submission_reference' => $actionable->reference, 'command_revision' => 0,
            'current_package' => '100gb', 'target_package' => 'unlimited', 'starlink_account_id' => $this->n1->id, 'account_number' => '101',
            'executed_by_user_id' => $admin->id, 'state' => 'verification_unknown', 'active_slot' => 1,
            'claimed_at' => now()->subHour(), 'lease_expires_at' => now()->subHour()->addMinutes(2),
        ])->save();
        $this->assertSame('unresolved', $open()['execution'] ?? null);
        $execution->forceFill(['state' => 'verified'])->save();
        $this->assertSame('verified', $open()['execution'] ?? null);
        // A refusal holds nothing.
        $execution->forceFill(['state' => 'refused', 'active_slot' => null])->save();
        $released = $open();
        $this->assertIsArray($released);
        $this->assertArrayHasKey('execution', $released);
        $this->assertNull($released['execution']);

        // However many finished ones came after it, the open one is found.
        foreach (range(1, 6) as $ignored) {
            $request(['status' => IntakeSubmission::STATUS_DONE]);
        }
        $this->assertSame($actionable->reference, $open()['reference'] ?? null, 'newer finished requests hid the open one');

        // The restricted projection never carries it.
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '801'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $this->ask($supervisor->fresh(), $this->evidence('ahmadsyria101'))->assertOk()->assertJsonPath('account.details.open_plan_change', null);
    }

    // ---- resolved is not synchronized: the device ------------------------------------------

    public function test_a_device_whose_identifiers_all_agree_is_synced(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT0101ABC', 'ut0101aaaa-0101bbbb-0101cccc');

        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4pba01010101', 'KIT0101ABC', '0101aaaa-0101bbbb-0101cccc'))
            ->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'synced')
            ->assertJsonPath('account.details.device_comparison.fields.serial.state', 'same')
            ->assertJsonPath('account.details.device_comparison.fields.kit.state', 'same')
            // The UT with or without its `ut` prefix is one terminal.
            ->assertJsonPath('account.details.device_comparison.fields.ut.state', 'same');
    }

    /**
     * The owner's case: M1696's KIT changed in LEVANT, Starlink still naming
     * the device by its serial and UT. The account still resolves — one
     * positive identifier proves the dish — and the KIT is reported different
     * with both values, so «مزامنة LEVANT» can repair it.
     */
    public function test_a_stale_kit_still_resolves_and_is_reported_different(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT-OLD-STALE', 'ut0101aaaa-0101bbbb-0101cccc');

        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA01010101', 'KIT0101ABC', '0101aaaa-0101bbbb-0101cccc'))
            ->assertOk()
            ->assertJsonPath('account.account_number', '101')
            ->assertJsonPath('account.details.device_comparison.state', 'mismatch')
            ->assertJsonPath('account.details.device_comparison.physical_match', true)
            ->assertJsonPath('account.details.device_comparison.fields.kit', ['state' => 'different', 'provider' => 'KIT0101ABC', 'stored' => 'KIT-OLD-STALE'])
            ->assertJsonPath('account.details.device_comparison.fields.serial.state', 'same')
            ->assertJsonPath('account.details.device_comparison.fields.ut.state', 'same');
    }

    public function test_identifiers_missing_in_levant_are_a_safe_mismatch_not_a_conflict(): void
    {
        $this->deviceOn101('4PBA01010101', null, null);

        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA01010101', 'KIT0101ABC', '0101aaaa-0101bbbb-0101cccc'))
            ->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'mismatch')
            ->assertJsonPath('account.details.device_comparison.physical_match', true)
            ->assertJsonPath('account.details.device_comparison.fields.kit', ['state' => 'different', 'provider' => 'KIT0101ABC', 'stored' => null])
            ->assertJsonPath('account.details.device_comparison.fields.ut.state', 'different');
    }

    /**
     * Another dish under the same login: nothing LEVANT stored matches. A sync
     * refuses that (`physical_device_mismatch`) — so it is not a "sync to fix
     * it" mismatch, and no Standby package may be read from this record.
     */
    public function test_a_dish_that_matches_nothing_stored_is_a_different_device_not_a_repairable_mismatch(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT0101ABC', null);

        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA09999999', 'KIT0999ZZZ', '0999aaaa-0999bbbb-0999cccc'))
            ->assertOk()
            ->assertJsonPath('account.account_number', '101')
            ->assertJsonPath('account.details.device_comparison.state', 'different_device')
            ->assertJsonPath('account.details.device_comparison.physical_match', false)
            ->assertJsonPath('account.details.device_comparison.fields.serial.state', 'different');

        // The controls: LEVANT holding nothing physical is populated by a sync, so it is repairable.
        $this->deviceOn101(null, null, null);
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA09999999', 'KIT0999ZZZ', null))
            ->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'mismatch')
            ->assertJsonPath('account.details.device_comparison.physical_match', true);
    }

    /** A KIT that belongs to ANOTHER account is a conflict, refused — never an ordinary mismatch. */
    public function test_a_live_identifier_held_by_another_account_is_refused_not_compared(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT0101ABC', null);
        $this->s1->forceFill(['kit_number' => 'KIT0201XYZ'])->saveQuietly();

        $response = $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA01010101', 'KIT0201XYZ', null))
            ->assertStatus(409)
            ->assertJsonPath('code', 'device_registered_elsewhere');
        $this->assertNull($response->json('account'));
        $this->assertStringNotContainsString('KIT0101ABC', (string) $response->getContent());
    }

    /** No live value — a failed read, or one Starlink did not report — is unknown, never "different". */
    public function test_a_field_starlink_did_not_report_is_unknown_not_a_mismatch(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT0101ABC', 'ut0101aaaa-0101bbbb-0101cccc');

        $this->ask($this->employee, $this->evidence('ahmadsyria101') + $this->live('4PBA01010101', null, null))
            ->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'unknown')
            ->assertJsonPath('account.details.device_comparison.fields.serial.state', 'same')
            ->assertJsonPath('account.details.device_comparison.fields.kit', ['state' => 'unknown', 'provider' => null, 'stored' => 'KIT0101ABC']);
    }

    /** The stored identifiers are LEVANT's record: never to a reader the website would not show them to. */
    public function test_stored_identifiers_never_reach_a_reader_outside_the_full_projection(): void
    {
        $this->deviceOn101('4PBA01010101', 'KIT-OLD-STALE', null);
        $this->s1->forceFill(['kit_number' => 'KIT-SOUTH-SECRET'])->saveQuietly();

        // Outside the website scope: the number and nothing else.
        $outside = $this->ask($this->employee, $this->evidence('ahmadsyria201') + $this->live(self::SERIAL, 'KIT9999', null))->assertOk();
        $this->assertNull($outside->json('account.details'));
        $this->assertStringNotContainsString('KIT-SOUTH-SECRET', (string) $outside->getContent());

        // A Supervisor's restricted projection: no comparison at all, not even its verdict.
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '900'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $restricted = $this->ask($supervisor->fresh(), $this->evidence('ahmadsyria101') + $this->live('4PBA01010101', 'KIT0101ABC', null))->assertOk();
        $this->assertNull($restricted->json('account.details.device_comparison'));
        $this->assertStringNotContainsString('KIT-OLD-STALE', (string) $restricted->getContent());
    }

    public function test_a_page_supplied_account_identifier_is_refused_and_never_followed(): void
    {
        foreach (['account_number' => '201', 'starlink_account_id' => $this->s1->id, 'billing_account' => 'bg.1', 'service_status' => 'فعال'] as $key => $value) {
            $this->ask($this->user(User::ROLE_ADMIN), $this->evidence('ahmadsyria101') + [$key => $value])
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error')
                ->assertJsonStructure(['errors' => [$key]]);
        }

        // The control: the same body without it is answered — for 101, the login's account.
        $this->ask($this->user(User::ROLE_ADMIN), $this->evidence('ahmadsyria101'))
            ->assertOk()->assertJsonPath('account.account_number', '101');
    }

    public function test_a_forged_device_cannot_move_the_answer_to_another_account(): void
    {
        // The login names 101; the page claims 201's dish. Refused, naming nothing.
        $response = $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['dish_serial_number' => self::SERIAL])
            ->assertStatus(409)
            ->assertJsonPath('code', 'device_registered_elsewhere');
        $this->assertStringNotContainsString('201', (string) $response->getContent());
        $this->assertStringNotContainsString('SOUTH', (string) $response->getContent());

        // A device nobody holds does not block (it is evidence, not identity).
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['dish_serial_number' => '4PBA99999999'])
            ->assertOk()->assertJsonPath('account.account_number', '101');
    }

    public function test_the_refusals_are_the_reservations(): void
    {
        $this->ask($this->employee, ['alias_evidence' => []])
            ->assertStatus(422)->assertJsonPath('code', 'alias_missing');
        $this->ask($this->employee, ['alias_evidence' => [['source' => 'auth_user', 'email' => 'person@gmail.com']]])
            ->assertStatus(422)->assertJsonPath('code', 'alias_missing');
        $this->ask($this->employee, ['alias_evidence' => [
            ['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site'],
            ['source' => 'account_contact', 'email' => 'ahmadsyria102@shamstar.site'],
        ]])->assertStatus(409)->assertJsonPath('code', 'alias_ambiguous');
        $this->ask($this->employee, $this->evidence('ahmadsyria999'))
            ->assertStatus(404)->assertJsonPath('code', 'account_not_matched');
        // 271 is never M271.
        $this->ask($this->employee, $this->evidence('ahmadsham101'))
            ->assertStatus(404)->assertJsonPath('code', 'account_not_matched');
    }

    public function test_the_login_is_required_and_the_device_alone_names_nothing(): void
    {
        $this->ask($this->employee, ['dish_serial_number' => self::SERIAL])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonStructure(['errors' => ['alias_evidence']]);
    }

    public function test_without_the_operations_permission_nothing_is_answered(): void
    {
        $this->rowOverride($this->employee, P::STARLINK_OPERATIONS_USE, P::EFFECT_DENY);

        // 101 is inside the website scope; the scope rescues nothing.
        $response = $this->ask($this->employee->fresh(), $this->evidence('ahmadsyria101'))
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->assertStringNotContainsString('NORTH', (string) $response->getContent());

        // The control: a Sender — no operations permission by role — is refused too.
        $this->ask($this->user(User::ROLE_SENDER), $this->evidence('ahmadsyria101'))
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    public function test_only_an_operations_token_reaches_it(): void
    {
        $codeOnly = $this->employee->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay())->plainTextToken;
        $this->withToken($codeOnly)->postJson(self::ROUTE, $this->evidence('ahmadsyria101'))
            ->assertStatus(403)->assertJsonPath('code', 'token_legacy');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson(self::ROUTE, $this->evidence('ahmadsyria101'))
            ->assertStatus(401);

        // A signed-in website session is not an operations token.
        $this->app['auth']->forgetGuards();
        $this->signInVerified($this->employee);
        $this->postJson(self::ROUTE, $this->evidence('ahmadsyria101'))->assertStatus(401);
    }

    public function test_it_writes_nothing(): void
    {
        $tables = ['starlink_accounts', 'billing_account_reservations', 'provider_sync_runs', 'provider_reconciliation_cases', 'starlink_operation_events', 'audit_events', 'intake_submissions'];
        $before = array_map(static fn (string $t): int => DB::table($t)->count(), array_combine($tables, $tables));
        $snapshot = StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all();

        // With the live product too: comparing is reading.
        $this->ask($this->user(User::ROLE_ADMIN), $this->evidence('ahmadsyria201') + ['dish_serial_number' => self::SERIAL, 'product_id' => 'cy-consumer-subscription-roam-100-0526'])->assertOk();
        $this->ask($this->employee, $this->evidence('ahmadsyria101') + ['dish_serial_number' => self::SERIAL])->assertStatus(409);

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "{$table} changed");
        }
        $this->assertSame($snapshot, StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    // ---- «متزامن» is Provider Sync's verdict (ProviderConvergence) ----------------------------

    public function test_without_the_page_snapshot_nothing_is_called_synchronized(): void
    {
        $this->ask($this->employee, $this->evidence('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.convergence', null);
    }

    public function test_every_provider_backed_field_agreeing_is_synced(): void
    {
        $this->convergent101();

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'synced')
            ->assertJsonPath('account.details.convergence.fields.service_status.state', 'same')
            ->assertJsonPath('account.details.convergence.fields.plan.state', 'same');
    }

    public function test_a_linked_account_in_off_mode_returns_the_money_and_commercial_comparisons_under_distinct_keys(): void
    {
        // The money field and the linked commercial plan are two facts. In `off`
        // mode a live sync still writes financial_value_amount, so both reach a
        // linked account's panel at once — and they used to collapse under one
        // 'plan' key, the commercial id hiding the money comparison. The real
        // response must carry each under its own key.
        config(['accounts.provider_fixed_plan_sync_mode' => 'off']);
        $plan = CommercialPlan::forceCreate(['key' => 'linked-off-plan', 'name_ar' => 'باقة مربوطة',
            'configuration_kind' => 'fixed', 'status' => 'active']);
        // Starlink shows a 100 GB line; LEVANT's stored money maps to unlimited —
        // a real money mismatch a sync would repair.
        $this->convergent101(['financial_value_amount' => '130.00', 'commercial_plan_id' => $plan->id]);

        $response = $this->ask($this->user(User::ROLE_ADMIN), $this->withSnapshot('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'mismatch')
            // The money comparison keeps the 'plan' key, shown as packages.
            ->assertJsonPath('account.details.convergence.fields.plan.state', 'different')
            ->assertJsonPath('account.details.convergence.fields.plan.provider', '100gb')
            ->assertJsonPath('account.details.convergence.fields.plan.levant', 'unlimited')
            // The commercial comparison has its OWN key — it no longer overwrites
            // the money field, and LEVANT's linked plan id is reported there.
            ->assertJsonPath('account.details.convergence.fields.commercial_plan.levant', (string) $plan->id)
            // The authoritative match the panel reads is ALSO in the response —
            // the server emits it; the extension background must relay it on
            // (the client harnesses cover that leg). Here the 0.10.10 snapshot is
            // too old for fixed-plan evidence, so it is `held`/`unknown`, never a
            // fabricated match.
            ->assertJsonPath('account.details.fixed_plan_match.state', 'held')
            ->assertJsonPath('account.details.fixed_plan_match.comparison', 'unknown');
        $fields = $response->json('account.details.convergence.fields');
        $this->assertArrayHasKey('plan', $fields);
        $this->assertArrayHasKey('commercial_plan', $fields);
        $this->assertNotSame($fields['plan'], $fields['commercial_plan'], 'the two comparisons must not be the same serialized object');
    }

    /**
     * The production case: Starlink Active, LEVANT `إيقاف مؤقت`, the plan and
     * the device agreeing — once read as «متزامن» because only those two were
     * compared.
     */
    public function test_an_active_line_levant_holds_stopped_needs_a_sync(): void
    {
        $this->convergent101(['service_status' => 'إيقاف مؤقت']);

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.device_comparison.state', 'synced')
            ->assertJsonPath('account.details.convergence.state', 'mismatch')
            ->assertJsonPath('account.details.convergence.fields.service_status', [
                'state' => 'different', 'reason' => null, 'values_hidden' => false, 'provider' => 'فعال', 'levant' => 'إيقاف مؤقت',
            ]);
    }

    public function test_a_new_account_name_at_starlink_needs_a_sync(): void
    {
        $this->convergent101(['account_name' => 'OLD CUSTOMER NAME']);

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101', ['account' => ['account_name' => 'NEW CUSTOMER NAME']]))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'mismatch')
            ->assertJsonPath('account.details.convergence.fields.account_name.provider', 'NEW CUSTOMER NAME')
            ->assertJsonPath('account.details.convergence.fields.account_name.levant', 'OLD CUSTOMER NAME');
    }

    public function test_the_billing_mailbox_is_compared_and_shown_only_to_a_sensitive_reader(): void
    {
        $this->convergent101();
        $body = $this->withSnapshot('ahmadsyria101', ['billing_contacts' => ['mailboxes' => ['bg-9@shamstar.site']]]);

        $plain = $this->ask($this->employee, $body)
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'review')
            ->assertJsonPath('account.details.convergence.fields.billing_account.state', 'review')
            ->assertJsonPath('account.details.convergence.fields.billing_account.values_hidden', true)
            ->assertJsonPath('account.details.convergence.fields.billing_account.levant', null);
        $this->assertStringNotContainsString('bg.7', (string) $plain->getContent());

        $this->ask($this->user(User::ROLE_ADMIN), $body)
            ->assertOk()
            ->assertJsonPath('account.details.convergence.fields.billing_account.levant', 'bg.7')
            ->assertJsonPath('account.details.convergence.fields.billing_account.provider', 'bg.9');
    }

    public function test_an_unread_billing_day_is_unknown_in_the_response_even_when_the_names_agree(): void
    {
        // LEVANT bg.7, Starlink bg-7: the names agree. With the line's day
        // read (7) that is «متزامن»; with the billing read failed the panel
        // gets `unknown` and why — never a day match on the names alone.
        $this->convergent101(['billing_account' => 'bg.7']);
        $contacts = ['billing_contacts' => ['mailboxes' => ['bg-7@shamstar.site']]];

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101', $contacts))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.fields.billing_account.state', 'same');

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101', $contacts + [
            'billing' => null,
            'read_errors' => [['source' => 'billing', 'reason' => 'http_500']],
        ]))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.fields.billing_account.state', 'unknown')
            ->assertJsonPath('account.details.convergence.fields.billing_account.reason', 'billing_day_unknown');
    }

    public function test_a_mailbox_starlink_proves_absent_is_review_and_its_value_stays_sensitive(): void
    {
        // LEVANT bg.7; Starlink's contacts READ, and no company mailbox among
        // them — evidence, not "nothing to compare".
        $this->convergent101();
        $body = $this->withSnapshot('ahmadsyria101', ['billing_contacts' => ['mailboxes' => []]]);

        $plain = $this->ask($this->employee, $body)
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'review')
            ->assertJsonPath('account.details.convergence.fields.billing_account.state', 'review')
            ->assertJsonPath('account.details.convergence.fields.billing_account.reason', 'billing_mailbox_not_in_starlink')
            ->assertJsonPath('account.details.convergence.fields.billing_account.values_hidden', true)
            ->assertJsonPath('account.details.convergence.fields.billing_account.levant', null);
        $this->assertStringNotContainsString('bg.7', (string) $plain->getContent());

        $this->ask($this->user(User::ROLE_ADMIN), $body)
            ->assertOk()
            ->assertJsonPath('account.details.convergence.fields.billing_account.levant', 'bg.7')
            ->assertJsonPath('account.details.convergence.fields.billing_account.provider', null);

        // A read that FAILED is not absence.
        $failed = $this->withSnapshot('ahmadsyria101', ['billing_contacts' => null, 'read_errors' => [['source' => 'billing_contacts', 'reason' => 'http_500']]]);
        $this->ask($this->employee, $failed)
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'unknown')
            ->assertJsonPath('account.details.convergence.fields.billing_account.state', 'unknown');
    }

    public function test_the_billing_day_is_starlinks_and_a_different_one_needs_a_sync(): void
    {
        $this->convergent101(['payment_date' => '2026-10-07']);

        $this->ask($this->employee, $this->withSnapshot('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.convergence.state', 'mismatch')
            ->assertJsonPath('account.details.convergence.fields.payment_date.state', 'different')
            ->assertJsonPath('account.details.convergence.fields.payment_date.provider', '7');
    }

    public function test_a_restricted_reader_is_not_told_even_whether_anything_differs(): void
    {
        $this->convergent101(['service_status' => 'إيقاف مؤقت', 'account_name' => 'OLD CUSTOMER NAME']);
        // The supervisor of test_a_supervisor_gets_the_restricted_projection…:
        // operating allowed, sensitive fields allowed, projection restricted.
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '800'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $this->rowOverride($supervisor, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);

        // Their projection shows the record's own name and status — and no
        // comparison of either with Starlink, as for the device.
        $this->ask($supervisor->fresh(), $this->withSnapshot('ahmadsyria101'))
            ->assertOk()
            ->assertJsonPath('account.details.account_name', 'OLD CUSTOMER NAME')
            ->assertJsonPath('account.details.device_comparison', null)
            ->assertJsonPath('account.details.convergence', null);
    }

    public function test_outside_the_website_scope_the_snapshot_reveals_nothing(): void
    {
        $response = $this->ask($this->employee, $this->withSnapshot('ahmadsyria201'))
            ->assertOk()
            ->assertJsonPath('account.details', null);

        foreach (['SOUTH CUSTOMER', 'bg.19', '2026-10-19'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), "leaked {$secret}");
        }
    }

    public function test_a_value_the_server_derives_is_refused_inside_the_snapshot_too(): void
    {
        $body = $this->withSnapshot('ahmadsyria101');
        $body['provider_snapshot']['service_line']['subscription']['service_status'] = 'فعال';

        $this->ask($this->employee, $body)
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonStructure(['errors' => ['provider_snapshot.service_line.subscription.service_status']]);
    }

    public function test_a_snapshot_of_another_contract_version_is_refused(): void
    {
        $body = $this->withSnapshot('ahmadsyria101');
        $body['provider_snapshot']['snapshot_version'] = 99;

        $this->ask($this->employee, $body)
            ->assertStatus(422)
            ->assertJsonPath('code', 'provider_sync_snapshot_unsupported');
    }

    public function test_comparing_against_the_snapshot_writes_nothing(): void
    {
        $this->convergent101(['service_status' => 'إيقاف مؤقت', 'account_name' => 'OLD CUSTOMER NAME']);
        $tables = ['starlink_accounts', 'provider_sync_runs', 'provider_reconciliation_cases', 'starlink_operation_events', 'audit_events'];
        $before = array_map(static fn (string $t): int => DB::table($t)->count(), array_combine($tables, $tables));
        $rows = StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->ask($this->user(User::ROLE_ADMIN), $this->withSnapshot('ahmadsyria101', ['billing_contacts' => ['mailboxes' => ['bg-9@shamstar.site']]]))->assertOk();

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "{$table} changed");
        }
        $this->assertSame($rows, StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    // ---- helpers ----------------------------------------------------------------------------

    private function fixedPriorityAgreement(): CommercialPlan
    {
        $plan = CommercialPlan::forceCreate(['key' => 'reviewed-fixed-priority', 'name_ar' => 'أولوية محلية ثابتة 100 GB',
            'configuration_kind' => CommercialPlan::KIND_FIXED, 'status' => CommercialPlan::STATUS_ACTIVE]);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 18000, 'effective_from' => now()->subDay()]);
        ProviderFixedPlanReadMap::forceCreate([
            'base_product_id' => self::PRIORITY_BASE, 'family' => 'Land',
            'recurring_blocks' => [['product_id' => 'cy-consumer-local-priority-50gb-data-block', 'units' => 2, 'unit_bytes' => 50_000_000_000]],
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id, 'approved_currency' => 'USD',
            'enabled' => true, 'reviewed_by_user_id' => $this->employee->id, 'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay(),
        ]);
        $this->n1->forceFill(['commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id,
            'commercial_price_quote_id' => null])->saveQuietly();

        return $plan;
    }

    private function priorityContextBody(int $units = 1): array
    {
        return $this->withSnapshot('ahmadsyria101', [
            'extension_version' => '0.20.0', 'observed_at' => now()->toISOString(),
            'service_line' => ['subscription' => [
                'product_id' => self::PRIORITY_BASE, 'product_description' => 'Local Priority',
                'subscription_reference_id' => 'SUB-101', 'data_pool_id' => self::PRIORITY_POOL, 'consume_from_pool' => true,
                'delayed_product_id' => null, 'delayed_data_pool_id' => null,
                'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
            ]],
            'data_pool' => ['data_pool_id' => self::PRIORITY_POOL, 'base_product_id' => self::PRIORITY_BASE,
                'data_product_type' => 'Land',
                'recurring' => [['product_id' => self::PRIORITY_BLOCK, 'units' => $units, 'unit_bytes' => 500_000_000_000]],
                // Steady state: this cycle renews what is reserved.
                'current_cycle' => $units > 0 ? [['product_id' => self::PRIORITY_BLOCK, 'count' => $units, 'bytes' => 411_290_322_581, 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()]] : []],
        ]);
    }

    private function renderAccountContext(TestResponse $response, array $body): array
    {
        $process = new Process(['node', base_path('tests/Support/ops-account-context-worker.mjs'), base_path('extension'), '--api-response'], base_path());
        $process->setInput(json_encode(['status' => $response->status(), 'request' => $body, 'response' => $response->json()], JSON_THROW_ON_ERROR));
        $process->setTimeout(30);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function deviceOn101(?string $serial, ?string $kit, ?string $ut): void
    {
        $this->n1->forceFill(['serial_number' => $serial, 'kit_number' => $kit, 'ut_number' => $ut])->saveQuietly();
    }

    /** @return array<string,?string> the page's live device evidence */
    private function live(?string $serial, ?string $kit, ?string $ut): array
    {
        return array_filter(['dish_serial_number' => $serial, 'kit_number' => $kit, 'user_terminal_id' => $ut], static fn (?string $v): bool => $v !== null);
    }

    /** @return array{alias_evidence: list<array{source: string, email: string}>} */
    private function evidence(string $local): array
    {
        return ['alias_evidence' => [['source' => 'auth_user', 'email' => $local.'@shamstar.site']]];
    }

    /**
     * Account 101 holding exactly what `withSnapshot('ahmadsyria101')` reads.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function convergent101(array $overrides = []): void
    {
        Carbon::setTestNow('2026-10-20 09:00:00');
        $this->n1->forceFill($overrides + [
            'account_name' => 'NORTH CUSTOMER',
            'acc_number' => 'ACC-DF-10100000-10100-01',
            'serial_number' => '4PBA01010101',
            'kit_number' => 'KIT0101ABC',
            'ut_number' => 'ut0101aaaa-0101bbbb-0101cccc',
            'device_type' => 'standard',
            'financial_value_amount' => '65',
            'service_status' => 'فعال',
            'payment_due_date' => '2026-10-07',
            'payment_date' => '7',
            'provider_alias' => 'ahmadsyria101',
        ])->saveQuietly();
    }

    /**
     * The page's evidence, and the whole snapshot it read: an active Roam
     * 100GB line on account 101's dish, billing day 7.
     *
     * @param  array<string,mixed>  $snapshot  merged one level deep
     * @return array<string,mixed>
     */
    private function withSnapshot(string $local, array $snapshot = []): array
    {
        $acc = 'ACC-DF-10100000-10100-01';
        $base = [
            'snapshot_version' => ProviderSnapshot::VERSION,
            'extension_version' => '0.10.10',
            'observed_at' => '2026-10-20T09:00:00Z',
            'account' => ['provider_account_reference' => $acc, 'account_name' => 'NORTH CUSTOMER', 'account_name_source' => ProviderSnapshot::NAME_FROM_ACCOUNT],
            'alias_evidence' => [['source' => 'auth_user', 'email' => $local.'@shamstar.site']],
            'service_line' => [
                'service_line_id' => 'SL-101000-01',
                'account_reference_id' => $acc,
                'terminal_status' => ProviderSnapshot::TERMINAL_SELECTED,
                'terminal' => ['dish_serial_number' => '4PBA01010101', 'kit_number' => 'KIT0101ABC', 'user_terminal_id' => '0101aaaa-0101bbbb-0101cccc'],
                'subscription' => [
                    'product_id' => 'cy-consumer-subscription-roam-100-0526', 'product_description' => 'Roam - 100 GB',
                    'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
                ],
            ],
            'billing' => ['account_reference' => $acc, 'billing_day_of_month' => 7, 'previous_due_date' => null, 'next_due_date' => null],
            'billing_contacts' => null,
            'read_errors' => [],
        ];
        foreach ($snapshot as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null) && ! array_is_list($value) ? array_replace($base[$key], $value) : $value;
        }

        return $this->evidence($local) + $this->live('4PBA01010101', 'KIT0101ABC', '0101aaaa-0101bbbb-0101cccc') + ['provider_snapshot' => $base];
    }

    /** @param array<string,mixed> $body */
    private function ask(User $user, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson(self::ROUTE, $body);
    }

    /** @param array<string,int|string> $columns */
    private function grant(User $user, array $columns): void
    {
        $row = new UserScopeGrant;
        $row->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function syncRun(StarlinkAccount $account, string $mode, string $status, ?string $outcome, ?string $completedAt): void
    {
        $run = new ProviderSyncRun;
        $run->forceFill([
            'client_operation_id' => (string) Str::uuid(),
            'snapshot_digest' => str_repeat('a', 64),
            'mode' => $mode,
            'status' => $status,
            'outcome' => $outcome,
            'starlink_account_id' => $account->id,
            'started_at' => $completedAt ?? now(),
            'completed_at' => $completedAt,
        ])->save();
    }
}
