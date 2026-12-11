<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationApprovalService;
use App\Modules\StarlinkIntake\Services\ActivationMessageFactory;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * Activation V2 end to end at the service layer: the approval binds an account
 * through the serial decision table, the active job is the only hold, and the
 * account row learns nothing until Billing decides.
 *
 * The three properties this file exists to pin:
 *
 *  1. **Nothing final before success.** Binding a pool account writes no
 *     serial, no status, no reservation columns — the job row is the hold.
 *  2. **Success writes everything at once**: serial (normalised), `فعال`,
 *     `activated_at`, the actor, and the request's destination hierarchy.
 *  3. **Failure is case-shaped**: an account that owned its serial before the
 *     request keeps it and returns to `غير مفعل بعد`; a pool account walks
 *     away untouched — still `جاهز للتفعيل`, never having seen the serial.
 */
final class ActivationV2FlowTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => 20,
        ])->save();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الأول'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->branch->id, 'name' => 'المستودع'])->save();
    }

    // ---- approval: binding -----------------------------------------------------

    public function test_an_unknown_serial_binds_pool_stock_without_writing_the_account(): void
    {
        $stock = $this->readyStock('700', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918910', 'standard');

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('approved', $result->status);
        $job = $result->activationJob;
        $this->assertSame($stock->id, $job?->starlink_account_id);
        $this->assertSame(ActivationStatus::Pending, $job?->status);
        $this->assertSame('serial', $job?->identifier_type);
        $this->assertSame('4PBA05918910', $job?->identifier_value);

        // The hold is the job; the account row must not have moved at all.
        $fresh = $stock->fresh();
        $this->assertNull($fresh->serial_number, 'the serial was written before Billing decided');
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $fresh->service_status);
        $this->assertNull($fresh->reserved_at);
        $this->assertNull($fresh->activated_at);
        $this->assertNotSame(AllocationStatus::Reserved, $fresh->allocation_status);
    }

    /**
     * A request filed with a commercial selection is approved as `commercial`
     * and nothing else (2026-10-31 review): `100gb` or `unlimited` chosen on
     * one activated it on the legacy package and dropped the frozen price the
     * requester was shown. Refused by name, nothing written — and `commercial`
     * on a request without a selection is refused the same way.
     */
    public function test_a_package_that_contradicts_the_commercial_selection_is_refused_by_name(): void
    {
        $plan = CommercialPlan::forceCreate(['key' => 'activation-mismatch', 'name_ar' => 'باقة الأعمال', 'status' => 'active']);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 7600, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);
        $this->readyStock('707', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918912', 'standard', reference: 'REQCOMM02');
        $submission->forceFill(['payload' => ['commercial_selection' => [
            'plan_id' => $plan->id, 'plan_key' => $plan->key, 'plan_name_ar' => 'باقة الأعمال',
            'price_id' => $price->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'selected_at' => now()->toISOString(),
        ]]])->save();
        $approvals = app(ActivationApprovalService::class);

        foreach ([ActivationPackage::OneHundredGb, ActivationPackage::Unlimited] as $legacy) {
            $refused = $approvals->approve($supervisor, $submission->id, $legacy, 0);
            $this->assertSame('package_not_accepted', $refused->status, $legacy->value);
            $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
            $this->assertSame(0, IntakeActivationJob::query()->count(), 'a job was created on the legacy package');
        }
        $this->assertSame('package_contradicts_selection', AuditEvent::query()->where('action', 'intake.activation.approval_denied')->latest('id')->first()?->metadata['reason']);

        // `commercial` on a request filed without a selection.
        [, $plain] = $this->pendingApproval('4PBA05918913', 'standard', reference: 'REQPLAIN1');
        $this->assertSame('package_not_accepted', $approvals->approve($supervisor, $plain->id, ActivationPackage::Commercial, 0)->status);

        // Control: the commercial request approved as `commercial` keeps its frozen price.
        $approved = $approvals->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0);
        $this->assertSame('approved', $approved->status);
        $this->assertSame($price->id, $approved->activationJob?->commercial_plan_price_id);
    }

    public function test_unmapped_fixed_activation_uses_the_request_snapshot_and_sets_the_account_price_only_on_success(): void
    {
        $plan = CommercialPlan::forceCreate([
            'key' => 'activation-business', 'name_ar' => 'باقة الأعمال', 'status' => 'active',
            'visible_in_new_activation' => true,
        ]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 7600, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);
        $stock = $this->readyStock('706', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918911', 'standard', reference: 'REQCOMM01');
        $selection = app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id, 'new_activation', 'USD');
        $this->assertNotNull($selection, 'an unmapped fixed plan must be selectable before approval');
        $submission->forceFill(['payload' => ['commercial_selection' => $selection]])->save();
        $stock->forceFill(['financial_status' => 'مجاني'])->saveQuietly();

        // Approval and fulfillment retain the selection the requester saw,
        // even after the catalog gets a newer name and price.
        $price->forceFill(['effective_to' => now()])->save();
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 13000, 'billing_cycle' => 'monthly', 'effective_from' => now(),
        ]);
        // A hide after filing controls new choices only. This frozen request
        // is allowed to proceed through its existing approval.
        $plan->forceFill(['name_ar' => 'اسم أحدث', 'visible_in_new_activation' => false])->save();
        $this->assertDatabaseCount('commercial_plan_provider_map', 0);

        $approval = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0);

        $this->assertSame('approved', $approval->status);
        $job = $approval->activationJob;
        $this->assertNotNull($job);
        $this->assertSame(ActivationPackage::Commercial, $job->package);
        $this->assertSame($plan->id, $job->commercial_plan_id);
        $this->assertSame($price->id, $job->commercial_plan_price_id);
        $this->assertSame('باقة الأعمال', $job->commercial_plan_name_snapshot);
        $this->assertNull($stock->fresh()->commercial_plan_price_id, 'the price reached the account before activation succeeded');
        $dispatch = app(ActivationMessageFactory::class)->activation($job);
        $this->assertStringContainsString('باقة الأعمال', $dispatch);
        foreach (['USD', '115.00', '130.00', '76.00'] as $money) {
            $this->assertStringNotContainsString($money, $dispatch, 'a commercial price reached the supplier');
        }
        foreach ([['activation', 1001], ['billing', 1002]] as [$destination, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        $result = app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id);

        $this->assertSame('activated', $result->status);
        $this->assertSame($plan->id, $stock->fresh()->commercial_plan_id);
        $this->assertSame($price->id, $stock->fresh()->commercial_plan_price_id);
        $latest = AccountCommercialPlanPeriod::query()->where('starlink_account_id', $stock->id)->orderByDesc('id')->first();
        $this->assertSame(['new_activation', $price->id], [$latest?->source, $latest?->commercial_plan_price_id]);
        $this->assertSame('مجاني', $stock->fresh()->financial_status, 'commercial identity must not change the free status');
        $this->assertDatabaseCount('intake_plan_change_executions', 0);
        $this->assertDatabaseCount('commercial_plan_provider_map', 0);
    }

    public function test_a_data_block_activation_carries_its_quote_and_the_account_gets_it_only_on_success(): void
    {
        ['selection' => $selection, 'quote' => $quote] = $this->frozenActivationSelection();
        $stock = $this->readyStock('707', DeviceType::Standard);
        // A pool account from a previous life still names a fixed price: the
        // activation must replace it, never leave the two side by side.
        $old = CommercialPlan::forceCreate(['key' => 'old-life', 'name_ar' => 'قديمة', 'status' => 'active']);
        $oldPrice = CommercialPlanPrice::create([
            'commercial_plan_id' => $old->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 6500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay(),
        ]);
        $stock->forceFill(['commercial_plan_id' => $old->id, 'commercial_plan_price_id' => $oldPrice->id])->saveQuietly();
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918912', 'standard', reference: 'REQBLK01');
        $submission->forceFill(['payload' => ['commercial_selection' => $selection]])->save();

        $approval = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0);

        $this->assertSame('approved', $approval->status);
        $job = $approval->activationJob;
        $this->assertSame(
            [$quote->commercial_plan_id, null, $quote->id, 'أولوية محلية — 2×50GB + 1×500GB'],
            [$job->commercial_plan_id, $job->commercial_plan_price_id, $job->commercial_price_quote_id, $job->commercial_plan_name_snapshot],
        );
        $this->assertNull($stock->fresh()->commercial_price_quote_id, 'the quote reached the account before activation succeeded');
        foreach ([['activation', 1003], ['billing', 1004]] as [$destination, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id)->status);

        $account = $stock->fresh();
        $this->assertSame(
            [$quote->commercial_plan_id, null, $quote->id],
            [$account->commercial_plan_id, $account->commercial_plan_price_id, $account->commercial_price_quote_id],
        );
    }

    public function test_the_supplier_is_told_the_configuration_and_never_its_price(): void
    {
        ['selection' => $selection] = $this->frozenActivationSelection();
        $this->readyStock('708', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918913', 'standard', reference: 'REQBLK02');
        $submission->forceFill(['payload' => ['commercial_selection' => $selection]])->save();

        $job = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0)->activationJob;
        $dispatch = app(ActivationMessageFactory::class)->activation($job->fresh());

        $this->assertStringContainsString('الباقة: أولوية محلية — 2×50GB + 1×500GB', $dispatch);
        foreach (['180', 'USD', '40.00', '20.00'] as $money) {
            $this->assertStringNotContainsString($money, $dispatch, 'a selling price reached the supplier');
        }
    }

    public function test_a_data_block_approval_refuses_a_payload_that_disagrees_with_its_quote(): void
    {
        ['selection' => $selection] = $this->frozenActivationSelection();
        $this->readyStock('709', DeviceType::Standard);
        $serial = 4_591_800_000;
        foreach ([
            'REQBLK03' => ['sell_price_minor' => 100],
            'REQBLK04' => ['plan_name_ar' => 'أولوية محلية — 9×50GB'],
            'REQBLK05' => ['quote_id' => null],
            'REQBLK06' => ['currency' => 'EUR'],
            'REQBLK07' => ['configuration_id' => 999_999],
        ] as $reference => $forged) {
            [$supervisor, $submission] = $this->pendingApproval('4PBA0'.$serial++, 'standard', reference: $reference);
            $submission->forceFill(['payload' => ['commercial_selection' => array_merge($selection, $forged)]])->save();

            $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0);

            $this->assertSame('incomplete_data', $result->status, "{$reference} was not refused for its selection");
            $this->assertSame(0, IntakeActivationJob::query()->where('submission_id', $submission->id)->count());
        }

        // Control: the same request with its payload as filed approves, so the
        // refusals above are the quote check and not a broken fixture.
        [$supervisor, $control] = $this->pendingApproval('4PBA0'.$serial, 'standard', reference: 'REQBLK08');
        $control->forceFill(['payload' => ['commercial_selection' => $selection]])->save();
        $this->assertSame('approved', app(ActivationApprovalService::class)->approve($supervisor, $control->id, ActivationPackage::Commercial, 0)->status);
    }

    public function test_a_fixed_shape_selection_on_a_data_block_plan_is_never_approved_at_its_base_price(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $base = CommercialPlanPrice::query()->where('commercial_plan_id', $quote->commercial_plan_id)->sole();
        $this->readyStock('710', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918920', 'standard', reference: 'REQBLK20');
        $submission->forceFill(['payload' => ['commercial_selection' => [
            'plan_id' => $quote->commercial_plan_id, 'plan_key' => 'local-priority', 'plan_name_ar' => 'أولوية محلية',
            'price_id' => $base->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $base->sell_price_minor, 'billing_cycle' => 'monthly', 'selected_at' => now()->toISOString(),
        ]]])->save();

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Commercial, 0);

        $this->assertSame('incomplete_data', $result->status, 'a data-block plan was approved at its base price');
        $this->assertSame(0, IntakeActivationJob::query()->where('submission_id', $submission->id)->count());
    }

    public function test_no_ready_stock_refuses_cleanly_and_leaves_the_submission_approvable(): void
    {
        [$supervisor, $submission] = $this->pendingApproval('4PBA05918910', 'standard');

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('no_stock', $result->status);
        $this->assertSame(0, IntakeActivationJob::query()->count(), 'a waiting job was created for the no-stock case');
        $this->assertSame(
            IntakeSubmission::APPROVAL_PENDING,
            $submission->fresh()->approval_status,
            'the submission must stay approvable for when stock arrives',
        );
    }

    public function test_a_known_serial_binds_that_account_and_takes_its_device_type(): void
    {
        $mine = $this->account('701', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->branch);
        // The requester said mini; the physical device the serial names is
        // standard. The serial is the identity, so the account decides.
        [$supervisor, $submission] = $this->pendingApproval('M1HT12345678', 'mini');

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('approved', $result->status);
        $this->assertSame($mine->id, $result->activationJob?->starlink_account_id);
        $this->assertSame(DeviceType::Standard, $result->activationJob?->device_type);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $mine->fresh()->service_status);
    }

    public function test_an_approval_pending_m1fv_request_uses_mini_even_if_the_old_bot_saved_standard(): void
    {
        $mini = $this->readyStock('M720', DeviceType::Mini);
        $standard = $this->readyStock('721', DeviceType::Standard);
        [$supervisor, $submission] = $this->pendingApproval('M1FV01061750TRK', 'standard', 'REQM1FV');

        $result = app(ActivationApprovalService::class)->approve(
            $supervisor,
            $submission->id,
            ActivationPackage::OneHundredGb,
        );

        $this->assertSame('approved', $result->status);
        $this->assertSame($mini->id, $result->activationJob?->starlink_account_id);
        $this->assertSame(DeviceType::Mini, $result->activationJob?->device_type);
        $this->assertSame('mini', $submission->fresh()->device_type);
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $standard->fresh()->service_status);
    }

    public function test_a_serial_in_a_non_eligible_status_refuses_with_the_status(): void
    {
        $this->account('702', DeviceType::Standard, ServiceStatus::Active->value, serial: 'M1HT12345678', entity: $this->branch, notes: 'ملاحظة');
        [$supervisor, $submission] = $this->pendingApproval('M1HT12345678', 'standard');

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('serial_not_eligible', $result->status);
        $this->assertSame(ServiceStatus::Active->value, $result->resolution?->serviceStatus);
        $this->assertSame('ملاحظة', $result->resolution?->notes);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
    }

    public function test_a_foreign_serial_refuses_without_carrying_anything(): void
    {
        $otherBranch = new Entity;
        $otherBranch->forceFill(['classification_id' => $this->company->id, 'name' => 'الفرع الثاني'])->save();
        $this->account('703', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $otherBranch, notes: 'سري');
        [$supervisor, $submission] = $this->pendingApproval('M1HT12345678', 'standard');

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('serial_foreign', $result->status);
        $this->assertNull($result->resolution?->serviceStatus);
        $this->assertNull($result->resolution?->notes);
    }

    public function test_a_serial_already_being_activated_refuses_a_second_approval(): void
    {
        $this->readyStock('704', DeviceType::Standard);
        $this->readyStock('705', DeviceType::Standard);
        [$supervisor, $first] = $this->pendingApproval('4PBA05918910', 'standard', reference: 'REQV0001');
        [, $second] = $this->pendingApproval('4PBA05918910', 'standard', reference: 'REQV0002');

        $this->assertSame('approved', app(ActivationApprovalService::class)->approve($supervisor, $first->id, ActivationPackage::OneHundredGb)->status);
        $result = app(ActivationApprovalService::class)->approve($supervisor, $second->id, ActivationPackage::OneHundredGb);

        $this->assertSame('serial_in_flight', $result->status);
        $this->assertSame(1, IntakeActivationJob::query()->count(), 'the same serial bound two accounts');
    }

    public function test_a_second_unknown_serial_takes_the_next_pool_account(): void
    {
        $first = $this->readyStock('706', DeviceType::Standard);
        $second = $this->readyStock('707', DeviceType::Standard);
        [$supervisor, $a] = $this->pendingApproval('4PBA05918910', 'standard', reference: 'REQV0003');
        [, $b] = $this->pendingApproval('4PBA05918911', 'standard', reference: 'REQV0004');

        app(ActivationApprovalService::class)->approve($supervisor, $a->id, ActivationPackage::OneHundredGb);
        $result = app(ActivationApprovalService::class)->approve($supervisor, $b->id, ActivationPackage::OneHundredGb);

        $this->assertSame('approved', $result->status);
        $this->assertSame($second->id, $result->activationJob?->starlink_account_id);
        $this->assertNotSame($first->id, $result->activationJob?->starlink_account_id);
    }

    // ---- success ---------------------------------------------------------------

    public function test_success_writes_serial_status_actor_and_destination_in_one_stroke(): void
    {
        [$job, $stock] = $this->boundPoolJob('4pba05918910');
        $billing = $this->billing();

        $result = app(ActivationWorkflowService::class)->activateForUser($billing, $job->id);

        $this->assertSame('activated', $result->status);
        $fresh = $stock->fresh();
        $this->assertSame('4PBA05918910', $fresh->serial_number, 'the serial must land normalised');
        $this->assertSame(ServiceStatus::Active->value, $fresh->service_status);
        $this->assertNotNull($fresh->activated_at);
        $this->assertSame($billing->id, (int) $fresh->activated_by_user_id);
        // The pool account came from anywhere; on success it belongs to the
        // request's destination.
        $this->assertSame($this->company->id, (int) $fresh->classification_id);
        $this->assertSame($this->branch->id, (int) $fresh->entity_id);
        $this->assertSame($this->place->id, (int) $fresh->distribution_place_id);
        $this->assertTrue(
            ActivationDataEntryTask::query()->where('activation_job_id', $job->id)->exists(),
            'the data-entry follow-up must still be queued',
        );
    }

    // ---- failure ---------------------------------------------------------------

    public function test_failure_on_a_pool_account_leaves_it_exactly_as_found(): void
    {
        [$job, $stock] = $this->boundPoolJob('4PBA05918910');
        $billing = $this->billing();

        $result = app(ActivationWorkflowService::class)->failForUser($billing, $job->id, 'العميل رفض الاستلام');

        $this->assertSame('failed', $result->status);
        $fresh = $stock->fresh();
        $this->assertNull($fresh->serial_number, 'a failed activation must never leave the serial behind');
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $fresh->service_status);
        $this->assertNull($fresh->activated_at);
        $this->assertNull($job->fresh()->active_slot, 'failure must release the hold');
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $job->submission->fresh()->status);
        $this->assertFalse(ActivationDataEntryTask::query()->where('activation_job_id', $job->id)->exists());
    }

    public function test_failure_on_a_known_serial_keeps_it_and_returns_the_account_to_not_yet_activated(): void
    {
        $mine = $this->account('708', DeviceType::Standard, ServiceStatus::NotYetActivated->value, serial: 'M1HT12345678', entity: $this->branch);
        [$job] = $this->boundJobFor($mine, 'M1HT12345678');
        $billing = $this->billing();

        $result = app(ActivationWorkflowService::class)->failForUser($billing, $job->id, 'تعذر الوصول');

        $this->assertSame('failed', $result->status);
        $fresh = $mine->fresh();
        $this->assertSame('M1HT12345678', $fresh->serial_number, 'the pre-existing identity was erased');
        $this->assertSame(ServiceStatus::NotYetActivated->value, $fresh->service_status);
        $this->assertNull($job->fresh()->active_slot);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $job->submission->fresh()->status);
        $this->assertFalse(ActivationDataEntryTask::query()->where('activation_job_id', $job->id)->exists());
    }

    public function test_a_freed_account_is_selectable_again_after_failure(): void
    {
        [$job, $stock] = $this->boundPoolJob('4PBA05918910');
        app(ActivationWorkflowService::class)->failForUser($this->billing(), $job->id, 'سبب');

        [$supervisor, $submission] = $this->pendingApproval('4PBA99999999', 'standard', reference: 'REQV0005');
        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('approved', $result->status);
        $this->assertSame($stock->id, $result->activationJob?->starlink_account_id);
    }

    // ---- V1-era compatibility ---------------------------------------------------

    public function test_success_on_a_v1_reserved_account_still_closes_the_old_allocation_state(): void
    {
        [$job, $stock] = $this->boundPoolJob('4PBA05918910');
        $stock->forceFill(['allocation_status' => AllocationStatus::Reserved->value, 'reserved_at' => now()])->saveQuietly();

        app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id);

        $fresh = $stock->fresh();
        $this->assertSame(AllocationStatus::Activated, $fresh->allocation_status, 'a V1-era hold must not survive success');
        $this->assertNull($fresh->reserved_at);
    }

    public function test_failure_on_a_v1_reserved_account_releases_the_old_allocation_state(): void
    {
        [$job, $stock] = $this->boundPoolJob('4PBA05918910');
        $stock->forceFill(['allocation_status' => AllocationStatus::Reserved->value, 'reserved_at' => now()])->saveQuietly();

        app(ActivationWorkflowService::class)->failForUser($this->billing(), $job->id, 'سبب');

        $fresh = $stock->fresh();
        $this->assertSame(AllocationStatus::Available, $fresh->allocation_status, 'a V1-era hold must not survive failure');
        $this->assertNull($fresh->reserved_at);
    }

    // ---- helpers ----------------------------------------------------------------

    private function account(
        string $number,
        DeviceType $deviceType,
        ?string $status,
        ?string $serial = null,
        ?Entity $entity = null,
        ?string $notes = null,
    ): StarlinkAccount {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => $deviceType->value,
            'service_status' => $status,
            'serial_number' => $serial,
            'classification_id' => $entity?->classification_id,
            'entity_id' => $entity?->id,
            'notes' => $notes,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function readyStock(string $number, DeviceType $deviceType): StarlinkAccount
    {
        $account = $this->account($number, $deviceType, ServiceStatus::ReadyForActivation->value);
        $account->forceFill(['classification_id' => $this->company->id])->saveQuietly();

        return $account->fresh();
    }

    /** @return array{IntakePartySupervisor, IntakeSubmission} */
    private function pendingApproval(string $serial, string $deviceType, string $reference = 'REQV9001'): array
    {
        $supervisor = IntakePartySupervisor::query()->firstOrCreate([
            'classification_id' => $this->company->id, 'telegram_id' => '700',
        ], ['name' => 'المشرف', 'is_active' => true]);

        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $serial,
            'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع الأول',
            'distribution_place' => 'المستودع', 'device_type' => $deviceType,
            'sender_telegram_id' => '500', 'classification_id' => $this->company->id,
            'party_name_snapshot' => $this->company->name, 'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
        $submission->forceFill([
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->place->id,
        ])->save();

        return [$supervisor, $submission];
    }

    private static int $sequence = 7100;

    /** @return array{IntakeActivationJob, StarlinkAccount} */
    private function boundPoolJob(string $serial): array
    {
        $stock = $this->readyStock((string) self::$sequence++, DeviceType::Standard);

        return [$this->boundJobFor($stock, $serial)[0], $stock];
    }

    /** @return array{IntakeActivationJob} */
    private function boundJobFor(StarlinkAccount $account, string $serial): array
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($serial.$account->id), 0, 5), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => strtoupper(trim($serial)),
            'holder_name' => 'Ahmad Ali', 'entity' => 'الفرع الأول',
            'distribution_place' => 'المستودع', 'device_type' => $account->device_type?->value ?? 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $this->company->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->company->id,
            'classification_name_snapshot' => $this->company->name,
            'device_type' => $account->device_type ?? DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => strtoupper(trim($serial)), 'customer_name' => 'Ahmad Ali',
            'entity' => 'الفرع الأول', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
        $job->forceFill([
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->place->id,
        ])->save();

        foreach ([['activation', 101], ['billing', 202]] as [$destination, $messageId]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id, 'destination' => $destination,
            ], [
                'telegram_chat_id' => '-1001', 'telegram_topic_id' => 10,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        return [$job];
    }

    private function billing(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();

        return $user->fresh();
    }
}
