<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Exceptions\SupplierTaskRefused;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask as Task;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTaskDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\SupplierTask\PaymentCardNumberGuard;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskDeliveryService;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «طلبات المورد» — an Operator asks the supplier to pay an account («💳 طلب
 * دفع») or to put a card on it («💳 إضافة بطاقة للحساب»), and the supplier
 * answers.
 *
 * The rules every test here is a case of: only an active Operator, only for
 * a device in a Classification they operate, and "not yours" reads exactly
 * like "no such device"; the card goes to the supplier group with no
 * hierarchy and no card number; «✅» is `done`, «❌» needs a reason and is
 * `not_done`, and either way only the requesting Operator is told; a button
 * decides only its own open task, once; nothing else moves — no account
 * field, no request, no requester; and both surfaces end in the one service.
 *
 * Fixture: the supplier (a Billing processor) on chat 900, a second supplier
 * on 901, the Operator on 701 operating «شركة الشام», account 271 there, and
 * account 501 in another Classification; the supplier group -1001 / topic 10.
 */
final class SupplierTaskTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const SUPPLIER = '900';

    private const OTHER_SUPPLIER = '901';

    private const OPERATOR = '701';

    private const CARD = '4111 1111 1111 1111';

    private FakeIntakeTelegramClient $telegram;

    private Classification $company;

    private User $operatorUser;

    private IntakeOperator $operator;

    private StarlinkAccount $account;

    private StarlinkAccount $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 1000);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);

        foreach ([self::SUPPLIER, self::OTHER_SUPPLIER] as $chat) {
            User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => $chat])->save();
        }

        $this->company = Classification::create(['name' => 'شركة الشام السرية']);
        $this->account = $this->accountIn($this->company, '271');
        $elsewhere = Classification::create(['name' => 'شركة الجنوب']);
        $this->foreign = $this->accountIn($elsewhere, '501');

        $this->operatorUser = User::factory()->create(['name' => 'المشغّل', 'telegram_chat_id' => self::OPERATOR]);
        $this->operator = IntakeOperator::create(['user_id' => $this->operatorUser->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$this->company->id]);
    }

    // ---- 19: an Operator asks, in their own Classification ----------------------------------

    public function test_an_operator_asks_for_a_payment_and_the_supplier_gets_a_card_with_no_hierarchy(): void
    {
        $before = $this->accountState();

        $this->ask(['note' => 'الرجاء الدفع اليوم'])->assertCreated()
            ->assertJsonPath('task.type', 'payment')
            ->assertJsonPath('task.status', 'open')
            ->assertJsonPath('task.account_number', '271')
            ->assertJsonPath('task.supplier_delivery', 'sent');

        $task = Task::query()->sole();
        $this->assertSame(1, $task->open_slot);
        $this->assertSame('web', $task->channel);
        $this->assertSame($this->operator->id, $task->requested_by_operator_id);
        $this->assertSame($this->company->id, $task->classification_id);

        $card = $this->telegram->lastRendered('-1001');
        $this->assertNotNull($card);
        $this->assertSame(10, $card->threadId);
        $this->assertStringContainsString('💳 طلب دفع', $card->text);
        $this->assertStringContainsString('الحساب: ahmadsyria271@shamstar.site', $card->text);
        $this->assertStringContainsString('الرقم: 271', $card->text);
        $this->assertStringContainsString('طلب من قسم العمليات', $card->text);
        $this->assertStringContainsString('ملاحظة: الرجاء الدفع اليوم', $card->text);
        foreach (['شركة الشام السرية', 'فرع', 'مستودع', 'المشغّل'] as $private) {
            $this->assertStringNotContainsString($private, $card->text, "{$private} reached the supplier");
        }
        $this->assertSame(['✅ تم الدفع', '❌ لم يتم الدفع'], array_column($this->telegram->lastRenderedKeyboard('-1001')[0], 'text'));

        // Nothing else moved, and nothing is a request.
        $this->assertSame($before, $this->accountState());
        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_task.created')->count());
    }

    public function test_the_operator_lists_their_classifications_tasks_only(): void
    {
        $this->ask()->assertCreated();
        $other = $this->foreignTask();

        $this->signInVerified($this->operatorUser->fresh());
        $items = $this->getJson('/api/platform/requests/supplier-tasks')->assertOk()
            ->assertJsonPath('capabilities.can_create', true)
            ->json('items');

        $this->assertSame(['271'], array_column($items, 'account_number'));
        $this->assertNotContains($other->public_id, array_column($items, 'id'));

        // Somebody who is not an Operator reads nothing.
        $stranger = User::factory()->create();
        $this->signInVerified($stranger);
        $this->getJson('/api/platform/requests/supplier-tasks')->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }

    // ---- 20: the Telegram flow ----------------------------------------------------------------

    public function test_the_bot_flow_asks_the_device_the_type_a_note_and_confirms(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->assertStringContainsString('أرسل رقم الجهاز', (string) $this->telegram->lastRenderedText(self::OPERATOR));

        // Any identifier the estate stores: the serial here.
        $this->say(self::OPERATOR, '4PBA068083778CT');
        $this->assertStringContainsString('ماذا تطلب من المورد', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->tap($this->button('os:c:'));
        $this->assertStringContainsString('اكتب ملاحظة للمورد', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->say(self::OPERATOR, 'الحساب بلا بطاقة');
        $review = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('💳 إضافة بطاقة للحساب', $review);
        $this->assertStringContainsString('الرقم: 271', $review);
        $this->assertStringContainsString('الملاحظة: الحساب بلا بطاقة', $review);
        $this->assertSame(0, Task::query()->count(), 'nothing before confirmation');

        $this->tap($this->button('os:y:'));

        $task = Task::query()->sole();
        $this->assertSame('add_card', $task->type);
        $this->assertSame('telegram', $task->channel);
        $this->assertSame('الحساب بلا بطاقة', $task->note);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'the flow is over');
        $this->assertStringContainsString('أُرسل', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame(['✅ تمت إضافة البطاقة', '❌ لم تتم إضافة البطاقة'], array_column($this->telegram->lastRenderedKeyboard('-1001')[0], 'text'));
    }

    public function test_the_note_is_optional_and_a_stale_button_does_nothing(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $typeButton = $this->button('os:p:');
        $this->tap($typeButton);
        $this->tap($this->button('os:s:'));
        $this->assertStringContainsString('الملاحظة: —', (string) $this->telegram->lastRenderedText(self::OPERATOR));

        // The type screen's button, pressed again from the review: refused.
        $this->tap($typeButton);
        $this->assertStringContainsString('انتهت صلاحية', $this->ack());

        $this->tap($this->button('os:y:'));
        $this->assertNull(Task::query()->sole()->note);
    }

    /** The same step drawn again — a fresh «/مورد» — leaves the older screen's buttons dead. */
    public function test_a_button_from_an_earlier_flow_at_the_same_step_does_nothing(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $old = $this->button('os:c:');
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');

        $this->tap($old);

        $this->assertStringContainsString('انتهت صلاحية', $this->ack());
        $this->assertSame(SupplierTaskOperatorFlow::STEP_TYPE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step, 'the old screen chose nothing');
    }

    /**
     * `/إلغاء` deletes the conversation and the next `/مورد` starts its
     * version at 0 again: a cancelled flow's «✅», still on screen, used to
     * file the NEW flow's account and type from a message showing the old.
     */
    public function test_a_cancelled_flow_s_confirm_never_files_the_next_flow(): void
    {
        $this->accountIn($this->company, '272');
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:c:'));
        $oldSkip = $this->button('os:s:');
        $this->tap($oldSkip);
        $oldConfirm = $this->button('os:y:');
        $this->say(self::OPERATOR, '/إلغاء');

        // Flow B reaches the same screens at the same versions, for 272.
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '272');
        $this->tap($this->button('os:p:'));
        $this->assertSame(explode(':', $oldSkip)[3], explode(':', $this->button('os:s:'))[3], 'the fixture: the versions coincide');

        $this->tap($oldSkip);
        $this->assertStringContainsString('انتهت صلاحية', $this->ack());
        $this->assertSame(SupplierTaskOperatorFlow::STEP_NOTE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step, 'A\'s skip moved B');
        $this->tap($this->button('os:s:'));
        $this->assertSame(explode(':', $oldConfirm)[3], explode(':', $this->button('os:y:'))[3], 'the fixture: the versions coincide');
        $this->tap($oldConfirm);
        $this->assertStringContainsString('انتهت صلاحية', $this->ack());
        $this->assertSame(0, Task::query()->count(), 'A\'s confirm filed B');

        // The control: B's own confirm files B.
        $this->tap($this->button('os:y:'));
        $task = Task::query()->sole();
        $this->assertSame(['payment', '272'], [$task->type, $task->account_number]);
    }

    /** Two taps of one «✅»: one task, and the second never overwrites the first's «أُرسل». */
    public function test_a_double_tapped_confirm_files_one_task_and_says_sent(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:p:'));
        $this->tap($this->button('os:s:'));
        $confirm = $this->button('os:y:');

        $this->tap($confirm);
        $this->tap($confirm);

        $this->assertSame(1, Task::query()->count());
        $this->assertStringContainsString('أُرسل', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertStringContainsString('انتهت صلاحية', $this->ack());
        $this->assertSame(0, AuditEvent::where('action', 'intake.supplier_task.denied')->count(), 'the second tap reached create()');
    }

    public function test_cancelling_the_flow_sends_nothing(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:x:'));

        $this->assertSame(0, Task::query()->count());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
        $this->assertSame([], $this->telegram->renderedTexts('-1001'));
    }

    // ---- 21: out of scope reads like nothing --------------------------------------------------

    public function test_a_device_outside_the_operator_s_classifications_reads_exactly_like_no_device(): void
    {
        $foreign = $this->ask(['identifier' => '501'])->assertNotFound();
        $missing = $this->ask(['identifier' => '9999'])->assertNotFound();

        $this->assertSame(['code' => 'account_not_matched'], $foreign->json());
        $this->assertSame($missing->json(), $foreign->json(), 'one answer for both');
        $this->assertSame(0, Task::query()->count());

        // The bot says the same sentence for both.
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '501');
        $notYours = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->say(self::OPERATOR, '9999');
        $this->assertSame($notYours, (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame(SupplierTaskOperatorFlow::STEP_DEVICE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step);

        // The control: their own device is found.
        $this->ask(['identifier' => '271'])->assertCreated();
    }

    /** The service decides again: a direct call for a foreign account is refused the same way. */
    public function test_the_service_refuses_a_foreign_account_whatever_the_surface_resolved(): void
    {
        try {
            app(SupplierTaskService::class)->create($this->operatorUser, $this->foreign->id, Task::TYPE_PAYMENT, null, SupplierTaskService::CHANNEL_WEB);
            $this->fail('a foreign account was accepted');
        } catch (SupplierTaskRefused $refused) {
            $this->assertSame('account_not_matched', $refused->codeName);
        }
        $this->assertSame(0, Task::query()->count());
    }

    // ---- 22: an inactive Operator -------------------------------------------------------------

    public function test_an_inactive_operator_is_refused_on_every_surface(): void
    {
        $this->operator->forceFill(['is_active' => false])->save();

        $this->ask()->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->signInVerified($this->operatorUser->fresh());
        $this->getJson('/api/platform/requests/supplier-tasks')->assertForbidden();
        try {
            app(SupplierTaskService::class)->create($this->operatorUser, $this->account->id, Task::TYPE_PAYMENT, null, SupplierTaskService::CHANNEL_TELEGRAM);
            $this->fail('an inactive Operator was accepted');
        } catch (SupplierTaskRefused $refused) {
            $this->assertSame('permission_denied', $refused->codeName);
        }
        $this->assertSame(0, Task::query()->count());
    }

    /** Deactivated between the review and the confirmation: the confirmation is refused. */
    public function test_an_operator_deactivated_mid_flow_sends_nothing(): void
    {
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:p:'));
        $this->tap($this->button('os:s:'));
        $confirm = $this->button('os:y:');
        $this->operator->assignedClassifications()->sync([]);

        $this->tap($confirm);

        $this->assertSame(0, Task::query()->count());
        $this->assertStringContainsString('لم يتم العثور على جهاز', (string) $this->telegram->lastRenderedText(self::OPERATOR));
    }

    // ---- 23–25: the supplier's answers ----------------------------------------------------------

    public function test_a_payment_yes_is_done_and_tells_the_requesting_operator(): void
    {
        $this->ask()->assertCreated();
        $before = $this->accountState();

        $this->press('y');

        $task = Task::query()->sole();
        $this->assertSame(Task::STATUS_DONE, $task->status);
        $this->assertNull($task->open_slot);
        $this->assertSame($this->supplier()->id, $task->decided_by_user_id);
        $this->assertNotNull($task->decided_at);
        $notice = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('رد المورد', $notice);
        $this->assertStringContainsString('✅ تم الدفع', $notice);
        $this->assertStringContainsString('الرقم: 271', $notice);
        $edit = $this->telegram->lastRendered('-1001');
        $this->assertTrue($edit?->isEdit());
        $this->assertNull($edit->keyboard, 'the buttons are gone');
        $this->assertStringContainsString('النتيجة: ✅ تم الدفع', $edit->text);
        $this->assertSame($before, $this->accountState(), 'nothing on the account moved');
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_task.resolved')->count());
    }

    public function test_a_payment_no_needs_the_supplier_s_reason_and_tells_the_operator(): void
    {
        $this->ask()->assertCreated();

        $this->press('n');
        $this->assertSame(Task::STATUS_OPEN, Task::query()->sole()->status, 'nothing decided before the reason');
        $this->assertStringContainsString('لم يتم الدفع', (string) $this->telegram->lastRenderedText(self::SUPPLIER));

        $this->say(self::SUPPLIER, 'لا يوجد رصيد في المحفظة');

        $task = Task::query()->sole();
        $this->assertSame(Task::STATUS_NOT_DONE, $task->status);
        $this->assertSame('لا يوجد رصيد في المحفظة', $task->outcome_note);
        $notice = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('❌ لم يتم الدفع', $notice);
        $this->assertStringContainsString('لا يوجد رصيد في المحفظة', $notice);
        $audit = AuditEvent::where('action', 'intake.supplier_task.unresolved')->sole();
        $this->assertSame(mb_strlen('لا يوجد رصيد في المحفظة'), $audit->metadata['note_length']);
        $this->assertStringNotContainsString('المحفظة', json_encode($audit->metadata, JSON_UNESCAPED_UNICODE));
    }

    public function test_add_card_answers_in_its_own_words(): void
    {
        $this->ask(['type' => 'add_card'])->assertCreated();
        $this->press('n');
        $this->say(self::SUPPLIER, 'الحساب مقفل');

        $this->assertSame(Task::STATUS_NOT_DONE, Task::query()->sole()->status);
        $this->assertStringContainsString('❌ لم تتم إضافة البطاقة', (string) $this->telegram->lastRenderedText(self::OPERATOR));

        $this->ask(['type' => 'add_card'])->assertCreated();
        $this->press('y');
        $this->assertStringContainsString('✅ تمت إضافة البطاقة', (string) $this->telegram->lastRenderedText(self::OPERATOR));
    }

    // ---- 26: never a card number -------------------------------------------------------------

    public function test_no_card_number_is_ever_taken_or_carried(): void
    {
        $this->ask(['type' => 'add_card', 'note' => 'البطاقة '.self::CARD])->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonPath('errors.note.0', 'card_number');
        $this->assertSame(0, Task::query()->count());

        // The bot asks again and keeps nothing of it.
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:c:'));
        $this->say(self::OPERATOR, 'رقمها 4111111111111111');
        $this->assertStringContainsString('لا تُرسل أرقام البطاقات', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame(SupplierTaskOperatorFlow::STEP_NOTE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step);
        $this->say(self::OPERATOR, 'تخطي');
        $this->tap($this->button('os:y:'));

        // The supplier's reason is refused too, and the question stays open.
        $this->press('n');
        $this->say(self::SUPPLIER, 'استخدمت '.self::CARD.' ورُفضت');
        $this->assertStringContainsString('لا تُرسل أرقام البطاقات', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertSame(Task::STATUS_OPEN, Task::query()->sole()->status);

        $everything = json_encode([
            DB::table('intake_supplier_tasks')->get(),
            DB::table('intake_conversations')->get(),
            AuditEvent::all()->toArray(),
            $this->telegram->renderHistory(),
        ], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('4111', str_replace(' ', '', (string) $everything), 'no card number was stored or sent');
    }

    /** Pasted from a statement or a phone: dots and no-break spaces are a card's grouping too. */
    public function test_a_card_number_is_refused_however_it_is_grouped(): void
    {
        foreach (['4111.1111.1111.1111', "4111\u{00A0}1111\u{00A0}1111\u{00A0}1111", "4111\u{202F}1111\u{202F}1111\u{202F}1111", '٤١١١-١١١١-١١١١-١١١١', '3782 822463 10005'] as $card) {
            $this->assertTrue(PaymentCardNumberGuard::contains('رقمها '.$card), "missed {$card}");
        }
        // The controls: the estate's own identifiers, amounts, dates and a
        // grouping that mixes separators are not cards.
        foreach (['ACC-DF-15668511-24635-49', '4PBA068083778CT', 'المبلغ 1234.56', '2026.10.04', '4111.1111 1111-1111', '4111.1111.1111.1112'] as $text) {
            $this->assertFalse(PaymentCardNumberGuard::contains($text), "refused {$text}");
        }
    }

    // ---- 27–28: idempotent, one winner ---------------------------------------------------------

    public function test_a_duplicate_yes_is_answered_once(): void
    {
        $this->ask()->assertCreated();
        $token = $this->token();

        $this->press('y', $token);
        $this->press('y', $token);

        $this->assertSame('تمت الإجابة على هذا الطلب مسبقاً.', $this->ack());
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_task.resolved')->count());
        $this->assertSame(1, Delivery::query()->where('recipient', 'operator')->count());
        $this->assertCount(1, collect($this->telegram->renderHistoryFor(self::OPERATOR))->where('ok', true));
    }

    public function test_a_yes_while_a_colleague_writes_a_no_wins_and_tells_them(): void
    {
        $this->ask()->assertCreated();
        $token = $this->token();
        $this->press('n', $token, self::OTHER_SUPPLIER);

        $this->press('y', $token);

        $this->assertSame(Task::STATUS_DONE, Task::query()->sole()->status);
        $this->assertStringContainsString('تمت الإجابة', (string) $this->telegram->lastRenderedText(self::OTHER_SUPPLIER));
        $this->say(self::OTHER_SUPPLIER, 'متأخر');
        $this->assertNull(Task::query()->sole()->outcome_note, 'the late reason decides nothing');
    }

    public function test_only_a_supplier_may_answer(): void
    {
        $this->ask()->assertCreated();

        $this->press('y', from: self::OPERATOR);
        $this->press('n', from: '123456');

        $this->assertSame(Task::STATUS_OPEN, Task::query()->sole()->status);
        $this->assertNull(Task::query()->sole()->note_prompt_open);
        $this->assertSame('غير مصرّح لك بهذا الإجراء.', $this->ack());
        $this->press('y');
        $this->assertSame(Task::STATUS_DONE, Task::query()->sole()->status, 'the control: the supplier may');
    }

    // ---- 29–31: durable delivery -----------------------------------------------------------------

    public function test_a_failed_card_is_retried_with_a_fresh_token_within_bounds(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === '-1001');
        $this->ask()->assertCreated()->assertJsonPath('task.supplier_delivery', 'failed');
        $card = Delivery::query()->where('recipient', 'supplier')->sole();
        $firstHash = Task::query()->sole()->action_token_hash;

        // Within the backoff nothing is retried; past it, once per run.
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->assertSame(1, $card->fresh()->attempt_count);
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->assertSame(3, $card->fresh()->attempt_count, 'the retry limit holds');
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $card->fresh()->status);

        // A fresh card once the group answers again, with the retry budget
        // re-armed by hand.
        Delivery::query()->whereKey($card->id)->update(['attempt_count' => 1]);
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $card->fresh()->status);
        $this->assertNotSame($firstHash, Task::query()->sole()->action_token_hash);
        $this->press('y');
        $this->assertSame(Task::STATUS_DONE, Task::query()->sole()->status, 'the delivered buttons work');
    }

    public function test_an_uncertain_notice_is_never_sent_again(): void
    {
        $this->ask()->assertCreated();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::OPERATOR);
        $this->press('y');
        $notice = Delivery::query()->where('recipient', 'operator')->sole();
        $notice->forceFill(['status' => ActivationDeliveryStatus::Uncertain->value])->save();
        $this->telegram->stopFailing();

        $this->travel(30)->minutes();
        app(SupplierTaskDeliveryService::class)->recover(100);

        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, $notice->fresh()->status);
        $this->assertCount(0, collect($this->telegram->renderHistoryFor(self::OPERATOR))->where('ok', true));
    }

    public function test_an_old_card_s_token_is_inert_once_a_new_one_is_sent_or_the_task_answered(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => false);
        $this->ask()->assertCreated();
        $old = $this->token();
        // A re-send of the card mints a new token; the old one acts on nothing.
        Delivery::query()->where('recipient', 'supplier')->update(['status' => ActivationDeliveryStatus::Failed->value, 'last_attempt_at' => now()->subMinutes(10)]);
        app(SupplierTaskDeliveryService::class)->recover(100);
        $new = $this->token();
        $this->assertNotSame($old, $new);

        $this->press('y', $old);
        $this->assertSame(Task::STATUS_OPEN, Task::query()->sole()->status);
        $this->press('y', $new);
        $this->assertSame(Task::STATUS_DONE, Task::query()->sole()->status);
        $this->press('n', $new);
        $this->assertNull(Task::query()->sole()->note_prompt_open, 'an answered task opens no reason');
    }

    public function test_an_operator_taken_off_the_classification_is_not_told(): void
    {
        $this->ask()->assertCreated();
        $this->operator->assignedClassifications()->sync([]);

        $this->press('y');

        $notice = Delivery::query()->where('recipient', 'operator')->sole();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $notice->status);
        $this->assertSame('operator_out_of_scope', $notice->error_code);
        $this->assertSame([], array_values(array_filter($this->telegram->renderedTexts(self::OPERATOR), fn (string $t): bool => str_contains($t, 'رد المورد'))));
    }

    // ---- 32: one service behind both surfaces ----------------------------------------------------

    public function test_the_web_and_the_bot_write_the_same_task(): void
    {
        $this->ask()->assertCreated();
        $this->press('y');
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->tap($this->button('os:p:'));
        $this->tap($this->button('os:s:'));
        $this->tap($this->button('os:y:'));

        $tasks = Task::query()->orderBy('id')->get();
        $this->assertSame(['web', 'telegram'], $tasks->pluck('channel')->all());
        $this->assertSame([['payment', '271', $this->company->id, $this->operator->id]], array_values(array_unique(
            $tasks->map(fn (Task $t): array => [$t->type, $t->account_number, $t->classification_id, $t->requested_by_operator_id])->all(),
            SORT_REGULAR,
        )));
        $this->assertSame(['web', 'telegram'], AuditEvent::where('action', 'intake.supplier_task.created')->orderBy('id')->get()->pluck('metadata.channel')->all());
    }

    // ---- 33: one open task per account and type ---------------------------------------------------

    public function test_one_open_task_per_account_and_type(): void
    {
        $this->ask()->assertCreated();
        $this->ask()->assertStatus(409)->assertJsonPath('code', 'supplier_task_exists');
        $this->ask(['type' => 'add_card'])->assertCreated();
        $this->assertSame(2, Task::query()->count());

        // Answered, the slot is free again.
        $payment = Task::query()->where('type', 'payment')->sole();
        $this->press('y', $this->tokenFor($payment));
        $this->ask()->assertCreated();
    }

    // ---- «سحب الطلب»: a task the supplier never answers does not hold the slot for ever --------

    public function test_a_task_the_supplier_never_got_is_withdrawn_and_the_account_can_be_asked_again(): void
    {
        // The card never reaches the group: three failed attempts, then nothing
        // retries it — the task used to hold the slot for ever.
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === '-1001');
        $this->ask()->assertCreated();
        $task = Task::query()->sole();
        $this->ask()->assertStatus(409)->assertJsonPath('code', 'supplier_task_exists');
        $this->assertTrue($this->list()->json('items.0.can_withdraw'));

        $this->withdraw($task)->assertOk()
            ->assertJsonPath('task.status', 'cancelled')
            ->assertJsonPath('task.decided_by', 'المشغّل')
            ->assertJsonPath('task.can_withdraw', false);

        $task->refresh();
        $this->assertSame(Task::STATUS_CANCELLED, $task->status);
        $this->assertNull($task->open_slot);
        $this->assertSame($this->operatorUser->id, $task->decided_by_user_id);
        $card = Delivery::query()->where('recipient', 'supplier')->sole();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $card->status, 'a card still owed was left to be sent');
        $this->assertSame('task_withdrawn', $card->error_code);
        $this->assertSame(0, Delivery::query()->where('recipient', 'operator')->count(), 'the withdrawing Operator was told');
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_task.withdrawn')->count());

        // Once the group works again nothing of the withdrawn task is sent…
        $this->telegram->stopFailing();
        $attempts = count($this->telegram->renderHistoryFor('-1001'));
        $this->travel(10)->minutes();
        $this->artisan('intake:supplier-tasks-recover')->assertSuccessful();
        $this->assertCount($attempts, $this->telegram->renderHistoryFor('-1001'), 'the withdrawn card was sent');
        // …and the account can be asked about again.
        $this->ask()->assertCreated();
        $this->assertSame(Task::STATUS_OPEN, Task::query()->latest('id')->first()->status);
    }

    public function test_a_withdrawn_task_s_card_says_so_and_its_buttons_decide_nothing(): void
    {
        $this->ask()->assertCreated();
        $token = $this->token();
        $task = Task::query()->sole();
        // A supplier is mid-way through a «❌» reason when it is withdrawn.
        $this->press('n', $token, self::OTHER_SUPPLIER);
        $this->assertSame(1, $task->fresh()->note_prompt_open);

        $this->withdraw($task)->assertOk();

        $this->assertStringContainsString('سُحب الطلب', (string) $this->telegram->lastRenderedText('-1001'), 'the sent card still asks');
        $this->assertStringContainsString('تمت الإجابة', (string) $this->telegram->lastRenderedText(self::OTHER_SUPPLIER), 'the writer was not told');
        $this->press('y', $token);
        $this->assertSame('🚫 سُحب هذا الطلب، لا حاجة لأي إجراء.', $this->ack());
        $this->press('n', $token, self::SUPPLIER);
        $this->assertSame('🚫 سُحب هذا الطلب، لا حاجة لأي إجراء.', $this->ack());
        $this->say(self::OTHER_SUPPLIER, 'لا يوجد رصيد كافٍ');
        $task->refresh();
        $this->assertSame(Task::STATUS_CANCELLED, $task->status, 'an old button decided a withdrawn task');
        $this->assertNull($task->outcome_note);
        $this->assertNull($task->note_prompt_open);
        $this->assertSame(0, AuditEvent::where('action', 'intake.supplier_task.resolved')->count());
        $this->assertSame([], $this->telegram->renderedTexts(self::OPERATOR), 'somebody notified the Operator');
    }

    public function test_only_an_operator_of_the_task_s_classification_may_withdraw_and_not_yours_reads_like_none(): void
    {
        $this->ask()->assertCreated();
        $task = Task::query()->sole();
        $foreign = $this->foreignTask();

        $this->withdraw($foreign)->assertNotFound()->assertJsonPath('code', 'supplier_task_not_found');
        $this->postJson('/api/platform/requests/supplier-tasks/01JZZZZZZZZZZZZZZZZZZZZZZZ/withdraw')->assertNotFound()->assertJsonPath('code', 'supplier_task_not_found');
        $this->postJson('/api/platform/requests/supplier-tasks/NOTAULID/withdraw')->assertNotFound()->assertJsonPath('code', 'supplier_task_not_found');
        $this->assertSame(Task::STATUS_OPEN, $foreign->fresh()->status);

        // Not an Operator at all.
        $stranger = User::factory()->create();
        $this->withdraw($task, $stranger)->assertForbidden()->assertJsonPath('code', 'permission_denied');
        // An inactive Operator of the Classification.
        $this->operator->forceFill(['is_active' => false])->save();
        $this->withdraw($task)->assertForbidden();
        $this->operator->forceFill(['is_active' => true])->save();
        $this->assertSame(Task::STATUS_OPEN, $task->fresh()->status);

        // The control: ANOTHER active Operator of the Classification may —
        // the one who asked may have left.
        $colleague = User::factory()->create(['name' => 'زميل']);
        IntakeOperator::create(['user_id' => $colleague->id, 'telegram_id' => '702', 'is_active' => true])
            ->assignedClassifications()->sync([$this->company->id]);
        $this->withdraw($task, $colleague)->assertOk()->assertJsonPath('task.decided_by', 'زميل');

        // Ended already: answered or withdrawn, it is a conflict, never re-decided.
        $this->withdraw($task)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->ask(['type' => 'add_card'])->assertCreated();
        $this->press('y', $this->tokenFor(Task::query()->where('type', 'add_card')->sole()));
        $this->withdraw(Task::query()->where('type', 'add_card')->sole())->assertStatus(409);
        $this->assertSame(Task::STATUS_DONE, Task::query()->where('type', 'add_card')->sole()->status);
    }

    /**
     * The withdrawal lands while the supplier's card is on its way: it found
     * no sent card to edit, so the card is edited the moment it is confirmed
     * sent — the supplier never sees a live-looking card for a withdrawn task.
     */
    public function test_a_card_withdrawn_while_it_was_being_sent_says_so_once_it_arrives(): void
    {
        $this->telegram->failSendsWhen(function (string $chat): bool {
            if ($chat === '-1001' && Task::query()->where('status', Task::STATUS_OPEN)->exists()) {
                // The withdrawal commits between the claim and Telegram's answer.
                Task::query()->update(['status' => Task::STATUS_CANCELLED, 'open_slot' => null, 'decided_at' => now(), 'decided_by_user_id' => $this->operatorUser->id]);
            }

            return false;
        });

        $this->ask()->assertCreated();

        $card = Delivery::query()->where('recipient', 'supplier')->sole();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $card->status);
        $last = $this->telegram->lastRendered('-1001');
        $this->assertSame(RenderedTelegramMessage::METHOD_EDIT, $last->method, 'the arrived card was left live');
        $this->assertStringContainsString('سُحب الطلب', (string) $last->text);
    }

    public function test_an_open_task_s_card_is_not_edited_when_it_arrives(): void
    {
        $this->ask()->assertCreated();

        $this->assertSame(RenderedTelegramMessage::METHOD_SEND, $this->telegram->lastRendered('-1001')->method, 'the control: a live card stays live');
    }

    /**
     * Nothing may leave a task where nobody can end it: an Operator still
     * holding a branch retired since may withdraw its task, and once the
     * account moves to another branch, that branch's Operator — whom the open
     * task would otherwise answer `supplier_task_exists` for ever — sees it
     * and may withdraw it.
     */
    public function test_a_task_in_a_retired_branch_or_on_a_moved_account_can_still_be_withdrawn(): void
    {
        $this->ask()->assertCreated();
        $task = Task::query()->sole();

        // The branch is retired: asking anew is refused, ending what is in flight is not.
        $this->company->forceFill(['is_active' => false])->save();
        $this->ask(['type' => 'add_card'])->assertNotFound();
        $this->assertTrue($this->list()->json('items.0.can_withdraw'));
        $this->withdraw($task)->assertOk()->assertJsonPath('task.status', 'cancelled');

        // A new task, then the account moves to another branch.
        $this->company->forceFill(['is_active' => true])->save();
        $this->ask()->assertCreated();
        $moved = Task::query()->where('status', Task::STATUS_OPEN)->sole();
        $this->account->forceFill(['classification_id' => $this->foreign->classification_id])->saveQuietly();
        $south = User::factory()->create(['name' => 'مشغل الجنوب']);
        IntakeOperator::create(['user_id' => $south->id, 'telegram_id' => '703', 'is_active' => true])
            ->assignedClassifications()->sync([$this->foreign->classification_id]);

        $this->signInVerified($south->fresh());
        $listed = $this->getJson('/api/platform/requests/supplier-tasks')->assertOk()->json('items');
        $this->assertSame([$moved->public_id], array_column($listed, 'id'), 'only the OPEN task now blocking their account is shown');
        $this->assertTrue($listed[0]['can_withdraw']);
        $this->withdraw($moved, $south)->assertOk()->assertJsonPath('task.decided_by', 'مشغل الجنوب');
        $this->assertSame(Task::STATUS_CANCELLED, $moved->fresh()->status);
    }

    public function test_withdrawing_needs_fresh_two_factor(): void
    {
        $this->ask()->assertCreated();
        $task = Task::query()->sole();
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson('/api/platform/requests/supplier-tasks/'.$task->public_id.'/withdraw')
            ->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');
        $this->assertSame(Task::STATUS_OPEN, $task->fresh()->status);
    }

    /** The bot refuses a device with the entity-bound flag off; the web must too. */
    public function test_with_the_entity_bound_flag_off_neither_surface_asks(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', false);

        $this->ask()->assertStatus(503)->assertJsonPath('code', 'entity_bound_disabled');
        $this->say(self::OPERATOR, '/مورد');
        $this->say(self::OPERATOR, '271');
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(SupplierTaskOperatorFlow::STEP_DEVICE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step, 'the bot took the device');

        config()->set('starlink_intake.entity_bound.enabled', true);
        $this->ask()->assertCreated();
    }

    public function test_no_supplier_group_refuses_before_anything_is_stored(): void
    {
        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);

        $this->ask()->assertStatus(409)->assertJsonPath('code', 'supplier_destination_missing');
        $this->say(self::OPERATOR, '/مورد');

        $this->assertSame(0, Task::query()->count());
        $this->assertStringContainsString('لم تُضبط مجموعة المورد', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
    }

    // ---- one typed line, one question ---------------------------------------------------------------

    public function test_a_supplier_with_an_open_handoff_note_cannot_open_a_task_reason_and_back(): void
    {
        $this->ask()->assertCreated();
        $taskToken = $this->token();
        $submission = IntakeSubmission::create([
            'reference' => 'REQK0001', 'command' => 'fault', 'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '500', 'classification_id' => $this->company->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'not_required', 'owner_operator_id' => $this->operator->id,
        ]);
        app(SupplierHandoffService::class)->create($this->operatorUser, $this->operator, $submission->id, 'payment_due', null, 0);
        $handoffToken = substr((string) $this->telegram->lastRenderedCallbacks('-1001')[0], 5);

        $this->assertSame('note_requested', app(SupplierHandoffService::class)->requestNote($handoffToken, self::SUPPLIER));
        $this->assertSame('note_open', app(SupplierTaskService::class)->requestNote($taskToken, self::SUPPLIER));
        $this->assertNull(Task::query()->sole()->note_prompt_open);

        // The line answers the handoff, and then the task's reason may open.
        $this->say(self::SUPPLIER, 'لا يوجد رصيد');
        $this->assertSame('unresolved', IntakeSupplierHandoff::query()->sole()->status);
        $this->assertSame('note_requested', app(SupplierTaskService::class)->requestNote($taskToken, self::SUPPLIER));
        $this->assertSame(1, Task::query()->sole()->note_prompt_open);
    }

    public function test_an_operator_s_open_flow_keeps_a_supplier_reason_from_opening_in_the_same_chat(): void
    {
        // One person: an Operator who also holds the supplier's authority.
        $this->operatorUser->forceFill(['role' => User::ROLE_BILLING])->save();
        $this->ask()->assertCreated();
        $token = $this->token();
        $this->say(self::OPERATOR, '/مورد');

        $this->assertSame('operator_prompt_open', app(SupplierTaskService::class)->requestNote($token, self::OPERATOR));

        // The line still reaches the flow, as a device.
        $this->say(self::OPERATOR, '271');
        $this->assertSame(SupplierTaskOperatorFlow::STEP_TYPE, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->step);
    }

    // ---- helpers ------------------------------------------------------------------------------------

    private function accountIn(Classification $classification, string $number): StarlinkAccount
    {
        /** @var Entity $entity */
        $entity = $classification->entities()->create(['name' => 'فرع '.$number]);
        /** @var DistributionPlace $place */
        $place = $entity->distributionPlaces()->create(['name' => 'مستودع '.$number]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        // Hierarchy and status are not mass assignable: set as a service would.
        $account->forceFill([
            'serial_number' => $number === '271' ? '4PBA068083778CT' : null,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
            'financial_status' => 'مدفوع',
        ])->saveQuietly();

        return $account->fresh();
    }

    /** @return array<string,mixed> */
    private function accountState(): array
    {
        return $this->account->fresh()->only(['service_status', 'financial_status', 'financial_value_amount', 'package', 'notes', 'billing_account']);
    }

    private function foreignTask(): Task
    {
        $task = new Task;
        $task->forceFill([
            'public_id' => (string) Str::ulid(), 'type' => 'payment', 'starlink_account_id' => $this->foreign->id,
            'account_number' => '501', 'classification_id' => $this->foreign->classification_id, 'status' => 'open', 'open_slot' => 1,
            'channel' => 'web', 'action_token_hash' => hash('sha256', 'foreign'),
        ])->save();

        return $task;
    }

    /** @param array<string,mixed> $body */
    private function ask(array $body = [], ?User $as = null): TestResponse
    {
        $this->signInVerified(($as ?? $this->operatorUser)->fresh());

        return $this->postJson('/api/platform/requests/supplier-tasks', array_merge(['identifier' => '271', 'type' => 'payment'], $body));
    }

    private function withdraw(Task $task, ?User $as = null): TestResponse
    {
        $this->signInVerified(($as ?? $this->operatorUser)->fresh());

        return $this->postJson('/api/platform/requests/supplier-tasks/'.$task->public_id.'/withdraw');
    }

    private function list(): TestResponse
    {
        $this->signInVerified($this->operatorUser->fresh());

        return $this->getJson('/api/platform/requests/supplier-tasks')->assertOk();
    }

    private function supplier(): User
    {
        return User::query()->where('telegram_chat_id', self::SUPPLIER)->sole();
    }

    private function token(): string
    {
        $data = $this->telegram->lastRenderedCallbacks('-1001')[0] ?? '';
        $this->assertStringStartsWith('sk:y:', $data);

        return substr($data, 5);
    }

    /** The token on the newest card drawn for this task. */
    private function tokenFor(Task $task): string
    {
        foreach (array_reverse($this->telegram->renderHistoryFor('-1001')) as $rendered) {
            $callbacks = $rendered->callbackData();
            if ($callbacks !== [] && hash('sha256', substr($callbacks[0], 5)) === $task->fresh()->action_token_hash) {
                return substr($callbacks[0], 5);
            }
        }
        $this->fail('no card for this task');
    }

    private function press(string $answer, ?string $token = null, string $from = self::SUPPLIER): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) $from],
            'message' => ['message_id' => 900, 'chat' => ['id' => -1001]],
            'data' => 'sk:'.$answer.':'.($token ?? $this->token()),
        ]]);
    }

    /** The newest Operator button whose data starts with `$prefix`. */
    private function button(string $prefix): string
    {
        foreach ($this->telegram->lastRenderedCallbacks(self::OPERATOR) as $data) {
            if (str_starts_with($data, $prefix)) {
                return $data;
            }
        }
        $this->fail("no {$prefix} button on the Operator's last message");
    }

    private function tap(string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) self::OPERATOR],
            'message' => ['message_id' => 555, 'chat' => ['id' => (int) self::OPERATOR]],
            'data' => $data,
        ]]);
    }

    private function say(string $chat, string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1000, 999999),
            'chat' => ['id' => (int) $chat, 'type' => 'private'],
            'from' => ['id' => (int) $chat],
            'text' => $text,
        ]]);
    }

    private function ack(): string
    {
        return (string) ($this->telegram->lastCallbackAcknowledgement()['text'] ?? '');
    }
}
