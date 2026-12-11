<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Commands\RequestApprovalPolicy;
use App\Modules\StarlinkIntake\Services\Commands\RequestDestinationMode;
use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestStatusPresenter;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «تغيير الباقة» filed by a requester: Sender bot → Classification Supervisor
 * → Operator → completion, on the existing architecture.
 *
 * The rules that are easy to break, each proved here:
 *
 * - the package pair is derived on the server (65/130 first, then the
 *   `package` column, else unsupported — owner, 2026-10-03), never chosen
 *   and never taken from a client;
 * - the change a requester reviewed is the change filed, or nothing is filed;
 * - approving it chooses nothing (SupervisorDirect);
 * - completing it writes nothing to the account.
 *
 * Account numbers avoid the digits 65 and 130 so an assertion that no price
 * reached Telegram cannot be satisfied by an account number.
 */
final class PlanChangeRequestTest extends TestCase
{
    use DataBlockPlanFixture;
    use InteractsWithFreshAdmin;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '790100';

    private const SUPERVISOR = '790200';

    private const OPERATOR = '790300';

    private const OTHER_SUPERVISOR = '790400';

    private const DATA_ENTRY_CHAT = '-100790900';

    private const DATA_ENTRY_TOPIC = 94;

    private Classification $classification;

    private Classification $otherClassification;

    private Entity $entity;

    private DistributionPlace $place;

    private User $requester;

    private IntakeOperator $operator;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->otherClassification = Classification::create(['name' => 'شركة الجنوب']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->account('700', amount: '65.00');               // 100 GB
        $this->account('701', amount: '130.00');              // the open package
        $this->account('702', amount: null, package: 'unlimited'); // no sync yet: the package column
        $this->account('703', amount: '95.00', package: '100gb');  // a value the table does not know
        $this->account('704', amount: null, package: null);        // nothing recorded

        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع آخر'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'مكان آخر'])->save();
        $this->account('800', amount: '65.00', entity: $foreignEntity, place: $foreignPlace);

        $this->linkRequester();
        $this->operator = $this->operator(self::OPERATOR);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- 1–3: the type, its grammar and its policy ---------------------------

    public function test_plan_change_is_offered_on_every_canonical_surface(): void
    {
        $type = PublicRequestTypes::all()['plan_change'] ?? null;
        $this->assertNotNull($type, 'plan_change is not a public request type');
        $this->assertSame('planchange', $type['command']);
        $this->assertSame('/تغيير-الباقة', $type['slash']);
        $this->assertSame('تغيير الباقة', $type['keyword']);
        $this->assertSame('تغيير الباقة', $type['label']);
        $this->assertSame('📦 تغيير الباقة', $type['menu']);
        $this->assertSame('menu:planchange', $type['callback']);

        $registry = app(CommandRegistry::class);
        foreach (['/planchange', 'planchange', '/تغيير-الباقة', 'تغيير الباقة', 'تغيير باقة'] as $word) {
            $this->assertSame('plan_change', $registry->resolve($word), "«{$word}» does not reach the plan change");
        }
        // Control: the password words still mean the password.
        $this->assertSame('password_change', $registry->resolve('تغيير كلمة المرور'));

        $messages = app(IntakeMessageCatalog::class);
        $this->assertStringContainsString('تغيير الباقة', $messages->help());
        $this->assertStringContainsString('تغيير الباقة', $messages->unknown());

        // The inline menu a requester actually taps.
        $this->bot()->handle($this->message(self::REQUESTER, '/start'));
        $this->assertContains('menu:planchange', $this->allCallbacks(self::REQUESTER));
    }

    public function test_it_is_an_existing_account_request_approved_directly_by_the_supervisor(): void
    {
        $registry = app(CommandRegistry::class);

        $this->assertSame(RequestDestinationMode::ExistingAccount, $registry->destinationModeFor('plan_change'));
        $this->assertSame(RequestApprovalPolicy::SupervisorDirect, $registry->approvalPolicyFor('plan_change'));
        $this->assertFalse($registry->approvalSelectsPackage('plan_change'), 'approving a plan change asks for a package');
        // Completing it writes nothing to the account (owner, 2026-10-03).
        $this->assertNull(RequestLifecycleEffect::forCommand('plan_change'));
    }

    // ---- 4–5: the derived pair, reviewed and filed ---------------------------

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function supportedDevices(): array
    {
        return [
            '65 = 100 GB' => ['700', '100gb', 'unlimited'],
            '130 = the open package' => ['701', 'unlimited', '100gb'],
            'no amount: the package column' => ['702', 'unlimited', '100gb'],
        ];
    }

    #[DataProvider('supportedDevices')]
    public function test_the_review_shows_the_derived_pair_and_the_request_files_exactly_it(string $device, string $current, string $target): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->driveToReview($device);

        $review = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('📦 طلب تغيير الباقة', $review);
        $this->assertStringContainsString("رقم الجهاز: {$device}", $review);
        // LEVANT's record, said as such, with its age: the bot reads no
        // Starlink, so it never presents the package as a live check.
        $this->assertStringContainsString('الباقة الحالية حسب LEVANT: '.PlanChangeIntent::LABELS[$current], $review);
        $this->assertStringContainsString('آخر مزامنة مع Starlink: لا توجد مزامنة مسجّلة لهذا الجهاز', $review);
        $this->assertStringContainsString('إن كانت الباقة الحالية غير صحيحة فألغِ الطلب', $review);
        $this->assertStringContainsString('الباقة المطلوبة: '.PlanChangeIntent::LABELS[$target], $review);
        $this->assertStringContainsString('هل تريد إرسال طلب تغيير الباقة للمراجعة؟', $review);
        $this->assertStringContainsString('ملاحظة: بدون ملاحظة', $review);
        $this->assertContains('✅ تأكيد طلب تغيير الباقة', $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER)));
        $this->assertNoInternalsIn($review);

        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame('plan_change', $submission->command);
        $this->assertSame(['current_package' => $current, 'target_package' => $target], $submission->payload);
        $this->assertNull($submission->package, 'the New Activation package column was written');
        $this->assertSame('account_number', $submission->identifier_type);
        $this->assertSame($device, $submission->identifier_value);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertSame(
            [$this->classification->id, $this->entity->id, $this->place->id],
            [$submission->classification_id, $submission->entity_id, $submission->distribution_place_id],
        );
    }

    public function test_the_amount_outranks_a_stale_package_column(): void
    {
        // The column is written by the activation workflow alone and is never
        // refreshed after a change; the synced amount is the plan now.
        $account = StarlinkAccount::query()->where('account_number', '700')->firstOrFail();
        $account->forceFill(['package' => 'unlimited'])->saveQuietly();

        $intent = app(PlanChangeIntentResolver::class)->resolve($account->fresh());

        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $intent?->payload());
    }

    // ---- 6: nobody chooses the target ----------------------------------------

    public function test_a_forged_target_in_the_conversation_files_nothing(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->driveToReview('700');

        // The review's answers are server state; this is the strongest forgery
        // a Telegram client could not even make — and it still files nothing.
        $conversation = IntakeConversation::query()->where('telegram_id', self::REQUESTER)->firstOrFail();
        $collected = $conversation->collected;
        $collected['attributes']['payload'] = ['current_package' => 'unlimited', 'target_package' => '100gb'];
        $conversation->forceFill(['collected' => $collected])->save();

        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertStringContainsString('تغيّرت باقة الجهاز الحالية', (string) $this->telegram->lastRenderedText(self::REQUESTER));
    }

    public function test_the_submission_service_derives_the_pair_and_refuses_a_contradicting_one(): void
    {
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->requester)['identity'];
        $service = app(SenderRequestSubmissionService::class);

        $forged = $service->submit($identity, 'plan_change', $this->answers('700', ['current_package' => 'unlimited', 'target_package' => '100gb']), null, null, SenderRequestSubmissionService::SOURCE_TELEGRAM);
        $this->assertSame(SenderRequestSubmissionService::ERR_PLAN_CHANGE_CHANGED, $forged['error']);

        // A pair that is no change at all is not a plan change either.
        $nonsense = $service->submit($identity, 'plan_change', $this->answers('700', ['current_package' => '100gb', 'target_package' => '100gb']), null, null, SenderRequestSubmissionService::SOURCE_TELEGRAM);
        $this->assertSame(SenderRequestSubmissionService::ERR_PLAN_CHANGE_CHANGED, $nonsense['error']);
        $this->assertSame(0, IntakeSubmission::query()->count());

        // Control: no claimed pair (the web) gets the derived one.
        $derived = $service->submit($identity, 'plan_change', $this->answers('700', ['problem' => 'تسلل']), null, null, SenderRequestSubmissionService::SOURCE_WEB);
        $this->assertNull($derived['error']);
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $derived['submission']->payload);
    }

    public function test_the_web_refuses_a_client_described_change_and_files_the_derived_one(): void
    {
        $this->actingAsRequesterOnTheWeb();

        foreach ([['package' => 'unlimited'], ['stop_reason' => 'لا'], ['problem' => 'لا']] as $extra) {
            $this->postJson('/api/platform/intake/my-requests', ['type' => 'plan_change', 'identifier_value' => '700'] + $extra)
                ->assertStatus(422)
                ->assertJsonPath('code', 'server_selects_package');
        }
        $this->assertSame(0, IntakeSubmission::query()->count());

        $this->postJson('/api/platform/intake/my-requests', ['type' => 'plan_change', 'identifier_value' => '700'])
            ->assertCreated();
        $this->assertSame(
            ['current_package' => '100gb', 'target_package' => 'unlimited'],
            IntakeSubmission::query()->latest('id')->firstOrFail()->payload,
        );

        // An unsupported package is refused on the web as in the bot.
        $this->postJson('/api/platform/intake/my-requests', ['type' => 'plan_change', 'identifier_value' => '704'])
            ->assertStatus(422)
            ->assertJsonPath('code', SenderRequestSubmissionService::ERR_PLAN_CHANGE_UNSUPPORTED);
    }

    public function test_dynamic_plan_change_requires_a_catalog_selection_and_timing(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->actingAsRequesterOnTheWeb();

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700',
        ])->assertStatus(422)
            ->assertJsonPath('code', SenderRequestSubmissionService::ERR_COMMERCIAL_PLAN_UNAVAILABLE);
    }

    public function test_web_plan_change_selection_freezes_the_usd_price_and_only_the_enabled_timing(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $plan = CommercialPlan::forceCreate([
            'key' => 'plan-change-unlimited', 'name_ar' => 'باقة مفتوحة جديدة',
            'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_plan_change' => true,
            'is_unlimited' => false, 'data_allowance_gb' => 200, 'plan_change_immediate_enabled' => true,
            'plan_change_next_cycle_enabled' => false,
        ]);
        $product = ProviderProduct::create([
            'product_id' => 'web-plan-change-unlimited', 'region_code' => 'US',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_unlimited' => true,
        ]);
        $product->forceFill(['classified_by_user_id' => User::factory()->create()->id, 'classified_at' => now()])->save();
        CommercialPlanProductMap::create([
            'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'US', 'direction' => CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        ]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);
        $this->actingAsRequesterOnTheWeb();

        $this->getJson('/api/platform/intake/commercial-plans/plan_change?identifier_value=700')
            ->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('offers.0.plan.id', $plan->id)
            ->assertJsonPath('offers.0.price.sell_price_minor', 11500)
            ->assertJsonPath('offers.0.timing_options', ['immediate']);

        $response = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700',
            'commercial_plan_id' => $plan->id, 'commercial_price_id' => $price->id,
            'plan_change_timing' => 'immediate',
        ])->assertCreated();
        $submission = IntakeSubmission::query()->findOrFail($response->json('request.id'));
        $snapshot = $submission->payload['commercial_selection'];
        $this->assertSame(11500, $snapshot['sell_price_minor']);
        $this->assertSame('USD', $snapshot['currency']);
        $this->assertSame('immediate', $snapshot['plan_change_timing']);
        $projected = app(RequestCenterProjector::class)->forSender($submission)['commercial_selection'];
        $this->assertSame('immediate', $projected['plan_change_timing']);
        $this->assertSame(11500, $projected['sell_price_minor']);

        $price->forceFill(['effective_to' => now()])->save();
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 17500, 'cost_minor' => 9000, 'billing_cycle' => 'monthly',
            'effective_from' => now(),
        ]);
        $this->assertSame(11500, $submission->fresh()->payload['commercial_selection']['sell_price_minor']);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700',
            'commercial_plan_id' => $plan->id, 'commercial_price_id' => $price->id,
            'plan_change_timing' => 'next_cycle',
        ])->assertStatus(422)->assertJsonPath('code', SenderRequestSubmissionService::ERR_COMMERCIAL_PLAN_UNAVAILABLE);
    }

    /**
     * A data-block configuration is a Plan Change target only while its own
     * flag is on (owner, 2026-10-30); filed, it is frozen into a quote like a
     * New Activation's, and the claim still refuses to write it.
     */
    // New boundary (manual commercial workflow, 2026-11-01): a configuration
    // target is OFFERED and FILED with the master dynamic-catalog flag alone;
    // the `configurable_plan_change_enabled` AUTOMATION flag is no longer needed
    // to offer or file it (it is applied/executed by hand). A forged token is
    // still refused, and the automated WRITE stays gated. Replaces the old test
    // that asserted the offer and filing were gated off without the flag.
    public function test_a_configuration_target_is_offered_and_filed_without_the_automation_flag(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('accounts.configurable_plan_change_enabled', false);
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $configuration = $this->publishedConfiguration($plan, [50 => 2], newActivation: false, planChange: true);
        $this->actingAsRequesterOnTheWeb();

        // Offered with the automation flag OFF.
        $listed = $this->getJson('/api/platform/intake/commercial-plans/plan_change?identifier_value=700')
            ->assertOk()
            ->assertJsonPath('configurations.0.configuration.id', $configuration->id)
            ->assertJsonPath('configurations.0.price.sell_price_minor', 8000)
            ->assertJsonPath('configurations.0.timing_options', ['immediate']);

        $file = fn (string $token) => $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700', 'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $configuration->id, 'commercial_pricing_token' => $token,
            'plan_change_timing' => 'immediate',
        ]);
        // A forged/stale pricing token is still refused.
        $file(str_repeat('0', 64))->assertStatus(422);
        $this->assertSame(0, IntakeSubmission::query()->count());

        // The real token files the request — no automation flag required.
        $submission = IntakeSubmission::query()->findOrFail($file($listed->json('configurations.0.price.pricing_token'))->assertCreated()->json('request.id'));
        $selection = $submission->payload['commercial_selection'];
        $this->assertSame($plan->id, $submission->payload['target_plan_id']);
        $this->assertSame([8000, 'immediate', $configuration->id], [$selection['sell_price_minor'], $selection['plan_change_timing'], $selection['configuration_id']]);
        $quote = CommercialPriceQuote::query()->findOrFail($selection['quote_id']);
        $this->assertSame(['plan_change', 8000], [$quote->direction, $quote->final_sell_price_minor]);

        // Control: the automated data-block write is still refused.
        $this->assertFalse(DynamicPlans::dataBlockWritesEnabled());
    }

    /**
     * A Priority line's other configurations are a change of its monthly
     * blocks (owner, 2026-10-31): offered from the configuration LEVANT and
     * Starlink agree it is on, never that one, next cycle only — and a filing
     * that asks for this cycle is refused, not filed for a claim to refuse.
     */
    public function test_a_monthly_block_change_is_offered_and_filed_from_the_next_cycle_only(): void
    {
        [$plan, $one, $two] = $this->monthlyChangeFixture();
        $this->actingAsRequesterOnTheWeb();

        $listed = $this->getJson('/api/platform/intake/commercial-plans/plan_change?identifier_value=700')->assertOk();
        $this->assertSame([$two->id], array_column(array_column($listed->json('configurations'), 'configuration'), 'id'), 'only the other configuration');
        $this->assertSame(['next_cycle'], $listed->json('configurations.0.timing_options'));

        $file = fn (string $timing) => $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700', 'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $two->id, 'commercial_pricing_token' => $listed->json('configurations.0.price.pricing_token'),
            'plan_change_timing' => $timing,
        ]);
        $file('immediate')->assertStatus(422)->assertJsonPath('code', SenderRequestSubmissionService::ERR_COMMERCIAL_PLAN_UNAVAILABLE);
        $this->assertSame(0, IntakeSubmission::query()->count(), 'a this-cycle block change was filed');

        $submission = IntakeSubmission::query()->findOrFail($file('next_cycle')->assertCreated()->json('request.id'));
        $this->assertSame([$plan->id, $plan->id], [$submission->payload['current_plan_id'], $submission->payload['target_plan_id']]);
        $this->assertSame([$one->id, $two->id], [$submission->payload['current_configuration_id'], $submission->payload['target_configuration_id']]);
        $this->assertSame(['next_cycle', $two->id], [$submission->payload['commercial_selection']['plan_change_timing'], $submission->payload['commercial_selection']['configuration_id']]);
    }

    /**
     * The same change from Telegram: offered as the one next-cycle choice, its
     * review naming both configurations, filed with both ids. The intent the
     * conversation carries has no selection of its own; until 2026-10-31 its
     * re-reading refused every such filing as «changed».
     */
    public function test_telegram_files_a_monthly_block_change_with_its_review_naming_both_configurations(): void
    {
        [$plan, $one, $two] = $this->monthlyChangeFixture();
        $intent = app(PlanChangeIntentResolver::class)->resolve(StarlinkAccount::query()->where('account_number', '700')->firstOrFail(), $plan->id, $two->id);
        $this->assertNotNull($intent);

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->assertSame('ask_commercial_plan', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
        // Next cycle is the only timing a monthly block change has, so it is
        // taken without a one-answer question (owner, 2026-11-14) — and the
        // review still names it, never «فوري».
        $this->bot()->handle($this->message(self::REQUESTER, '1'));
        $this->assertSame('awaiting_optional_note', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $review = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString($intent->currentLabel(), $review);
        $this->assertStringContainsString($intent->targetLabel(), $review);
        $this->assertStringContainsString('موعد التغيير: مع بداية دورة الفوترة القادمة', $review);
        $this->assertStringNotContainsString('فوري', $review, 'a monthly change offered for this cycle');
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame([$one->id, $two->id], [$submission->payload['current_configuration_id'], $submission->payload['target_configuration_id']]);
        $this->assertSame(['next_cycle', $two->id], [$submission->payload['commercial_selection']['plan_change_timing'], $submission->payload['commercial_selection']['configuration_id']]);
    }

    public function test_a_line_on_a_data_block_plan_is_offered_no_change_while_the_flag_is_off(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $blocks = $this->dataBlockPlan();
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $blocks->id]);
        $fixed = CommercialPlan::query()->where('configuration_kind', CommercialPlan::KIND_FIXED)->firstOrFail();
        $fixed->forceFill(['visible_in_plan_change' => true, 'status' => CommercialPlan::STATUS_ACTIVE])->save();
        $this->actingAsRequesterOnTheWeb();

        $this->getJson('/api/platform/intake/commercial-plans/plan_change?identifier_value=700')
            ->assertOk()->assertExactJson(['enabled' => true, 'offers' => [], 'configurations' => []]);
        // A forged fixed target is refused at the filing, not just hidden.
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'plan_change', 'identifier_value' => '700', 'commercial_plan_id' => $fixed->id,
            'commercial_price_id' => (int) $fixed->prices()->value('id'), 'plan_change_timing' => 'immediate',
        ])->assertStatus(422)->assertJsonPath('code', SenderRequestSubmissionService::ERR_PLAN_CHANGE_UNSUPPORTED);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_telegram_offers_a_line_on_a_data_block_plan_nothing_while_the_flag_is_off(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $blocks = $this->dataBlockPlan();
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $blocks->id]);
        CommercialPlan::query()->where('configuration_kind', CommercialPlan::KIND_FIXED)
            ->update(['visible_in_plan_change' => true, 'status' => CommercialPlan::STATUS_ACTIVE]);

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));

        $this->assertStringContainsString('لا توجد باقة تغيير منشورة ومناسبة لهذا الجهاز حالياً', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_telegram_plan_change_collects_plan_and_supported_timing_before_filing(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $plan = CommercialPlan::forceCreate([
            'key' => 'telegram-plan-change-unlimited', 'name_ar' => 'باقة 50 للتيليغرام',
            'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_plan_change' => true,
            'is_unlimited' => false, 'data_allowance_gb' => 50, 'plan_change_immediate_enabled' => true,
            'plan_change_next_cycle_enabled' => false,
        ]);
        $product = ProviderProduct::create([
            'product_id' => 'telegram-plan-change-unlimited', 'region_code' => 'US',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_unlimited' => true,
        ]);
        $product->forceFill(['classified_by_user_id' => User::factory()->create()->id, 'classified_at' => now()])->save();
        CommercialPlanProductMap::create([
            'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'US', 'direction' => CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        ]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->assertSame('ask_commercial_plan', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
        // The plan is a name-only button now; the price has left the chooser and
        // returns on the review below, where '115.00 USD' is still asserted.
        $this->assertContains('باقة 50 للتيليغرام', $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER)));
        $this->assertStringNotContainsString('USD', (string) $this->telegram->lastRenderedText(self::REQUESTER));

        // A typed number still works alongside the buttons (nothing mid-flow breaks).
        // Immediate is the plan's only published timing, so it is taken without
        // the one-answer «1) فوري» question that used to follow (owner,
        // 2026-11-14); the review below still names it and «إرسال» still files.
        $this->bot()->handle($this->message(self::REQUESTER, '1'));
        $this->assertSame('awaiting_optional_note', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
        $this->assertStringNotContainsString('اختر موعد تغيير الباقة', implode('|', $this->telegram->renderedTexts(self::REQUESTER)));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->assertStringContainsString('115.00 USD', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->assertStringContainsString('موعد التغيير: فوري', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame($plan->id, $submission->payload['target_plan_id']);
        $this->assertArrayNotHasKey('target_package', $submission->payload);
        $this->assertSame('immediate', $submission->payload['commercial_selection']['plan_change_timing']);
        $this->assertSame(11500, $submission->payload['commercial_selection']['sell_price_minor']);
        $this->assertSame('USD', $submission->payload['commercial_selection']['currency']);
    }

    // ---- review follow-up: the REAL wizard uses manual commercial state ------

    /** A visible, active, USD-priced fixed plan — no provider mapping. */
    private function commercialPlan(string $key, string $sell, bool $visible): CommercialPlan
    {
        $plan = CommercialPlan::forceCreate([
            'key' => $key, 'name_ar' => 'باقة '.$key, 'status' => CommercialPlan::STATUS_ACTIVE,
            'visible_in_plan_change' => $visible, 'is_unlimited' => false, 'data_allowance_gb' => 100,
            'plan_change_immediate_enabled' => true, 'plan_change_next_cycle_enabled' => false,
        ]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => (int) round((float) $sell * 100), 'cost_minor' => 4000,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subMinute(),
        ]);

        return $plan->fresh();
    }

    private function accountId(string $number): int
    {
        return (int) StarlinkAccount::query()->where('account_number', $number)->value('id');
    }

    // Regression: at afa17e93 the wizard's accountNumber() used the PROVIDER
    // reading, so an unknown read blocked selection despite a valid stored plan.
    // It now reads LEVANT's own commercial_plan_id.
    public function test_telegram_wizard_offers_targets_despite_an_unknown_provider_reading(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $b = $this->commercialPlan('stored-b', '65.00', visible: false);
        $this->commercialPlan('target-c', '115.00', visible: true);
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $b->id]);
        (new AccountProviderPlanReading)->forceFill([
            'starlink_account_id' => $this->accountId('700'), 'product_id' => null, 'observed_at' => now(),
        ])->save();

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));

        $this->assertSame('ask_commercial_plan', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'), 'an unknown provider reading must not block a valid stored plan');
    }

    // Regression: with stored commercial B and a STALE provider reading A, the
    // wizard at afa17e93 recorded A at accountNumber() while timing() resolved B,
    // rejecting the mismatch. It now uses B throughout and files B -> C.
    public function test_telegram_wizard_files_from_the_stored_plan_not_a_stale_provider_reading(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $a = $this->commercialPlan('old-a', '40.00', visible: false);
        $b = $this->commercialPlan('new-b', '65.00', visible: false);
        $c = $this->commercialPlan('next-c', '115.00', visible: true);
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $b->id]);
        // A stale provider reading still showing A (mapped so the provider-state
        // resolver recognises it).
        $product = ProviderProduct::create([
            'product_id' => 'us-old-a-0001', 'region_code' => 'US', 'currency' => 'USD',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_unlimited' => false, 'data_allowance_gb' => 100,
        ]);
        $product->forceFill(['classified_by_user_id' => User::factory()->create()->id, 'classified_at' => now()])->save();
        CommercialPlanProductMap::create([
            'commercial_plan_id' => $a->id, 'provider_product_id' => $product->id,
            'region_code' => 'US', 'direction' => CommercialPlanProductMap::DIRECTION_PLAN_CHANGE,
        ]);
        (new AccountProviderPlanReading)->forceFill([
            'starlink_account_id' => $this->accountId('700'), 'product_id' => 'us-old-a-0001', 'observed_at' => now(),
        ])->save();

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->bot()->handle($this->message(self::REQUESTER, '1')); // the only visible target, C; immediate is its only timing
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame([$b->id, $c->id], [$submission->payload['current_plan_id'], $submission->payload['target_plan_id']], 'the request changes FROM the stored plan B, not the stale provider A');
    }

    // Regression: a DATA-BLOCK line's own-plan configuration change is offered
    // and filed in the wizard with the automation flag OFF. At afa17e93
    // targetOptions() returned [] for a data-block line while that flag was off,
    // and used the provider-CONFIRMED current configuration; the wizard now
    // reads LEVANT's stored quote and offers the same-plan next-cycle change.
    public function test_telegram_wizard_offers_and_files_a_data_block_configuration_change_with_automation_off(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('accounts.configurable_plan_change_enabled', false);
        $plan = $this->dataBlockPlan();
        $plan->forceFill(['plan_change_next_cycle_enabled' => true])->save();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $this->blockPrice($plan, 500, '100.00');
        $one = $this->publishedConfiguration($plan, [50 => 2, 500 => 1], newActivation: true, planChange: true);
        $two = $this->publishedConfiguration($plan, [50 => 2, 500 => 2], newActivation: false, planChange: true);

        // Put 700 ON configuration $one via its frozen quote (LEVANT's record),
        // with NO dependence on a provider pool reading.
        $offer = collect(app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('new_activation', 'USD'))->firstWhere('configuration.id', $one->id);
        $snapshot = app(CustomerPlanSelection::class)->configurationSnapshot($plan->id, $one->id, $offer['price']['pricing_token'], 'new_activation', 'USD');
        $quote = CommercialPriceQuote::query()->findOrFail(app(CustomerPlanSelection::class)->freezeConfiguration($snapshot, 'new_activation', 'USD')['quote_id']);
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $plan->id, 'commercial_price_quote_id' => $quote->id]);

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        // Not blocked (afa17e93: a data-block line with the flag off → "no plan").
        $this->assertSame('ask_commercial_plan', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));

        // The same-plan target configuration $two is offered (next cycle only).
        $options = IntakeConversation::query()->where('telegram_id', self::REQUESTER)->first()->collected['commercial_plan_options'] ?? [];
        $index = null;
        foreach ($options as $i => $opt) {
            if (($opt['configuration_id'] ?? null) === $two->id) {
                $this->assertSame(['next_cycle'], $opt['timing_options'], 'a monthly block change is next cycle only');
                $index = $i + 1;
            }
        }
        $this->assertNotNull($index, 'the same-plan configuration is offered from a data-block line with automation off');

        $this->bot()->handle($this->message(self::REQUESTER, (string) $index)); // next cycle is its only timing
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame([$plan->id, $two->id], [$submission->payload['target_plan_id'], $submission->payload['commercial_selection']['configuration_id']]);
        // Control: the automated data-block write is still refused.
        $this->assertFalse(DynamicPlans::dataBlockWritesEnabled());
    }

    // ---- 6b: the plan chooser is buttons (name only), paged -------------------

    public function test_dynamic_plan_change_draws_name_only_buttons_and_a_tap_selects(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        $this->publishFixedTarget('باقة الذهب', 'pc-gold');

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->assertSame('ask_commercial_plan', $this->step());

        $texts = $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER));
        $this->assertContains('باقة الذهب', $texts, 'the plan is not drawn as a button');
        // The question, and the way out — nothing on how the price is kept
        // (owner, 2026-11-14).
        $this->assertSame("اختر الباقة المطلوبة للتغيير من الأزرار أدناه.\nللإلغاء أرسل /الغاء.", $this->telegram->lastRenderedText(self::REQUESTER));
        // No price anywhere in the chooser — not in a caption, not in the body.
        $this->assertStringNotContainsString('USD', implode('|', $texts));
        $this->assertStringNotContainsString('$', implode('|', $texts));
        $this->assertStringNotContainsString('USD', (string) $this->telegram->lastRenderedText(self::REQUESTER));

        // A tapped button reaches the same handler a typed number does. The
        // target publishes immediate alone, so the tap selects it and moves on
        // to the note with no timing question.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'1'));
        $this->assertSame('awaiting_optional_note', $this->step());
        $this->assertSame('immediate', $this->conversation()->collected['attributes']['plan_change_timing'] ?? null);
    }

    public function test_two_published_timings_still_ask_which_and_file_the_one_chosen(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        $this->publishFixedTarget('باقة الذهب', 'pc-gold')->forceFill(['plan_change_next_cycle_enabled' => true])->save();

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'1'));

        // A real choice is still a question, with both answers on it.
        $this->assertSame('ask_plan_change_timing', $this->step());
        $prompt = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('1) فوري', $prompt);
        $this->assertStringContainsString('2) مع بداية دورة الفوترة القادمة', $prompt);

        // A number past the list is refused and changes nothing.
        $this->bot()->handle($this->message(self::REQUESTER, '3'));
        $this->assertStringContainsString('رقم الموعد غير صحيح', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->assertSame('ask_plan_change_timing', $this->step());

        $this->bot()->handle($this->message(self::REQUESTER, '2'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->assertStringContainsString('موعد التغيير: مع بداية دورة الفوترة القادمة', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->assertSame('next_cycle', IntakeSubmission::query()->sole()->payload['commercial_selection']['plan_change_timing']);
    }

    public function test_a_sole_timing_is_still_rechecked_against_the_stored_plan_before_the_review(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        $this->publishFixedTarget('باقة الذهب', 'pc-gold');

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));
        $this->assertSame('ask_commercial_plan', $this->step());

        // The account's plan moves while the chooser is on screen.
        $moved = CommercialPlan::forceCreate([
            'key' => 'moved-700', 'name_ar' => 'باقة أخرى', 'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_plan_change' => false,
        ]);
        StarlinkAccount::query()->where('account_number', '700')->update(['commercial_plan_id' => $moved->id]);

        // Skipping the one-answer timing question skips no check: the pick is
        // refused exactly as a typed timing would have been, and nothing files.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'1'));
        $this->assertStringContainsString('تغيّرت الباقة الحالية منذ عرض الخيارات', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->assertSame('ask_commercial_plan', $this->step());
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_old_plan_button_selects_nothing_after_the_screen_moved(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        $this->publishFixedTarget('باقة الذهب', 'pc-gold');

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));

        // Tap the plan button once: it selects and the screen moves on (to the
        // note: the target publishes one timing, so there is no timing question).
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'1'));
        $this->assertSame('awaiting_optional_note', $this->step());

        // Tapping the SAME button again — now a button from a screen that has
        // moved on — must be refused, not select a second time.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'1'));
        $this->assertSame('awaiting_optional_note', $this->step(), 'a stale plan tap re-opened the chooser or re-selected');
        $this->assertArrayNotHasKey('note', $this->conversation()->collected['attributes'] ?? [], 'a stale plan tap was taken as the note');
    }

    public function test_plan_pager_shows_the_next_page_and_an_old_page_button_cannot_select(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        for ($i = 1; $i <= 9; $i++) {
            $this->publishFixedTarget("باقة رقم {$i}", "pc-{$i}");
        }

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));

        // The first page is a full page of plan buttons plus a pager.
        $page1 = $this->telegram->lastRenderedKeyboard(self::REQUESTER);
        $this->assertSame(CommercialPlanChoice::PAGE_SIZE, count($this->planButtons($page1)), 'the first page is not full');
        $stalePlanButton = $this->planButtons($page1)[0]['callback_data'];   // drawn with this screen's revision

        // Go to the second page: the ninth plan appears, the first is gone.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'1'));
        $this->assertSame('ask_commercial_plan', $this->step(), 'paging changed the step');
        $page2Texts = $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER));
        $this->assertContains('باقة رقم 9', $page2Texts);
        $this->assertNotContains('باقة رقم 1', $page2Texts, 'page two still shows the first page');

        // The captured first-page button is now from a superseded screen: tapping
        // it must select nothing out of the page now on screen.
        $this->bot()->handle($this->tap(self::REQUESTER, $stalePlanButton));
        $this->assertSame('ask_commercial_plan', $this->step(), 'an old page button selected a plan');
        $this->assertNull($this->conversation()->collected['commercial_selected_plan'] ?? null, 'an old page button filed a selection');

        // A fresh second-page button selects the plan at its absolute position.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'9'));
        $this->assertSame('awaiting_optional_note', $this->step());
        $this->assertSame('باقة رقم 9', $this->conversation()->collected['attributes']['commercial_selected_plan']['name_ar'] ?? null);
    }

    public function test_a_wrong_number_refuses_and_redraws_the_same_page_on_both_pages_then_a_valid_pick_selects(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->fixedCurrentPlan('700');
        for ($i = 1; $i <= 9; $i++) {
            $this->publishFixedTarget("باقة رقم {$i}", "pc-{$i}");
        }

        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '700'));

        // Page one: a number past the list is refused, and the page's OWN buttons
        // come back rather than a bare text error — the sender keeps choosing.
        $this->bot()->handle($this->message(self::REQUESTER, '99'));
        $this->assertSame('ask_commercial_plan', $this->step(), 'a wrong number advanced the step');
        $this->assertNull($this->conversation()->collected['commercial_selected_plan'] ?? null, 'a wrong number selected a plan');
        $this->assertContains('باقة رقم 1', $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER)), 'the refusal did not redraw page one');

        // Page two: the same refusal must keep them on page two, not reset to one.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'1'));
        $this->bot()->handle($this->message(self::REQUESTER, '99'));
        $this->assertSame('ask_commercial_plan', $this->step());
        $page2Texts = $this->buttonTexts($this->telegram->lastRenderedKeyboard(self::REQUESTER));
        $this->assertContains('باقة رقم 9', $page2Texts, 'the refusal lost the page');
        $this->assertNotContains('باقة رقم 1', $page2Texts, 'the refusal fell back to page one');

        // A valid number next still selects — the refusals changed no state.
        $this->bot()->handle($this->tap(self::REQUESTER, CommercialPlanChoice::CALLBACK_PREFIX.'9'));
        $this->assertSame('awaiting_optional_note', $this->step());
        $this->assertSame('باقة رقم 9', $this->conversation()->collected['attributes']['commercial_selected_plan']['name_ar'] ?? null);
    }

    // ---- 7–8: unsupported, unknown, foreign ----------------------------------

    /** @return array<string,array{0:string}> */
    public static function unsupportedDevices(): array
    {
        return [
            'an amount the table does not know (the column is not consulted)' => ['703'],
            'nothing recorded' => ['704'],
        ];
    }

    #[DataProvider('unsupportedDevices')]
    public function test_an_unsupported_package_creates_no_request(string $device): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, $device));

        $reply = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('تعذّر تحديد الباقة الحالية لهذا الجهاز', $reply);
        $this->assertNoInternalsIn($reply);
        // Still at the device question: another device or a cancel.
        $this->assertSame('ask_identifier', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_unknown_and_an_out_of_scope_device_read_the_same_and_say_nothing_of_a_package(): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, '9999'));
        $unknown = (string) $this->telegram->lastRenderedText(self::REQUESTER);

        $this->bot()->handle($this->message(self::REQUESTER, '800'));
        $foreign = (string) $this->telegram->lastRenderedText(self::REQUESTER);

        $this->assertSame($unknown, $foreign);
        $this->assertStringNotContainsString('الباقة', $foreign, 'a foreign account\'s package question was answered');
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // ---- 9: the plan moved between the review and the confirmation -----------

    public function test_a_plan_that_moved_after_the_review_is_refused_with_a_restart_never_flipped(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->driveToReview('700');
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', (string) $this->telegram->lastRenderedText(self::REQUESTER));

        // A live sync lands: the device is on the open package now.
        StarlinkAccount::query()->where('account_number', '700')->update(['financial_value_amount' => '130.00']);

        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count(), 'the opposite change was filed');
        $reply = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('لم يتم إرسال الطلب', $reply);
        $this->assertStringContainsString('ابدأ طلب تغيير الباقة من جديد', $reply);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::REQUESTER)->first(), 'the stale review stayed confirmable');
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.request.denied']);

        // Restarting reviews — and files — the change the device means now.
        $this->resetChats();
        $this->driveToReview('700');
        $this->assertStringContainsString('الباقة المطلوبة: باقة 100 GB', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));
        $this->assertSame(['current_package' => 'unlimited', 'target_package' => '100gb'], IntakeSubmission::query()->firstOrFail()->payload);
    }

    // ---- 10–15: the Supervisor -----------------------------------------------

    public function test_the_supervisor_card_names_the_change_and_nothing_internal(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');

        $card = $this->textFor(self::SUPERVISOR);
        $this->assertStringContainsString('📩 طلب تغيير الباقة بانتظار الموافقة', $card);
        $this->assertStringContainsString("رقم الطلب: {$submission->reference}", $card);
        $this->assertStringContainsString('المعرّف: 700', $card);
        $this->assertStringContainsString('الباقة الحالية حسب LEVANT: باقة 100 GB', $card);
        $this->assertStringContainsString('آخر مزامنة مع Starlink: لا توجد مزامنة مسجّلة لهذا الجهاز', $card);
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', $card);
        $this->assertNoInternalsIn($card);
        foreach (['شركة الشام', 'مدرسة الزهور'] as $hierarchy) {
            $this->assertStringNotContainsString($hierarchy, $card, 'a hierarchy name reached Telegram');
        }
        // The ordinary decision buttons, and no package keyboard.
        $callbacks = $this->allCallbacks(self::SUPERVISOR);
        $this->assertNotEmpty(array_filter($callbacks, fn (string $c): bool => str_starts_with($c, 'ap:ok:')));
        $this->assertEmpty(array_filter($callbacks, fn (string $c): bool => str_starts_with($c, 'apkg:')));
    }

    public function test_approval_makes_it_the_operators_once_and_never_asks_for_a_package(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR), 'the Operator heard before approval');
        $this->assertStringNotContainsString($submission->reference, $this->operatorQueueText());

        $before = count($this->telegram->renderHistoryFor(self::SUPERVISOR));
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));

        // Counted before `/mine` below, which draws the card again on request.
        $notices = array_filter(
            $this->telegram->renderHistoryFor(self::OPERATOR),
            fn ($m): bool => str_contains($m->text, $submission->reference) && str_contains($m->text, '📨 طلب — تغيير الباقة'),
        );
        $this->assertCount(1, $notices, 'the Operator was not told exactly once');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertTrue($fresh->isOperatorActionable());
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload, 'approval rewrote the change');
        $this->assertStringContainsString($submission->reference, $this->operatorQueueText());
        foreach (array_slice($this->telegram->renderHistoryFor(self::SUPERVISOR), $before) as $message) {
            foreach ($message->callbackData() as $callback) {
                $this->assertFalse(str_starts_with($callback, 'apkg:'), 'approving offered a package keyboard');
            }
        }
    }

    public function test_a_supervisor_of_another_classification_cannot_approve(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $this->supervisor(self::OTHER_SUPERVISOR, $this->otherClassification);
        $submission = $this->file('700');

        $this->bot()->handle($this->tap(self::OTHER_SUPERVISOR, 'ap:ok:'.$submission->id.':0'));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR));
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OTHER_SUPERVISOR), 'another Classification was shown the request');
    }

    public function test_an_inactive_or_offboarded_supervisor_cannot_approve(): void
    {
        $inactive = $this->supervisor('790500', $this->classification, active: false);
        $offboarded = $this->supervisor(self::SUPERVISOR, $this->classification);
        $user = User::factory()->create(['telegram_chat_id' => self::SUPERVISOR.'9']);
        $offboarded->forceFill(['user_id' => $user->id])->save();
        $submission = $this->file('700');
        $user->forceFill(['disabled_at' => now()])->save();

        $this->bot()->handle($this->tap((string) $inactive->telegram_id, 'ap:ok:'.$submission->id.':0'));
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR));
    }

    public function test_a_supervisors_own_plan_change_commits_without_a_self_approval_row(): void
    {
        $this->supervisorRequester();

        $submission = $this->file('700');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertNull($fresh->approved_by_supervisor_id, 'a self-approval row was fabricated');
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload);
        $this->assertEmpty(
            array_filter($this->allCallbacks(self::REQUESTER), fn (string $c): bool => str_starts_with($c, 'apkg:') || str_starts_with($c, 'ap:ok:')),
            'the Supervisor was handed a card for their own request',
        );
        $this->assertStringContainsString($fresh->reference, $this->operatorQueueText());
    }

    public function test_a_rejection_closes_it_and_tells_the_requester_in_its_own_words(): void
    {
        $supervisor = $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');

        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:no:'.$submission->id.':0'));
        $this->bot()->handle($this->message(self::SUPERVISOR, 'الباقة الحالية كافية'));

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $fresh->status);
        $this->assertSame($supervisor->id, $fresh->rejected_by_supervisor_id);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR));
        $toRequester = $this->textFor(self::REQUESTER);
        $this->assertStringContainsString('❌ تم رفض طلب تغيير الباقة', $toRequester);
        $this->assertStringContainsString('الباقة الحالية كافية', $toRequester);
    }

    public function test_the_review_and_the_cards_say_when_levant_last_synced_the_device(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $account = StarlinkAccount::query()->where('account_number', '700')->firstOrFail();
        // 07:40 UTC is 10:40 on the company's clock (UTC+3, all year).
        $this->syncRun($account, 'live', 'completed', 'exact_match', '2026-10-02 07:40:00');
        // Not one that brought LEVANT up to date: never "last synced".
        $this->syncRun($account, 'shadow', 'completed', 'exact_match', '2026-10-03 07:40:00');
        $this->syncRun($account, 'live', 'completed', 'physical_device_mismatch', '2026-10-03 08:00:00');

        $this->driveToReview('700');
        $this->assertStringContainsString('آخر مزامنة مع Starlink: 2026-10-02 10:40', (string) $this->telegram->lastRenderedText(self::REQUESTER));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        // The date is shown, never stored on the request.
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $submission->payload);
        $this->assertStringContainsString('آخر مزامنة مع Starlink: 2026-10-02 10:40', $this->textFor(self::SUPERVISOR));
    }

    // ---- 16–19: the Operator and the requester -------------------------------

    public function test_the_operator_card_shows_the_change_with_its_own_outcome_buttons_and_no_supplier(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));

        $card = $this->lastOperatorCardFor($submission);
        $this->assertStringContainsString('📨 طلب — تغيير الباقة', $card->text);
        $this->assertStringContainsString('الباقة الحالية حسب LEVANT: باقة 100 GB', $card->text);
        $this->assertStringContainsString('⚠️ تحقّق من الباقة الحالية في Starlink قبل التنفيذ.', $card->text);
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', $card->text);
        $this->assertNoInternalsIn($card->text);
        $this->assertContains('✅ تم تغيير الباقة', $this->buttonTexts($card->keyboard));
        $this->assertContains('❌ لم يتم تغيير الباقة', $this->buttonTexts($card->keyboard));
        $this->assertContains("st:done:{$submission->id}:0", $card->callbackData());
        $this->assertContains("cv:{$submission->id}:0", $card->callbackData(), 'a plan change cannot be converted away');

        // Not handed to the supplier: not offered, and refused by the rule
        // every surface reads (owner, 2026-10-03 — a separate decision).
        $this->assertEmpty(array_filter($card->callbackData(), fn (string $c): bool => str_starts_with($c, 'oh:')));
        $this->assertSame('not_handoffable', app(SupplierHandoffEligibility::class)->stateRefusal($submission->fresh()));
    }

    public function test_done_updates_the_legacy_package_and_preserves_financial_and_operational_fields(): void
    {
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => self::DATA_ENTRY_CHAT,
            'data_entry_group_topic_id' => self::DATA_ENTRY_TOPIC,
        ])->save();
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));
        $account = StarlinkAccount::query()->where('account_number', '700')->firstOrFail();
        $before = $account->only(['financial_value_amount', 'service_status', 'notes', 'financial_status']);
        $toRequester = count($this->telegram->renderHistoryFor(self::REQUESTER));

        $this->operatorPress("st:done:{$submission->id}:0");
        $this->assertCount($toRequester, $this->telegram->renderHistoryFor(self::REQUESTER), 'the requester heard before «إنهاء»');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count(), 'staging the outcome announced work before it was confirmed');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::DATA_ENTRY_CHAT));
        $this->operatorPress("cf:done:{$submission->id}");

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::STATUS_DONE, $fresh->status);
        $this->assertSame($before, $account->fresh()->only(array_keys($before)), 'completion changed unrelated account data');
        $this->assertSame('unlimited', $account->fresh()->package);
        $this->assertNotNull($account->fresh()->manual_package_confirmed_at);
        // Confirming the manual work owes Data Entry a follow-up; it still
        // changes only the package/provenance and is not provider verification.
        $this->assertSame(1, ActivationDataEntryTask::query()->count(), 'the confirmed plan change lost its data-entry follow-up');
        $this->assertSame(0, IntakePlanChangeExecution::query()->count(), 'manual completion invented provider verification');
        $notices = $this->telegram->renderHistoryFor(self::DATA_ENTRY_CHAT);
        $this->assertCount(1, $notices);
        $this->assertSame(self::DATA_ENTRY_TOPIC, $notices[0]->threadId);
        $this->assertStringContainsString('بإنهاء يدوي للطلب', $notices[0]->text);
        $this->assertStringContainsString('رقم الحساب: 700', $notices[0]->text);
        $this->assertStringContainsString('الباقة: باقة 100 GB ← الباقة المفتوحة', $notices[0]->text);
        $this->assertNoInternalsIn($notices[0]->text);
        foreach (['شركة الشام', 'فرع الشمال', 'مدرسة الزهور'] as $privateName) {
            $this->assertStringNotContainsString($privateName, $notices[0]->text);
        }

        $message = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('✅ تم تغيير الباقة إلى «الباقة المفتوحة» للجهاز 700', $message);
        $this->assertStringContainsString('نوع الطلب: تغيير الباقة', $message);
        $this->assertStringContainsString('الحالة: تم تغيير الباقة', $message);
        $this->assertNoInternalsIn($message);

        $this->operatorPress("cf:done:{$submission->id}");
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertCount(1, $this->telegram->renderHistoryFor(self::DATA_ENTRY_CHAT));
    }

    public function test_not_done_says_so_in_the_plan_changes_words(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('701');
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));

        $this->operatorPress("st:notdone:{$submission->id}:0");
        $this->operatorPress("cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $message = (string) $this->telegram->lastRenderedText(self::REQUESTER);
        $this->assertStringContainsString('⚠️ لم يتم تغيير باقة الجهاز 701', $message);
        $this->assertStringContainsString('الحالة: لم يتم تغيير الباقة', $message);
    }

    /** @return array<string,array{0:string}> */
    public static function unresolvedCompletionDetails(): array
    {
        return [
            'account no longer resolves' => ['account'],
            'stored package pair is malformed' => ['pair'],
        ];
    }

    #[DataProvider('unresolvedCompletionDetails')]
    public function test_an_unresolvable_follow_up_keeps_the_telegram_completion_pending_with_a_clear_refusal(string $problem): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');
        $this->bot()->handle($this->tap(self::SUPERVISOR, 'ap:ok:'.$submission->id.':0'));
        $this->operatorPress("st:done:{$submission->id}:0");
        $toRequester = count($this->telegram->renderHistoryFor(self::REQUESTER));
        $submission->forceFill($problem === 'account'
            ? ['identifier_value' => '999999']
            : ['payload' => ['current_package' => '100gb', 'target_package' => '100gb']])->save();

        $this->operatorPress("cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertSame(0, IntakePlanChangeExecution::query()->count());
        $this->assertCount($toRequester, $this->telegram->renderHistoryFor(self::REQUESTER));
        $refusal = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString($problem === 'account' ? '999999' : 'الباقة', $refusal);
        $this->assertNoInternalsIn($refusal);

        // Correcting the named details makes the same saved completion usable.
        $submission->forceFill([
            'identifier_value' => '700',
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ])->save();
        $this->operatorPress("cf:done:{$submission->id}");
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
    }

    public function test_status_wording_is_the_plan_changes_everywhere(): void
    {
        $messages = app(IntakeMessageCatalog::class);
        $this->assertSame('تم تغيير الباقة', $messages->statusLabel('plan_change', IntakeSubmission::STATUS_DONE));
        $this->assertSame('لم يتم تغيير الباقة', $messages->statusLabel('plan_change', IntakeSubmission::STATUS_NOT_DONE));
        $this->assertSame('تغيير الباقة', $messages->requestTypeLabel('plan_change'));

        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700');
        $presenter = app(RequestStatusPresenter::class);

        $submission->forceFill(['status' => IntakeSubmission::STATUS_DONE, 'approval_status' => IntakeSubmission::APPROVAL_APPROVED])->save();
        $this->assertSame('تم تغيير الباقة', $presenter->display($submission->fresh())['label']);
        $submission->forceFill(['status' => IntakeSubmission::STATUS_NOT_DONE])->save();
        $this->assertSame('لم يتم تغيير الباقة', $presenter->display($submission->fresh())['label']);

        // The requester's own /استعلام names the type, never a fallback.
        $inquiry = $messages->statusInquiry($submission->fresh());
        $this->assertStringContainsString('نوع الطلب: تغيير الباقة', $inquiry);
        $this->assertStringNotContainsString('تفعيل جديد', $inquiry);
    }

    public function test_every_request_center_view_carries_the_pair_and_no_other_type_does(): void
    {
        $this->supervisor(self::SUPERVISOR, $this->classification);
        $submission = $this->file('700')->fresh();
        $projector = app(RequestCenterProjector::class);
        $pair = ['current_package' => '100gb', 'target_package' => 'unlimited'];

        $this->assertSame($pair, $projector->forSender($submission)['plan_change']);
        $this->assertSame($pair, $projector->forSupervisor($submission, [])['plan_change']);
        $this->assertSame($pair, $projector->forOperator($submission, [])['plan_change']);
        $this->assertSame('plan_change', $projector->forSupervisor($submission, [])['type']);
        $this->assertSame('بانتظار موافقة المشرف', $projector->forSupervisor($submission, [])['display_status']);

        // Control: another type carries null, not a stray pair.
        $fault = $submission->replicate()->forceFill(['command' => 'fault', 'reference' => 'FLT'.random_int(1000, 9999), 'payload' => ['problem' => 'x']]);
        $fault->save();
        $this->assertNull($projector->forOperator($fault->fresh(), [])['plan_change']);
    }

    // ---- helpers ------------------------------------------------------------

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    private function step(): ?string
    {
        return IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step');
    }

    private function conversation(): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::REQUESTER)->firstOrFail();
    }

    /**
     * The plan buttons on a keyboard, in order, without the pager row.
     *
     * @param  ?array<int,array<int,array<string,mixed>>>  $keyboard
     * @return list<array<string,string>>
     */
    private function planButtons(?array $keyboard): array
    {
        $buttons = [];
        foreach ($keyboard ?? [] as $row) {
            foreach ($row as $button) {
                // The revision is a suffix, so the prefix is still at the start.
                $data = (string) ($button['callback_data'] ?? '');
                if (str_starts_with($data, CommercialPlanChoice::CALLBACK_PREFIX)) {
                    $buttons[] = $button;
                }
            }
        }

        return $buttons;
    }

    /** A fixed current plan on the account, so dynamic plan change has a target list to offer. */
    private function fixedCurrentPlan(string $number): CommercialPlan
    {
        $current = CommercialPlan::forceCreate([
            'key' => 'current-'.$number, 'name_ar' => 'الباقة الحالية',
            'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_plan_change' => false,
        ]);
        StarlinkAccount::query()->where('account_number', $number)->update(['commercial_plan_id' => $current->id]);

        return $current;
    }

    /** A published, immediate-change fixed target (no provider SKU: the manual flow needs none). */
    private function publishFixedTarget(string $nameAr, string $key): CommercialPlan
    {
        $plan = CommercialPlan::forceCreate([
            'key' => $key, 'name_ar' => $nameAr, 'status' => CommercialPlan::STATUS_ACTIVE,
            'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true,
            'plan_change_next_cycle_enabled' => false,
        ]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 5000, 'cost_minor' => 3000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);

        return $plan;
    }

    private function driveToReview(string $device): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:planchange'));
        $this->bot()->handle($this->message(self::REQUESTER, $device));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->assertSame('review', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step'));
    }

    private function file(string $device): IntakeSubmission
    {
        $this->driveToReview($device);
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));
        $this->resetChats();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    /** @param array<string,mixed> $payload */
    private function answers(string $device, array $payload): array
    {
        return [
            'identifier_type' => 'account_number',
            'identifier_value' => $device,
            'priority' => 'normal',
            'payload' => $payload,
        ];
    }

    private function syncRun(StarlinkAccount $account, string $mode, string $status, string $outcome, string $completedAt): void
    {
        (new ProviderSyncRun)->forceFill([
            'client_operation_id' => (string) Str::uuid(),
            'snapshot_digest' => str_repeat('a', 64),
            'mode' => $mode,
            'status' => $status,
            'outcome' => $outcome,
            'starlink_account_id' => $account->id,
            'started_at' => $completedAt,
            'completed_at' => $completedAt,
        ])->save();
    }

    private function operatorPress(string $data): void
    {
        $this->bot()->handle($this->tap(self::OPERATOR, $data));
    }

    private function operatorQueueText(): string
    {
        $before = count($this->telegram->renderHistoryFor(self::OPERATOR));
        $this->app->make(OperatorBotService::class)->handleMessage($this->operator->fresh(), self::OPERATOR, '/mine');

        return implode("\n", array_map(fn ($m) => $m->text, array_slice($this->telegram->renderHistoryFor(self::OPERATOR), $before)));
    }

    private function lastOperatorCardFor(IntakeSubmission $submission): RenderedTelegramMessage
    {
        $cards = array_values(array_filter(
            $this->telegram->renderHistoryFor(self::OPERATOR),
            fn ($m): bool => str_contains($m->text, $submission->reference) && str_contains($m->text, '📨 طلب —'),
        ));
        $this->assertNotEmpty($cards, 'the Operator never received the card');

        return $cards[array_key_last($cards)];
    }

    /**
     * No provider product id, price, currency or classification-level
     * internals in anything a Telegram user reads.
     */
    private function assertNoInternalsIn(string $text): void
    {
        foreach (['cy-consumer', 'EUR', '€', '$', 'financial', '100gb', 'unlimited', 'plan_change'] as $internal) {
            $this->assertStringNotContainsString($internal, $text, "«{$internal}» reached Telegram");
        }
    }

    /**
     * @param  ?array<int,array<int,array<string,mixed>>>  $keyboard
     * @return list<string>
     */
    private function buttonTexts(?array $keyboard): array
    {
        $texts = [];
        foreach ($keyboard ?? [] as $row) {
            foreach ($row as $button) {
                $texts[] = (string) ($button['text'] ?? '');
            }
        }

        return $texts;
    }

    /** @return list<string> */
    private function allCallbacks(string $chatId): array
    {
        $all = [];
        foreach ($this->telegram->renderHistoryFor($chatId) as $message) {
            $all = [...$all, ...$message->callbackData()];
        }

        return $all;
    }

    private function textFor(string $chatId): string
    {
        return implode("\n", array_map(fn ($m) => $m->text, $this->telegram->renderHistoryFor($chatId)));
    }

    private function resetChats(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::REQUESTER, self::SUPERVISOR, self::OPERATOR] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }

    /**
     * Device 700 on a Local Priority plan, sold one 500 GB block, with
     * Starlink renewing exactly that; a second configuration of two blocks.
     *
     * @return array{0:CommercialPlan,1:CommercialPlanConfiguration,2:CommercialPlanConfiguration}
     */
    private function monthlyChangeFixture(): array
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('accounts.configurable_plan_change_enabled', true);
        $base = 'cy-consumer-local-priority-terminal-access-fee';
        $block = 'cy-consumer-local-priority-500gb-data-block';
        $plan = $this->dataBlockPlan(rules: [500 => [0, 40]], productId: $base);
        $plan->forceFill(['plan_change_immediate_enabled' => true, 'plan_change_next_cycle_enabled' => true])->save();
        $product = ProviderProduct::forceCreate(['product_id' => $block, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK]);
        app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $plan, [
            'block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $product->id,
        ]);
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 500, '100.00');
        $one = $this->publishedConfiguration($plan, [500 => 1], newActivation: false, planChange: true);
        $two = $this->publishedConfiguration($plan, [500 => 2], newActivation: false, planChange: true);

        // Device 700 was sold one 500 GB block, and Starlink renews exactly that.
        $offers = collect(app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('plan_change', 'USD', '700'));
        $selection = app(CustomerPlanSelection::class);
        $sold = $selection->freezeConfiguration($selection->configurationSnapshot($plan->id, $one->id,
            $offers->firstWhere('configuration.id', $one->id)['price']['pricing_token'], 'plan_change', 'USD', '700', 'next_cycle'), 'plan_change', 'USD', '700');
        $account = StarlinkAccount::query()->where('account_number', '700')->firstOrFail();
        $account->forceFill(['commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => null, 'commercial_price_quote_id' => $sold['quote_id']])->saveQuietly();
        AccountProviderPlanReading::query()->updateOrInsert(['starlink_account_id' => $account->id], [
            'product_id' => $base, 'service_line_id' => 'SL-700-1', 'subscription_reference_id' => 'SUB-700-1', 'observed_at' => now()->subMinute(),
        ]);
        AccountProviderDataPoolReading::query()->updateOrInsert(['starlink_account_id' => $account->id], [
            'service_line_id' => 'SL-700-1', 'subscription_reference_id' => 'SUB-700-1', 'data_pool_id' => 'DP-DF-700', 'base_product_id' => $base,
            'recurring_blocks' => json_encode([['product_id' => $block, 'units' => 1, 'unit_bytes' => null]]),
            'current_blocks' => json_encode([['product_id' => $block, 'count' => 1, 'bytes' => null, 'type' => 'RecurringPerBillingCycle', 'starts_at' => null, 'expires_at' => now()->addWeeks(3)->toISOString()]]),
            'observed_at' => now()->subMinute(),
        ]);

        return [$plan, $one, $two];
    }

    private function actingAsRequesterOnTheWeb(): void
    {
        $this->actingAs($this->requester);
        $twoFactor = app(TwoFactorService::class);
        $setup = $twoFactor->beginSetup($this->requester);
        $twoFactor->confirmSetup($this->requester, $this->totpCodeFor($setup['secret']));
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function account(string $number, ?string $amount, ?string $package = null, ?Entity $entity = null, ?DistributionPlace $place = null): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => ($entity ?? $this->entity)->id,
            'distribution_place_id' => ($place ?? $this->place)->id,
            'service_status' => 'فعال',
            'financial_value_amount' => $amount,
            'package' => $package,
            'is_active' => true,
        ])->saveQuietly();
    }

    private function linkRequester(): void
    {
        $this->requester = User::factory()->create(['email' => 'plan-requester@example.test', 'telegram_chat_id' => self::REQUESTER]);
        $this->requester->forceFill(['role' => User::ROLE_SENDER, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $this->requester->id, 'entity_id' => $this->entity->id, 'granted_at' => now()])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => self::REQUESTER,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'user_id' => $this->requester->id,
            'is_active' => true,
        ])->save();
    }

    /** The requester becomes their own branch's Classification Supervisor. */
    private function supervisorRequester(): void
    {
        IntakeSender::query()->where('telegram_id', self::REQUESTER)->delete();
        UserScopeGrant::query()->where('user_id', $this->requester->id)->delete();
        $this->requester->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $this->requester->id, 'classification_id' => $this->classification->id, 'granted_at' => now()])->save();

        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف نفسه',
            'telegram_id' => self::REQUESTER,
            'is_active' => true,
        ]);
        $supervisor->forceFill(['user_id' => $this->requester->id])->save();
    }

    private function supervisor(string $telegramId, Classification $classification, bool $active = true): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$telegramId,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }

    private function operator(string $telegramId): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);

        return $operator->fresh();
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
    }

    /**
     * A press on the chat's live message, bound the way the bot binds its own
     * customer buttons (`InteractsWithIntakeTelegram::customerCallback`).
     *
     * @return array<string,mixed>
     */
    private function tap(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => [
                'message_id' => $this->customerCallbackMessageId($chatId),
                'chat' => ['id' => $chatId, 'type' => 'private'],
            ],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }
}
