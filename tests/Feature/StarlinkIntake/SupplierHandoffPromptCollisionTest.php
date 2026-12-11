<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask as SupplierTask;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffTelegramHandler;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One supplier, two private questions: a «❌» note on a handoff and a reason
 * for «لم يتم التفعيل» — three, when the supplier is also an Operator writing
 * a «سبب آخر» for their own handoff. A typed line must answer exactly the one
 * it was meant for.
 *
 * The bot reads a private line as the activation reason FIRST, so the danger
 * is one-directional: with a handoff note open, a newly opened activation
 * prompt would take the note — an explanation about one request's payment
 * filed as another device's failure reason, with nobody told. Each prompt
 * therefore refuses to open while the other is open for the same chat. The
 * handoff side has refused from the start; this pins the activation side,
 * which the branch's security review found missing.
 */
final class SupplierHandoffPromptCollisionTest extends TestCase
{
    use EmailUsedFixtures;
    use RefreshDatabase;

    public function test_an_open_handoff_note_holds_back_an_activation_reason_prompt(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $this->openHandoffNote();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(0, IntakeActivationFailurePrompt::query()->count(), 'no second private question opened');
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertStringContainsString('ملاحظة', (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? ''));

        // The supplier's line reaches the handoff it was written for.
        $this->privately('الحساب غير موجود لدينا');
        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_UNRESOLVED, $handoff->status);
        $this->assertSame('الحساب غير موجود لدينا', $handoff->outcome_note);
        $this->assertNull($job->fresh()->failure_reason);

        // The control: with the note written, the failure button works again.
        $this->tap('ia:fail_token_1234567890abc');
        $this->assertSame(1, IntakeActivationFailurePrompt::query()->count());
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_an_expired_handoff_note_holds_nothing_back(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $this->openHandoffNote();
        $this->travel(31)->minutes();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_an_open_activation_reason_holds_back_a_handoff_note(): void
    {
        $this->awaitingJob();
        $token = $this->handOff();

        $this->handoffPress('n', $token);

        $this->assertNull(Handoff::query()->sole()->note_prompt_open);
        $this->assertSame('أكمل سبب عدم التفعيل المفتوح أولاً.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
    }

    /**
     * The same one-directional danger for an Operator's «سبب آخر»: the bot
     * reads the activation reason first, so a handoff reason prompt opened
     * beside it would never get its line — or worse, its words would be filed
     * as why a device failed. It refuses to open instead.
     */
    public function test_an_open_activation_reason_holds_back_an_operator_s_handoff_reason(): void
    {
        [$job] = $this->awaitingJob();
        $request = $this->supplierAsOperatorRequest();

        $this->operatorPress("oh:o:{$request->id}:0");

        $this->assertSame('⚠️ أكمل سبب عدم التفعيل المفتوح أولاً.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::SUPPLIER)->first());

        // The line reaches the activation it was typed for…
        $this->privately('الجهاز لا يستجيب');
        $this->assertSame(0, Handoff::query()->count());
        $this->assertNotSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);

        // …and with it answered, the handoff question opens.
        $this->operatorPress("oh:o:{$request->id}:0");
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::SUPPLIER)->sole()->command);
    }

    /**
     * The other direction, which the review of this change found open: a
     * «سبب آخر» asked FIRST must not have its words taken by a failure
     * reason opened after it and read before it.
     */
    public function test_an_open_handoff_reason_holds_back_an_activation_failure_prompt(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $request = $this->supplierAsOperatorRequest();
        $this->operatorPress("oh:o:{$request->id}:0");
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::SUPPLIER)->sole()->command, 'fixture: the reason is asked');

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(0, IntakeActivationFailurePrompt::query()->count(), 'no second private question opened');
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertStringContainsString('سبب الإحالة للمورد', (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? ''));

        // The line reaches the handoff it was typed for.
        $this->privately('المورد طلب تسوية الدفع');
        $this->assertSame('المورد طلب تسوية الدفع', Handoff::query()->sole()->reason_text);
        $this->assertNull($job->fresh()->failure_reason);

        // The control: with the reason given, the failure button works again.
        $this->tap('ia:fail_token_1234567890abc');
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_an_open_handoff_reason_holds_back_a_supplier_note(): void
    {
        $token = $this->handOff();
        $request = $this->supplierAsOperatorRequest();
        $this->operatorPress("oh:o:{$request->id}:0");

        $this->handoffPress('n', $token);

        $answered = Handoff::query()->where('submission_id', '!=', $request->id)->sole();
        $this->assertNull($answered->note_prompt_open, 'no second private question opened');
        $this->assertSame('أكمل سبب الإحالة للمورد المفتوح أولاً، أو أرسل /إلغاء.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);

        // The line is the Operator's reason, never the supplier's verdict.
        $this->privately('العميل لم يسدد الاشتراك');
        $this->assertSame(Handoff::STATUS_ACTIVE, $answered->fresh()->status);
        $this->assertNull($answered->fresh()->outcome_note);
        $this->assertSame('العميل لم يسدد الاشتراك', Handoff::query()->where('submission_id', $request->id)->sole()->reason_text);

        // The control: with the reason given, the «❌» opens its note.
        $this->handoffPress('n', $token);
        $this->assertSame(1, $answered->fresh()->note_prompt_open);
    }

    /**
     * «طلبات المورد» asks the same supplier its own «❌» reason, read after a
     * handoff note and before the Operator bot — and the activation reason is
     * read before both, so it must not open over it.
     */
    public function test_an_open_supplier_task_reason_holds_back_an_activation_failure_prompt(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $this->assertSame('note_requested', app(SupplierTaskService::class)->requestNote($this->supplierTask(), self::SUPPLIER));

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(0, IntakeActivationFailurePrompt::query()->count(), 'no second private question opened');
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertStringContainsString('طلب المورد', (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? ''));

        // The line reaches the task it was typed for.
        $this->privately('لا يوجد رصيد');
        $this->assertSame(SupplierTask::STATUS_NOT_DONE, SupplierTask::query()->sole()->status);
        $this->assertNull($job->fresh()->failure_reason);

        // The control: with the reason given, the failure button works again.
        $this->tap('ia:fail_token_1234567890abc');
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    public function test_an_open_supplier_task_flow_holds_back_an_activation_failure_prompt(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $this->supplierAsOperatorRequest();
        $this->privately('/مورد');
        $this->assertSame(SupplierTaskOperatorFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::SUPPLIER)->sole()->command, 'fixture: the flow is open');

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(0, IntakeActivationFailurePrompt::query()->count());
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertStringContainsString('طلب المورد', (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? ''));
    }

    /** And an open activation reason holds back a task's reason. */
    public function test_an_open_activation_reason_holds_back_a_supplier_task_reason(): void
    {
        $this->awaitingJob();

        $this->assertSame('activation_prompt_open', app(SupplierTaskService::class)->requestNote($this->supplierTask(), self::SUPPLIER));
        $this->assertNull(SupplierTask::query()->sole()->note_prompt_open);
    }

    public function test_an_abandoned_handoff_reason_holds_nothing_back(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        $request = $this->supplierAsOperatorRequest();
        $this->operatorPress("oh:o:{$request->id}:0");
        $this->travel((int) config('starlink_intake.conversation_ttl_minutes', 15) + 1)->minutes();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    /**
     * Scoped to the one question this guard is for. Other Operator
     * conversations were not changed by it — whether they should hold a
     * failure reason back too is its own decision, not made here.
     */
    public function test_only_the_handoff_reason_holds_a_failure_prompt_back(): void
    {
        [$job] = $this->pendingJobWithFailToken();
        IntakeConversation::query()->create([
            'telegram_id' => self::SUPPLIER, 'command' => 'operator_note', 'step' => 'await_note',
            'collected' => [], 'expires_at' => now()->addMinutes(10),
        ]);

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $job->fresh()->status);
    }

    // ---- helpers ------------------------------------------------------------------

    private function openHandoffNote(): void
    {
        $this->handoffPress('n', $this->handOff());
        $this->assertSame(1, Handoff::query()->sole()->note_prompt_open, 'fixture: the note is open');
    }

    /** A handoff of an Operator's own request; answers the card's token. */
    private function handOff(): string
    {
        $operator = $this->operator('701', [$this->company]);
        $request = IntakeSubmission::create([
            'reference' => 'REQH0009', 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id, 'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $operator->id,
        ]);
        app(SupplierHandoffService::class)->create($operator->user, IntakeOperator::query()->findOrFail($operator->id), $request->id, 'payment_due', null, 0);
        $callbacks = $this->telegram->lastRenderedCallbacks('-1001');
        $this->assertStringStartsWith('sh:y:', $callbacks[0] ?? '');

        return substr($callbacks[0], 5);
    }

    /** A supplier task for an account of the Classification; answers its card's token. */
    private function supplierTask(): string
    {
        $operator = $this->operator('702', [$this->company]);
        $account = StarlinkAccount::createWithNumber(['account_number' => '275']);
        $account->forceFill(['classification_id' => $this->company->id, 'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id])->saveQuietly();
        app(SupplierTaskService::class)->create($operator->user, $account->id, SupplierTask::TYPE_PAYMENT, null, SupplierTaskService::CHANNEL_WEB);
        $callbacks = $this->telegram->lastRenderedCallbacks('-1001');
        $this->assertStringStartsWith('sk:y:', $callbacks[0] ?? '');

        return substr($callbacks[0], 5);
    }

    private function handoffPress(string $answer, string $token): void
    {
        app(SupplierHandoffTelegramHandler::class)->handleCallback([
            'id' => 'cb'.random_int(1000, 99999),
            'data' => 'sh:'.$answer.':'.$token,
            'from' => ['id' => (int) self::SUPPLIER],
        ]);
    }

    /** The supplier is also an Operator of the Classification, owning one request. */
    private function supplierAsOperatorRequest(): IntakeSubmission
    {
        $operator = IntakeOperator::create(['user_id' => $this->billing->id, 'telegram_id' => self::SUPPLIER, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->company->id]);

        return IntakeSubmission::create([
            'reference' => 'REQH0010', 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '272',
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id, 'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $operator->id,
        ]);
    }

    private function operatorPress(string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 99999),
            'from' => ['id' => (int) self::SUPPLIER],
            'message' => ['message_id' => 555, 'chat' => ['id' => (int) self::SUPPLIER]],
            'data' => $data,
        ]]);
    }

    /** Through the bot's own routing, so the order of the two handlers is what is tested. */
    private function privately(string $text): void
    {
        app(IntakeBotService::class)->handle([
            'update_id' => random_int(1, 1_000_000),
            'message' => [
                'message_id' => random_int(1, 1_000_000),
                'chat' => ['id' => (int) self::SUPPLIER, 'type' => 'private'],
                'from' => ['id' => (int) self::SUPPLIER],
                'text' => $text,
            ],
        ]);
    }
}
