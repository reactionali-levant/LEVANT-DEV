<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityVerifier;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «تحويل الطلب»: an Operator converts a pending request into the operation it
 * actually needs, and nothing about the approval gate, the lifecycle effect or
 * the request's history is lost on the way.
 *
 * The anchor case is the owner's: a Sender files «عطل», the Operator finds the
 * device temporarily stopped at Starlink, and the work is a reactivation.
 *
 * Since 2026-09-29 EVERY conversion is itself approved by the Classification
 * Supervisor, whatever the target type's own policy: approving makes the
 * request actionable as its new type (once — no second trip round the gate),
 * and rejecting puts it back exactly as it was, still pending, with the
 * Operators. The requester hears nothing either way.
 */
final class OperatorRequestConversionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '880100';

    private const SUPERVISOR = '880200';

    private const OPERATOR = '880300';

    private const OUTSIDER = '880400';

    private const CARD = 5000;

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

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Suspended->value,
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

        $this->operator = $this->operator(self::OPERATOR, $this->classification);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the owner's case: fault -> reactivation -----------------------------

    public function test_a_fault_converted_to_a_reactivation_waits_for_the_supervisor_then_finishes_as_a_reactivation(): void
    {
        $submission = $this->fault();

        $this->convert($submission, 'r', 'الجهاز موجود بحالة إيقاف مؤقت في Starlink.');

        // The conversion persisted, with its history.
        $fresh = $submission->fresh();
        $this->assertSame('stopped_device_reactivation', $fresh->command);
        $this->assertSame(1, $fresh->command_revision);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);

        // The Operator no longer holds actionable work.
        $this->assertFalse($fresh->isOperatorActionable());
        $this->assertStringNotContainsString($submission->reference, $this->queueText(), 'an unapproved reactivation is in the queue');
        // Never silent: the Operator is told it went to the Supervisor, and what.
        $card = $this->lastRenderOf(self::OPERATOR, self::CARD)->text;
        $this->assertStringContainsString('📨 تم إرسال طلب تحويل النوع إلى مشرف التصنيف للموافقة.', $card);
        $this->assertStringContainsString('إلى: '.app(IntakeMessageCatalog::class)->requestTypeLabel('stopped_device_reactivation'), $card);
        $this->assertStringContainsString('لا يمكن إنهاء الطلب حتى يقرر المشرف', $card);
        $this->assertSame([], $this->lastRenderOf(self::OPERATOR, self::CARD)->callbackData(), 'the old card kept its actions');

        // Even the current revision's button cannot act before approval.
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:1", 6000);
        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'an Operator staged an unapproved request');

        // The Supervisor is asked about the TYPE CHANGE, not the request as filed.
        $supervisorCard = $this->textFor(self::SUPERVISOR);
        $this->assertStringContainsString('🔄 طلب تحويل نوع', $supervisorCard);
        $this->assertStringContainsString('السبب: الجهاز موجود بحالة إيقاف مؤقت في Starlink.', $supervisorCard);
        $this->assertStringContainsString('المشغل: Op '.self::OPERATOR, $supervisorCard);
        $this->assertStringNotContainsString(PublicRequestTypes::label('stopped_device_reactivation').' بانتظار الموافقة', $supervisorCard);

        // Approval hands the reactivation back to the Operator, with buttons.
        // The card the Supervisor was sent carries the revision it describes.
        $this->assertContains('ap:ok:'.$submission->id.':1', $this->allCallbacks(self::SUPERVISOR));
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7000);
        $this->assertTrue($submission->fresh()->isOperatorActionable());
        $this->assertStringContainsString("st:done:{$submission->id}:1", implode(' ', $this->allCallbacks(self::OPERATOR)));
        $this->assertStringContainsString('✅ وافق مشرف التصنيف على تحويل نوع الطلب', $this->textFor(self::OPERATOR));
        $this->assertSame(IntakeSubmissionConversionDecision::APPROVED, IntakeSubmissionConversionDecision::query()->sole()->decision);

        // Finishing applies the reactivation's effect — no second request.
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:1", 6001);
        $this->tapAs(self::OPERATOR, "cf:done:{$submission->id}", 6002);

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::Active->value, $this->account->fresh()->service_status, 'the target effect was not applied');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(1, IntakeSubmission::query()->count(), 'a second request was created');
        $this->assertCount(1, $this->completionNoticesToRequester(), 'the requester was told more than once');
    }

    public function test_the_requester_hears_nothing_when_a_request_is_converted(): void
    {
        $submission = $this->fault();

        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً لدى المزوّد.');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::REQUESTER), 'a conversion reached the requester');

        // Nor when the Supervisor decides it — either way.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7001);
        $rejected = $this->fault();
        $this->convert($rejected, 's', 'سبب التحويل');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$rejected->id.':1', 7002);

        $this->assertSame([], $this->telegram->renderHistoryFor(self::REQUESTER), 'a conversion decision reached the requester');
    }

    public function test_a_fault_can_become_a_stop_or_a_temporary_stop_and_carries_the_reason_they_need(): void
    {
        // A temporary stop is for a running device: one already «إيقاف مؤقت»
        // would be a request that changes nothing (`ServiceStateNoOp`).
        $this->running();
        foreach (['s' => 'device_stop', 't' => 'device_temporary_stop'] as $code => $target) {
            $submission = $this->fault();

            $this->convert($submission, $code, 'طلب الجهة إيقاف الجهاز نهائياً');

            $fresh = $submission->fresh();
            $this->assertSame($target, $fresh->command);
            $this->assertSame(['stop_reason' => 'طلب الجهة إيقاف الجهاز نهائياً'], $fresh->payload);
            $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        }
    }

    public function test_a_previous_approval_never_carries_to_a_different_operation(): void
    {
        // A Supervisor approved a stop. They did not approve a temporary stop.
        $this->running();
        $submission = $this->request('device_stop', ['stop_reason' => 'انتهاء العقد'], IntakeSubmission::APPROVAL_APPROVED);

        $this->convert($submission, 't', 'إيقاف مؤقت فقط حسب طلب الجهة');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertNull($submission->fresh()->approved_at);
    }

    /**
     * Was: a conversion to an ungated type (a fault) took effect at once, on
     * the Operator's word alone. Since 2026-09-29 the conversion ITSELF waits
     * for the Classification Supervisor, whatever the target's own policy —
     * and is approved once, not sent round the gate again as a fault.
     */
    public function test_an_ungated_target_still_waits_for_the_supervisor_then_returns_with_fresh_buttons(): void
    {
        $submission = $this->request('stopped_device_reactivation', [], IntakeSubmission::APPROVAL_APPROVED);

        $this->convert($submission, 'f', 'الجهاز يعمل؛ المشكلة في الراوتر');

        $fresh = $submission->fresh();
        $this->assertSame('fault', $fresh->command);
        $this->assertSame(['problem' => 'الجهاز يعمل؛ المشكلة في الراوتر'], $fresh->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status, 'a fault conversion skipped the Supervisor');
        $this->assertFalse($fresh->isOperatorActionable());
        $this->assertNotContains("st:done:{$submission->id}:1", $this->allCallbacks(self::OPERATOR), 'the Operator got buttons before approval');
        $this->assertStringNotContainsString($submission->reference, $this->queueText());

        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7050);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
        $this->assertStringContainsString("st:done:{$submission->id}:1", implode(' ', $this->allCallbacks(self::OPERATOR)));
        $this->assertStringContainsString($submission->reference, $this->queueText());

        // And a fault has no account effect.
        $before = $this->account->fresh()->service_status;
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:1", 6100);
        $this->tapAs(self::OPERATOR, "cf:done:{$submission->id}", 6101);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame($before, $this->account->fresh()->service_status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
    }

    /**
     * Was: rejecting a converted request rejected the REQUEST — `not_done`,
     * kept from every Operator. Owner decision, 2026-09-29: rejecting a
     * conversion rejects only the type change. The request goes back to its
     * previous type, payload and approval, still pending, at a new revision,
     * and the Operators get it back — told the Supervisor refused the change.
     */
    public function test_a_rejected_conversion_restores_the_request_and_returns_it_to_the_operators(): void
    {
        $submission = $this->fault('الإنترنت مقطوع منذ يومين');
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');
        $this->assertStringNotContainsString($submission->reference, $this->queueText(), 'control — held while the Supervisor decides');

        $this->assertContains('ap:no:'.$submission->id.':1', $this->allCallbacks(self::SUPERVISOR));
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7100);

        $fresh = $submission->fresh();
        $this->assertSame('fault', $fresh->command);
        $this->assertSame(['problem' => 'الإنترنت مقطوع منذ يومين'], $fresh->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $fresh->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status, 'a rejected conversion closed the request');
        $this->assertSame(2, (int) $fresh->command_revision);
        $this->assertTrue($fresh->isOperatorActionable());

        // Back with the Operators, told why, with buttons for the restored revision.
        $this->assertStringContainsString('↩️ رفض مشرف التصنيف تحويل نوع الطلب', $this->textFor(self::OPERATOR));
        $this->assertContains("st:done:{$submission->id}:2", $this->allCallbacks(self::OPERATOR));
        $this->assertStringContainsString($submission->reference, $this->queueText());
        // The Supervisor is told what happened; no reason is asked for a requester who hears nothing.
        $this->assertStringContainsString('↩️ تم رفض تحويل الطلب', $this->textFor(self::SUPERVISOR));
        $this->assertSame([], $this->telegram->renderHistoryFor(self::REQUESTER));

        // The history answers everything, immutably.
        $decision = IntakeSubmissionConversionDecision::query()->sole();
        $this->assertSame(IntakeSubmissionConversionDecision::REJECTED, $decision->decision);
        $this->assertSame(2, $decision->restored_revision);
        $this->assertNotNull($decision->created_at);
        $conversion = IntakeSubmissionConversion::query()->sole();
        $this->assertSame(['fault', 'stopped_device_reactivation'], [$conversion->from_command, $conversion->to_command]);
        $this->assertTrue($conversion->requires_approval);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.submission.conversion_rejected']);

        // And the restored fault finishes as a fault.
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:2", 7101);
        $this->tapAs(self::OPERATOR, "cf:done:{$submission->id}", 7102);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::Suspended->value, $this->account->fresh()->service_status, 'the rejected reactivation ran anyway');
    }

    public function test_a_rejected_conversion_restores_who_had_approved_the_original(): void
    {
        $supervisor = IntakePartySupervisor::query()->sole();
        $this->running();
        $submission = $this->request('device_stop', ['stop_reason' => 'انتهاء العقد'], IntakeSubmission::APPROVAL_APPROVED);
        $approvedAt = now()->subDay()->startOfSecond();
        $submission->forceFill(['approved_by_supervisor_id' => $supervisor->id, 'approved_at' => $approvedAt])->save();

        $this->convert($submission, 't', 'إيقاف مؤقت فقط');
        $this->assertNull($submission->fresh()->approved_by_supervisor_id, 'control — the approval does not carry to a different operation');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7110);

        $fresh = $submission->fresh();
        $this->assertSame('device_stop', $fresh->command);
        $this->assertSame(['stop_reason' => 'انتهاء العقد'], $fresh->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertSame($supervisor->id, (int) $fresh->approved_by_supervisor_id);
        $this->assertTrue($approvedAt->equalTo($fresh->approved_at));
    }

    // ---- history ---------------------------------------------------------------------

    public function test_the_original_request_and_the_reason_stay_answerable(): void
    {
        $submission = $this->fault('الإنترنت مقطوع منذ يومين');

        $this->convert($submission, 'r', 'الجهاز بحالة إيقاف مؤقت في Starlink');

        $row = IntakeSubmissionConversion::query()->where('submission_id', $submission->id)->sole();
        $this->assertSame('fault', $row->from_command);
        $this->assertSame('stopped_device_reactivation', $row->to_command);
        $this->assertSame(['problem' => 'الإنترنت مقطوع منذ يومين'], $row->from_payload);
        $this->assertSame('الجهاز بحالة إيقاف مؤقت في Starlink', $row->reason);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $row->previous_approval_status);
        $this->assertSame($this->operator->user_id, $row->converted_by_user_id);
        $this->assertNotNull($row->created_at);

        $audit = AuditEvent::query()->where('action', 'intake.submission.converted')->sole();
        $this->assertSame('fault', $audit->metadata['from']);
        $this->assertSame('stopped_device_reactivation', $audit->metadata['to']);
    }

    // ---- refusals ----------------------------------------------------------------------

    public function test_an_operator_outside_the_classification_is_refused(): void
    {
        $submission = $this->fault();
        $outsider = $this->operator(self::OUTSIDER, Classification::create(['name' => 'شركة الجنوب']));

        $result = app(RequestConversionService::class)->convert($outsider, $submission->id, 0, 'stopped_device_reactivation', 'سبب كافٍ');

        $this->assertSame('forbidden', $result->refusal);
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.submission.conversion_denied', 'result' => 'denied']);
    }

    public function test_a_terminal_request_is_refused(): void
    {
        $submission = $this->fault();
        $submission->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();

        $result = app(RequestConversionService::class)->convert($this->operator, $submission->id, 0, 'stopped_device_reactivation', 'سبب كافٍ');

        $this->assertSame('not_pending', $result->refusal);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    public function test_a_staged_completion_blocks_conversion_and_is_left_intact(): void
    {
        $submission = $this->fault();
        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}:0", 6200);
        $this->assertNotNull(IntakeCompletionDraft::query()->first(), 'control — an outcome was staged');

        $result = app(RequestConversionService::class)->convert($this->operator, $submission->id, 0, 'stopped_device_reactivation', 'سبب كافٍ');

        $this->assertSame('draft_staged', $result->refusal);
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertSame(IntakeSubmission::STATUS_DONE, IntakeCompletionDraft::query()->value('target_status'));
    }

    public function test_the_target_data_is_validated_and_the_allow_list_is_closed(): void
    {
        $submission = $this->fault();
        $service = app(RequestConversionService::class);

        $this->assertSame('invalid_reason', $service->convert($this->operator, $submission->id, 0, 'device_stop', 'x')->refusal);
        $this->assertSame('invalid_target', $service->convert($this->operator, $submission->id, 0, 'new_activation', 'سبب كافٍ')->refusal);
        $this->assertSame('invalid_target', $service->convert($this->operator, $submission->id, 0, 'password_change', 'سبب كافٍ')->refusal);
        $this->assertSame('invalid_target', $service->convert($this->operator, $submission->id, 0, 'fault', 'سبب كافٍ')->refusal, 'converted to itself');
        $this->assertSame('fault', $submission->fresh()->command);

        // A New Activation is never a source.
        $activation = $this->request('new_activation', []);
        $this->assertSame('not_convertible', $service->convert($this->operator, $activation->id, 0, 'device_stop', 'سبب كافٍ')->refusal);

        // A too-short reason over Telegram keeps the conversation open for a retry.
        $this->startConversion($submission, 's');
        $this->say(self::OPERATOR, 'ab');
        $this->assertSame('fault', $submission->fresh()->command);
        $this->say(self::OPERATOR, 'سبب كافٍ للإيقاف');
        $this->assertSame('device_stop', $submission->fresh()->command);
    }

    public function test_the_completion_transaction_itself_refuses_an_unapproved_request(): void
    {
        /*
         * Not through a button: through the finaliser directly, the way the web
         * Requests page reaches it — an explicit outcome, no draft, no
         * revision. The gate has to hold here too, or a converted request
         * awaiting its Supervisor could be completed from a browser tab.
         */
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً لدى المزوّد');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);

        $outcome = app(RequestCompletionService::class)->complete($this->operator, $submission->fresh(), IntakeSubmission::STATUS_DONE);

        $this->assertNull($outcome);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::Suspended->value, $this->account->fresh()->service_status, 'an unapproved reactivation moved the account');

        // Control: approved, the same call completes it.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7200);
        $this->assertNotNull(app(RequestCompletionService::class)->complete($this->operator, $submission->fresh(), IntakeSubmission::STATUS_DONE));
        $this->assertSame(ServiceStatus::Active->value, $this->account->fresh()->service_status);
    }

    // ---- races and stale buttons ----------------------------------------------------------

    public function test_a_double_conversion_produces_one_transition_and_one_approval_request(): void
    {
        $submission = $this->fault();
        $service = app(RequestConversionService::class);

        $first = $service->convert($this->operator, $submission->id, 0, 'stopped_device_reactivation', 'السبب الأول');
        $second = $service->convert($this->operator, $submission->id, 0, 'device_stop', 'السبب الثاني');

        $this->assertTrue($first->ok());
        $this->assertSame('stale', $second->refusal);
        $this->assertSame('stopped_device_reactivation', $submission->fresh()->command);
        $this->assertSame(1, IntakeSubmissionConversion::query()->count());

        // Through the bot: the second press of the same card is stale.
        $other = $this->fault();
        $this->convert($other, 'r', 'السبب');
        $this->startConversion($other, 's', revision: 0);
        $this->assertSame('stopped_device_reactivation', $other->fresh()->command);
        $this->assertSame(1, substr_count($this->textFor(self::SUPERVISOR), $other->reference), 'two approval requests for one request');
    }

    public function test_conversion_and_finish_resolve_to_exactly_one_outcome_in_either_order(): void
    {
        // Finish side first: once staged, conversion is refused (above), and
        // once finished it is terminal.
        $finished = $this->fault();
        $this->tapAs(self::OPERATOR, "st:done:{$finished->id}:0", 6300);
        $this->tapAs(self::OPERATOR, "cf:done:{$finished->id}", 6301);
        $this->assertSame('not_pending', app(RequestConversionService::class)
            ->convert($this->operator, $finished->id, 0, 'stopped_device_reactivation', 'سبب كافٍ')->refusal);

        // Conversion side first: the old card can no longer stage or finish.
        $converted = $this->fault();
        $this->convert($converted, 'r', 'الجهاز موقوف مؤقتاً');
        $this->tapAs(self::OPERATOR, "st:done:{$converted->id}:0", 6302);
        $this->tapAs(self::OPERATOR, "cf:done:{$converted->id}", 6303);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $converted->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->where('submission_id', $converted->id)->count());
    }

    public function test_an_old_callback_after_conversion_mutates_nothing_and_says_the_request_changed(): void
    {
        $submission = $this->request('stopped_device_reactivation', [], IntakeSubmission::APPROVAL_APPROVED);
        $this->convert($submission, 'f', 'الجهاز يعمل؛ عطل في الراوتر');
        // Every conversion now waits for the Supervisor first.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 6399);
        $this->assertTrue($submission->fresh()->isOperatorActionable(), 'control — the fault is the operator\'s now');

        // The reactivation's buttons, in both shapes a phone may still hold.
        foreach (["st:done:{$submission->id}", "st:done:{$submission->id}:0", "cv:{$submission->id}:0"] as $stale) {
            $this->tapAs(self::OPERATOR, $stale, 6400);
        }

        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'a stale button staged the converted request');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame('fault', $submission->fresh()->command);
        $this->assertStringContainsString('تغيّر نوع هذا الطلب', $this->textFor(self::OPERATOR));
    }

    public function test_an_unconverted_request_still_accepts_the_older_three_part_buttons(): void
    {
        // Control for the test above: revision 0 is every existing request.
        $submission = $this->fault();

        $this->tapAs(self::OPERATOR, "st:done:{$submission->id}", 6500);

        $this->assertNotNull(IntakeCompletionDraft::query()->where('submission_id', $submission->id)->first());
    }

    // ---- the conversion's own approval: stale cards, one decision, nobody to ask -------------

    public function test_an_old_supervisor_card_cannot_decide_a_newer_proposal(): void
    {
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الاقتراح الأول');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7300); // rejected: restored at revision 2
        $this->convert($submission, 's', 'الاقتراح الثاني');                   // proposed at revision 3
        $this->assertSame(3, (int) $submission->fresh()->command_revision);

        // Both buttons of the first proposal's card, pressed again.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7301);
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7302);

        $fresh = $submission->fresh();
        $this->assertSame('device_stop', $fresh->command);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status, 'an old card decided the newer proposal');
        $this->assertSame(1, IntakeSubmissionConversionDecision::query()->count());
        $this->assertStringContainsString('تغيّر نوع هذا الطلب', implode("\n", array_column($this->telegram->callbackAcknowledgements(), 'text')));

        // Control: the current card decides it.
        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':3', 7303);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    public function test_a_conversion_is_decided_once(): void
    {
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');
        $supervisor = IntakePartySupervisor::query()->sole();
        $approvals = app(IntakeApprovalService::class);

        $approved = $approvals->approve($supervisor, $submission->id, 1);
        $rejected = $approvals->reject($supervisor, $submission->id, 1);

        $this->assertSame('approved', $approved->status);
        $this->assertSame('already_handled', $rejected->status);
        $this->assertSame('stopped_device_reactivation', $submission->fresh()->command);
        $this->assertSame(1, IntakeSubmissionConversionDecision::query()->count());

        // Past the lock too: the database holds one decision per conversion.
        $this->expectException(QueryException::class);
        (new IntakeSubmissionConversionDecision)->forceFill([
            'conversion_id' => IntakeSubmissionConversion::query()->sole()->id,
            'decision' => IntakeSubmissionConversionDecision::REJECTED,
            'restored_revision' => 2,
            'created_at' => now(),
        ])->save();
    }

    public function test_a_pending_conversion_can_be_neither_converted_again_nor_finished(): void
    {
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');

        $again = app(RequestConversionService::class)->convert($this->operator, $submission->id, 1, 'device_stop', 'سبب آخر');
        $this->assertSame('awaiting_approval', $again->refusal);
        $this->assertNull(app(RequestCompletionService::class)->complete($this->operator, $submission->fresh(), IntakeSubmission::STATUS_NOT_DONE));

        $fresh = $submission->fresh();
        $this->assertSame('stopped_device_reactivation', $fresh->command);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
        $this->assertSame(1, IntakeSubmissionConversion::query()->count());
    }

    public function test_a_conversion_nobody_could_approve_is_refused_and_changes_nothing(): void
    {
        // The only Supervisor is also the converting Operator: they may not
        // decide their own conversion, and there is nobody else.
        IntakePartySupervisor::query()->update(['telegram_id' => self::OPERATOR, 'user_id' => $this->operator->user_id]);
        $submission = $this->fault();

        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');

        $fresh = $submission->fresh();
        $this->assertSame('fault', $fresh->command);
        $this->assertSame(0, (int) $fresh->command_revision);
        $this->assertTrue($fresh->isOperatorActionable());
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
        $this->assertStringContainsString('لا يوجد مشرف تصنيف يمكنه الموافقة على هذا التحويل', $this->textFor(self::OPERATOR));
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.submission.conversion_denied']);

        // Control: with a colleague who may decide it, the same conversion is proposed.
        IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف آخر',
            'telegram_id' => '880299',
            'is_active' => true,
        ]);
        $this->convert($submission->fresh(), 'r', 'الجهاز موقوف مؤقتاً');
        $this->assertSame('stopped_device_reactivation', $submission->fresh()->command);
    }

    public function test_a_card_left_live_on_a_request_an_administrator_closed_decides_nothing(): void
    {
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        app(SubmissionStatusService::class)
            ->change($admin, $submission->fresh(), IntakeSubmission::STATUS_NOT_DONE, null, false);
        $toOperator = count($this->telegram->renderHistoryFor(self::OPERATOR));

        $this->tapAs(self::SUPERVISOR, 'ap:ok:'.$submission->id.':1', 7500);

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $fresh->status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status, 'a closed request was approved');
        $this->assertSame(0, IntakeSubmissionConversionDecision::query()->count());
        $this->assertCount($toOperator, $this->telegram->renderHistoryFor(self::OPERATOR), 'the Operators were handed a closed request');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::REQUESTER));
    }

    public function test_the_identity_check_explains_a_restored_revision(): void
    {
        $submission = $this->fault();
        $this->convert($submission, 'r', 'الجهاز موقوف مؤقتاً');
        $this->tapAs(self::SUPERVISOR, 'ap:no:'.$submission->id.':1', 7400);

        $verifier = app(IntakeIdentityVerifier::class);
        $codes = fn (IntakeSubmission $row): array => array_column($verifier->forSubmission((string) $row->id)['submissions'][0]['findings'], 'code');

        $this->assertSame(2, (int) $submission->fresh()->command_revision);
        $this->assertNotContains('conversion_missing', $codes($submission->fresh()));

        // Control: a revision nothing explains is still reported.
        $broken = $this->fault();
        $broken->forceFill(['command_revision' => 2])->save();
        $this->assertContains('conversion_missing', $codes($broken->fresh()));
    }

    // ---- helpers ------------------------------------------------------------------------

    private function fault(string $problem = 'الإنترنت لا يعمل'): IntakeSubmission
    {
        return $this->request('fault', ['problem' => $problem]);
    }

    /** @param array<string,string> $payload */
    private function request(string $command, array $payload, string $approval = IntakeSubmission::APPROVAL_NOT_REQUIRED): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => 'CNV'.random_int(10000, 99999),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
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

    private function convert(IntakeSubmission $submission, string $code, string $reason): void
    {
        $this->startConversion($submission, $code);
        $this->say(self::OPERATOR, $reason);
    }

    private function startConversion(IntakeSubmission $submission, string $code, ?int $revision = null): void
    {
        $rev = $revision ?? (int) $submission->fresh()->command_revision;
        $this->tapAs(self::OPERATOR, "cv:{$submission->id}:{$rev}", self::CARD);
        $this->tapAs(self::OPERATOR, "cvt:{$submission->id}:{$rev}:{$code}", self::CARD);
    }

    private function operator(string $telegramId, Classification $classification): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$classification->id]);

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

    private function lastRenderOf(string $chatId, int $messageId): RenderedTelegramMessage
    {
        $matches = array_values(array_filter(
            $this->telegram->renderHistoryFor($chatId),
            fn ($m): bool => $m->messageId === $messageId,
        ));
        $this->assertNotEmpty($matches, "message {$messageId} was never rendered");

        return $matches[array_key_last($matches)];
    }

    /** @return list<string> */
    private function completionNoticesToRequester(): array
    {
        return array_values(array_filter(
            array_map(fn ($m) => $m->text, $this->telegram->renderHistoryFor(self::REQUESTER)),
            fn (string $text): bool => str_contains($text, 'نوع الطلب:') && str_contains($text, 'رقم الطلب:'),
        ));
    }

    /** The fixture's device is stopped (for the reactivations); a temporary stop needs it running. */
    private function running(): void
    {
        $this->account->forceFill(['service_status' => ServiceStatus::Active->value])->save();
    }
}
