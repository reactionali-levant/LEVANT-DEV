<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeConversionApprovalDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «تحويل الطلب» → «📦 تغيير الباقة», and back.
 *
 * Most requests that really need a package change arrive as «بلاغ عطل»: the
 * customer used up the 100 GB priority data. The Operator converts — and the
 * pair the request becomes is the SERVER's, derived from the account,
 * previewed before the Operator writes a reason, and derived again under the
 * row lock, where it must still be the pair the preview showed.
 *
 * Everything else is the conversion architecture as it stands: one
 * Classification Supervisor approval, a rejection that restores the request
 * exactly, nothing to the requester, an independent approver, a durable card.
 */
final class PlanChangeConversionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '880100';

    private const SUPERVISOR = '880200';

    private const OPERATOR = '880300';

    private const CARD = 5000;

    private const PRIORITY_BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    private IntakeOperator $operator;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Active->value,
            'financial_value_amount' => '65.00',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ]);

        $this->operator = $this->operator(self::OPERATOR);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    public function test_dynamic_conversion_selects_a_published_200gb_plan_binds_preview_and_requires_fresh_approval(): void
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);
        $plan = CommercialPlan::forceCreate(['key' => 'conversion-200', 'name_ar' => 'باقة 200',
            'data_allowance_gb' => 200, 'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
        $product = ProviderProduct::forceCreate(['product_id' => 'new-reviewed-200', 'region_code' => 'CY',
            'product_type' => 'subscription_plan', 'data_allowance_gb' => 200, 'classified_by_user_id' => User::factory()->create()->id, 'classified_at' => now()]);
        CommercialPlanProductMap::create(['commercial_plan_id' => $plan->id,
            'provider_product_id' => $product->id, 'region_code' => 'CY', 'direction' => 'both']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $choose = "cvt:{$submission->id}:0:p";
        $this->tapAs(self::OPERATOR, $choose, self::CARD);
        $old = $this->lastRenderOf(self::OPERATOR, self::CARD)->callbackData()[0];
        $this->tapAs(self::OPERATOR, $choose, self::CARD);
        $current = $this->lastRenderOf(self::OPERATOR, self::CARD)->callbackData()[0];
        $this->tapAs(self::OPERATOR, $old, self::CARD);
        $this->assertSame('choose_commercial_plan', IntakeConversation::where('telegram_id', self::OPERATOR)->value('step'));
        $this->tapAs(self::OPERATOR, $current, self::CARD);
        $preview = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('باقة 200', $preview->text);
        $this->assertStringContainsString('115.00 USD', $preview->text);
        $this->tapAs(self::OPERATOR, "cvp:{$submission->id}:0:forged", self::CARD);
        $this->assertSame('commercial_preview', IntakeConversation::where('telegram_id', self::OPERATOR)->value('step'));
        $this->tapAs(self::OPERATOR, $preview->callbackData()[0], self::CARD);
        $this->say(self::OPERATOR, 'المطلوب تغيير الباقة');
        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame($plan->id, $fresh->payload['target_plan_id']);
        $this->assertArrayNotHasKey('target_package', $fresh->payload);
        $this->assertSame($price->id, $fresh->payload['commercial_selection']['price_id']);
        $this->assertSame(11500, $fresh->payload['commercial_selection']['sell_price_minor']);
        $this->assertSame('pending', $fresh->approval_status);
        $this->assertFalse($fresh->isOperatorActionable());
        $this->tapAs(self::OPERATOR, $preview->callbackData()[0], self::CARD);
        $this->assertSame(1, IntakeSubmissionConversion::count(), 'stale continuation repeated the conversion');
    }

    // ---- the current plan is LEVANT's record, never a provider read ---------
    //
    // A conversion is the MANUAL flow, like the requester's own «تغيير الباقة»:
    // its current plan is the account's `commercial_plan_id` (then the legacy
    // baseline), and the lock re-derives it the same way. The preview used to
    // take it from the last sync's provider reading through the legacy product
    // map instead — which cannot name a Priority plan at all, nor a Roam id
    // outside the five it knows — so once a sync had read the line, the
    // Operator was told its package was unknown (or offered a list the next
    // step refused as «changed»). Found 2026-11-11 after fixed-plan sync went live.

    public function test_a_priority_line_bound_by_a_sync_converts_from_its_stored_plan(): void
    {
        [$local50, $local50Price] = $this->commercialCatalog();
        [$local100, $local100Price] = $this->fixedPlan('localpriority100', 'Local Priority 100', 100, 9000);
        $this->bindAccount($local50, $local50Price);
        ProviderProduct::forceCreate(['product_id' => self::PRIORITY_BASE, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK_BASE]);
        $this->readByProvider(self::PRIORITY_BASE);
        $submission = $this->request('fault', ['problem' => 'انتهت البيانات']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $menu = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('الباقة الحالية: Local Priority 50', $menu->text);
        $this->assertContains('Local Priority 100 — 90.00 USD — فوري', $this->buttonTexts($menu->keyboard));
        $this->assertEmpty(array_filter($this->buttonTexts($menu->keyboard), fn (string $t): bool => str_starts_with($t, 'Local Priority 50')), 'the current plan was offered as its own target');

        $this->tapAs(self::OPERATOR, $this->callbackFor($menu, 'Local Priority 100 — 90.00 USD — فوري'), self::CARD);
        $preview = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('90.00 USD', $preview->text);
        $this->tapAs(self::OPERATOR, $preview->callbackData()[0], self::CARD);
        $this->say(self::OPERATOR, 'انتهت بيانات الدورة ويحتاج باقة أكبر');

        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame($local50->id, $fresh->payload['current_plan_id']);
        $this->assertSame($local100->id, $fresh->payload['target_plan_id']);
        $this->assertSame($local100Price->id, $fresh->payload['commercial_selection']['price_id']);
        $this->assertSame('pending', $fresh->approval_status);
        $this->assertSame(1, IntakeSubmissionConversion::count());
    }

    /** @return array<string,array{0:?string}> */
    public static function readsTheLegacyMapCannotName(): array
    {
        return [
            'a read with no product' => [null],
            'a Roam id outside the legacy map' => ['us-consumer-subscription-mini-roam-300'],
            'a Priority base' => [self::PRIORITY_BASE],
        ];
    }

    #[DataProvider('readsTheLegacyMapCannotName')]
    public function test_a_provider_read_the_legacy_map_cannot_name_never_blocks_the_stored_plan(?string $productId): void
    {
        $this->commercialCatalog();
        $this->fixedPlan('localpriority100', 'Local Priority 100', 100, 9000);
        $unlimited = CommercialPlan::query()->where('key', 'legacy-unlimited')->firstOrFail();
        $this->bindAccount($unlimited, $unlimited->prices()->firstOrFail());
        $this->readByProvider($productId);
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $menu = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('الباقة الحالية: غير محدود', $menu->text);
        $this->assertContains('Local Priority 100 — 90.00 USD — فوري', $this->buttonTexts($menu->keyboard));
        $this->assertSame('choose_commercial_plan', IntakeConversation::where('telegram_id', self::OPERATOR)->value('step'));
    }

    public function test_a_provider_read_of_another_plan_never_replaces_the_stored_plan(): void
    {
        [$local50] = $this->commercialCatalog();
        $hundred = CommercialPlan::query()->where('key', 'legacy-100gb')->firstOrFail();
        $this->bindAccount($hundred, $hundred->prices()->firstOrFail());
        // The seeded legacy map names this id «غير محدود»: Starlink and LEVANT disagree.
        $this->readByProvider('cy-consumer-subscription-mini-mobile-regional-increased-0526');
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $menu = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('الباقة الحالية: 100 GB', $menu->text);
        $this->tapAs(self::OPERATOR, $this->callbackFor($menu, 'Local Priority 50 — 65.00 USD — فوري'), self::CARD);
        $preview = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertSame('commercial_preview', IntakeConversation::where('telegram_id', self::OPERATOR)->value('step'), 'the choice was refused: '.$this->lastAcknowledgement());
        $this->tapAs(self::OPERATOR, $preview->callbackData()[0], self::CARD);
        $this->say(self::OPERATOR, 'العميل يريد الباقة المحلية');

        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame($hundred->id, $fresh->payload['current_plan_id'], 'the provider read replaced LEVANT\'s plan');
        $this->assertSame($local50->id, $fresh->payload['target_plan_id']);
    }

    public function test_a_known_provider_read_never_supplies_a_plan_levant_does_not_have(): void
    {
        $this->commercialCatalog();
        // No commercial plan and no legacy baseline LEVANT can name.
        $this->account->forceFill(['financial_value_amount' => '95.00', 'package' => '100gb'])->saveQuietly();
        $this->readByProvider('cy-consumer-subscription-mini-mobile-regional-increased-0526');
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $this->assertStringContainsString('تعذّر تحديد الباقة الحالية لهذا الجهاز', $this->lastAcknowledgement());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'a choice was offered for a plan LEVANT does not hold');
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertSame(0, IntakeSubmissionConversion::count());
    }

    public function test_a_data_block_plan_is_offered_no_conversion_target_whatever_its_flag(): void
    {
        $this->commercialCatalog();
        config()->set('accounts.configurable_plan_change_enabled', true);
        $blocks = CommercialPlan::forceCreate(['key' => 'local-priority-blocks', 'name_ar' => 'Local Priority حزم',
            'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true,
            'configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS]);
        $this->account->forceFill(['commercial_plan_id' => $blocks->id])->saveQuietly();
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        // Leaving a data-block plan is not a built transition (the resolver
        // refuses it whatever the flag): a list here only dead-ends at «تغيّرت».
        $this->assertStringContainsString('لا توجد باقة تغيير منشورة ومناسبة لهذا الجهاز', $this->lastAcknowledgement());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
        $this->assertSame('fault', $submission->fresh()->command);
    }

    public function test_a_known_plan_with_nothing_published_to_change_to_is_not_called_unknown(): void
    {
        [$local50, $local50Price] = $this->commercialCatalog();
        // The seeded legacy plans are published for a change: unpublish them so
        // the account's own plan is the only one left.
        CommercialPlan::query()->where('key', 'like', 'legacy-%')->update(['visible_in_plan_change' => false]);
        $this->bindAccount($local50, $local50Price);
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $this->assertStringContainsString('لا توجد باقة تغيير منشورة ومناسبة لهذا الجهاز', $this->lastAcknowledgement());
        $this->assertStringNotContainsString('تعذّر تحديد الباقة الحالية', $this->lastAcknowledgement());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
        $this->assertSame('fault', $submission->fresh()->command);
    }

    // ---- 20–22: what may become a plan change, and what it may become --------

    public function test_a_fault_becomes_the_derived_plan_change_after_a_preview_and_a_reason(): void
    {
        $submission = $this->request('fault', ['problem' => 'الإنترنت بطيء جداً']);

        $this->convert($submission, 'نفدت بيانات الأولوية');

        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload);
        $this->assertSame(1, (int) $fresh->command_revision);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertFalse($fresh->isOperatorActionable());

        $row = IntakeSubmissionConversion::query()->sole();
        $this->assertSame(['fault', 'plan_change'], [$row->from_command, $row->to_command]);
        $this->assertSame(['problem' => 'الإنترنت بطيء جداً'], $row->from_payload);
        // The reason is the conversion's context, never the new payload.
        $this->assertSame('نفدت بيانات الأولوية', $row->reason);
        $this->assertArrayNotHasKey('problem', $fresh->payload);

        $card = $this->lastRenderOf(self::OPERATOR, self::CARD)->text;
        $this->assertStringContainsString('📨 تم إرسال طلب تحويل النوع إلى مشرف التصنيف للموافقة.', $card);
        $this->assertStringContainsString('إلى: تغيير الباقة', $card);
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', $card);
    }

    /** @return array<string,array{0:string,1:array<string,string>,2:string}> */
    public static function otherSources(): array
    {
        return [
            'password' => ['password_change', [], IntakeSubmission::APPROVAL_NOT_REQUIRED],
            'stop' => ['device_stop', ['stop_reason' => 'انتهى العقد'], IntakeSubmission::APPROVAL_APPROVED],
            'temporary stop' => ['device_temporary_stop', ['stop_reason' => 'إجازة'], IntakeSubmission::APPROVAL_APPROVED],
            'reactivation' => ['stopped_device_reactivation', [], IntakeSubmission::APPROVAL_APPROVED],
        ];
    }

    /** @param array<string,string> $payload */
    #[DataProvider('otherSources')]
    public function test_every_existing_account_source_may_become_a_plan_change(string $source, array $payload, string $approval): void
    {
        $submission = $this->request($source, $payload, $approval);
        $this->assertContains('plan_change', app(RequestConversionService::class)->targetsFor($submission));

        $this->convert($submission, 'المطلوب تغيير الباقة');

        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertNull($fresh->approved_at, 'an approval of the old type carried to the plan change');
    }

    public function test_a_plan_change_may_become_any_other_existing_account_type_and_never_itself(): void
    {
        $service = app(RequestConversionService::class);
        $plan = $this->request('plan_change', ['current_package' => '100gb', 'target_package' => 'unlimited'], IntakeSubmission::APPROVAL_APPROVED);

        // Every type that would change something. The device is «فعال», so a
        // reactivation would not (since 2026-10-16, `ServiceStateNoOp`) and is
        // not offered; stopped, it is offered and a temporary stop is not.
        $this->assertSame(
            ['device_stop', 'device_temporary_stop', 'fault'],
            $service->targetsFor($plan),
        );
        $this->account->forceFill(['service_status' => ServiceStatus::Suspended->value])->save();
        $this->assertSame(
            ['stopped_device_reactivation', 'device_stop', 'fault'],
            $service->targetsFor($plan),
        );
        $this->account->forceFill(['service_status' => ServiceStatus::Active->value])->save();
        // Never a New Activation, either way round.
        $this->assertSame([], $service->targetsFor($this->request('new_activation', [])));
        $this->assertNotContains('new_activation', RequestConversionService::TARGETS);

        $this->tapAs(self::OPERATOR, "cv:{$plan->id}:0", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$plan->id}:0:f", self::CARD);
        $this->say(self::OPERATOR, 'العطل في الراوتر وليس في الباقة');

        $fresh = $plan->fresh();
        $this->assertSame('fault', $fresh->command);
        $this->assertSame(['problem' => 'العطل في الراوتر وليس في الباقة'], $fresh->payload, 'the package pair leaked into the fault');
        $this->assertSame(
            ['current_package' => '100gb', 'target_package' => 'unlimited'],
            IntakeSubmissionConversion::query()->sole()->from_payload,
        );
    }

    // ---- 23–27: the preview, and what it binds -------------------------------

    /** @return array<string,array{0:string,1:string,2:string,3:string}> */
    public static function directions(): array
    {
        return [
            '100 GB → open' => ['65.00', 'باقة 100 GB', 'الباقة المفتوحة', 'unlimited'],
            'open → 100 GB' => ['130.00', 'الباقة المفتوحة', 'باقة 100 GB', '100gb'],
        ];
    }

    #[DataProvider('directions')]
    public function test_choosing_the_plan_change_shows_the_derived_preview_first(string $amount, string $current, string $target, string $targetKey): void
    {
        $this->account->forceFill(['financial_value_amount' => $amount])->saveQuietly();
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:0", self::CARD);
        $targets = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertContains("cvt:{$submission->id}:0:p", $targets->callbackData());
        $this->assertContains('📦 تغيير الباقة', $this->buttonTexts($targets->keyboard));

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $preview = $this->lastRenderOf(self::OPERATOR, self::CARD);
        $this->assertStringContainsString('📦 تحويل الطلب إلى تغيير باقة', $preview->text);
        $this->assertStringContainsString('رقم الجهاز: 700', $preview->text);
        $this->assertStringContainsString("الباقة الحالية حسب LEVANT: {$current}", $preview->text);
        $this->assertStringContainsString('آخر مزامنة مع Starlink: لا توجد مزامنة مسجّلة لهذا الجهاز', $preview->text);
        $this->assertStringContainsString('تحقّق من الباقة في Starlink قبل المتابعة.', $preview->text);
        $this->assertStringContainsString("سيصبح الطلب: تغيير الباقة إلى «{$target}»", $preview->text);
        $this->assertSame(["cvp:{$submission->id}:0:{$targetKey}", "cv:{$submission->id}:0"], $preview->callbackData());
        $this->assertSame(['✅ متابعة التحويل', '↩️ رجوع'], $this->buttonTexts($preview->keyboard));

        // A preview writes nothing and asks nothing yet.
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'the reason was asked before the preview was confirmed');
    }

    public function test_an_unsupported_package_cannot_become_a_plan_change(): void
    {
        $this->account->forceFill(['financial_value_amount' => '95.00', 'package' => '100gb'])->saveQuietly();
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:0", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);

        $this->assertStringContainsString('تعذّر تحديد الباقة الحالية لهذا الجهاز', $this->lastAcknowledgement());
        $this->assertStringNotContainsString('📦 تحويل الطلب إلى تغيير باقة', $this->lastRenderOf(self::OPERATOR, self::CARD)->text);

        // And the service refuses it outright, whatever it is told.
        $result = app(RequestConversionService::class)->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ', 'unlimited');
        $this->assertSame('package_unknown', $result->refusal);
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    public function test_a_forged_continue_cannot_choose_the_target_package(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);

        // The account means 100 GB → open; the forged press names 100 GB.
        $this->tapAs(self::OPERATOR, "cvp:{$submission->id}:0:100gb", self::CARD);

        $this->assertStringContainsString('تغيّرت باقة الجهاز بعد عرض المعاينة', $this->lastAcknowledgement());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
        $this->assertSame('fault', $submission->fresh()->command);

        // Below the button, the service holds the same line: the expected
        // target is compared, never written, and is required.
        $service = app(RequestConversionService::class);
        $this->assertSame('intent_changed', $service->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ', '100gb')->refusal);
        $this->assertSame('intent_changed', $service->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ', 'anything')->refusal);
        $this->assertSame('intent_changed', $service->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ')->refusal);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.submission.conversion_denied']);

        // Control: the pair the account means converts.
        $this->assertTrue($service->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ', 'unlimited')->ok());
    }

    public function test_another_operators_request_is_never_previewed(): void
    {
        $outsider = $this->operator('880400', Classification::create(['name' => 'شركة أخرى']));
        $submission = $this->request('fault', ['problem' => 'بطء']);

        $this->tapAs('880400', "cvt:{$submission->id}:0:p", self::CARD);
        $this->tapAs('880400', "cvp:{$submission->id}:0:unlimited", self::CARD);

        $this->assertSame([], $this->telegram->renderHistoryFor('880400'), 'another Classification\'s request was drawn');
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertNotNull($outsider);
    }

    // ---- 28–31: the reason, the lock, the revision, the moved plan ----------

    public function test_the_reason_is_still_required_and_written_by_the_operator(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->openReason($submission);

        $prompt = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('🔄 تحويل الطلب', $prompt);
        $this->assertStringContainsString('اكتب سبب التحويل', $prompt);

        $this->say(self::OPERATOR, 'لا');
        $this->assertSame('fault', $submission->fresh()->command, 'a two-letter reason converted the request');
        $this->assertStringContainsString('سبب التحويل يجب أن يكون', (string) $this->telegram->lastRenderedText(self::OPERATOR));

        $this->say(self::OPERATOR, 'نفدت بيانات الأولوية');
        $this->assertSame('plan_change', $submission->fresh()->command);
        $this->assertSame('نفدت بيانات الأولوية', IntakeSubmissionConversion::query()->sole()->reason);
    }

    public function test_a_stale_revision_is_refused_at_every_step(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $submission->forceFill(['command_revision' => 2])->save();

        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:1:p", self::CARD);
        $this->assertStringContainsString('تغيّر نوع هذا الطلب بعد إرسال هذه البطاقة', $this->lastAcknowledgement());
        $this->tapAs(self::OPERATOR, "cvp:{$submission->id}:1:unlimited", self::CARD);
        $this->assertStringContainsString('تغيّر نوع هذا الطلب بعد إرسال هذه البطاقة', $this->lastAcknowledgement());
        $this->assertSame('stale', app(RequestConversionService::class)->convert($this->operator, $submission->id, 1, 'plan_change', 'سبب كافٍ', 'unlimited')->refusal);

        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    public function test_a_plan_that_moves_after_the_preview_is_refused_and_the_reopened_preview_shows_the_new_direction(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->openReason($submission);

        // A live sync lands while the Operator is typing the reason.
        $this->account->forceFill(['financial_value_amount' => '130.00'])->saveQuietly();
        $this->say(self::OPERATOR, 'نفدت بيانات الأولوية');

        $fresh = $submission->fresh();
        $this->assertSame('fault', $fresh->command, 'the opposite change was written');
        $this->assertSame(['problem' => 'بطء'], $fresh->payload);
        $this->assertSame(0, (int) $fresh->command_revision);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
        $this->assertSame(0, IntakeConversionApprovalDelivery::query()->count(), 'a Supervisor was owed a card for nothing');
        $this->assertStringContainsString('تغيّرت باقة الجهاز بعد عرض المعاينة', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'the stale reason prompt stayed open');

        // Reopened, the preview describes the account as it is now.
        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:0", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:0:p", self::CARD);
        $this->assertStringContainsString('سيصبح الطلب: تغيير الباقة إلى «باقة 100 GB»', $this->lastRenderOf(self::OPERATOR, self::CARD)->text);
    }

    public function test_a_staged_completion_and_a_conversion_cannot_both_happen(): void
    {
        // The completion staging takes the same row lock; whichever is first
        // wins and the other is refused with nothing written.
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:0", 6000);

        $result = app(RequestConversionService::class)->convert($this->operator, $submission->id, 0, 'plan_change', 'سبب كافٍ', 'unlimited');

        $this->assertSame('draft_staged', $result->refusal);
        $this->assertSame('fault', $submission->fresh()->command);
    }

    // ---- 32–37: the Supervisor, once, independently -------------------------

    public function test_the_conversion_card_names_the_change_and_one_approval_makes_it_actionable(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->convert($submission, 'نفدت بيانات الأولوية');

        $card = $this->textFor(self::SUPERVISOR);
        $this->assertStringContainsString('🔄 طلب تحويل نوع — بانتظار موافقتك', $card);
        $this->assertStringContainsString('من: بلاغ عطل', $card);
        $this->assertStringContainsString('إلى: تغيير الباقة', $card);
        $this->assertStringContainsString('السبب: نفدت بيانات الأولوية', $card);
        $this->assertStringContainsString('الباقة الحالية حسب LEVANT: باقة 100 GB', $card);
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', $card);
        foreach (['cy-consumer', 'EUR', '€', 'شركة الشام', 'مدرسة الزهور'] as $internal) {
            $this->assertStringNotContainsString($internal, $card);
        }
        // Exactly one card, on the durable path.
        $this->assertSame(1, IntakeConversionApprovalDelivery::query()->count());
        $this->assertCount(1, array_filter($this->allCallbacks(self::SUPERVISOR), fn (string $c): bool => $c === 'ap:ok:'.$submission->id.':1'));

        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7000);

        $fresh = $submission->fresh();
        $this->assertSame('plan_change', $fresh->command);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertTrue($fresh->isOperatorActionable(), 'the converted plan change waits for a second approval');
        $this->assertSame(1, IntakeSubmissionConversionDecision::query()->count());
        // No second card for the plan change as a fresh request.
        $this->assertCount(1, array_filter($this->allCallbacks(self::SUPERVISOR), fn (string $c): bool => str_starts_with($c, 'ap:ok:')));
        $this->assertContains("st:done:{$submission->id}:1", $this->allCallbacks(self::OPERATOR));
        $this->assertStringContainsString($submission->reference, $this->queueText());

        // The approved conversion completes as a plan change: its own words,
        // target package with financial state unchanged, and one Data Entry follow-up. The
        // snapshot belongs to the converted revision, not the original fault.
        $before = $this->account->fresh()->only(['financial_value_amount', 'service_status']);
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:1", 6001);
        $this->tapAs(self::OPERATOR, "cf:done:{$submission->id}", 6002);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame($before, $this->account->fresh()->only(array_keys($before)));
        $this->assertSame('unlimited', $this->account->fresh()->package);
        $this->assertNotNull($this->account->fresh()->manual_package_confirmed_at);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame(ActivationDataEntryTask::OPERATION_PLAN_CHANGE, $task->operation);
        $this->assertSame((int) $submission->id, (int) $task->submission_id);
        $this->assertSame((int) $this->account->id, (int) $task->starlink_account_id);
        $this->assertNull($task->plan_change_execution_id);
        $this->assertSame('manual_completion', $task->plan_change_completion['source']);
        $this->assertSame(1, $task->plan_change_completion['command_revision']);
        $this->assertSame('100gb', $task->plan_change_completion['current_package']);
        $this->assertSame('unlimited', $task->plan_change_completion['target_package']);
        $this->assertStringContainsString('✅ تم تغيير الباقة إلى «الباقة المفتوحة» للجهاز 700', $this->textFor(self::REQUESTER));
    }

    public function test_a_rejection_restores_the_original_exactly_with_nothing_of_the_plan_change_left(): void
    {
        $supervisor = IntakePartySupervisor::query()->sole();
        $submission = $this->request('device_stop', ['stop_reason' => 'انتهى العقد'], IntakeSubmission::APPROVAL_APPROVED);
        $approvedAt = now()->subDay()->startOfSecond();
        $submission->forceFill(['approved_by_supervisor_id' => $supervisor->id, 'approved_at' => $approvedAt])->save();

        $this->convert($submission, 'المطلوب تغيير الباقة لا الإيقاف');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7100);

        $fresh = $submission->fresh();
        $this->assertSame('device_stop', $fresh->command);
        $this->assertSame(['stop_reason' => 'انتهى العقد'], $fresh->payload, 'the plan-change pair leaked into the restored request');
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame($supervisor->id, (int) $fresh->approved_by_supervisor_id);
        $this->assertTrue($approvedAt->equalTo($fresh->approved_at));
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertSame(2, (int) $fresh->command_revision);
        $this->assertSame(IntakeSubmissionConversionDecision::REJECTED, IntakeSubmissionConversionDecision::query()->sole()->decision);
        $this->assertStringContainsString('↩️ رفض مشرف التصنيف تحويل نوع الطلب', $this->textFor(self::OPERATOR));
    }

    public function test_the_requester_hears_nothing_of_a_conversion_either_way(): void
    {
        $approved = $this->request('fault', ['problem' => 'بطء']);
        $this->convert($approved, 'نفدت بيانات الأولوية');
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$approved->id.':1', 7200);

        $rejected = $this->request('fault', ['problem' => 'بطء']);
        $this->convert($rejected, 'نفدت بيانات الأولوية');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$rejected->id.':1', 7201);

        $this->assertSame([], $this->telegram->renderHistoryFor(self::REQUESTER));
    }

    public function test_the_audit_records_who_converted_what_from_what_and_why(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->convert($submission, 'نفدت بيانات الأولوية');

        $audit = AuditEvent::query()->where('action', 'intake.submission.converted')->sole();
        $this->assertSame('fault', $audit->metadata['from']);
        $this->assertSame('plan_change', $audit->metadata['to']);
        $this->assertSame(1, $audit->metadata['revision']);
        $this->assertSame(mb_strlen('نفدت بيانات الأولوية'), $audit->metadata['reason_length']);
        $this->assertSame(['current_package' => '100gb', 'target_package' => 'unlimited'], $audit->metadata['plan_change']);
        $this->assertSame((int) $this->operator->user_id, (int) $audit->actor_user_id);
        $this->assertSame((int) $this->operator->id, (int) IntakeSubmissionConversion::query()->sole()->converted_by_operator_id);
    }

    public function test_a_supervisor_who_converted_it_may_not_approve_it(): void
    {
        // The converting Operator is also a Supervisor of the Classification.
        $converter = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشغل المشرف',
            'telegram_id' => self::OPERATOR,
            'is_active' => true,
        ]);
        $converter->forceFill(['user_id' => $this->operator->user_id])->save();
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->convert($submission, 'نفدت بيانات الأولوية');

        $this->tapAs(self::OPERATOR, 'ap:ok:'.$submission->id.':1', 7300);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status, 'the converter approved their own conversion');

        // Control: the independent Supervisor can.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7301);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    // ---- 38: the card is owed, and recovered ---------------------------------

    public function test_a_card_that_failed_to_send_is_recovered_with_the_package_lines(): void
    {
        $submission = $this->request('fault', ['problem' => 'بطء']);
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SUPERVISOR);

        $this->convert($submission, 'نفدت بيانات الأولوية');

        $delivery = IntakeConversionApprovalDelivery::query()->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $delivery->status);
        $this->assertSame('plan_change', $submission->fresh()->command);

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:conversion-approvals-recover')->assertSuccessful();

        $this->assertSame(ActivationDeliveryStatus::Sent->value, $delivery->fresh()->status);
        $card = $this->textFor(self::SUPERVISOR);
        $this->assertStringContainsString('إلى: تغيير الباقة', $card);
        $this->assertStringContainsString('الباقة المطلوبة: الباقة المفتوحة', $card);
        $this->assertContains('ap:ok:'.$submission->id.':1', $this->allCallbacks(self::SUPERVISOR));
    }

    // ---- helpers --------------------------------------------------------------

    /**
     * The dynamic catalogue as production runs it: the legacy plans and their
     * seeded product map, and one published fixed Priority plan.
     *
     * @return array{0:CommercialPlan,1:CommercialPlanPrice}
     */
    private function commercialCatalog(): array
    {
        $this->seed(LegacyPlansCatalogSeeder::class);
        config()->set('accounts.dynamic_plans_enabled', true);

        return $this->fixedPlan('localpriority50', 'Local Priority 50', 50, 6500);
    }

    /** @return array{0:CommercialPlan,1:CommercialPlanPrice} */
    private function fixedPlan(string $key, string $name, int $gb, int $sellMinor): array
    {
        $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $name, 'data_allowance_gb' => $gb,
            'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => $sellMinor, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);

        return [$plan, $price];
    }

    private function bindAccount(CommercialPlan $plan, CommercialPlanPrice $price): void
    {
        $this->account->forceFill(['commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id])->saveQuietly();
    }

    /** What a clean live sync records (`ProviderPlanIdentity::record`). */
    private function readByProvider(?string $productId): void
    {
        (new AccountProviderPlanReading)->forceFill([
            'starlink_account_id' => $this->account->id,
            'product_id' => $productId,
            'service_line_id' => 'SL-DF-700-1',
            'subscription_reference_id' => 'ref-700',
            'observed_at' => now()->subMinute(),
        ])->save();
    }

    private function callbackFor(RenderedTelegramMessage $message, string $buttonText): string
    {
        foreach ($message->keyboard ?? [] as $row) {
            foreach ($row as $button) {
                if (($button['text'] ?? null) === $buttonText) {
                    return (string) $button['callback_data'];
                }
            }
        }
        $this->fail("no «{$buttonText}» button among: ".implode(' | ', $this->buttonTexts($message->keyboard)));
    }

    /** @param array<string,string> $payload */
    private function request(string $command, array $payload, string $approval = IntakeSubmission::APPROVAL_NOT_REQUIRED): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => 'PCV'.random_int(10000, 99999),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '700',
            'sender_telegram_id' => self::REQUESTER,
            'owner_operator_id' => $this->operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => $approval,
            'priority' => 'normal',
            'payload' => $payload,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ]);
        if ($approval === IntakeSubmission::APPROVAL_APPROVED) {
            $submission->forceFill(['approved_at' => now()])->save();
        }

        return $submission->fresh();
    }

    /** Menu → «تغيير الباقة» → preview → «متابعة»: the reason prompt is open. */
    private function openReason(IntakeSubmission $submission): void
    {
        $rev = (int) $submission->fresh()->command_revision;
        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:{$rev}", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:{$rev}:p", self::CARD);
        $continue = array_values(array_filter(
            $this->lastRenderOf(self::OPERATOR, self::CARD)->callbackData(),
            fn (string $c): bool => str_starts_with($c, 'cvp:'),
        ));
        $this->assertCount(1, $continue, 'the preview offered no «متابعة»');
        $this->tapAs(self::OPERATOR, $continue[0], self::CARD);
    }

    private function convert(IntakeSubmission $submission, string $reason): void
    {
        $this->openReason($submission);
        $this->say(self::OPERATOR, $reason);
    }

    private function operator(string $telegramId, ?Classification $classification = null): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => true]);
        $operator->assignedClassifications()->sync([($classification ?? $this->classification)->id]);

        return $operator->fresh();
    }

    private function tapAs(string $chatId, string $data, int $messageId): void
    {
        $this->app->make(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => $chatId]],
            'data' => $data,
        ]]);
    }

    private function say(string $chatId, string $text): void
    {
        $this->app->make(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]]);
    }

    private function queueText(): string
    {
        $before = count($this->telegram->renderHistoryFor(self::OPERATOR));
        $this->app->make(OperatorBotService::class)->handleMessage($this->operator->fresh(), self::OPERATOR, '/mine');

        return implode("\n", array_map(fn ($m) => $m->text, array_slice($this->telegram->renderHistoryFor(self::OPERATOR), $before)));
    }

    private function lastAcknowledgement(): string
    {
        return (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? '');
    }

    private function textFor(string $chatId): string
    {
        return implode("\n", array_map(fn ($m) => $m->text, $this->telegram->renderHistoryFor($chatId)));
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

    private function lastRenderOf(string $chatId, int $messageId): RenderedTelegramMessage
    {
        $matches = array_values(array_filter(
            $this->telegram->renderHistoryFor($chatId),
            fn ($m): bool => $m->messageId === $messageId,
        ));
        $this->assertNotEmpty($matches, "message {$messageId} was never rendered");

        return $matches[array_key_last($matches)];
    }
}
