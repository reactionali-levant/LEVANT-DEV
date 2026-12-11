<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\DataBlockCurrentConfiguration;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAccountContext;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryMessage;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Plans\DataBlockPlanFixture;

/**
 * Priority (data-block) writes: BUILT, and granted only while
 * `PLANS_DATA_BLOCK_WRITES_ENABLED` is on (owner, 2026-10-31). Every case here
 * runs with that flag on, except the one that proves "off" refuses exactly as
 * before — nothing here reaches Starlink, and no real-provider behaviour is
 * claimed: the grant, its refusals, the blocks it names and how a READ proves
 * it are what is pinned.
 *
 *   switch     a line on a fixed plan to a published Priority configuration;
 *              the line has no pool; the configuration's blocks by product
 *   recurring  the same Priority plan, another configuration: from the one
 *              LEVANT and Starlink agree it is on, next cycle only, nothing
 *              already scheduled; proven only when THIS cycle holds the blocks
 *
 * Shaped like M2049 (read-only capture, 2026-10-31).
 */
final class DataBlockPlanChangeExecutionTest extends AccessControlTestCase
{
    use DataBlockPlanFixture;

    private const CLAIM = '/api/starlink/operations/plan-change/executions';

    private const ROAM = 'cy-consumer-subscription-roam-100-0526';

    private const BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const B50 = 'cy-consumer-local-priority-50gb-data-block';

    private const B500 = 'cy-consumer-local-priority-500gb-data-block';

    private const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';

    private User $employee;

    private CommercialPlan $roam;

    private CommercialPlanPrice $roamPrice;

    private CommercialPlan $priority;

    private CommercialPlanConfiguration $one;

    private CommercialPlanConfiguration $two;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
        config()->set('accounts.automated_plan_change_enabled', true);
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('accounts.configurable_plan_change_enabled', true);
        config()->set('accounts.dynamic_plan_scheduled_writes_enabled', true);
        config()->set('accounts.data_block_writes_enabled', true);
        // The validation's line, named: the flag reaches no other account.
        config()->set('accounts.data_block_writes_accounts', '101');
        config()->set('starlink_helper.provider_sync.mode', 'live');

        $this->employee = $this->user(User::ROLE_EMPLOYEE);
        $this->employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $this->employee->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();
        $this->employee = $this->employee->fresh();

        $this->roam = CommercialPlan::forceCreate([
            'key' => 'roam-100', 'name_ar' => 'باقة 100', 'data_allowance_gb' => 100, 'status' => 'active',
            'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true,
        ]);
        $roamProduct = ProviderProduct::forceCreate(['product_id' => self::ROAM, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'data_allowance_gb' => 100]);
        CommercialPlanProductMap::create(['commercial_plan_id' => $this->roam->id, 'provider_product_id' => $roamProduct->id, 'region_code' => 'CY', 'direction' => 'both']);
        $this->roamPrice = CommercialPlanPrice::create(['commercial_plan_id' => $this->roam->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 6500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);

        $this->priority = $this->dataBlockPlan(rules: [50 => [0, 40], 500 => [0, 40]], productId: self::BASE);
        $this->priority->forceFill(['plan_change_immediate_enabled' => true, 'plan_change_next_cycle_enabled' => true])->save();
        foreach ([50 => self::B50, 500 => self::B500] as $size => $id) {
            $block = ProviderProduct::forceCreate(['product_id' => $id, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK]);
            app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $this->priority, [
                'block_size_gb' => $size, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $block->id,
            ]);
        }
        $this->basePrice($this->priority, '40.00');
        $this->blockPrice($this->priority, 50, '20.00');
        $this->blockPrice($this->priority, 500, '100.00');
        $this->one = $this->publishedConfiguration($this->priority, [500 => 1], newActivation: false, planChange: true);
        $this->two = $this->publishedConfiguration($this->priority, [500 => 2], newActivation: false, planChange: true);
    }

    // ---- switch to Priority ----------------------------------------------------------------

    public function test_a_switch_to_priority_grants_the_configurations_blocks_and_applies_its_quote_when_verified(): void
    {
        $request = $this->switchRequest();
        $selection = $request->payload['commercial_selection'];

        $claimed = $this->claim($this->switchBody($request))->assertCreated()
            ->assertJsonPath('execution.data_blocks.kind', Execution::KIND_DATA_BLOCK_SWITCH)
            ->assertJsonPath('execution.data_blocks.base_product_id', self::BASE)
            ->assertJsonPath('execution.data_blocks.data_pool_id', null);
        // The configuration's blocks by product, counts above zero: never the client's.
        $this->assertSame([['product_id' => self::B500, 'count' => 1]], $claimed->json('execution.data_blocks.blocks'));
        $this->assertSame('65.00', (string) $this->n1->fresh()->financial_value_amount, 'a grant moves no money');

        // The claimant's word verifies nothing here: until 2026-10-31 a bare
        // `verified` report applied the quote on a read only the claimant saw.
        $this->report($claimed->json('execution.id'), 'verified')->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(Execution::STATE_CLAIMED, Execution::query()->sole()->state);
        $this->assertNull($this->n1->fresh()->commercial_price_quote_id, 'priced on the claimant\'s word');
        // What the Extension reports instead, then the sync that proves it.
        $this->report($claimed->json('execution.id'), 'verification_unknown')->assertOk()
            ->assertJsonPath('execution.state', Execution::STATE_VERIFICATION_UNKNOWN);
        $this->assertSame(Execution::KIND_DATA_BLOCK_SWITCH, AuditEvent::query()->where('action', 'intake.plan_change.execution_reported')->latest('id')->first()->metadata['execution_kind']);
        $this->sync(self::BASE, [self::B500 => 1], [self::B500 => 1], $claimed->json('execution.correlation_id'))->assertOk();
        $this->assertSame(Execution::STATE_VERIFIED, Execution::query()->sole()->state);

        $account = $this->n1->fresh();
        $this->assertSame([$this->priority->id, null, $selection['quote_id']],
            [(int) $account->commercial_plan_id, $account->commercial_plan_price_id, (int) $account->commercial_price_quote_id],
            'the account is billed from the configuration\'s quote alone');
        $applied = AuditEvent::query()->where('action', 'account.commercial_plan_applied')->latest('id')->first();
        $this->assertSame([$this->roam->id, $this->roamPrice->id, null], [$applied->metadata['previous_plan_id'], $applied->metadata['previous_price_id'], $applied->metadata['previous_quote_id']]);
        $this->assertSame([['prior_state', $this->roamPrice->id, null, null], ['plan_change_execution', null, $selection['quote_id'], Execution::query()->sole()->public_id]],
            AccountCommercialPlanPeriod::query()->where('starlink_account_id', $account->id)->orderBy('id')->get()->map(fn (AccountCommercialPlanPeriod $p): array => [$p->source, $p->commercial_plan_price_id, $p->commercial_price_quote_id, $p->source_reference])->all());
    }

    public function test_the_write_flag_reaches_only_the_accounts_named_for_it(): void
    {
        foreach (['', '102, 103'] as $listed) {
            config()->set('accounts.data_block_writes_accounts', $listed);
            Execution::query()->delete();
            IntakeSubmission::query()->update(['status' => IntakeSubmission::STATUS_DONE]);
            $request = $this->switchRequest();
            $this->claim($this->switchBody($request))->assertStatus(409);
            $this->assertSame('data_block_account_not_allowed', $this->lastRefusal(), "listed: «{$listed}»");
            // ... and the panel is told nothing it could act on.
            $this->assertArrayNotHasKey('data_blocks', app(OperationsAccountContext::class)->describe($this->employee, $this->n1->fresh())['details']['open_plan_change']);
            $this->assertArrayNotHasKey('commercial_plan_id', $this->offeredBase(), 'the panel drew a write the claim refuses');
        }
        $this->assertSame(0, Execution::count());

        // Control: named among others, the panel draws it and the claim is granted.
        config()->set('accounts.data_block_writes_accounts', '102, 101');
        $this->assertSame($this->priority->id, $this->offeredBase()['commercial_plan_id'] ?? null);
        $this->claim($this->switchBody($this->switchRequest()))->assertCreated();
    }

    public function test_the_master_kill_switch_refuses_a_data_block_claim_even_with_every_block_flag_on(): void
    {
        // Every data-block write flag is on (setUp). The master automated
        // plan-change kill-switch still withholds the grant when off: it sits
        // above all the per-feature flags, so no data-block write slips past it.
        config()->set('accounts.automated_plan_change_enabled', false);
        $this->claim($this->switchBody($this->switchRequest()))
            ->assertStatus(409)
            ->assertJsonPath('code', 'plan_change_automation_disabled');
        $this->assertSame(0, Execution::count());

        // Control: on, the same data-block claim is granted.
        config()->set('accounts.automated_plan_change_enabled', true);
        $this->claim($this->switchBody($this->switchRequest()))->assertCreated();
    }

    public function test_one_data_block_write_is_in_flight_per_account_whatever_request_it_serves(): void
    {
        $first = $this->recurringRequest();
        $claimed = $this->claim($this->recurringBody($first))->assertCreated();
        $this->report($claimed->json('execution.id'), 'scheduled')->assertOk();

        // A second request for the same change, judged on the pool as it was
        // read before the first was written.
        $second = $this->submission($first->payload);
        $this->claim($this->recurringBody($second))->assertStatus(409);
        $this->assertSame('data_block_execution_open', $this->lastRefusal());
        $this->assertSame(1, Execution::count());
    }

    /**
     * What the grant decides, a client does not say: each data-block key is
     * refused by name, never dropped (2026-10-31 review) — the eligibility's
     * own `data_pool_id` is evidence and stays accepted (the control).
     */
    public function test_a_client_naming_what_the_grant_decides_is_refused_by_name(): void
    {
        $request = $this->recurringRequest();
        foreach (['data_blocks' => ['kind' => 'recurring'], 'blocks' => [['product_id' => self::B500, 'count' => 9]], 'target_blocks' => [],
            'execution_kind' => 'data_block_recurring', 'base_product_id' => self::BASE, 'data_pool_id' => self::POOL,
            'current_configuration_id' => $this->one->id, 'target_configuration_id' => $this->two->id, 'quote_id' => 1, 'commercial_price_quote_id' => 1] as $key => $value) {
            $this->claim($this->recurringBody($request) + [$key => $value])
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors([$key], 'errors');
        }
        $this->assertSame(0, Execution::count());
        $this->claim($this->recurringBody($request))->assertCreated();
    }

    public function test_while_the_write_flag_is_off_every_data_block_claim_is_refused_as_before(): void
    {
        config()->set('accounts.data_block_writes_enabled', false);
        $this->claim($this->switchBody($this->switchRequest()))->assertStatus(409)->assertJsonPath('code', 'plan_change_not_claimable');
        $this->assertSame('configurable_execution_unproven', $this->lastRefusal());

        Execution::query()->delete();
        IntakeSubmission::query()->update(['status' => IntakeSubmission::STATUS_DONE]);
        $this->claim($this->recurringBody($this->recurringRequest()))->assertStatus(409);
        $this->assertSame('configurable_execution_unproven', $this->lastRefusal());
        $this->assertSame(0, Execution::count());
    }

    public static function switchRefusals(): array
    {
        return ['a line with a pool' => ['line_has_pool', 'data_pool_present'],
            'a pool read on the line' => ['pool_reading', 'data_pool_present'],
            'a size with no product' => ['unmapped_block', 'block_product_unmapped'],
            'no reading of the line\'s pool at all' => ['no_pool_reading', 'data_pool_unread'],
            'the configuration unpublished' => ['unpublished_configuration', 'commercial_selection_changed'],
            'more of one size than Starlink takes' => ['over_limit', 'block_quantity_unsupported'],
            'a frozen configuration with no block' => ['empty_quote', 'configuration_has_no_block'],
            'a price moved since filing' => ['price_moved', 'commercial_selection_changed'],
            'another line' => ['other_line', 'service_line_changed'],
            'a target product of another plan' => ['wrong_target_sku', 'provider_identity_changed']];
    }

    #[DataProvider('switchRefusals')]
    public function test_a_switch_is_refused_by_name_when_its_line_or_configuration_moved(string $case, string $reason): void
    {
        $request = $this->switchRequest();
        $body = $this->switchBody($request);
        match ($case) {
            'line_has_pool' => $body['eligibility']['data_pool_id'] = self::POOL,
            'pool_reading' => $this->poolReading([self::B500 => 1], [self::B500 => 1]),
            'unmapped_block' => $this->priority->blockRules()->where('block_size_gb', 500)->update(['provider_product_id' => null]),
            'no_pool_reading' => AccountProviderDataPoolReading::query()->delete(),
            'unpublished_configuration' => $this->one->forceFill(['published_plan_change' => false])->save(),
            'over_limit' => DB::table('commercial_price_quotes')->where('id', $request->payload['commercial_selection']['quote_id'])->update(['block_quantities' => json_encode(['500' => 41])]),
            'empty_quote' => DB::table('commercial_price_quotes')->where('id', $request->payload['commercial_selection']['quote_id'])->update(['block_quantities' => json_encode(['50' => 0, '500' => 0])]),
            'price_moved' => $request->forceFill(['payload' => array_replace_recursive($request->payload, ['commercial_selection' => ['sell_price_minor' => 1]])])->save(),
            'other_line' => $body['service_line_id'] = 'SL-999-9',
            'wrong_target_sku' => $body['target_product_id'] = self::ROAM,
        };

        $this->claim($body)->assertStatus(409);
        $this->assertSame($reason, $this->lastRefusal());
        $this->assertSame(0, Execution::count());
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function foreignBlocks(): array
    {
        return ['a Global block behind the Local plan' => ['cy-consumer-global-priority-500gb-data-block', 'CY', 'block_product_family_mismatch'],
            'the Local block read in another region' => [self::B500, 'GR', 'block_product_region_mismatch']];
    }

    /**
     * A block that does not belong with the line's base — stored before the
     * admin rule, or behind it — is neither drawn on the panel nor granted:
     * the server's check, against the base the write is for.
     */
    #[DataProvider('foreignBlocks')]
    public function test_a_block_of_another_family_or_region_is_never_drawn_or_granted(string $productId, string $region, string $reason): void
    {
        $request = $this->switchRequest();
        $foreign = ProviderProduct::forceCreate(['product_id' => $productId, 'region_code' => $region, 'product_type' => ProviderProduct::TYPE_DATA_BLOCK]);
        $this->priority->blockRules()->where('block_size_gb', 500)->update(['provider_product_id' => $foreign->id]);

        $this->assertArrayNotHasKey('data_blocks', app(OperationsAccountContext::class)->describe($this->employee, $this->n1->fresh())['details']['open_plan_change']);
        $this->claim($this->switchBody($request))->assertStatus(409);
        $this->assertSame($reason, $this->lastRefusal());
        $this->assertSame(0, Execution::count());
    }

    public function test_leaving_priority_for_a_fixed_plan_is_not_built_and_is_refused_by_name(): void
    {
        $this->recurringRequest();
        IntakeSubmission::query()->update(['status' => IntakeSubmission::STATUS_DONE]);
        $intent = PlanChangeIntent::commercial($this->priority, $this->roam);
        $request = $this->submission($intent->payload() + ['commercial_selection' => [
            'plan_id' => $this->roam->id, 'price_id' => $this->roamPrice->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 6500, 'plan_name_ar' => 'باقة 100', 'plan_change_timing' => 'immediate',
        ]]);

        $this->claim($this->body($request, $this->priority->id, $this->roam->id, self::BASE, self::ROAM, 'immediate', self::POOL))->assertStatus(409);
        $this->assertSame('data_block_transition_unsupported', $this->lastRefusal());

        // Priority to ANOTHER data-block plan (Local → Global) is no switch:
        // the panel is not told one, and the claim refuses it by name.
        IntakeSubmission::query()->update(['status' => IntakeSubmission::STATUS_DONE]);
        $global = $this->dataBlockPlan(key: 'global-priority', rules: [500 => [0, 40]], productId: 'cy-consumer-global-priority-terminal-access-fee');
        $global->forceFill(['plan_change_immediate_enabled' => true])->save();
        $globalBlock = ProviderProduct::forceCreate(['product_id' => 'cy-consumer-global-priority-500gb-data-block', 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK]);
        app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $global, [
            'block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $globalBlock->id,
        ]);
        $this->basePrice($global, '150.00');
        $this->blockPrice($global, 500, '200.00');
        $globalOne = $this->publishedConfiguration($global, [500 => 1], newActivation: false, planChange: true);
        $offer = collect(app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('plan_change', 'USD', '101'))->firstWhere('configuration.id', $globalOne->id);
        $selection = app(CustomerPlanSelection::class);
        $toGlobal = $this->submission(PlanChangeIntent::commercial($this->priority, $global)->payload() + ['commercial_selection' => $selection->freezeConfiguration(
            $selection->configurationSnapshot($global->id, $globalOne->id, $offer['price']['pricing_token'], 'plan_change', 'USD', '101', 'immediate'), 'plan_change', 'USD', '101')]);
        $this->assertArrayNotHasKey('data_blocks', app(OperationsAccountContext::class)->describe($this->employee, $this->n1->fresh())['details']['open_plan_change']);
        $this->claim($this->body($toGlobal, $this->priority->id, $global->id, self::BASE, 'cy-consumer-global-priority-terminal-access-fee', 'immediate', self::POOL))->assertStatus(409);
        $this->assertSame('data_block_transition_unsupported', $this->lastRefusal());

        // A configuration selection between two FIXED plans is no data-block
        // change either: refused by the same name, not left to the quote check.
        IntakeSubmission::query()->update(['status' => IntakeSubmission::STATUS_DONE]);
        $other = CommercialPlan::forceCreate(['key' => 'roam-200', 'name_ar' => 'باقة 200', 'data_allowance_gb' => 200, 'status' => 'active',
            'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
        $this->n1->forceFill(['commercial_plan_id' => $this->roam->id, 'commercial_plan_price_id' => $this->roamPrice->id, 'commercial_price_quote_id' => null])->saveQuietly();
        $this->planReading(self::ROAM);
        $forged = ['plan_id' => $other->id] + $this->selection($this->one, 'immediate');
        $fixed = $this->submission(PlanChangeIntent::commercial($this->roam, $other)->payload() + ['commercial_selection' => $forged]);
        $this->claim($this->body($fixed, $this->roam->id, $other->id, self::ROAM, self::BASE, 'immediate', null))->assertStatus(409);
        $this->assertSame('data_block_transition_unsupported', $this->lastRefusal());
        $this->assertSame(0, Execution::count());
    }

    // ---- monthly blocks --------------------------------------------------------------------

    public function test_a_change_of_monthly_blocks_is_granted_next_cycle_and_proven_only_when_this_cycle_holds_it(): void
    {
        $request = $this->recurringRequest();
        $selection = $request->payload['commercial_selection'];

        $claimed = $this->claim($this->recurringBody($request))->assertCreated()
            ->assertJsonPath('execution.data_blocks.kind', Execution::KIND_DATA_BLOCK_RECURRING)
            ->assertJsonPath('execution.data_blocks.data_pool_id', self::POOL);
        // Every size the plan sells, zeros included: the whole set is re-stated.
        $this->assertSame([['product_id' => self::B50, 'count' => 0], ['product_id' => self::B500, 'count' => 2]], $claimed->json('execution.data_blocks.blocks'));

        $this->report($claimed->json('execution.id'), 'scheduled')->assertOk();
        $this->assertSame(Execution::STATE_SCHEDULED, Execution::query()->sole()->state);

        // A sync on the same product, the old blocks still this cycle's: the
        // product alone proves nothing — the change has not happened yet.
        $this->sync(self::BASE, [self::B500 => 2], [self::B500 => 1])->assertOk();
        $this->assertSame(Execution::STATE_SCHEDULED, Execution::query()->sole()->state);
        $this->assertNotSame($selection['quote_id'], (int) $this->n1->fresh()->commercial_price_quote_id);

        // The next cycle: this cycle's blocks are the new ones.
        $this->sync(self::BASE, [self::B500 => 2], [self::B500 => 2])->assertOk();
        $this->assertSame(Execution::STATE_VERIFIED, Execution::query()->sole()->state);
        $this->assertSame($selection['quote_id'], (int) $this->n1->fresh()->commercial_price_quote_id);

        // Data Entry is told the move by name, from the execution's snapshot
        // — which, like any intent alone, carries no selection.
        $intent = PlanChangeIntent::fromPayload($request->payload);
        $this->assertSame($intent?->payload(), PlanChangeIntent::fromPayload($intent?->payload())?->payload(), 'a configuration change does not read back as itself');
        $move = app(DataEntryMessage::class)->packageMove(Execution::query()->sole());
        $this->assertSame($intent->currentLabel().' ← '.$intent->targetLabel(), $move);
        $this->assertNotSame('— ← —', $move);
        // ... and so for a manual completion of the same request.
        $manual = (new ActivationDataEntryTask)->forceFill(['operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE, 'plan_change_completion' => [
            'source' => ActivationDataEntryTask::PLAN_CHANGE_SOURCE_MANUAL_COMPLETION, 'account_number' => '101', 'submission_reference' => $request->reference,
            ...$intent->payload(),
        ]]);
        $this->assertStringContainsString($intent->currentLabel().' ← '.$intent->targetLabel(), app(DataEntryMessage::class)->forPlanChange($manual, null));
    }

    /**
     * A switch whose answer was lost is proven by the claimant's correlated
     * sync — and only by its BLOCKS: the product-based proof, which would
     * accept the base alone, never takes a data-block execution.
     */
    public function test_a_lost_answer_is_proven_by_the_claimants_sync_only_when_its_blocks_hold(): void
    {
        $request = $this->switchRequest();
        $claimed = $this->claim($this->switchBody($request))->assertCreated();
        $this->report($claimed->json('execution.id'), 'verification_unknown')->assertOk();
        $correlation = $claimed->json('execution.correlation_id');

        $this->sync(self::BASE, [self::B500 => 3], [self::B500 => 3], $correlation)->assertOk();
        $this->assertSame(Execution::STATE_VERIFICATION_UNKNOWN, Execution::query()->sole()->state, 'the base alone proved a data-block switch');
        $this->assertNotSame($request->payload['commercial_selection']['quote_id'], (int) $this->n1->fresh()->commercial_price_quote_id);

        $this->sync(self::BASE, [self::B500 => 1], [self::B500 => 1], $correlation)->assertOk();
        $this->assertSame(Execution::STATE_VERIFIED, Execution::query()->sole()->state);
        $this->assertSame($request->payload['commercial_selection']['quote_id'], (int) $this->n1->fresh()->commercial_price_quote_id);
    }

    public static function recurringRefusals(): array
    {
        return ['another pool claimed' => ['pool_claimed', 'data_pool_changed'],
            'no pool read' => ['no_pool_reading', 'data_pool_changed'],
            'a change already scheduled' => ['pending', 'data_block_change_pending'],
            'the line moved to other blocks' => ['moved', 'current_configuration_changed'],
            'an immediate change' => ['immediate', 'commercial_selection_changed'],
            'another base' => ['other_base', 'provider_identity_changed'],
            // Mapped to the same plan, so every lookup agrees; only "a monthly
            // change keeps its product" refuses it.
            'another base of the same plan' => ['second_base', 'provider_identity_changed']];
    }

    #[DataProvider('recurringRefusals')]
    public function test_a_change_of_blocks_is_refused_by_name_when_starlink_and_levant_do_not_agree(string $case, string $reason): void
    {
        $request = $this->recurringRequest();
        $body = $this->recurringBody($request);
        match ($case) {
            'pool_claimed' => $body['eligibility']['data_pool_id'] = 'DP-DF-00000000',
            'no_pool_reading' => AccountProviderDataPoolReading::query()->delete(),
            // Renews what LEVANT sold, but this cycle holds something else: a
            // change Starlink already has scheduled.
            'pending' => $this->poolReading([self::B500 => 1], [self::B500 => 2]),
            'moved' => $this->poolReading([self::B500 => 3], [self::B500 => 3]),
            'immediate' => $request->forceFill(['payload' => array_replace_recursive($request->payload, ['commercial_selection' => ['plan_change_timing' => 'immediate']])])->save(),
            'other_base' => $body['target_product_id'] = self::ROAM,
            'second_base' => $body['target_product_id'] = $this->secondBase(),
        };

        $this->claim($body)->assertStatus(409);
        $this->assertSame($reason, $this->lastRefusal());
        $this->assertSame(0, Execution::count());
    }

    /**
     * The claim reads this cycle by the one rule, at the reading's own time
     * (ProviderDataBlockCycle): a previous cycle's block Starlink left
     * unarchived is no part of it — so it neither refuses a healthy line as
     * "change pending" nor stands in for what renews — and a cycle that cannot
     * be judged refuses by its own reason.
     */
    public function test_a_claim_judges_this_cycle_at_the_readings_time_and_refuses_what_it_cannot_judge(): void
    {
        $block = fn (string $type = 'RecurringPerBillingCycle', ?string $expires = 'future', int $count = 1): array => ['product_id' => self::B500, 'count' => $count, 'bytes' => null,
            'type' => $type, 'starts_at' => null] + ($expires === null ? [] : ['expires_at' => $expires === 'future' ? now()->addWeeks(3)->toISOString() : $expires]);
        $expired = now()->subWeek()->toISOString();
        foreach ([
            'only a previous cycle\'s block' => [[$block(expires: $expired)], 'current_cycle_empty'],
            'a block of a type nobody has seen' => [[$block(), $block('Promotional')], 'current_cycle_block_type_unknown'],
            'a block with no expiry' => [[$block(expires: null)], 'current_cycle_block_undated'],
            'two renewing where one is reserved' => [[$block(count: 2)], 'data_block_change_pending'],
        ] as $case => [$current, $reason]) {
            // The request first (it reads the steady line), then the reading the claim sees.
            $request = $this->recurringRequest();
            $this->poolReading([self::B500 => 1], [], $current);
            $this->claim($this->recurringBody($request))->assertStatus(409);
            $this->assertSame($reason, $this->lastRefusal(), $case);
            $this->assertSame(0, Execution::count(), $case);
        }

        // Healthy: the same line with a previous cycle's block left beside the
        // current one is granted — the expired block is not counted twice.
        $request = $this->recurringRequest();
        $this->poolReading([self::B500 => 1], [], [$block(expires: $expired), $block()]);
        $this->claim($this->recurringBody($request))->assertCreated();
    }

    /**
     * A scheduled monthly change is proven only by THIS cycle's recurring
     * blocks at the sync's own read: blocks that had already expired, a block
     * of an unknown type or one with no expiry prove nothing, and neither does
     * a read with no time. The control proves it.
     */
    public function test_a_scheduled_change_is_proven_only_by_current_dated_typed_blocks(): void
    {
        $claimed = $this->claim($this->recurringBody($this->recurringRequest()))->assertCreated();
        $this->report($claimed->json('execution.id'), 'scheduled')->assertOk();
        $block = fn (string $type = 'RecurringPerBillingCycle', ?string $expires = 'future'): array => ['product_id' => self::B500, 'count' => 2, 'bytes' => 1_000_000_000_000,
            'type' => $type, 'starts_at' => null] + ($expires === null ? [] : ['expires_at' => $expires === 'future' ? now()->addWeeks(3)->toISOString() : $expires]);

        foreach ([
            'the target blocks, but already expired at the read' => [$block(expires: now()->subMinute()->toISOString())],
            'the target blocks beside a block of an unknown type' => [$block(), ['product_id' => self::B50, 'count' => 1, 'bytes' => null, 'type' => 'Promotional', 'expires_at' => now()->addWeeks(3)->toISOString()]],
            'the target blocks with no expiry' => [$block(expires: null)],
        ] as $case => $current) {
            $this->sync(self::BASE, [self::B500 => 2], [], null, $current)->assertOk();
            $this->assertSame(Execution::STATE_SCHEDULED, Execution::query()->sole()->state, $case);
        }
        // A read with no time proves nothing either (the service, as a sync calls it).
        $execution = Execution::query()->sole();
        DB::transaction(fn () => app(PlanChangeExecutionService::class)->confirmDataBlocksFromLiveSync(
            $this->n1, $this->employee, null, self::BASE, 'SL-101-1', 'SUB-101-1', true,
            ['data_pool_id' => self::POOL, 'read_error' => null, 'current_cycle' => [$block()]], null));
        $this->assertSame(Execution::STATE_SCHEDULED, $execution->fresh()->state, 'a read with no time');

        // Control: the target blocks, current, typed and dated — verified.
        $this->sync(self::BASE, [self::B500 => 2], [], null, [$block()])->assertOk();
        $this->assertSame(Execution::STATE_VERIFIED, Execution::query()->sole()->state);
    }

    public function test_a_monthly_change_is_offered_only_from_a_confirmed_configuration_and_only_next_cycle(): void
    {
        $this->recurringRequest();
        $resolver = app(PlanChangeIntentResolver::class);
        $intent = $resolver->resolve($this->n1->fresh(), $this->priority->id, $this->two->id);
        $this->assertTrue($intent?->isConfigurationChange());
        $this->assertSame([$this->one->id, $this->two->id], [$intent->currentConfigurationId, $intent->targetConfigurationId]);
        $this->assertNull($resolver->resolve($this->n1->fresh(), $this->priority->id, $this->one->id), 'the configuration it is on');
        $this->assertNull($resolver->resolve($this->n1->fresh(), $this->priority->id), 'the same plan without a configuration');

        // New boundary (manual commercial workflow, 2026-11-01): the manual flow
        // resolves the current configuration from LEVANT's OWN stored quote, so a
        // provider reading that renews OTHER blocks neither hides nor blocks the
        // configuration change. The AUTOMATED path keeps the provider-agreement
        // guard — asserted right after.
        $this->poolReading([self::B500 => 3], [self::B500 => 3]);
        $this->assertTrue($resolver->resolve($this->n1->fresh(), $this->priority->id, $this->two->id)?->isConfigurationChange());
        $this->assertNull(
            $resolver->currentConfiguration($this->n1->fresh(), $this->priority),
            'the automated path still requires the provider reading to agree with the sold quote',
        );

        $offer = ['plan' => ['id' => $this->priority->id], 'configuration' => ['id' => $this->two->id], 'timing_options' => ['immediate', 'next_cycle']];
        $this->assertSame(['next_cycle'], DataBlockCurrentConfiguration::offerTimings($offer, $this->priority, $this->one->id));
        $this->assertSame([], DataBlockCurrentConfiguration::offerTimings($offer, $this->priority, null));
        $this->assertSame([], DataBlockCurrentConfiguration::offerTimings(['configuration' => ['id' => $this->one->id]] + $offer, $this->priority, $this->one->id));
        $this->assertSame(['immediate', 'next_cycle'], DataBlockCurrentConfiguration::offerTimings($offer, $this->roam, null), 'another plan keeps its own');
        $this->assertSame([], DataBlockCurrentConfiguration::offerTimings(['timing_options' => ['immediate']] + $offer, $this->priority, $this->one->id));
    }

    public function test_the_worker_is_told_the_blocks_a_request_asks_for_and_what_the_line_is_on(): void
    {
        $this->recurringRequest();

        $details = app(OperationsAccountContext::class)->describe($this->employee, $this->n1->fresh())['details'];

        $this->assertSame(['kind' => 'recurring',
            'target' => [['product_id' => self::B50, 'count' => 0], ['product_id' => self::B500, 'count' => 2]],
            'current' => [['product_id' => self::B50, 'count' => 0], ['product_id' => self::B500, 'count' => 1]],
        ], $details['open_plan_change']['data_blocks']);
        $this->assertSame($this->two->id, $details['open_plan_change']['commercial_selection']['configuration_id']);
        $this->assertSame([$this->one->id, $this->two->id], [$details['open_plan_change']['current_configuration_id'], $details['open_plan_change']['target_configuration_id']]);
    }

    // ---- helpers ---------------------------------------------------------------------------

    private function switchRequest(string $timing = 'immediate'): IntakeSubmission
    {
        $this->n1->forceFill(['financial_value_amount' => '65', 'commercial_plan_id' => $this->roam->id, 'commercial_plan_price_id' => $this->roamPrice->id])->saveQuietly();
        $this->planReading(self::ROAM);
        // A 0.16.0+ sync of a Roam line records that it has no pool.
        AccountProviderDataPoolReading::query()->updateOrInsert(['starlink_account_id' => $this->n1->id], [
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1', 'data_pool_id' => null, 'observed_at' => now()->subMinute(),
        ]);
        $intent = PlanChangeIntent::commercial($this->roam, $this->priority);

        return $this->submission($intent->payload() + ['commercial_selection' => $this->selection($this->one, $timing)]);
    }

    private function recurringRequest(): IntakeSubmission
    {
        $sold = $this->selection($this->one, 'next_cycle');
        $this->n1->forceFill(['commercial_plan_id' => $this->priority->id, 'commercial_plan_price_id' => null, 'commercial_price_quote_id' => $sold['quote_id']])->saveQuietly();
        $this->planReading(self::BASE);
        $this->poolReading([self::B500 => 1], [self::B500 => 1]);
        $intent = app(PlanChangeIntentResolver::class)->resolve($this->n1->fresh(), $this->priority->id, $this->two->id);
        $this->assertNotNull($intent);

        return $this->submission($intent->payload() + ['commercial_selection' => $this->selection($this->two, 'next_cycle')]);
    }

    /** @return array<string,mixed> the request's frozen selection, quote included */
    private function selection(CommercialPlanConfiguration $configuration, string $timing): array
    {
        $offer = collect(app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('plan_change', 'USD', '101'))->firstWhere('configuration.id', $configuration->id);
        $this->assertNotNull($offer, 'the configuration is not offered');
        $selection = app(CustomerPlanSelection::class);
        $snapshot = $selection->configurationSnapshot($this->priority->id, $configuration->id, $offer['price']['pricing_token'], 'plan_change', 'USD', '101', $timing);

        return $selection->freezeConfiguration($snapshot, 'plan_change', 'USD', '101');
    }

    /** @param array<string,mixed> $payload */
    private function submission(array $payload): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'PLN'.random_int(1000, 9999), 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => '101', 'sender_telegram_id' => '880100',
            'status' => IntakeSubmission::STATUS_PENDING, 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'priority' => 'normal', 'payload' => $payload,
        ]);
    }

    /** @return array<string,mixed> what the panel says of the Priority base, offered on this line */
    private function offeredBase(): array
    {
        return app(OperationsAccountContext::class)->offeredPlans([['product_id' => self::BASE, 'product_description' => null]], $this->n1->fresh(), $this->employee)[0];
    }

    /** Another region's base, mapped to the same Priority plan. */
    private function secondBase(): string
    {
        $product = $this->classifiedProduct('gr-consumer-local-priority-terminal-access-fee', ProviderProduct::TYPE_DATA_BLOCK_BASE);
        CommercialPlanProductMap::create(['commercial_plan_id' => $this->priority->id, 'provider_product_id' => $product->id, 'region_code' => 'GR', 'direction' => 'both']);

        return $product->product_id;
    }

    private function planReading(string $product): void
    {
        AccountProviderPlanReading::query()->updateOrInsert(['starlink_account_id' => $this->n1->id], [
            'product_id' => $product, 'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1', 'observed_at' => now()->subMinute(),
        ]);
    }

    /**
     * @param  array<string,int>  $reserved
     * @param  array<string,int>  $thisCycle
     * @param  list<array<string,mixed>>|null  $current  explicit current-cycle blocks, in place of $thisCycle's
     */
    private function poolReading(array $reserved, array $thisCycle, ?array $current = null): void
    {
        AccountProviderDataPoolReading::query()->updateOrInsert(['starlink_account_id' => $this->n1->id], [
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1', 'data_pool_id' => self::POOL, 'base_product_id' => self::BASE,
            'recurring_blocks' => json_encode(array_map(fn ($id, $n) => ['product_id' => $id, 'units' => $n, 'unit_bytes' => null], array_keys($reserved), $reserved)),
            // Starlink dates every block: this cycle ends after the reading.
            'current_blocks' => json_encode($current ?? array_map(fn ($id, $n) => ['product_id' => $id, 'count' => $n, 'bytes' => null, 'type' => 'RecurringPerBillingCycle', 'starts_at' => null, 'expires_at' => now()->addWeeks(3)->toISOString()], array_keys($thisCycle), $thisCycle)),
            'observed_at' => now()->subMinute(),
        ]);
    }

    /** @return array<string,mixed> */
    private function switchBody(IntakeSubmission $request): array
    {
        return $this->body($request, $this->roam->id, $this->priority->id, self::ROAM, self::BASE, 'immediate', null);
    }

    /** @return array<string,mixed> */
    private function recurringBody(IntakeSubmission $request): array
    {
        return $this->body($request, $this->priority->id, $this->priority->id, self::BASE, self::BASE, 'next_cycle', self::POOL);
    }

    /** @return array<string,mixed> */
    private function body(IntakeSubmission $request, int $current, int $target, string $currentSku, string $targetSku, string $timing, ?string $pool): array
    {
        return ['alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'request_reference' => $request->reference, 'command_revision' => 0,
            'current_plan_id' => $current, 'target_plan_id' => $target,
            'current_product_id' => $currentSku, 'target_product_id' => $targetSku,
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1',
            'eligibility' => ['observed_at' => now()->toISOString(), 'timing' => $timing,
                'effective_at' => $timing === 'next_cycle' ? now()->addMonth()->toISOString() : null,
                'active' => true, 'is_paused' => false, 'is_suspended' => false,
                'pending_product_id' => null, 'delayed_product_id' => null, 'data_pool_id' => $pool],
        ];
    }

    /** @param array<string,mixed> $body */
    private function claim(array $body): TestResponse
    {
        return $this->withToken($this->token())->postJson(self::CLAIM, $body);
    }

    private function report(string $id, string $outcome): TestResponse
    {
        return $this->withToken($this->token())->postJson(self::CLAIM.'/'.$id.'/result', ['outcome' => $outcome]);
    }

    /**
     * @param  array<string,int>  $reserved
     * @param  array<string,int>  $thisCycle
     * @param  list<array<string,mixed>>|null  $current  explicit current-cycle blocks, in place of $thisCycle's
     */
    private function sync(string $product, array $reserved, array $thisCycle, ?string $correlationId = null, ?array $current = null): TestResponse
    {
        return $this->withToken($this->token())->postJson('/api/starlink/operations/provider-sync', [
            'snapshot_version' => 1, 'client_operation_id' => (string) Str::uuid(), 'extension_version' => '0.17.0',
            ...($correlationId === null ? [] : ['correlation_id' => $correlationId]),
            'observed_at' => now()->toIso8601String(),
            'account' => ['provider_account_reference' => 'ACC-101-1', 'account_name' => 'NORTH', 'account_name_source' => 'provider_account'],
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']],
            'service_line' => [
                'service_line_id' => 'SL-101-1', 'account_reference_id' => 'ACC-101-1', 'terminal_status' => 'selected',
                'terminal' => ['dish_serial_number' => '4PBA00000101', 'kit_number' => null, 'user_terminal_id' => null],
                'subscription' => ['product_id' => $product, 'product_description' => 'Local Priority', 'subscription_reference_id' => 'SUB-101-1',
                    'delayed_product_id' => null, 'active' => true, 'is_suspended' => false, 'is_paused' => false,
                    'data_pool_id' => self::POOL, 'delayed_data_pool_id' => null, 'consume_from_pool' => true],
            ],
            'data_pool' => [
                'data_pool_id' => self::POOL, 'base_product_id' => self::BASE, 'data_product_type' => 'Land', 'usage_limit_bytes' => null, 'automatic_top_up' => false,
                'recurring' => array_map(fn ($id, $n) => ['product_id' => $id, 'units' => $n, 'unit_bytes' => 500_000_000_000], array_keys($reserved), $reserved),
                'current_cycle' => $current ?? array_map(fn ($id, $n) => ['product_id' => $id, 'count' => $n, 'bytes' => 500_000_000_000, 'type' => 'RecurringPerBillingCycle', 'starts_at' => null, 'expires_at' => now()->addWeeks(3)->toISOString()], array_keys($thisCycle), $thisCycle),
            ],
            'billing' => null, 'billing_contacts' => null, 'read_errors' => [],
        ]);
    }

    private function lastRefusal(): ?string
    {
        return AuditEvent::query()->where('action', 'intake.plan_change.execution_denied')->latest('id')->first()?->metadata['reason'] ?? null;
    }

    private function token(): string
    {
        $this->app['auth']->forgetGuards();

        return $this->employee->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }
}
