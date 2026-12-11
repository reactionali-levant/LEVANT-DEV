<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationOperationalNotifier;
use App\Modules\StarlinkIntake\Services\ActivationOperationsQueryService;
use App\Modules\StarlinkIntake\Services\ActivationRecoveryService;
use App\Modules\StarlinkIntake\Services\ActivationRolloverService;
use App\Modules\StarlinkIntake\Services\ActivationSerialResolver;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\SerialResolution;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * «الايميل مستخدم» → «خذ التالي» (owner decision, 2026-09-29).
 *
 * The supplier found the generated Starlink email already taken. That is
 * LEVANT's stock problem, not the requester's: the account is blocked, the
 * SAME request continues on the next attempt, and the requester hears nothing
 * until the request has a real outcome.
 */
final class ActivationEmailUsedRolloverTest extends TestCase
{
    use DataBlockPlanFixture;
    use EmailUsedFixtures;
    use RefreshDatabase;

    // ---- 4.1 / 4.2 the reason, and the offer -------------------------------------

    public function test_the_reason_keyboard_offers_email_used(): void
    {
        [$job] = $this->pendingJobWithFailToken();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(
            ['iafr:already_activated', 'iafr:invalid_serial', 'iafr:email_used', 'iafr:other'],
            $this->telegram->lastRenderedCallbacks(self::SUPPLIER),
        );
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_choosing_email_used_changes_nothing_and_offers_take_next(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');

        $this->tap('iafr:email_used');

        $job->refresh();
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->status, 'choosing the reason decides nothing');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $old->fresh()->service_status);
        $this->assertSame(FailurePromptStatus::Ready, $prompt->fresh()->status);
        $this->assertSame(['iatn:'.$prompt->id], $this->telegram->lastRenderedCallbacks(self::SUPPLIER));
        $this->assertStringContainsString('خذ التالي', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertStringContainsString('ahmadsyria770@shamstar.site', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertSenderHeardNothing();
    }

    public function test_email_used_is_never_a_concluding_reason(): void
    {
        [$job] = $this->awaitingJob();

        $result = app(ActivationWorkflowService::class)->submitStructuredFailureReason(self::SUPPLIER, 'email_used');

        $this->assertSame('invalid_reason', $result->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
    }

    // ---- 4.3 – 4.5, 4.7 the rollover ---------------------------------------------

    public function test_take_next_blocks_the_account_and_continues_the_same_request_on_the_next(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();
        $next = $this->readyStock('771');
        $this->readyStock('M772', DeviceType::Mini);

        $this->tap('iafr:email_used');
        $this->tap('iatn:'.$prompt->id);

        // The attempt ended — with the code, not the request.
        $job->refresh();
        $this->assertSame(ActivationStatus::Failed, $job->status);
        $this->assertSame('email_used', $job->failure_reason_code);
        $this->assertSame('الايميل مستخدم', $job->failure_reason);
        $this->assertSame($this->billing->id, $job->processed_by_user_id);
        $this->assertNull($job->active_slot);
        $this->assertSame(FailurePromptStatus::Consumed, $prompt->fresh()->status);
        $this->assertSame(0, IntakeActivationAction::where('activation_job_id', $job->id)
            ->where(fn ($q) => $q->whereNull('consumed_at')->orWhereNull('invalidated_at'))->count());

        // Its account left stock: blocked, the note appended, nothing else.
        $old->refresh();
        $this->assertSame(ServiceStatus::Blocked->value, $old->service_status);
        $this->assertSame("ملاحظة قديمة عن الحساب\n[REQK0001] الايميل مستخدم", $old->notes);
        $this->assertSame('#FF0000', $old->row_color);
        $this->assertSame($this->otherCompany->id, (int) $old->classification_id);
        $this->assertSame('65.00', (string) $old->financial_value_amount);
        $this->assertNull($old->serial_number);

        // The same request, the next attempt, the next account.
        $submission = $job->submission->fresh();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertSame(2, IntakeActivationJob::where('submission_id', $submission->id)->count());
        $attempt = IntakeActivationJob::where('submission_id', $submission->id)->where('attempt_number', 2)->firstOrFail();
        $this->assertSame($next->id, $attempt->starlink_account_id);
        $this->assertNotSame($old->id, $attempt->starlink_account_id);
        $this->assertSame(1, $attempt->active_slot);
        $this->assertSame(self::SERIAL, $attempt->identifier_value);
        $this->assertSame('serial', $attempt->identifier_type);
        $this->assertSame('100gb', $attempt->package->value);
        $this->assertSame('Ahmad Ali', $attempt->customer_name);
        $this->assertSame([$this->company->id, $this->entity->id, $this->place->id], [
            (int) $attempt->classification_id, (int) $attempt->entity_id, (int) $attempt->distribution_place_id,
        ]);
        $this->assertSame(['شركة الشام', 'الفرع', 'المستودع'], [
            $attempt->classification_name_snapshot, $attempt->entity, $attempt->distribution_place,
        ]);
        $this->assertSame(DeviceType::Standard, $attempt->device_type);

        // Redispatched through the normal pipeline: the supplier gets the new
        // email, Billing the new number, the old message loses its buttons.
        $this->telegram->assertRendered(fn (string $chat, string $text): bool => $chat === '-1001'
            && str_contains($text, 'ahmadsyria771@shamstar.site') && str_contains($text, self::SERIAL));
        $this->telegram->assertRendered(fn (string $chat, string $text): bool => $chat === '-1002' && str_contains($text, '771'));
        $this->assertSame(ActivationStatus::Pending, $attempt->fresh()->status, 'both destinations confirmed');
        $this->assertContains(['method' => 'editMessageReplyMarkupDetailed', 'arguments' => ['-1001', 101]], $this->telegram->otherCalls());

        // Fresh tokens for the new attempt; the buttons drawn are exactly those.
        $callbacks = collect($this->telegram->renderHistoryFor('-1001'))->last()->callbackData();
        $this->assertCount(2, $callbacks);
        foreach ($callbacks as $callback) {
            $action = IntakeActivationAction::where('token_hash', hash('sha256', substr($callback, 3)))->firstOrFail();
            $this->assertSame($attempt->id, $action->activation_job_id);
        }

        $this->assertSenderHeardNothing();
        $this->assertStringContainsString('تم استبعاد الحساب', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
    }

    /**
     * The request's frozen commercial choice travels with every attempt. The
     * next attempt used to be created without it, so a commercial New
     * Activation that rolled over activated with no plan and no price and was
     * billed by the legacy rules instead of the price the requester was shown.
     */
    public function test_take_next_carries_the_frozen_commercial_price_to_the_account_it_activates(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $next = $this->readyStock('771');
        $plan = CommercialPlan::forceCreate(['key' => 'activation-business', 'name_ar' => 'باقة الأعمال', 'status' => 'active']);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subMinute(),
        ]);
        $job->forceFill([
            'package' => ActivationPackage::Commercial, 'commercial_plan_id' => $plan->id,
            'commercial_plan_price_id' => $price->id, 'commercial_plan_name_snapshot' => 'باقة الأعمال',
        ])->save();

        $this->tap('iatn:'.$prompt->id);

        $attempt = IntakeActivationJob::where('submission_id', $job->submission_id)->where('attempt_number', 2)->firstOrFail();
        $this->assertSame(ActivationPackage::Commercial, $attempt->package);
        $this->assertSame(
            [$plan->id, $price->id, null, 'باقة الأعمال'],
            [$attempt->commercial_plan_id, $attempt->commercial_plan_price_id, $attempt->commercial_price_quote_id, $attempt->commercial_plan_name_snapshot],
        );

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activateForUser($this->billing, $attempt->id)->status);
        $this->assertSame([$plan->id, $price->id], [$next->fresh()->commercial_plan_id, $next->fresh()->commercial_plan_price_id]);
    }

    public function test_take_next_carries_a_configurations_frozen_quote_to_the_account_it_activates(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $next = $this->readyStock('771');
        $quote = $this->frozenActivationSelection()['quote'];
        $job->forceFill([
            'package' => ActivationPackage::Commercial, 'commercial_plan_id' => $quote->commercial_plan_id,
            'commercial_price_quote_id' => $quote->id, 'commercial_plan_name_snapshot' => $quote->name_snapshot,
        ])->save();

        $this->tap('iatn:'.$prompt->id);

        $attempt = IntakeActivationJob::where('submission_id', $job->submission_id)->where('attempt_number', 2)->firstOrFail();
        $this->assertSame(
            [$quote->commercial_plan_id, null, $quote->id, 'أولوية محلية — 2×50GB + 1×500GB'],
            [$attempt->commercial_plan_id, $attempt->commercial_plan_price_id, $attempt->commercial_price_quote_id, $attempt->commercial_plan_name_snapshot],
        );

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activateForUser($this->billing, $attempt->id)->status);
        $this->assertSame([$quote->commercial_plan_id, null, $quote->id], [
            $next->fresh()->commercial_plan_id, $next->fresh()->commercial_plan_price_id, $next->fresh()->commercial_price_quote_id,
        ]);
    }

    public function test_a_blocked_account_is_never_selected_again(): void
    {
        [, $old, $prompt] = $this->awaitingJob();

        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(ServiceStatus::Blocked->value, $old->fresh()->service_status);
        $resolution = app(ActivationSerialResolver::class)->resolve(
            SerialNumber::from('4PBA05918999'), DeviceType::Standard, $this->company->id, $this->entity->id,
        );
        $this->assertSame(SerialResolution::NO_STOCK, $resolution->outcome, 'the blocked account is not stock');
    }

    public function test_the_old_supplier_buttons_cannot_complete_the_old_attempt(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');

        $this->tap('iatn:'.$prompt->id);
        $result = app(ActivationWorkflowService::class)->activate('activate_token_1234567890abc', self::SUPPLIER);

        $this->assertSame('already_processed', $result->status);
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame(ServiceStatus::Blocked->value, $old->fresh()->service_status);
        $this->assertNull($old->fresh()->activated_at);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
    }

    // ---- 4.6 no replacement -------------------------------------------------------

    public function test_without_stock_the_request_waits_and_the_drain_continues_it(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();

        $this->tap('iafr:email_used');
        $this->tap('iatn:'.$prompt->id);

        $attempt = IntakeActivationJob::where('submission_id', $job->submission_id)->where('attempt_number', 2)->firstOrFail();
        $this->assertSame(ActivationStatus::WaitingForAccount, $attempt->status);
        $this->assertNull($attempt->starlink_account_id);
        $this->assertSame(1, $attempt->active_slot);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        $this->assertSame(ServiceStatus::Blocked->value, $old->fresh()->service_status);
        $this->assertStringContainsString('بانتظار توفر حساب', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertSame([], $this->telegram->renderedTexts('-1001'), 'nothing to dispatch while waiting');
        $this->assertSenderHeardNothing();

        // Stock lands; the existing drain binds and dispatches the same attempt.
        $stock = $this->readyStock('773');
        $result = app(ActivationRecoveryService::class)->recoverWaiting($attempt->id);

        $this->assertSame('allocated_and_dispatched', $result->status);
        $attempt->refresh();
        $this->assertSame($stock->id, $attempt->starlink_account_id);
        $this->assertSame(ActivationStatus::Pending, $attempt->status);
        $this->telegram->assertRendered(fn (string $chat, string $text): bool => $chat === '-1001' && str_contains($text, 'ahmadsyria773@shamstar.site'));
        $this->assertSenderHeardNothing();
    }

    // ---- 4.8 the requester -------------------------------------------------------

    public function test_the_requester_is_never_sent_a_failure(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');

        $this->tap('iafr:email_used');
        $this->tap('iatn:'.$prompt->id);

        $this->assertSenderHeardNothing();
        $this->assertSame(0, IntakeActivationCompletionDelivery::where('event', 'sender_failure')->count());
        $this->assertSame(0, AuditEvent::where('action', 'intake.activation.failed')->count());
        $this->assertNotSame(IntakeSubmission::STATUS_NOT_DONE, $job->submission->fresh()->status);
    }

    // ---- 4.9 Operators: told nothing (2026-10-17) ---------------------------------
    //
    // Was: every active Operator of the Classification was told «الايميل مستخدم»
    // — blocked and continued, or waiting — and nobody else. New Activation is
    // supplier, activation and Data Entry work, not Operator work: a rollover
    // needs nobody, so nobody is told, and the audit and the attempt history
    // keep the record. These pin the silence with every kind of Operator the
    // old rule distinguished, and with an operational-alert recipient beside.

    public function test_no_operator_is_told_of_a_rollover_and_neither_is_the_alert_list(): void
    {
        [, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->operator('701', [$this->company]);
        $this->operator('702', [$this->company], active: false);
        $this->operator('703', [$this->otherCompany, $this->company]);
        $this->operator('704', [$this->otherCompany]);
        $this->alertRecipient('601');

        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(2, IntakeActivationJob::count(), 'control: the rollover happened');
        foreach (['701', '702', '703', '704', '601'] as $untold) {
            $this->assertSame([], $this->telegram->renderedTexts($untold), "{$untold} was told of a rollover");
        }
        $this->assertSame(0, IntakeActivationOperatorNotice::count());
        $this->assertSame(0, IntakeOperationalAlertDelivery::count());
        // What stays: the audit trail of the block and the new attempt.
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.email_used')->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.attempt_created')->count());
    }

    /**
     * Was: the Operators were told the request was waiting for another
     * account. A wait that lasts is the existing `waiting_for_account`
     * operational alert, raised by the drain — to the alert list, never to an
     * Operator.
     */
    public function test_a_rollover_with_no_stock_tells_no_operator_and_a_lasting_wait_alerts_the_alert_list(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->operator('701', [$this->company]);
        $this->alertRecipient('601');

        $this->tap('iatn:'.$prompt->id);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
        $this->assertSame([], $this->telegram->renderedTexts('601'), 'a fresh wait is not yet a shortage');

        $this->travel(31)->minutes();
        app(ActivationRecoveryService::class)->recover('waiting-for-account', 100);

        $alerts = $this->telegram->renderedTexts('601');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('لا يوجد حساب متاح', $alerts[0]);
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    public function test_an_operator_serving_several_classifications_is_told_about_none(): void
    {
        [, , $prompt] = $this->awaitingJob();
        [, , $otherPrompt] = $this->awaitingJob('REQK0002', '780', '4PBA05918911', $this->otherCompany, $this->otherBilling('901'));
        $this->readyStock('771');
        $this->readyStock('772');
        $this->operator('703', [$this->company, $this->otherCompany]);

        $this->tap('iatn:'.$prompt->id);
        $this->tap('iatn:'.$otherPrompt->id, '901');

        $this->assertSame(4, IntakeActivationJob::count(), 'control: both rolled over');
        $this->assertSame([], $this->telegram->renderedTexts('703'));
    }

    // ---- replay, races -------------------------------------------------------------

    public function test_a_replayed_take_next_changes_nothing_twice(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->readyStock('772');
        $this->operator('701', [$this->company]);

        $this->tap('iatn:'.$prompt->id);
        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(2, IntakeActivationJob::where('submission_id', $job->submission_id)->count());
        $this->assertSame(1, IntakeActivationJob::where('submission_id', $job->submission_id)->where('active_slot', 1)->count());
        $this->assertSame([], $this->telegram->renderedTexts('701'));
        $this->assertSame(1, AuditEvent::where('action', 'intake.activation.email_used')->count());
        $this->assertSame(
            ServiceStatus::ReadyForActivation->value,
            StarlinkAccount::where('account_number', '772')->value('service_status'),
            'the replay took no second account',
        );
    }

    /**
     * Was: the Operator notice was claimed once per attempt, so a second
     * delivery pass found nothing owed. Nothing is owed at all now, and the
     * recovery that used to send owed notices finds nothing to send.
     */
    public function test_no_operator_notice_is_owed_for_an_attempt(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->operator('701', [$this->company]);
        $this->tap('iatn:'.$prompt->id);

        app(ActivationRecoveryService::class)->recover('operator-notices', 100);

        $this->assertSame(0, IntakeActivationOperatorNotice::count());
        $this->assertSame(0, AuditEvent::where('action', 'intake.activation.operator_notices_planned')->count());
        $this->assertSame([], $this->telegram->renderedTexts('701'));
    }

    public function test_two_requests_racing_for_the_last_account_cannot_both_take_it(): void
    {
        [$first, , $firstPrompt] = $this->awaitingJob();
        [$second, , $secondPrompt] = $this->awaitingJob('REQK0002', '780', '4PBA05918911', $this->company, $this->otherBilling('901'));
        $last = $this->readyStock('771');

        $this->tap('iatn:'.$firstPrompt->id);
        $this->tap('iatn:'.$secondPrompt->id, '901');

        $firstNext = IntakeActivationJob::where('submission_id', $first->submission_id)->where('attempt_number', 2)->firstOrFail();
        $secondNext = IntakeActivationJob::where('submission_id', $second->submission_id)->where('attempt_number', 2)->firstOrFail();
        $this->assertSame($last->id, $firstNext->starlink_account_id);
        $this->assertSame(ActivationStatus::WaitingForAccount, $secondNext->status);
        $this->assertNull($secondNext->starlink_account_id);
        $this->assertSame(1, IntakeActivationJob::where('starlink_account_id', $last->id)->where('active_slot', 1)->count());
    }

    public function test_a_take_next_drawn_for_another_prompt_decides_nothing(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');

        $this->tap('iatn:'.($prompt->id + 100));

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    public function test_nobody_but_the_prompt_owner_may_take_next(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->otherBilling('901');

        $this->tap('iatn:'.$prompt->id, '901');

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    // ---- fail closed ---------------------------------------------------------------

    // ---- a known serial is HELD for internal handling --------------------------------
    //
    // Restated 2026-09-29 (owner decision). This used to refuse «خذ التالي» and
    // send the supplier back to the generic failure reasons — which would have
    // failed the request and told the requester. The serial is the account's
    // own, so nothing may move; the attempt is held for a person. Restated
    // 2026-10-17: that person is reached by the operational alert, not the
    // Classification's Operators — New Activation is not Operator work.

    public function test_a_known_serial_is_held_for_internal_handling_and_nothing_moves(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob(ownSerial: true);
        $this->readyStock('771');
        $this->operator('701', [$this->company]);
        $this->operator('704', [$this->otherCompany]);
        $this->alertRecipient('601');
        $this->alertRecipient('602', receives: false);

        $this->tap('iafr:email_used');

        // The supplier is told, plainly, and offered nothing to press.
        $this->assertSame([], $this->telegram->lastRenderedCallbacks(self::SUPPLIER), 'no «خذ التالي» for a known serial');
        $supplierText = (string) $this->telegram->lastRenderedText(self::SUPPLIER);
        $this->assertStringContainsString('يحتاج معالجة داخلية', $supplierText);
        $this->assertStringContainsString('مسجل مسبقاً على هذا الحساب نفسه', $supplierText);
        $this->assertStringContainsString('لا حاجة لاختيار سبب آخر', $supplierText);

        // The attempt is alive — pending, active, holding its account and serial.
        $job->refresh();
        $this->assertSame(ActivationStatus::Pending, $job->status);
        $this->assertSame(1, $job->active_slot);
        $this->assertSame(IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, $job->hold_code);
        $this->assertSame($this->billing->id, $job->held_by_user_id);
        $this->assertNotNull($job->held_at);
        $this->assertNull($job->failure_reason_code);
        $this->assertSame($old->id, $job->starlink_account_id);
        $this->assertSame(FailurePromptStatus::Consumed, $prompt->fresh()->status);

        // Nothing moved: no block, no note, no rebind, no new attempt.
        $account = $old->fresh();
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->service_status);
        $this->assertSame(self::SERIAL, $account->serial_number);
        $this->assertSame('ملاحظة قديمة عن الحساب', $account->notes);
        $this->assertSame(1, IntakeActivationJob::count());
        $this->assertSame(ServiceStatus::ReadyForActivation->value, StarlinkAccount::where('account_number', '771')->value('service_status'));

        // The request stays open and approved; the requester hears nothing.
        $submission = $job->submission->fresh();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertSenderHeardNothing();

        // The operational-alert recipients are told why; no Operator is.
        $texts = $this->telegram->renderedTexts('601');
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('يحتاج معالجة داخلية', $texts[0]);
        $this->assertStringContainsString('الجهاز مسجل على هذا الحساب نفسه', $texts[0]);
        $this->assertStringContainsString('«خذ التالي» غير آمن', $texts[0]);
        $this->assertStringContainsString('رقم الحساب: 770', $texts[0]);
        $this->assertStringContainsString('السيريال: '.self::SERIAL, $texts[0]);
        $this->assertStringContainsString('REQK0001', $texts[0]);
        // No hierarchy (Telegram rule) and nothing to press.
        $this->assertStringNotContainsString('الفرع', $texts[0]);
        $this->assertStringNotContainsString('شركة الشام', $texts[0]);
        $this->assertNull($this->telegram->lastRenderedKeyboard('601'));
        foreach (['701', '704', '602'] as $untold) {
            $this->assertSame([], $this->telegram->renderedTexts($untold), "{$untold} was told of the hold");
        }
        $this->assertSame(0, IntakeActivationOperatorNotice::count());
        $delivery = IntakeOperationalAlertDelivery::query()->sole();
        $this->assertSame('known_serial_hold', $delivery->alert_type);
        $this->assertSame('sent', $delivery->status);
        $this->assertSame($job->submission_id, (int) $delivery->submission_id);
    }

    public function test_a_held_attempt_can_still_be_activated_once_the_email_is_sorted_out(): void
    {
        // Held, not frozen: the ordinary ✅ decides THIS attempt after the
        // internal follow-up, on the same account.
        [$job, $old] = $this->awaitingJob(ownSerial: true);
        $this->tap('iafr:email_used');

        $result = app(ActivationWorkflowService::class)->activate('activate_token_1234567890abc', self::SUPPLIER);

        $this->assertSame('activated', $result->status);
        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame($old->id, $job->fresh()->starlink_account_id);
        $this->assertSame(IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, $job->fresh()->hold_code, 'the hold stays as history');
    }

    public function test_a_repeated_email_used_on_a_held_attempt_owes_nobody_a_second_notice(): void
    {
        [$job, , $prompt] = $this->awaitingJob(ownSerial: true);
        $this->operator('701', [$this->company]);
        $this->alertRecipient('601');
        $this->tap('iafr:email_used');
        $firstHeldAt = $job->fresh()->held_at;

        // The supplier presses ❌ again and picks «الايميل مستخدم» again.
        $this->travel(5)->minutes();
        IntakeActivationAction::where('activation_job_id', $job->id)->where('action', 'fail')
            ->update(['claimed_by_user_id' => $this->billing->id, 'claimed_at' => now()]);
        IntakeActivationFailurePrompt::create([
            'activation_job_id' => $job->id, 'billing_user_id' => $this->billing->id,
            'telegram_user_id' => self::SUPPLIER, 'status' => FailurePromptStatus::Ready,
            'expires_at' => now()->addMinutes(10),
        ]);
        $job->refresh()->forceFill(['status' => ActivationStatus::AwaitingFailureReason])->save();
        $this->tap('iafr:email_used');

        // The second «الايميل مستخدم» really was handled — as a hold again.
        $this->assertSame(2, AuditEvent::where('action', 'intake.activation.email_used_known_serial_held')->count());
        $this->assertCount(2, $this->telegram->renderedTexts(self::SUPPLIER));
        // One alert for the attempt (keyed by it), and still no Operator.
        $this->assertCount(1, $this->telegram->renderedTexts('601'));
        $this->assertSame(1, IntakeOperationalAlertDelivery::count());
        $this->assertSame([], $this->telegram->renderedTexts('701'));
        $this->assertEquals($firstHeldAt, $job->fresh()->held_at, 'the first hold keeps its time');
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    /**
     * The hold alert is keyed by the attempt: the same attempt never alerts
     * twice, and a hold on another attempt of the same request is a new
     * condition and alerts again.
     */
    public function test_the_hold_alert_is_once_per_attempt_not_once_per_request(): void
    {
        [$job] = $this->awaitingJob(ownSerial: true, status: ActivationStatus::Pending, withPrompt: false);
        $this->alertRecipient('601');
        $later = $job->replicate();
        $job->forceFill(['active_slot' => null, 'status' => ActivationStatus::Failed])->saveQuietly();
        $later->forceFill(['attempt_number' => 2])->save();
        $alerts = app(ActivationOperationalNotifier::class);

        $alerts->notify(ActivationOperationalAlertType::KnownSerialHold, $job->submission, $job);
        $alerts->notify(ActivationOperationalAlertType::KnownSerialHold, $job->submission, $job);
        $this->assertCount(1, $this->telegram->renderedTexts('601'), 'one attempt alerted twice');

        $alerts->notify(ActivationOperationalAlertType::KnownSerialHold, $job->submission, $later);
        $this->assertCount(2, $this->telegram->renderedTexts('601'), 'a later attempt\'s hold was swallowed');
    }

    public function test_a_take_next_pressed_on_a_known_serial_holds_instead_of_rolling_over(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob(ownSerial: true);
        $this->readyStock('771');

        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, $job->fresh()->hold_code);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(1, IntakeActivationJob::count());
        $this->assertSame(ServiceStatus::NotYetActivated->value, $old->fresh()->service_status);
        $this->assertSenderHeardNothing();
    }

    public function test_holding_never_rolls_over_an_attempt_whose_serial_is_not_the_accounts_own(): void
    {
        // The email-used tap asks for a hold only after reading a known serial;
        // if the serial left the account in between, the hold refuses — it
        // must never fall through into blocking the account.
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');

        $result = app(ActivationRolloverService::class)
            ->holdKnownSerial(self::SUPPLIER, $prompt->id);

        $this->assertSame('not_known_serial', $result->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertNull($job->fresh()->hold_code);
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $old->fresh()->service_status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    public function test_the_hold_is_visible_to_operators_and_admins_and_never_to_the_requester(): void
    {
        [$job] = $this->awaitingJob(ownSerial: true);
        $this->tap('iafr:email_used');
        $submission = $job->submission->fresh();

        $projector = app(RequestCenterProjector::class);
        $this->assertSame(
            ['code' => 'email_used_known_serial', 'reason_code' => 'email_used', 'account_number' => '770'],
            $projector->forOperator($submission, [])['activation_hold'],
        );
        $this->assertSame('email_used_known_serial', $projector->forSupervisor($submission, [])['activation_hold']['code']);
        $this->assertSame(['code' => 'email_used_known_serial', 'reason_code' => 'email_used'], $projector->forAdmin($submission, [])['activation_hold']);
        $this->assertSame('email_used_known_serial', $projector->forBilling($job->fresh(), [])['hold_code']);
        $sender = $projector->forSender($submission);
        $this->assertArrayNotHasKey('activation_hold', $sender);
        $this->assertArrayNotHasKey('hold_code', $sender);
        $this->assertStringNotContainsString('معالجة داخلية', json_encode($sender, JSON_UNESCAPED_UNICODE));

        // The Operator's Telegram card says so too.
        $card = app(IntakeMessageCatalog::class)->operatorCard($submission->fresh());
        $this->assertStringContainsString('يحتاج معالجة داخلية', $card);

        $admin = User::factory()->create();
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $detail = app(ActivationOperationsQueryService::class)->detail($job->id, $admin);
        $this->assertSame('email_used_known_serial', $detail['hold']['code']);
        $this->assertSame('email_used', $detail['hold']['reason_code']);
        $this->assertSame('770', $detail['hold']['account_number']);
        $this->assertSame(self::SERIAL, $detail['hold']['serial']);
        $this->assertTrue($detail['hold']['active']);
        $this->assertSame('REQK0001', $detail['job']['reference']);
    }

    public function test_a_serial_the_decision_table_now_refuses_commits_nothing(): void
    {
        // Between approval and «خذ التالي» the serial was registered on another
        // branch's account. The decision table refuses it (foreign), and that
        // is not "no stock": nothing is blocked, nothing is created.
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $foreignEntity = $this->otherCompany->entities()->create(['name' => 'فرع آخر']);
        $foreign = StarlinkAccount::createWithNumber(['account_number' => '790']);
        $foreign->forceFill([
            'device_type' => DeviceType::Standard->value, 'serial_number' => self::SERIAL,
            'service_status' => ServiceStatus::NotYetActivated->value,
            'classification_id' => $this->otherCompany->id, 'entity_id' => $foreignEntity->id,
        ])->saveQuietly();

        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $old->fresh()->service_status);
        $this->assertSame(1, IntakeActivationJob::count());
        $this->assertStringContainsString('تعذر أخذ حساب آخر', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertSame('serial_refused', AuditEvent::where('action', 'intake.activation.rollover_refused')->firstOrFail()->metadata['reason']);
    }

    public function test_a_request_that_is_no_longer_pending_is_not_rolled_over(): void
    {
        [$job, $old, $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $job->submission->forceFill(['status' => IntakeSubmission::STATUS_NOT_DONE])->save();

        $this->tap('iatn:'.$prompt->id);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
        $this->assertSame(ServiceStatus::ReadyForActivation->value, $old->fresh()->service_status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    // ---- 4.10 history ----------------------------------------------------------------

    public function test_the_admin_history_shows_the_rollover(): void
    {
        [$job, , $prompt] = $this->awaitingJob();
        $this->readyStock('771');
        $this->operator('701', [$this->company]);
        $this->tap('iatn:'.$prompt->id);

        $admin = User::factory()->create();
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $detail = app(ActivationOperationsQueryService::class)->detail($job->id, $admin);

        $this->assertSame(1, $detail['job']['attempt_number']);
        $this->assertSame('email_used', $detail['job']['failure_reason_code']);
        $this->assertSame([1, 2], array_column($detail['attempts'], 'attempt_number'));
        $this->assertSame(['770', '771'], array_column($detail['attempts'], 'account_number'));
        $this->assertSame(['email_used', null], array_column($detail['attempts'], 'failure_reason_code'));
        $this->assertSame(ServiceStatus::Blocked->value, $detail['attempts'][0]['account_service_status']);
        $this->assertSame($this->billing->name, $detail['attempts'][0]['processed_by']);
        // Was: the Operator notice's delivery was part of the history. No
        // Operator is told any more (2026-10-17); the history is the attempts
        // and the timeline.
        $this->assertCount(0, $detail['operator_notices']);
        $this->assertContains('intake.activation.email_used', array_column($detail['timeline'], 'action'));

        $event = AuditEvent::where('action', 'intake.activation.attempt_created')->firstOrFail();
        $this->assertSame('replaced', $event->metadata['outcome']);
        $this->assertSame($job->id, $event->metadata['previous_activation_job_id']);
        $this->assertArrayNotHasKey('customer_name', $event->metadata);
    }
}
