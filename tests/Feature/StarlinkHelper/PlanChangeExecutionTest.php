<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAccountContext;
use App\Modules\StarlinkIntake\Exceptions\PlanChangeExecutionRefused;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Platform\Admin\UserDeletionService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;

/**
 * «تغيير الباقة» — the server-side grant a Starlink plan-change write needs.
 *
 * Before 0.10.5 the Extension guarded the write with a key in each browser's
 * own storage, read then written: two tabs both read it free, both passed
 * their preflight and both sent the change, and another browser or Operator
 * never saw it. Now the write is sent only after LEVANT granted it here,
 * under the request's row lock and `UNIQUE (submission_id, active_slot)`.
 *
 * Pinned: the grant is bound to the request, its revision, its pair, its
 * account and the person; a request that is not an open, approved plan change
 * filed against the page's account at that revision and pair is refused with
 * one answer; one execution holds a request; a definite refusal releases it,
 * a verified change and an unknown result never do — not after a lease, not
 * for another person, not after a restart; only the claimant reports; a live
 * sync that READS the target under the execution's correlation verifies it;
 * and the write's two products must be ids the SERVER knows as the confirmed
 * pair — a description-only product is never granted (0.10.8).
 *
 * The genuinely concurrent race runs on MySQL:
 * `MySqlPlanChangeExecutionConcurrencyTest`.
 */
final class PlanChangeExecutionTest extends AccessControlTestCase
{
    use DataBlockPlanFixture;
    use InteractsWithIntakeTelegram;

    private const CLAIM = '/api/starlink/operations/plan-change/executions';

    private const CY_100 = 'cy-consumer-subscription-roam-100-0526';

    private const CY_UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    // The `gr-` pair read only on M1696 (2026-10-04) and added to the server's map.
    private const GR_100 = 'gr-consumer-subscription-roam-100-0526';

    private const GR_UNLIMITED = 'gr-consumer-subscription-mini-mobile-regional-increased-0526';

    private User $employee;

    private User $colleague;

    private IntakeSubmission $request;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        // The execution tests are ABOUT the automated write; the master
        // kill-switch is on for them. Its own default-off behaviour is asserted
        // by its dedicated cases below, which turn it back off explicitly.
        config()->set('accounts.automated_plan_change_enabled', true);

        $this->n1->forceFill(['financial_value_amount' => '65'])->saveQuietly();
        $this->employee = $this->northEmployee();
        $this->colleague = $this->northEmployee();
        $this->request = $this->planChange(['reference' => 'PLN0101']);
    }

    // ---- the grant ---------------------------------------------------------------------

    public function test_dynamic_changes_use_plan_ids_across_different_allowances_and_sync_the_frozen_price(): void
    {
        $plans = $this->dynamicPlans();
        $this->fakeIntakeTelegram();
        config()->set('starlink_intake.entity_bound.enabled', true);
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $sender = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '880100', 'telegram_linked_at' => now()]);
        $sender->forceFill(['role' => User::ROLE_SENDER, 'telegram_linked_at' => now()])->save();
        $this->grant($sender, ['entity_id' => $this->northEntity->id]);
        IntakeSender::forceCreate(['user_id' => $sender->id, 'telegram_id' => '880100', 'label' => 'المرسل', 'classification_id' => $this->north->id, 'entity_id' => $this->northEntity->id, 'is_active' => true]);
        $supervisor = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'المشرف', 'telegram_id' => '880200', 'is_active' => true]);
        foreach ([0, 1, 2] as $i) {
            [$current, , $currentSku] = $plans[$i];
            [$target, $price, $targetSku] = $plans[$i + 1];
            $this->withHeader('Authorization', '');
            $this->login($sender);
            $offers = $this->getJson('/api/platform/intake/commercial-plans/plan_change?identifier_value=101')->assertOk()->json('offers');
            $this->assertNotContains($current->id, array_column(array_column($offers, 'plan'), 'id'));
            $response = $this->postJson('/api/platform/intake/my-requests', [
                'type' => 'plan_change', 'identifier_value' => '101',
                'commercial_plan_id' => $target->id, 'commercial_price_id' => $price->id, 'plan_change_timing' => 'immediate',
            ])->assertCreated();
            $submission = IntakeSubmission::findOrFail($response->json('request.id'));
            $reference = $submission->reference;
            $selection = $submission->payload['commercial_selection'];
            $this->assertSame($current->id, $submission->payload['current_plan_id']);
            $this->assertSame($target->id, $submission->payload['target_plan_id']);
            $this->assertSame('pending', $submission->approval_status);
            app(IntakeApprovalService::class)->approve($supervisor, $submission->id, 1);
            $this->assertSame('pending', $submission->fresh()->approval_status, 'stale approval accepted');
            app(IntakeApprovalService::class)->approve($supervisor, $submission->id, 0);
            $this->assertTrue($submission->fresh()->isOperatorActionable());
            // A catalog update after submission must not reprice the request.
            $price->forceFill(['effective_to' => now()])->save();
            CommercialPlanPrice::create(['commercial_plan_id' => $target->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => 99900, 'billing_cycle' => 'monthly', 'effective_from' => now()]);
            $body = $this->evidence('ahmadsyria101') + [
                'request_reference' => $reference, 'command_revision' => 0,
                'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
                'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
                'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1',
                'eligibility' => ['observed_at' => now()->toIso8601String(), 'timing' => 'immediate',
                    'effective_at' => null, 'active' => true, 'is_paused' => false, 'is_suspended' => false,
                    'pending_product_id' => null, 'delayed_product_id' => null],
            ];
            $claimed = $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)
                ->assertCreated()->assertJsonPath('execution.target_plan_id', $target->id);
            $this->withToken($this->token($this->colleague))->postJson(self::CLAIM, $body)->assertStatus(409);
            $id = $claimed->json('execution.id');
            $this->report($this->employee, $id, 'verification_unknown')->assertOk();
            $this->sync($this->employee, $targetSku, $claimed->json('execution.correlation_id'), 'Provider subscription')->assertOk();
            $this->assertSame('verified', Execution::query()->where('submission_id', $submission->id)->sole()->state);
            $account = $this->n1->fresh();
            $this->assertSame($target->id, (int) $account->commercial_plan_id);
            $this->assertSame($price->id, (int) $account->commercial_plan_price_id);
            $latest = AccountCommercialPlanPeriod::query()->where('starlink_account_id', $account->id)->orderByDesc('id')->first();
            $this->assertSame(['plan_change_execution', $price->id, $id], [$latest?->source, $latest?->commercial_plan_price_id, $latest?->source_reference]);
            $this->assertSame($target->id, app(PlanChangeIntentResolver::class)->currentCommercialPlan($account)?->id);
            $this->assertSame($selection, $submission->fresh()->payload['commercial_selection']);
            $submission->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        }
    }

    /**
     * The commercial «تغيير الباقة» proof must keep the provider's three
     * delayed-change answers apart, and apply the plan/price only on the first.
     * The three tests below share the claim→unknown-report setup and differ
     * only in the delayed-change shape the sync then reads.
     */
    private function unresolvedCommercialExecution(): array
    {
        $plans = $this->dynamicPlans();
        $this->fakeIntakeTelegram();
        $claimed = $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $this->commercialClaimBody($plans))
            ->assertCreated()->assertJsonPath('execution.target_plan_id', $plans[1][0]->id);
        $this->report($this->employee, $claimed->json('execution.id'), 'verification_unknown')->assertOk();
        $this->assertSame('verification_unknown', Execution::query()->where('submission_id', $this->request->id)->sole()->state);

        return [$plans, $claimed->json('execution.correlation_id')];
    }

    public function test_a_settled_commercial_change_verifies_when_the_provider_reports_no_pending_delayed_change(): void
    {
        // present-null: the provider positively reports no pending delayed
        // change, so a clean active read is settled and the change verifies.
        // This is the success path the other two cases must not swallow.
        [$plans, $correlation] = $this->unresolvedCommercialExecution();

        $this->sync($this->employee, $plans[1][2], $correlation, 'Provider subscription', delayedProductId: null)->assertOk();

        $this->assertSame('verified', Execution::query()->where('submission_id', $this->request->id)->sole()->state);
        $this->assertSame($plans[1][0]->id, (int) $this->n1->fresh()->commercial_plan_id);
    }

    public function test_a_commercial_change_stays_unverified_while_the_provider_reports_a_pending_delayed_change(): void
    {
        // present-value: a pending delayed change means the line is not settled,
        // so the change is never confirmed and the plan/price are not applied.
        [$plans, $correlation] = $this->unresolvedCommercialExecution();

        $this->sync($this->employee, $plans[1][2], $correlation, 'Provider subscription', delayedProductId: 'cy-pending-delayed-change')->assertOk();

        $this->assertSame('verification_unknown', Execution::query()->where('submission_id', $this->request->id)->sole()->state);
        $this->assertNotSame($plans[1][0]->id, (int) $this->n1->fresh()->commercial_plan_id, 'the target plan must not be applied without verification');
    }

    public function test_a_commercial_change_stays_unverified_when_the_provider_read_omits_the_delayed_product_key(): void
    {
        // key absent: 0.20.0 OMITS delayed_product_id for an undefined/malformed
        // value, i.e. the delayed state is UNKNOWN — not "no pending change".
        // The change must stay held (fail-closed). Keying the proof off
        // `subscription !== null` instead would wrongly verify here, applying
        // the plan and price on an unread delayed state.
        [$plans, $correlation] = $this->unresolvedCommercialExecution();

        $this->sync($this->employee, $plans[1][2], $correlation, 'Provider subscription', omitDelayedProductId: true)->assertOk();

        $this->assertSame('verification_unknown', Execution::query()->where('submission_id', $this->request->id)->sole()->state);
        $this->assertNotSame($plans[1][0]->id, (int) $this->n1->fresh()->commercial_plan_id, 'the target plan must not be applied on an unread delayed state');
    }

    private function dynamicPlans(): array
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_helper.provider_sync.mode', 'live');
        $plans = [];
        foreach ([[100, self::CY_100], [200, 'cy-subscription-roam-200-test'], [null, self::CY_UNLIMITED], [50, 'cy-subscription-roam-50-test']] as $i => [$gb, $sku]) {
            $plan = CommercialPlan::forceCreate([
                'key' => 'transition-'.$i, 'name_ar' => $gb === null ? 'غير محدودة' : 'باقة '.$gb,
                'data_allowance_gb' => $gb, 'is_unlimited' => $gb === null,
                'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true,
            ]);
            $product = ProviderProduct::forceCreate([
                'product_id' => $sku, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
                'data_allowance_gb' => $gb, 'is_unlimited' => $gb === null,
                'classified_by_user_id' => $this->employee->id, 'classified_at' => now(),
            ]);
            CommercialPlanProductMap::create([
                'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
                'region_code' => 'CY', 'direction' => 'both',
            ]);
            $price = CommercialPlanPrice::create([
                'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => 11500 + $i * 1000, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay(),
            ]);
            $plans[] = [$plan, $price, $sku];
        }
        $this->n1->forceFill(['commercial_plan_id' => $plans[0][0]->id, 'commercial_plan_price_id' => $plans[0][1]->id])->saveQuietly();

        return $plans;
    }

    public function test_distinct_commercial_plans_with_the_same_allowance_are_not_a_noop(): void
    {
        $plans = $this->dynamicPlans();
        $plans[1][0]->forceFill(['name_ar' => 'باقة 100 أخرى', 'data_allowance_gb' => 100])->save();
        ProviderProduct::where('product_id', $plans[1][2])->update(['data_allowance_gb' => 100]);
        $body = $this->commercialClaimBody($plans);
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated()
            ->assertJsonPath('execution.current_plan_id', $plans[0][0]->id)
            ->assertJsonPath('execution.target_plan_id', $plans[1][0]->id);
    }

    public function test_latest_live_product_identity_overrides_old_price_and_unknown_reads_do_not_fall_back(): void
    {
        $plans = $this->dynamicPlans();
        $this->sync($this->employee, $plans[1][2], null, 'Reviewed subscription')->assertOk();
        $this->assertSame('65.00', $this->n1->fresh()->financial_value_amount);
        $this->assertSame($plans[1][0]->id, app(PlanChangeIntentResolver::class)->currentCommercialPlan($this->n1->fresh())?->id);
        $this->sync($this->employee, 'unknown-latest-subscription', null, 'Other subscription')->assertOk();
        $this->assertNull(app(PlanChangeIntentResolver::class)->currentCommercialPlan($this->n1->fresh()));
        $this->assertDatabaseHas('audit_events', ['action' => 'account.provider_plan_identity_read']);
    }

    private function commercialClaimBody(array $plans, string $timing = 'immediate'): array
    {
        [$current] = $plans[0];
        [$target, $price] = $plans[1];
        $this->request->forceFill(['payload' => [
            'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
            'current_plan_name' => $current->name_ar, 'target_plan_name' => $target->name_ar,
            'commercial_selection' => ['plan_id' => $target->id, 'price_id' => $price->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => $price->sell_price_minor,
                'plan_name_ar' => $target->name_ar, 'plan_change_timing' => $timing],
        ]])->save();

        return $this->evidence('ahmadsyria101') + [
            'request_reference' => $this->request->reference, 'command_revision' => 0,
            'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
            'current_product_id' => $plans[0][2], 'target_product_id' => $plans[1][2],
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1',
            'eligibility' => ['observed_at' => now()->toISOString(), 'timing' => $timing,
                'effective_at' => $timing === 'next_cycle' ? now()->addMonth()->toISOString() : null,
                'active' => true, 'is_paused' => false, 'is_suspended' => false,
                'pending_product_id' => null, 'delayed_product_id' => null],
        ];
    }

    public static function commercialRefusals(): array
    {
        return array_map(fn ($case) => [$case], [
            'stale_revision', 'wrong_target', 'wrong_current', 'approval_pending', 'mapping_removed',
            'mapping_conflict', 'unpublished', 'disabled_timing', 'stale_read', 'future_read',
            'pending', 'delayed', 'inactive', 'paused', 'suspended', 'wrong_timing',
            'wrong_line', 'wrong_subscription', 'unknown_current', 'flag_off', 'forged_sku',
            'cross_direction_conflict', 'duplicate_region', 'approval_revoked', 'access_fee', 'standby',
            'same_product',
        ]);
    }

    #[DataProvider('commercialRefusals')]
    public function test_dynamic_claim_refuses_changed_authority_identity_mapping_and_eligibility(string $case): void
    {
        $plans = $this->dynamicPlans();
        $body = $this->commercialClaimBody($plans);
        $reading = ['starlink_account_id' => $this->n1->id, 'product_id' => $plans[0][2],
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1', 'observed_at' => now()];
        AccountProviderPlanReading::forceCreate($reading);
        switch ($case) {
            case 'stale_revision': $body['command_revision'] = 1;
                break;
            case 'wrong_target': $body['target_plan_id'] = $plans[2][0]->id;
                break;
            case 'wrong_current': $body['current_plan_id'] = $plans[2][0]->id;
                break;
            case 'approval_pending': $this->request->forceFill(['approval_status' => 'pending'])->save();
                break;
            case 'mapping_removed': CommercialPlanProductMap::where('commercial_plan_id', $plans[1][0]->id)->delete();
                break;
            case 'mapping_conflict':
                CommercialPlanProductMap::create(['commercial_plan_id' => $plans[2][0]->id,
                    'provider_product_id' => ProviderProduct::where('product_id', $plans[1][2])->value('id'),
                    'region_code' => 'CY', 'direction' => 'plan_change']);
                break;
            case 'cross_direction_conflict':
                CommercialPlanProductMap::where('commercial_plan_id', $plans[1][0]->id)->update(['direction' => 'plan_change']);
                CommercialPlanProductMap::create(['commercial_plan_id' => $plans[2][0]->id,
                    'provider_product_id' => ProviderProduct::where('product_id', $plans[1][2])->value('id'),
                    'region_code' => 'CY', 'direction' => 'new_activation']);
                break;
            case 'duplicate_region':
                ProviderProduct::forceCreate(['product_id' => $plans[1][2], 'region_code' => 'GR', 'product_type' => 'subscription_plan',
                    'classified_at' => now(), 'classified_by_user_id' => $this->employee->id]);
                break;
            case 'approval_revoked':
                ProviderProduct::where('product_id', $plans[1][2])->update(['classified_at' => null, 'classified_by_user_id' => null]);
                break;
            case 'access_fee':
                ProviderProduct::where('product_id', $plans[1][2])->update(['product_type' => 'access_fee']);
                break;
            case 'standby':
                ProviderProduct::where('product_id', $plans[1][2])->update(['is_standby' => true]);
                break;
            case 'unpublished': $plans[1][0]->forceFill(['visible_in_plan_change' => false])->save();
                break;
            case 'disabled_timing': $plans[1][0]->forceFill(['plan_change_immediate_enabled' => false])->save();
                break;
            case 'stale_read': $body['eligibility']['observed_at'] = now()->subMinutes(3)->toISOString();
                break;
            case 'future_read': $body['eligibility']['observed_at'] = now()->addMinute()->toISOString();
                break;
            case 'pending': $body['eligibility']['pending_product_id'] = $plans[1][2];
                break;
            case 'delayed': $body['eligibility']['delayed_product_id'] = $plans[1][2];
                break;
            case 'inactive': $body['eligibility']['active'] = false;
                break;
            case 'paused': $body['eligibility']['is_paused'] = true;
                break;
            case 'suspended': $body['eligibility']['is_suspended'] = true;
                break;
            case 'wrong_timing': $body['eligibility']['timing'] = 'next_cycle';
                break;
            case 'wrong_line': $body['service_line_id'] = 'SL-OTHER';
                break;
            case 'wrong_subscription': $body['subscription_reference_id'] = 'SUB-OTHER';
                break;
            case 'unknown_current': AccountProviderPlanReading::whereKey($this->n1->id)->update(['product_id' => 'unknown-subscription']);
                break;
            case 'flag_off': config()->set('accounts.dynamic_plans_enabled', false);
                break;
            case 'forged_sku': $body['target_product_id'] = 'client-invented-200';
                break;
                // One product twice: a validation error until 2026-10-31, when a
                // Priority line's monthly change began naming its base twice.
                // The shape now admits it, so the service must refuse it for
                // every other change, under its lock.
            case 'same_product': $body['target_product_id'] = $plans[0][2];
                break;
        }
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertStatus(409);
        $this->assertSame(0, Execution::count());
        $this->assertSame($plans[0][1]->id, (int) $this->n1->fresh()->commercial_plan_price_id);
    }

    /**
     * Data blocks on either side are not written while their write flag is
     * off. Until 2026-10-31 this held "whatever the flags": no data-block
     * write payload was known. M2049's read showed it, and the owner had the
     * write built behind `PLANS_DATA_BLOCK_WRITES_ENABLED` (default off) — so
     * every OTHER flag is on here, and the refusal must not depend on any of
     * them. The grant with that flag on is `DataBlockPlanChangeExecutionTest`.
     */
    public function test_a_claim_to_or_from_a_data_block_plan_is_refused_while_its_write_flag_is_off(): void
    {
        config()->set('accounts.configurable_plan_change_enabled', true);
        config()->set('accounts.dynamic_plan_scheduled_writes_enabled', true);
        $plans = $this->dynamicPlans();
        $body = $this->commercialClaimBody($plans);
        $refused = function (string $why) use ($body): void {
            $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)
                ->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
            $this->assertSame(0, Execution::count(), $why);
            $this->assertSame('configurable_execution_unproven', AuditEvent::query()
                ->where('action', 'intake.plan_change.execution_denied')->latest('id')->firstOrFail()->metadata['reason'], $why);
        };

        foreach ([1 => 'a data-block target', 0 => 'a data-block current plan'] as $index => $why) {
            CommercialPlan::query()->whereKey($plans[$index][0]->id)->update(['configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS]);
            $refused($why);
            CommercialPlan::query()->whereKey($plans[$index][0]->id)->update(['configuration_kind' => CommercialPlan::KIND_FIXED]);
        }

        // A configuration selection is refused even against fixed plans.
        $payload = $this->request->fresh()->payload;
        $this->request->forceFill(['payload' => array_replace_recursive($payload, ['commercial_selection' => ['configuration_id' => 1]])])->save();
        $refused('a data-block selection');
        $this->request->forceFill(['payload' => $payload])->save();

        // Control: the same claim between two fixed plans is granted.
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
    }

    /** Off, the panel draws no data-block write either: it would be refused. */
    public function test_the_panel_draws_no_data_block_write_while_its_write_flag_is_off(): void
    {
        $plans = $this->dynamicPlans();
        $this->commercialClaimBody($plans);
        $context = app(OperationsAccountContext::class);
        $offered = fn (): array => $context->offeredPlans([['product_id' => $plans[1][2], 'product_description' => null]], $this->n1->fresh(), $this->employee)[0];

        // Control: between fixed plans the request's target is drawn as the write.
        $this->assertSame($plans[1][0]->id, $offered()['commercial_plan_id'] ?? null);

        foreach ([1, 0] as $index) {
            CommercialPlan::query()->whereKey($plans[$index][0]->id)->update(['configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS]);
            $this->assertArrayNotHasKey('commercial_plan_id', $offered(), 'the panel drew a data-block write');
            CommercialPlan::query()->whereKey($plans[$index][0]->id)->update(['configuration_kind' => CommercialPlan::KIND_FIXED]);
        }
    }

    public function test_applying_a_fixed_plan_replaces_a_configurations_quote(): void
    {
        $plans = $this->dynamicPlans();
        ['quote' => $quote] = $this->frozenActivationSelection(productId: 'cy-priority-local-exec-test');
        // The account was sold a configuration: billed from its quote alone.
        $this->n1->forceFill(['commercial_plan_price_id' => null, 'commercial_price_quote_id' => $quote->id])->saveQuietly();
        $body = $this->commercialClaimBody($plans);

        $claimed = $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
        $this->report($this->employee, $claimed->json('execution.id'), 'verification_unknown')->assertOk();
        $this->sync($this->employee, $plans[1][2], $claimed->json('execution.correlation_id'), 'Provider subscription')->assertOk();

        $account = $this->n1->fresh();
        $this->assertSame('verified', Execution::query()->sole()->state);
        $this->assertSame(
            [$plans[1][0]->id, $plans[1][1]->id, null],
            [(int) $account->commercial_plan_id, (int) $account->commercial_plan_price_id, $account->commercial_price_quote_id],
            'a fixed price was applied beside the old quote, which would keep billing the configuration',
        );
    }

    public function test_dynamic_scheduled_write_is_disabled_by_default_and_only_fresh_exact_sync_applies_its_price(): void
    {
        $plans = $this->dynamicPlans();
        $plans[1][0]->forceFill(['plan_change_next_cycle_enabled' => true])->save();
        $body = $this->commercialClaimBody($plans, 'next_cycle');
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertStatus(409);
        // Simulation only. No provider request is made by these API tests.
        config()->set('accounts.dynamic_plan_scheduled_writes_enabled', true);
        $response = $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
        $this->report($this->employee, $response->json('execution.id'), 'scheduled')->assertOk();
        $execution = Execution::sole();
        $this->assertSame($body['eligibility'], $execution->provider_eligibility);
        $this->assertSame($plans[0][1]->id, (int) $this->n1->fresh()->commercial_plan_price_id);
        $service = app(PlanChangeExecutionService::class);
        foreach ([['SL-WRONG', 'SUB-101-1', true, now(), true], ['SL-101-1', 'SUB-WRONG', true, now(), true],
            ['SL-101-1', 'SUB-101-1', false, now(), true], ['SL-101-1', 'SUB-101-1', true, now()->subMinutes(3), true],
            ['SL-101-1', 'SUB-101-1', true, now(), false]] as [$line,$sub,$active,$time,$pendingRead]) {
            DB::transaction(fn () => $service->confirmFromLiveSync($this->n1, $this->employee, null, null, $plans[1][2], $line, $sub, $active, $time, $pendingRead));
            $this->assertSame('scheduled', $execution->fresh()->state);
        }
        DB::transaction(fn () => $service->confirmFromLiveSync($this->n1, $this->employee, null, null, $plans[1][2], 'SL-101-1', 'SUB-101-1', true, now(), true));
        $this->assertSame('verified', $execution->fresh()->state);
        $this->assertSame($plans[1][1]->id, (int) $this->n1->fresh()->commercial_plan_price_id);
    }

    public function test_next_cycle_offer_with_writes_disabled_allows_only_manual_completion_not_price_application(): void
    {
        $this->fakeIntakeTelegram();
        $plans = $this->dynamicPlans();
        config()->set('accounts.dynamic_plan_scheduled_writes_enabled', false);
        $plans[1][0]->forceFill(['plan_change_next_cycle_enabled' => true])->save();
        $offers = app(CommercialCatalogQuery::class)->customerOffersAnyRegion('plan_change', 'USD', '101');
        $offer = collect($offers)->firstWhere('plan.id', $plans[1][0]->id);
        $this->assertContains('next_cycle', $offer['timing_options']);
        $body = $this->commercialClaimBody($plans, 'next_cycle');
        $before = $this->n1->fresh()->getAttributes();
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertStatus(409);
        $this->assertSame(0, Execution::query()->count());

        app(SubmissionStatusService::class)->change(
            $this->user(User::ROLE_ADMIN), $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false,
        );
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame('manual_completion', $task->plan_change_completion['source']);
        $this->assertNull($task->plan_change_execution_id);
        $this->assertSame($before, $this->n1->fresh()->getAttributes());

        // Even a later ordinary live sync cannot correlate an execution that
        // was never granted. It identifies the live plan, not its selling price.
        $this->sync($this->employee, $plans[1][2], null, 'Reviewed subscription')->assertOk();
        $this->assertSame($plans[1][0]->id, app(PlanChangeIntentResolver::class)->currentCommercialPlan($this->n1->fresh())?->id);
        $this->assertSame($plans[0][1]->id, (int) $this->n1->fresh()->commercial_plan_price_id);
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_direct_result_service_refuses_a_disabled_claimant_and_retains_the_execution_hold(): void
    {
        $body = $this->commercialClaimBody($this->dynamicPlans());
        $response = $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
        $beforePrice = $this->n1->fresh()->commercial_plan_price_id;
        $this->employee->forceFill(['disabled_at' => now()])->save();
        try {
            app(PlanChangeExecutionService::class)
                ->report($this->employee->fresh(), $response->json('execution.id'), 'verified', 200, []);
            $this->fail('disabled claimant finalized execution');
        } catch (PlanChangeExecutionRefused $error) {
            $this->assertSame('not_authorized', $error->reason);
        }
        $this->assertSame('claimed', Execution::sole()->state);
        $this->assertSame(1, Execution::sole()->active_slot);
        $this->assertSame($beforePrice, $this->n1->fresh()->commercial_plan_price_id);
    }

    // ---- the automated plan-change kill-switch (PLANS_AUTOMATED_PLAN_CHANGE_ENABLED) ----

    public function test_the_kill_switch_refuses_a_legacy_claim_while_off_and_a_control_claim_succeeds_while_on(): void
    {
        // Off: the known-product (legacy) path is refused by the master switch,
        // with its own code, and nothing is granted.
        config()->set('accounts.automated_plan_change_enabled', false);
        $this->claim($this->employee)
            ->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_automation_disabled');
        $this->assertSame(0, Execution::query()->count());

        // Control (so the refusal is not vacuous): on, the same claim is granted.
        config()->set('accounts.automated_plan_change_enabled', true);
        $this->claim($this->employee)->assertCreated();
        $this->assertSame(1, Execution::query()->count());
    }

    public function test_the_kill_switch_refuses_a_commercial_claim_while_off(): void
    {
        $body = $this->commercialClaimBody($this->dynamicPlans());
        config()->set('accounts.automated_plan_change_enabled', false);
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)
            ->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_automation_disabled');
        $this->assertSame(0, Execution::query()->count());

        // Control: on, the dynamic path is granted.
        config()->set('accounts.automated_plan_change_enabled', true);
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
        $this->assertSame(1, Execution::query()->count());
    }

    public function test_turning_the_switch_off_still_records_a_write_already_authorized(): void
    {
        // A grant issued while the switch was on: the Extension holds it and the
        // write has left. Turning the switch off must NOT strand it — the
        // claimant's result still records the real outcome (report is not gated).
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        config()->set('accounts.automated_plan_change_enabled', false);
        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->assertSame('verified', Execution::sole()->state);
    }

    public function test_a_claim_held_before_the_switch_cannot_become_a_new_write_after_it(): void
    {
        // Granted while on, so the request is held (active_slot = 1) but no write
        // was reported — the "ready to execute before the stop" case.
        $this->claim($this->employee)->assertCreated();
        $this->assertSame(1, Execution::query()->count());

        // Switch off: a fresh attempt on the same held request is refused, no
        // second grant is minted, and the original hold is untouched. Preventing
        // new claims is not enough on its own; the held one must not write either.
        config()->set('accounts.automated_plan_change_enabled', false);
        $this->claim($this->employee)
            ->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_automation_disabled');
        $this->assertSame(1, Execution::query()->count());
        $this->assertSame('claimed', Execution::sole()->state);
        $this->assertSame(1, Execution::sole()->active_slot);
    }

    public function test_a_pre_switch_claim_with_an_undecided_outcome_is_settled_by_a_read_not_by_the_lease(): void
    {
        // Granted while on — a write may be in flight — then the switch is off.
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        config()->set('accounts.automated_plan_change_enabled', false);

        // The lease expires. It is NOT proof the write did not happen: the row
        // stays `claimed`, still holds the request, and now reads as
        // `unresolved` — a write may have landed and only a read can say.
        Execution::sole()->forceFill(['lease_expires_at' => now()->subMinutes(5)])->save();
        $this->assertSame('claimed', Execution::sole()->state);
        $this->assertSame(1, Execution::sole()->active_slot);
        $this->assertSame('unresolved', Execution::sole()->hold());

        // Time passing starts no new write: a fresh attempt is refused and no
        // second execution is minted. The held row is untouched.
        $this->claim($this->employee)->assertStatus(409)->assertJsonPath('code', 'plan_change_automation_disabled');
        $this->assertSame(1, Execution::query()->count());
        $this->assertSame('claimed', Execution::sole()->state);

        // It is settled only by a READ — here the claimant's own result, which
        // is NOT gated by the switch (an outcome that actually happened must be
        // recordable). An unknown keeps it held; a later verified closes it.
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();
        $this->assertSame('verification_unknown', Execution::sole()->state);
        $this->report($this->employee, $id, 'verified')->assertOk();
        $this->assertSame('verified', Execution::sole()->state);
    }

    public function test_the_pending_roster_command_lists_a_held_execution_and_reports_the_switch_state(): void
    {
        // A real granted claim (switch on), then turn it off: the roster the
        // owner reads during the transition still shows the execution that
        // holds the request, and reports the switch as off.
        $this->claim($this->employee)->assertCreated();
        config()->set('accounts.automated_plan_change_enabled', false);

        $this->assertSame(0, Artisan::call('intake:plan-change-pending', ['--json' => true]));
        $held = Artisan::output();
        $this->assertStringContainsString('"automated_plan_change_enabled": false', $held);
        $this->assertStringContainsString('"pending_count": 1', $held);
        $this->assertStringContainsString('"state": "claimed"', $held);

        // A released (refused) execution drops off the roster.
        Execution::sole()->forceFill(['state' => 'refused', 'active_slot' => null])->save();
        $this->assertSame(0, Artisan::call('intake:plan-change-pending', ['--json' => true]));
        $this->assertStringContainsString('"pending_count": 0', Artisan::output());
    }

    public function test_draft_era_commercial_pair_requires_a_new_id_based_request_when_dynamic_flow_is_enabled(): void
    {
        $plans = $this->dynamicPlans();
        $this->request->forceFill(['payload' => ['current_package' => '100gb', 'target_package' => 'unlimited',
            'commercial_selection' => ['plan_id' => $plans[2][0]->id, 'price_id' => $plans[2][1]->id,
                'currency' => 'USD', 'sell_price_minor' => 13500, 'plan_change_timing' => 'immediate']]])->save();
        $this->claim($this->employee)->assertStatus(409);
        $this->assertSame(0, Execution::count());
        $this->assertSame($plans[0][1]->id, (int) $this->n1->fresh()->commercial_plan_price_id);
    }

    public function test_commercial_identity_migration_round_trip_preserves_legacy_execution_evidence(): void
    {
        $this->claim($this->employee)->assertCreated();
        $execution = Execution::sole();
        $migration = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_29_000005_add_commercial_plan_execution_identity.php');
        $migration->down();
        $this->assertSame($execution->public_id, DB::table('intake_plan_change_executions')->value('public_id'));
        $migration->up();
        $this->assertSame('100gb', $execution->fresh()->current_package);
        $this->assertNull($execution->fresh()->current_plan_id);
    }

    public function test_commercial_identity_migration_never_discards_dynamic_execution_evidence_on_rollback(): void
    {
        $body = $this->commercialClaimBody($this->dynamicPlans());
        $this->withToken($this->token($this->employee))->postJson(self::CLAIM, $body)->assertCreated();
        $migration = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_29_000005_add_commercial_plan_execution_identity.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Commercial executions exist');
        $migration->down();
    }

    public function test_a_claim_is_granted_once_and_bound_to_request_revision_pair_account_and_person(): void
    {
        $response = $this->claim($this->employee)->assertCreated();

        $execution = Execution::query()->sole();
        $this->assertSame($execution->public_id, $response->json('execution.id'));
        $this->assertSame($execution->correlation_id, $response->json('execution.correlation_id'));
        $this->assertTrue(Str::isUuid($execution->correlation_id));
        $this->assertSame('claimed', $response->json('execution.state'));
        $this->assertSame(Execution::LEASE_SECONDS, $response->json('execution.lease_seconds'));
        $this->assertSame($this->request->id, $execution->submission_id);
        $this->assertSame('PLN0101', $execution->submission_reference);
        $this->assertSame(0, $execution->command_revision);
        $this->assertSame(['100gb', 'unlimited'], [$execution->current_package, $execution->target_package]);
        $this->assertSame($this->n1->id, $execution->starlink_account_id);
        $this->assertSame('101', $execution->account_number);
        $this->assertSame($this->employee->id, $execution->executed_by_user_id);
        $this->assertSame(1, $execution->active_slot);
        $this->assertTrue($execution->lease_expires_at->equalTo($execution->claimed_at->copy()->addSeconds(Execution::LEASE_SECONDS)));
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.plan_change.execution_claimed']);

        // The request itself is not touched: the Operator still finishes it.
        $fresh = $this->request->fresh();
        $this->assertSame(['pending', 'approved', 'plan_change', 0], [$fresh->status, $fresh->approval_status, $fresh->command, (int) $fresh->command_revision]);
    }

    /**
     * Same person in a second tab, or another Operator: one grant. (The
     * concurrent version — two processes released together — is the MySQL
     * test; this is the rule they must both obey.)
     */
    public function test_a_second_claim_is_refused_for_the_same_person_and_for_another(): void
    {
        $this->claim($this->employee)->assertCreated();

        foreach ([$this->employee, $this->colleague] as $who) {
            $this->claim($who)
                ->assertStatus(409)
                ->assertJsonPath('code', 'plan_change_execution_exists')
                ->assertJsonPath('hold', 'in_progress');
        }
        $this->assertSame(1, Execution::query()->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.plan_change.execution_denied']);
    }

    public function test_the_schema_holds_one_active_execution_per_request(): void
    {
        $this->claim($this->employee)->assertCreated();
        $copy = Execution::query()->sole()->replicate();
        $copy->forceFill(['public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid()]);

        $this->expectException(UniqueConstraintViolationException::class);
        $copy->save();
    }

    // ---- what is not claimable -----------------------------------------------------------

    public function test_a_stale_revision_is_refused(): void
    {
        $this->claim($this->employee, ['command_revision' => 1])->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->request->forceFill(['command_revision' => 2])->save();
        $this->claim($this->employee, ['command_revision' => 0])->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
        // Control: the revision the row now has.
        $this->claim($this->employee, ['command_revision' => 2])->assertCreated();
    }

    public function test_a_converted_request_cannot_be_claimed_under_either_revision(): void
    {
        $this->request->forceFill(['command' => 'fault', 'command_revision' => 1, 'payload' => ['problem' => 'بطء']])->save();

        $this->claim($this->employee, ['command_revision' => 0])->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->claim($this->employee, ['command_revision' => 1])->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_a_finished_request_cannot_be_claimed(): void
    {
        foreach ([IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE] as $status) {
            $this->request->forceFill(['status' => $status])->save();
            $this->claim($this->employee)->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        }
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_a_request_without_approval_or_with_the_supplier_cannot_be_claimed(): void
    {
        foreach ([IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::APPROVAL_REJECTED] as $approval) {
            $this->request->forceFill(['approval_status' => $approval])->save();
            $this->claim($this->employee)->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        }
        $this->request->forceFill(['approval_status' => IntakeSubmission::APPROVAL_APPROVED])->save();
        $handoff = new IntakeSupplierHandoff;
        $handoff->forceFill([
            'submission_id' => $this->request->id, 'command_revision' => 0, 'reason_code' => 'payment_due',
            'status' => 'active', 'active_slot' => 1, 'action_token_hash' => hash('sha256', 'x'),
        ])->save();
        $this->claim($this->employee)->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_an_outcome_being_staged_blocks_the_claim(): void
    {
        (new IntakeCompletionDraft)->forceFill([
            'submission_id' => $this->request->id,
            'operator_telegram_id' => '880200',
            'target_status' => IntakeSubmission::STATUS_DONE,
        ])->save();

        $this->claim($this->employee)->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
    }

    /**
     * The page names the account; a reference filed against another account
     * is the same answer as no reference at all — never "it exists".
     */
    public function test_another_accounts_request_cannot_be_claimed_and_says_nothing_about_it(): void
    {
        $other = $this->planChange(['reference' => 'PLN0102', 'identifier_value' => '102']);

        $wrong = $this->claim($this->employee, ['request_reference' => 'PLN0102']);
        $none = $this->claim($this->employee, ['request_reference' => 'PLN9999']);
        $wrong->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame($none->json(), $wrong->json());
        $this->assertSame(0, Execution::query()->count());

        // Control: the same request, from its own account's page.
        $this->claim($this->employee, ['request_reference' => 'PLN0102'] + $this->evidence('ahmadsyria102'))->assertCreated();
        $this->assertSame($other->id, Execution::query()->sole()->submission_id);
    }

    public function test_a_forged_pair_cannot_be_claimed(): void
    {
        // The products agree with the forged pair, so it is the REQUEST that refuses it.
        $this->claim($this->employee, ['current_package' => 'unlimited', 'target_package' => '100gb', 'current_product_id' => self::CY_UNLIMITED, 'target_product_id' => self::CY_100])
            ->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->claim($this->employee, ['current_package' => '100gb', 'target_package' => '100gb'])->assertStatus(422);
        $this->claim($this->employee, ['target_package' => 'residential'])->assertStatus(422);
        $this->assertSame(0, Execution::query()->count());
    }

    /**
     * Owner, 2026-10-04: a provider write is authorised only by product ids the
     * SERVER knows. Starlink's description may name a plan for display and a
     * sync; a write to a description-only product is never granted, whatever
     * the Extension decided — and the refusal is decided from the products
     * alone, before any request is read, so it says nothing about one.
     */
    public function test_both_products_must_be_ids_the_server_knows_as_the_confirmed_pair(): void
    {
        $refused = function (array $products, string $which): void {
            $this->claim($this->employee, $products)
                ->assertStatus(422)
                ->assertJsonPath('code', 'provider_product_not_trusted')
                ->assertJsonPath('product', $which);
        };
        // A product LEVANT recognises only from Starlink's words — the confirmed
        // package, read exactly as account-context reads it — is still never
        // granted: only the id makes a product writable.
        $refused(['target_product_id' => 'gr-consumer-subscription-roam-unlimited-0626', 'target_product_description' => 'التجوال - غير محدود'], 'target');
        $refused(['current_product_id' => 'gr-consumer-subscription-roam-100-0626', 'current_product_description' => 'Roam - 100 GB'], 'current');
        // Without the words, an unseen id is no plan at all.
        $refused(['target_product_id' => 'gr-consumer-subscription-roam-unlimited-0626'], 'target');
        // Known ids that are not the confirmed pair, or not a plan at all.
        $refused(['target_product_id' => self::CY_100, 'current_product_id' => 'cy-consumer-subscription-roam-100'], 'target');
        $refused(['current_product_id' => self::CY_UNLIMITED, 'target_product_id' => self::CY_100], 'current');
        foreach (['cy-consumer-subscription-residential-lite-0526', 'gr-consumer-subscription-residential-100-mbps-0526', 'gr-standby-mode', 'cy-standby-mode'] as $notAPlan) {
            $refused(['target_product_id' => $notAPlan], 'target');
        }
        // Before the request is read: an unknown reference answers the same.
        $this->claim($this->employee, ['request_reference' => 'PLN9999', 'target_product_id' => 'gr-x-unseen'])
            ->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
        // Why, for whoever reads it: which product, and how LEVANT knew it.
        $denied = AuditEvent::query()->where('action', 'intake.plan_change.execution_denied')->orderBy('id')->get();
        $this->assertSame(
            ['target_product', 'gr-consumer-subscription-roam-unlimited-0626', 'description', 'unlimited'],
            [$denied[0]->metadata['reason'], $denied[0]->metadata['product_id'], $denied[0]->metadata['product_source'], $denied[0]->metadata['product_package']],
        );
        $this->assertSame(['unknown', null], [$denied[2]->metadata['product_source'], $denied[2]->metadata['product_package']]);

        // Missing, malformed or the same product twice: refused before any of it.
        foreach ([['current_product_id' => null], ['target_product_id' => ''], ['target_product_id' => 'Not An Id!'], ['target_product_id' => self::CY_100]] as $bad) {
            $this->claim($this->employee, $bad)->assertStatus(422)->assertJsonPath('code', 'validation_error');
        }
        // A client cannot say how a product is known.
        foreach (['source' => 'known_product_id', 'trusted_for_provider_write' => true, 'confidence' => 'high'] as $key => $value) {
            $this->claim($this->employee, [$key => $value, 'target_product_id' => 'gr-consumer-subscription-roam-unlimited-0626'])
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors([$key], 'errors');
        }
        $this->assertSame(0, Execution::query()->count());

        // The control: the `gr-` pair observed on M1696 is a known pair, and
        // granted — with Starlink's words beside it, as the Extension sends
        // them, and the id still deciding over contrary words.
        $this->claim($this->employee, [
            'current_product_id' => self::GR_100, 'current_product_description' => 'التجوال - 100 غيغابايت',
            'target_product_id' => self::GR_UNLIMITED, 'target_product_description' => 'Roam - 100 GB',
        ])->assertCreated();
        $this->assertSame(1, Execution::query()->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.plan_change.execution_claimed']);
        $claimed = AuditEvent::query()->where('action', 'intake.plan_change.execution_claimed')->latest('id')->first();
        $this->assertSame([self::GR_100, self::GR_UNLIMITED], [$claimed->metadata['current_product_id'] ?? null, $claimed->metadata['target_product_id'] ?? null]);
    }

    public function test_a_new_catalog_product_is_granted_only_for_the_selected_published_plan_and_enabled_timing(): void
    {
        config()->set('accounts.dynamic_plan_scheduled_writes_enabled', true); // Simulated provider only.
        $plan = CommercialPlan::forceCreate([
            'key' => 'dynamic-unlimited', 'name_ar' => 'باقة مفتوحة جديدة',
            'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_plan_change' => true,
            'is_unlimited' => true, 'plan_change_immediate_enabled' => true,
            'plan_change_next_cycle_enabled' => true,
        ]);
        $product = ProviderProduct::create([
            'product_id' => 'captured-roam-unlimited-v2', 'region_code' => 'US',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_standby' => false,
            'is_unlimited' => true,
        ]);
        $product->forceFill(['classified_by_user_id' => $this->employee->id, 'classified_at' => now()])->save();
        CommercialPlanProductMap::create([
            'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'US', 'direction' => CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        ]);
        $this->request->forceFill(['payload' => [
            'current_package' => '100gb', 'target_package' => 'unlimited',
            'commercial_selection' => ['plan_id' => $plan->id, 'plan_change_timing' => 'next_cycle'],
        ]])->save();

        $this->claim($this->employee, ['target_product_id' => $product->product_id])->assertCreated();
        $execution = Execution::query()->sole();
        $this->assertSame($product->product_id, $execution->target_product_id);
        $this->assertSame('claimed', $execution->state);

        $this->report($this->employee, $execution->public_id, Execution::STATE_SCHEDULED, ['http_status' => 200])
            ->assertOk()->assertJsonPath('execution.state', 'scheduled');
        config()->set('starlink_helper.provider_sync.mode', 'live');
        $this->sync($this->employee, $product->product_id, null, 'Roam Unlimited', 'SL-101-2', 'SUB-101-2')->assertOk();
        $this->assertSame(Execution::STATE_SCHEDULED, $execution->fresh()->state, 'a matching SKU on another service line verified this schedule');
        $sync = $this->sync($this->employee, $product->product_id, null, 'Roam Unlimited');
        $this->assertSame(200, $sync->status(), $sync->getContent());
        $this->assertSame(Execution::STATE_VERIFIED, $execution->fresh()->state);
        $this->assertSame(Execution::VERIFIED_BY_PROVIDER_SYNC, $execution->fresh()->verified_via);
    }

    public function test_catalog_mapping_alone_cannot_authorize_an_unpublished_plan_or_disabled_timing(): void
    {
        $plan = CommercialPlan::forceCreate([
            'key' => 'dynamic-unlimited-hidden', 'name_ar' => 'باقة مخفية',
            'status' => CommercialPlan::STATUS_DISABLED, 'visible_in_plan_change' => false,
            'is_unlimited' => true, 'plan_change_immediate_enabled' => false,
            'plan_change_next_cycle_enabled' => false,
        ]);
        $product = ProviderProduct::create([
            'product_id' => 'captured-roam-unlimited-hidden', 'region_code' => 'US',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_standby' => false,
        ]);
        CommercialPlanProductMap::create([
            'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'US', 'direction' => CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        ]);
        $this->request->forceFill(['payload' => [
            'current_package' => '100gb', 'target_package' => 'unlimited',
            'commercial_selection' => ['plan_id' => $plan->id, 'plan_change_timing' => 'immediate'],
        ]])->save();

        $this->claim($this->employee, ['target_product_id' => $product->product_id])
            ->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_a_value_only_the_server_may_say_is_refused_by_name(): void
    {
        foreach (['account_number' => '102', 'submission_id' => 99, 'correlation_id' => (string) Str::uuid(), 'state' => 'verified', 'executed_by_user_id' => 1] as $key => $value) {
            $this->claim($this->employee, [$key => $value])
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error')
                ->assertJsonValidationErrors([$key]);
        }
        $this->assertSame(0, Execution::query()->count());
    }

    /**
     * Where account-context would not have named the request — outside the
     * website scope, or on the restricted projection — nothing is granted,
     * with the same answer as any other refusal.
     */
    public function test_outside_the_website_scope_or_on_the_restricted_projection_nothing_is_granted(): void
    {
        $south = $this->planChange(['reference' => 'PLN0201', 'identifier_value' => '201']);
        $this->s1->forceFill(['financial_value_amount' => '65'])->saveQuietly();
        $this->claim($this->employee, ['request_reference' => 'PLN0201'] + $this->evidence('ahmadsyria201'))
            ->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');

        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $record = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '801'.$supervisor->id, 'is_active' => true]);
        $record->forceFill(['user_id' => $supervisor->id])->save();
        $this->rowOverride($supervisor, P::STARLINK_OPERATIONS_USE, P::EFFECT_ALLOW);
        $this->claim($supervisor->fresh())->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');

        $this->assertSame(0, Execution::query()->count());
        // Control: an unrestricted employee may.
        $this->claim($this->user(User::ROLE_EMPLOYEE), ['request_reference' => 'PLN0201'] + $this->evidence('ahmadsyria201'))->assertCreated();
        $this->assertSame($south->id, Execution::query()->sole()->submission_id);
    }

    public function test_without_the_operations_permission_or_a_login_nothing_is_granted(): void
    {
        $this->rowOverride($this->employee, P::STARLINK_OPERATIONS_USE, P::EFFECT_DENY);
        $this->claim($this->employee->fresh())->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->claim($this->colleague, ['alias_evidence' => []])->assertStatus(422)->assertJsonPath('code', 'alias_missing');
        $this->assertSame(0, Execution::query()->count());
    }

    // ---- what the result may do ----------------------------------------------------------

    public function test_a_definite_refusal_releases_the_request_for_a_deliberate_new_attempt(): void
    {
        $first = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $first, 'refused', ['http_status' => 400, 'provider_error_codes' => ['MFA_PROTECTED_ENDPOINT']])
            ->assertOk()->assertJsonPath('execution.state', 'refused');

        $row = Execution::query()->where('public_id', $first)->sole();
        $this->assertNull($row->active_slot);
        $this->assertSame(400, $row->provider_http_status);
        $this->assertSame(['MFA_PROTECTED_ENDPOINT'], $row->provider_error_codes);

        // A new, deliberate attempt — by anybody who may — is a new execution.
        $second = $this->claim($this->colleague)->assertCreated()->json('execution.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(2, Execution::query()->count());
    }

    public function test_a_verified_change_never_allows_another_claim(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verified', ['http_status' => 200])->assertOk()->assertJsonPath('execution.state', 'verified');

        $this->travel(30)->days();
        foreach ([$this->employee, $this->colleague] as $who) {
            $this->claim($who)->assertStatus(409)->assertJsonPath('hold', 'verified');
        }
        // Not undone by a late or forged result, and its evidence is not rewritten.
        $this->report($this->employee, $id, 'refused')->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->report($this->employee, $id, 'verification_unknown', ['http_status' => 504])->assertOk()->assertJsonPath('execution.state', 'verified');
        $this->assertSame(200, Execution::query()->sole()->provider_http_status);
        $this->assertSame(1, Execution::query()->count());
    }

    /**
     * A lost answer or a 200 nobody could confirm: Starlink may have changed
     * the plan. The request is held for good — after the lease, after the
     * Extension's two-hour proof window, after a restart, for anybody — and
     * nothing but a READ may still turn it verified.
     */
    public function test_an_unknown_result_holds_the_request_for_good(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');
        $this->report($this->employee, $id, 'verification_unknown', ['http_status' => 200])->assertOk();

        $this->travel(3)->hours();
        foreach ([$this->employee, $this->colleague] as $who) {
            $this->claim($who)->assertStatus(409)->assertJsonPath('hold', 'unresolved');
        }
        // Nobody can declare it refused to free the request.
        $this->report($this->employee, $id, 'refused')->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(1, Execution::query()->where('active_slot', 1)->count());

        // A later read that proves it.
        $this->report($this->employee, $id, 'verified')->assertOk()->assertJsonPath('execution.state', 'verified');
    }

    /** A page that crashed after the grant may have sent the write: time never releases it. */
    public function test_an_unreported_claim_is_never_released_by_time(): void
    {
        $this->claim($this->employee)->assertCreated();
        $this->claim($this->colleague)->assertStatus(409)->assertJsonPath('hold', 'in_progress');

        $this->travel(Execution::LEASE_SECONDS + 1)->seconds();
        $this->claim($this->colleague)->assertStatus(409)->assertJsonPath('hold', 'unresolved');
        $this->travel(1)->days();
        $this->claim($this->employee)->assertStatus(409)->assertJsonPath('hold', 'unresolved');
        $this->assertSame(1, Execution::query()->count());
    }

    public function test_only_the_claimant_reports(): void
    {
        $id = $this->claim($this->employee)->assertCreated()->json('execution.id');

        $this->report($this->colleague, $id, 'refused')->assertStatus(404)->assertJsonPath('code', 'plan_change_execution_not_found');
        $this->report($this->employee, (string) Str::uuid(), 'refused')->assertStatus(404);
        $this->report($this->employee, $id, 'finished')->assertStatus(422);
        $this->report($this->employee, $id, 'refused', ['body' => 'x'])->assertStatus(422);
        $this->assertSame('claimed', Execution::query()->sole()->state);
    }

    // ---- a read proves it ------------------------------------------------------------------

    /**
     * The Extension's follow-up (or the immediate sync) under the execution's
     * correlation, by its claimant, reading the line active on the target:
     * verified. Another person's sync, a sync without the correlation, or one
     * reading the old plan proves nothing. The request stays the Operator's.
     */
    public function test_a_live_sync_that_reads_the_target_under_the_correlation_verifies_it(): void
    {
        config(['starlink_helper.provider_sync.mode' => 'live', 'starlink_helper.provider_sync.alerts' => false]);
        $response = $this->claim($this->employee)->assertCreated();
        $id = $response->json('execution.id');
        $correlation = $response->json('execution.correlation_id');
        $this->report($this->employee, $id, 'verification_unknown')->assertOk();

        $this->sync($this->employee, 'cy-consumer-subscription-roam-100-0526', $correlation)->assertOk();
        $this->sync($this->colleague, 'cy-consumer-subscription-mini-mobile-regional-increased-0526', $correlation)->assertOk();
        $this->sync($this->employee, 'cy-consumer-subscription-mini-mobile-regional-increased-0526', null)->assertOk();
        // The target package read only from Starlink's words proves nothing
        // (0.10.8): the write went to a known id, and only that id read back
        // says where the line is.
        $this->sync($this->employee, 'cy-consumer-subscription-roam-unlimited-0726', $correlation, 'Roam - Unlimited')->assertOk();
        $this->assertSame('verification_unknown', Execution::query()->sole()->state, 'something other than the proof verified it');

        $this->sync($this->employee, 'cy-consumer-subscription-mini-mobile-regional-increased-0526', $correlation)->assertOk()->assertJsonPath('success', true);
        $row = Execution::query()->sole();
        $this->assertSame('verified', $row->state);
        $this->assertSame('provider_sync', $row->verified_via);
        $this->assertSame('pending', $this->request->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.plan_change.execution_verified_by_sync']);
    }

    public function test_a_refusal_writes_nothing(): void
    {
        $before = DB::table('intake_plan_change_executions')->count();
        $request = $this->request->fresh()->getAttributes();

        $this->claim($this->employee, ['command_revision' => 5])->assertStatus(409);
        $this->claim($this->employee, ['request_reference' => 'PLN9999'])->assertStatus(409);

        $this->assertSame($before, DB::table('intake_plan_change_executions')->count());
        $this->assertSame($request, $this->request->fresh()->getAttributes());
    }

    /**
     * The execution row is the only durable record that a Starlink write was
     * granted or made. Requests are soft-deleted — the record stays — and a
     * hard delete is refused rather than cascading it away.
     */
    public function test_a_request_with_an_execution_keeps_it_through_a_delete(): void
    {
        $this->claim($this->employee)->assertCreated();

        $this->request->delete();
        $this->assertSoftDeleted('intake_submissions', ['id' => $this->request->id]);
        $this->assertSame(1, Execution::query()->count());

        try {
            $this->request->forceDelete();
            $this->fail('a request with an execution was hard-deleted');
        } catch (QueryException) {
            $this->assertSame(1, Execution::query()->count());
        }
    }

    /**
     * The executor of a write still in flight cannot be deleted: only the
     * claimant may report its result. It used to be refused for ANY execution,
     * as request history; deletion now keeps the account as a tombstone, so a
     * finished execution stays attributed and no longer refuses (2026-10-15).
     */
    public function test_an_executor_is_not_deleted_from_under_their_execution(): void
    {
        $this->claim($this->employee)->assertCreated();
        $deletions = app(UserDeletionService::class);

        $admin = $this->user(User::ROLE_ADMIN);
        $impact = $deletions->impact($admin, $this->employee);
        $this->assertFalse($impact['can_delete']);
        $this->assertContains(['type' => 'plan_change_in_progress', 'count' => 1], $impact['blockers']);

        // Reported: history, kept and still naming them, and no longer a reason.
        Execution::query()->update(['state' => 'verified']);
        $this->assertTrue($deletions->impact($admin, $this->employee)['can_delete']);
    }

    // ---- helpers ---------------------------------------------------------------------------

    private function northEmployee(): User
    {
        $user = $this->user(User::ROLE_EMPLOYEE);
        $user->forceFill(['account_scope_mode' => 'restricted'])->save();
        $this->grant($user, ['classification_id' => $this->north->id]);

        return $user->fresh();
    }

    /** @param array<string,mixed> $columns */
    private function planChange(array $columns): IntakeSubmission
    {
        return IntakeSubmission::create($columns + [
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => '101',
            'sender_telegram_id' => '880100',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'priority' => 'normal',
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
    }

    /** @return array{alias_evidence: list<array{source: string, email: string}>} */
    private function evidence(string $local): array
    {
        return ['alias_evidence' => [['source' => 'auth_user', 'email' => $local.'@shamstar.site']]];
    }

    /** @param array<string,mixed> $overrides */
    private function claim(User $user, array $overrides = []): TestResponse
    {
        $body = $overrides + $this->evidence('ahmadsyria101') + [
            'request_reference' => 'PLN0101',
            'command_revision' => 0,
            'current_package' => '100gb',
            'target_package' => 'unlimited',
            'current_product_id' => self::CY_100,
            'target_product_id' => self::CY_UNLIMITED,
            'service_line_id' => 'SL-101-1',
            'subscription_reference_id' => 'SUB-101-1',
        ];

        return $this->withToken($this->token($user))->postJson(self::CLAIM, $body);
    }

    /** @param array<string,mixed>|null $details */
    private function report(User $user, string $id, string $outcome, ?array $details = null): TestResponse
    {
        return $this->withToken($this->token($user))->postJson(self::CLAIM.'/'.$id.'/result', array_filter(['outcome' => $outcome, 'details' => $details], static fn ($v) => $v !== null));
    }

    private function sync(User $user, string $productId, ?string $correlation, string $description = 'Roam', string $serviceLineId = 'SL-101-1', string $subscriptionReferenceId = 'SUB-101-1', bool $omitDelayedProductId = false, ?string $delayedProductId = null): TestResponse
    {
        // The provider's three delayed-change answers: present-null (no pending
        // change) by default, a product id for a pending change, or the key
        // omitted the way 0.20.0 does for an undefined/malformed value.
        $subscription = ['product_id' => $productId, 'product_description' => $description, 'subscription_reference_id' => $subscriptionReferenceId, 'delayed_product_id' => $delayedProductId, 'active' => true, 'is_suspended' => false, 'is_paused' => false];
        if ($omitDelayedProductId) {
            unset($subscription['delayed_product_id']);
        }
        $payload = [
            'snapshot_version' => 1,
            'client_operation_id' => (string) Str::uuid(),
            'extension_version' => '0.10.5',
            'observed_at' => now()->toIso8601String(),
            'account' => ['provider_account_reference' => 'ACC-101-1', 'account_name' => 'NORTH', 'account_name_source' => 'provider_account'],
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'service_line' => [
                'service_line_id' => $serviceLineId, 'account_reference_id' => 'ACC-101-1', 'terminal_status' => 'selected',
                'terminal' => ['dish_serial_number' => '4PBA00000101', 'kit_number' => null, 'user_terminal_id' => null],
                'subscription' => $subscription,
            ],
            'billing' => null,
            'billing_contacts' => null,
            'read_errors' => [],
        ] + ($correlation === null ? [] : ['correlation_id' => $correlation]);

        return $this->withToken($this->token($user))->postJson('/api/starlink/operations/provider-sync', $payload);
    }

    private function token(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }

    /** @param array<string,int|string> $columns */
    private function grant(User $user, array $columns): void
    {
        $row = new UserScopeGrant;
        $row->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }
}
