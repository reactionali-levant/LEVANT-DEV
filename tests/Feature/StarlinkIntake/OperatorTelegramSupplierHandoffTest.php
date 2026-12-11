<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «إحالة للمورد» from the Operator bot — the SAME handoff the web makes,
 * offered on the same rule and written by the same service.
 *
 * What every test here is a case of: the button is drawn exactly where
 * `SupplierHandoffEligibility` says (and so exactly where the web row offers
 * it), only to the request's own Operator; every press is re-decided by
 * `SupplierHandoffService` under the row lock, whatever the card said; a
 * card drawn for an older state hands nothing off; the «سبب آخر» words answer
 * only their own prompt; and once created the handoff is indistinguishable
 * from one made on the web.
 *
 * Fixture: the Operator on 701 (owner of every request), a colleague on 702
 * in the same Classification, an outsider on 703 elsewhere, the supplier on
 * 900, the requester on 500, the supplier group -1001 / topic 10.
 */
final class OperatorTelegramSupplierHandoffTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const OPERATOR = '701';

    private const COLLEAGUE = '702';

    private const OUTSIDER = '703';

    private const SUPPLIER = '900';

    private const SENDER = '500';

    private FakeIntakeTelegramClient $telegram;

    private Classification $company;

    private Entity $entity;

    private DistributionPlace $place;

    private User $operatorUser;

    private IntakeOperator $operator;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.rate_limit.per_minute', 1000);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);

        User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => self::SUPPLIER])->save();

        $this->company = Classification::create(['name' => 'شركة الشام السرية']);
        $this->entity = $this->company->entities()->create(['name' => 'فرع سري']);
        $this->place = $this->entity->distributionPlaces()->create(['name' => 'مستودع سري']);

        [$this->operatorUser, $this->operator] = $this->operatorOn(self::OPERATOR, $this->company);
    }

    // ---- where the button is drawn ----------------------------------------------------

    public function test_a_fault_card_offers_the_handoff(): void
    {
        $fault = $this->request(['command' => 'fault', 'payload' => ['problem' => 'الإنترنت لا يعمل']]);

        $this->assertContains("oh:m:{$fault->id}:0", $this->showCard($fault)->callbackData());
    }

    public function test_a_stopped_device_reactivation_card_offers_it_too(): void
    {
        $reactivation = $this->request(['command' => 'stopped_device_reactivation']);

        $this->assertContains("oh:m:{$reactivation->id}:0", $this->showCard($reactivation)->callbackData());
    }

    /**
     * Was: the Operator's card for a New Activation offered no handoff. Since
     * 2026-10-16 a New Activation is not Operator work, so `/طلب` gives no
     * card at all and the web's queue does not list it (it left the parity
     * provider below for that reason); a forged press is still refused.
     */
    public function test_a_new_activation_is_never_offered_and_a_forged_press_is_refused(): void
    {
        $activation = $this->request(['command' => 'new_activation', 'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910', 'approval_status' => 'approved']);

        $this->say(self::OPERATOR, '/طلب '.$activation->reference);
        $this->assertSame(app(IntakeMessageCatalog::class)->operatorNotOperatorWork(), $this->telegram->lastRendered(self::OPERATOR)?->text);
        $this->signInVerified($this->operatorUser->fresh());
        $this->assertNotContains($activation->id, array_column($this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items'), 'id'));

        $this->tap("oh:p:{$activation->id}:0");
        $this->assertSame(0, Handoff::query()->count());
        $this->assertStringContainsString('التفعيل الجديد', $this->ack());
    }

    public function test_a_request_nobody_may_act_on_yet_is_not_offered(): void
    {
        $awaiting = $this->request(['approval_status' => 'pending']);
        $done = $this->request(['status' => 'done']);

        $this->assertSame([], $this->handoffCallbacks($this->showCard($awaiting)));
        $this->assertSame([], $this->handoffCallbacks($this->showCard($done)));

        $this->tap("oh:p:{$awaiting->id}:0");
        $this->tap("oh:p:{$done->id}:0");
        $this->assertSame(0, Handoff::query()->count());
    }

    public function test_without_a_supplier_destination_nothing_is_offered(): void
    {
        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);
        $request = $this->request();

        $this->assertSame([], $this->handoffCallbacks($this->showCard($request)));
    }

    public function test_only_the_request_s_own_operator_is_offered_it_on_every_surface(): void
    {
        [, $colleague] = $this->operatorOn(self::COLLEAGUE, $this->company);
        $request = $this->request(['command' => 'fault', 'payload' => ['problem' => 'بطء']]);

        // Was: a new request went to the owner AND every Operator of the
        // Classification, the colleague with its status buttons. Since
        // 2026-10-22 a request is worked by its owner alone, so a request that
        // has one is sent to its owner only.
        app(OperatorBotService::class)->notifyNewSubmission($request);
        $this->assertContains("oh:m:{$request->id}:0", $this->telegram->lastRendered(self::OPERATOR)?->callbackData() ?? []);
        $this->assertSame([], $this->telegram->renderHistoryFor(self::COLLEAGUE), 'the colleague was sent somebody else\'s request');

        // /طلباتي is the owner's own queue.
        $this->say(self::OPERATOR, '/طلباتي');
        $this->assertContains("oh:m:{$request->id}:0", $this->telegram->lastRendered(self::OPERATOR)?->callbackData() ?? []);

        // And a forged press by the colleague is refused, with nothing written.
        $this->tap("oh:p:{$request->id}:0", self::COLLEAGUE);
        $this->assertSame(0, Handoff::query()->count());
        $this->assertStringContainsString('ليس ضمن طلباتك', $this->ack());
        $denied = AuditEvent::where('action', 'intake.supplier_handoff.denied')->sole();
        $this->assertSame('not_owner', $denied->metadata['reason'] ?? null);
        $this->assertSame('telegram', $denied->metadata['channel'] ?? null);
        $this->assertNotNull($colleague);
    }

    public function test_an_operator_outside_the_classification_gets_nothing_back(): void
    {
        $elsewhere = Classification::create(['name' => 'شركة أخرى']);
        $this->operatorOn(self::OUTSIDER, $elsewhere);
        $request = $this->request();

        foreach (['m', 'p', 'o', 'x'] as $action) {
            $this->tap("oh:{$action}:{$request->id}:0", self::OUTSIDER);
            $this->assertSame('⛔ هذا الطلب ليس ضمن تصنيفاتك.', $this->ack());
        }

        $this->assertSame(0, Handoff::query()->count());
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OUTSIDER), 'no card of another Classification is drawn into their chat');
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OUTSIDER)->first());
        $this->assertSame(4, AuditEvent::where('action', 'intake.submission.callback_denied')->count());
    }

    /**
     * The Telegram button and the web row answer from one rule, so they can
     * never disagree — checked against the web's own JSON, not the rule.
     */
    #[DataProvider('requestStates')]
    public function test_the_bot_offers_it_exactly_where_the_web_does(array $attributes): void
    {
        $request = $this->request($attributes);

        $offeredInTelegram = in_array("oh:m:{$request->id}:0", $this->showCard($request)->callbackData(), true);

        $this->signInVerified($this->operatorUser->fresh());
        $row = collect($this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items'))->firstWhere('id', $request->id);
        $this->assertNotNull($row);

        $this->assertSame((bool) $row['capabilities']['can_hand_off_to_supplier'], $offeredInTelegram);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function requestStates(): array
    {
        return [
            'fault' => [['command' => 'fault', 'payload' => ['problem' => 'بطء']]],
            'reactivation' => [['command' => 'stopped_device_reactivation']],
            'stop' => [['command' => 'device_stop']],
            'temporary stop' => [['command' => 'device_temporary_stop']],
            'password change' => [['command' => 'password_change']],
            'awaiting the supervisor' => [['command' => 'fault', 'approval_status' => 'pending']],
            'refused by the supervisor' => [['command' => 'device_stop', 'approval_status' => 'rejected']],
            'done' => [['command' => 'fault', 'status' => 'done']],
            // No New Activation: neither surface shows one to an Operator
            // (test_a_new_activation_is_never_offered_and_a_forged_press_is_refused).
        ];
    }

    // ---- «💳 عليه دفع» ----------------------------------------------------------------

    public function test_payment_due_from_telegram_is_the_web_s_handoff(): void
    {
        $request = $this->request(['command' => 'fault', 'payload' => ['problem' => 'الإنترنت لا يعمل']]);
        $card = $this->showCard($request);

        $this->tap("oh:m:{$request->id}:0", self::OPERATOR, $card->messageId);
        $menu = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertTrue($menu->isEdit());
        $this->assertSame(
            ["oh:p:{$request->id}:0", "oh:o:{$request->id}:0", "oh:x:{$request->id}:0"],
            $menu->callbackData(),
        );
        $this->assertSame(['💳 عليه دفع', '📝 سبب آخر', '↩️ رجوع'], array_map(fn (array $row): string => $row[0]['text'], $menu->keyboard));
        $this->assertSame(0, Handoff::query()->count(), 'opening the menu writes nothing');

        $this->tap("oh:p:{$request->id}:0", self::OPERATOR, $card->messageId);

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->status);
        $this->assertSame(Handoff::REASON_PAYMENT_DUE, $handoff->reason_code);
        $this->assertSame($this->operator->id, $handoff->requested_by_operator_id);
        $this->assertSame($this->operatorUser->id, $handoff->requested_by_user_id);
        $this->assertSame('📨 تمت الإحالة للمورد', $this->ack());

        // The request: untouched, and nobody's but the supplier's.
        $fresh = $request->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('fault', $fresh->command);
        $this->assertSame(0, (int) $fresh->command_revision);
        $this->assertFalse($fresh->isOperatorActionable());

        // The same supplier destination and buttons as a web handoff.
        $supplierCard = $this->telegram->lastRendered('-1001');
        $this->assertSame(10, $supplierCard->threadId);
        $this->assertSame(['✅ تم الدفع', '❌ لم يتم الدفع'], array_column($supplierCard->keyboard[0], 'text'));
        foreach (['شركة الشام السرية', 'فرع سري', 'مستودع سري'] as $name) {
            $this->assertStringNotContainsString($name, $supplierCard->text);
        }

        $created = AuditEvent::where('action', 'intake.supplier_handoff.created')->sole();
        $this->assertSame('telegram', $created->metadata['channel'] ?? null);
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'creating a handoff tells the requester nothing');

        // The card: with the supplier, and nothing on it acts but the withdrawal.
        $redrawn = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertTrue($redrawn->isEdit());
        $this->assertStringContainsString('📨 بانتظار المورد — عليه دفع', $redrawn->text);
        $this->assertSame(["oh:w:{$request->id}:0:{$handoff->id}"], $this->actionCallbacks($redrawn));
    }

    public function test_a_card_with_the_supplier_has_no_other_action_on_any_surface(): void
    {
        $request = $this->request(['command' => 'stopped_device_reactivation']);
        $handoff = $this->webHandoff($request);

        $card = $this->showCard($request);
        $this->assertStringContainsString('بانتظار المورد', $card->text);
        $this->assertSame(["oh:w:{$request->id}:0:{$handoff->id}"], $this->actionCallbacks($card));

        $this->say(self::OPERATOR, '/طلباتي');
        $this->assertSame(["oh:w:{$request->id}:0:{$handoff->id}"], $this->actionCallbacks($this->telegram->lastRendered(self::OPERATOR)));
    }

    public function test_a_second_handoff_is_refused_and_a_double_press_makes_one(): void
    {
        $request = $this->request();

        $this->tap("oh:p:{$request->id}:0");
        $this->tap("oh:p:{$request->id}:0");

        $this->assertSame(1, Handoff::query()->count());
        $this->assertStringContainsString('محال إلى المورد بالفعل', $this->ack());
        $this->assertCount(1, array_filter($this->telegram->renderHistoryFor('-1001'), fn (RenderedTelegramMessage $m): bool => ! $m->isEdit()), 'one supplier card');
        $this->assertSame('already_with_supplier', AuditEvent::where('action', 'intake.supplier_handoff.denied')->sole()->metadata['reason'] ?? null);

        // «سبب آخر» on a request already with the supplier opens no prompt.
        $this->tap("oh:o:{$request->id}:0");
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
    }

    // ---- «📝 سبب آخر» ----------------------------------------------------------------

    public function test_another_reason_asks_for_the_words_and_the_typed_line_hands_it_off(): void
    {
        $request = $this->request(['command' => 'fault', 'payload' => ['problem' => 'بطء']]);
        $card = $this->showCard($request);

        $this->tap("oh:o:{$request->id}:0", self::OPERATOR, $card->messageId);

        $this->assertSame(0, Handoff::query()->count(), 'nothing is written before the words arrive');
        $this->assertStringContainsString('اكتب سبب إحالة الطلب REQT0001', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $conversation = IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole();
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, $conversation->command);
        $this->assertSame(OperatorSupplierHandoffFlow::STEP_REASON, $conversation->step);

        $this->say(self::OPERATOR, 'الجهاز محظور لدى المزود');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::REASON_OTHER, $handoff->reason_code);
        $this->assertSame('الجهاز محظور لدى المزود', $handoff->reason_text);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());

        $supplierCard = $this->telegram->lastRendered('-1001');
        $this->assertStringContainsString('سبب آخر: الجهاز محظور لدى المزود', $supplierCard->text);
        $this->assertSame(['✅ تم الحل', '❌ لم يتم الحل'], array_column($supplierCard->keyboard[0], 'text'));

        $this->assertTrue($this->telegram->renderHistoryFor(self::OPERATOR)[count($this->telegram->renderHistoryFor(self::OPERATOR)) - 2]->isEdit(), 'the origin card is redrawn');
        $this->assertStringContainsString('أُحيل الطلب REQT0001 إلى المورد', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER));
    }

    public function test_cancelling_the_words_writes_nothing(): void
    {
        foreach (['/إلغاء', '/cancel'] as $cancel) {
            $request = $this->request();
            $this->tap("oh:o:{$request->id}:0");

            $this->say(self::OPERATOR, $cancel);

            $this->assertSame(0, Handoff::query()->count());
            $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
            $this->assertSame('أُلغيت الإحالة للمورد قبل إرسالها. لم يتغيّر شيء في الطلب.', $this->telegram->lastRenderedText(self::OPERATOR));
            $request->forceDelete();
        }

        // The next line is nobody's reason.
        $this->say(self::OPERATOR, 'عليه دفع متأخر');
        $this->assertSame(0, Handoff::query()->count());
    }

    public function test_words_too_long_are_asked_for_again(): void
    {
        $request = $this->request();
        $this->tap("oh:o:{$request->id}:0");

        $this->say(self::OPERATOR, str_repeat('س', SupplierHandoffService::REASON_TEXT_MAX + 1));

        $this->assertSame(0, Handoff::query()->count());
        $this->assertNotNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'the question stays open');
        $this->assertStringContainsString('حتى 500 حرف', (string) $this->telegram->lastRenderedText(self::OPERATOR));

        $this->say(self::OPERATOR, str_repeat('س', SupplierHandoffService::REASON_TEXT_MAX));
        $this->assertSame(1, Handoff::query()->count());
    }

    public function test_paying_while_the_words_are_asked_ends_the_question(): void
    {
        $request = $this->request();
        $this->tap("oh:o:{$request->id}:0");
        $this->tap("oh:p:{$request->id}:0");

        $this->assertSame(Handoff::REASON_PAYMENT_DUE, Handoff::query()->sole()->reason_code);
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
    }

    // ---- stale cards ------------------------------------------------------------------

    public function test_a_card_drawn_before_a_conversion_hands_nothing_off(): void
    {
        $request = $this->request();
        $card = $this->showCard($request);
        $request->forceFill(['command' => 'stopped_device_reactivation', 'command_revision' => 1])->save();

        foreach (['m', 'p', 'o'] as $action) {
            $this->tap("oh:{$action}:{$request->id}:0", self::OPERATOR, $card->messageId);
            $this->assertStringContainsString('تغيّر هذا الطلب بعد إرسال هذه البطاقة', $this->ack());
        }

        $this->assertSame(0, Handoff::query()->count());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());
        $redrawn = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertTrue($redrawn->isEdit(), 'the stale card is redrawn as the request now is');
        $this->assertContains("oh:m:{$request->id}:1", $redrawn->callbackData());
    }

    public function test_words_typed_after_the_request_moved_on_hand_nothing_off(): void
    {
        $request = $this->request();
        $this->tap("oh:o:{$request->id}:0");
        $request->forceFill(['command_revision' => 1])->save();

        $this->say(self::OPERATOR, 'سبب قديم');

        $this->assertSame(0, Handoff::query()->count());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first(), 'the question ends with the request it asked about');
        $this->assertStringContainsString('تغيّر هذا الطلب', (string) $this->telegram->lastRenderedText(self::OPERATOR));
    }

    public function test_a_card_drawn_before_completion_or_a_supervisor_hold_hands_nothing_off(): void
    {
        $done = $this->request();
        $done->forceFill(['status' => 'done'])->save();
        $held = $this->request();
        $held->forceFill(['approval_status' => 'pending'])->save();

        $this->tap("oh:p:{$done->id}:0");
        $this->assertStringContainsString('تمت معالجة هذا الطلب مسبقاً', $this->ack());
        $this->tap("oh:p:{$held->id}:0");
        $this->assertStringContainsString('بانتظار قرار المشرف', $this->ack());

        $this->assertSame(0, Handoff::query()->count());
    }

    public function test_a_malformed_button_does_nothing(): void
    {
        $request = $this->request();

        foreach (["oh:p:{$request->id}", "oh:p:{$request->id}:0:9", "oh:w:{$request->id}:0", "oh:zz:{$request->id}:0", "oh:p:{$request->id}:-1"] as $data) {
            $this->tap($data);
        }

        $this->assertSame(0, Handoff::query()->count());
    }

    // ---- withdrawal ---------------------------------------------------------------------

    public function test_the_owning_operator_withdraws_it_from_telegram(): void
    {
        $request = $this->request(['command' => 'fault', 'payload' => ['problem' => 'بطء']]);
        $card = $this->showCard($request);
        $this->tap("oh:p:{$request->id}:0", self::OPERATOR, $card->messageId);
        $handoff = Handoff::query()->sole();
        $supplierToken = substr($this->telegram->lastRenderedCallbacks('-1001')[0], 5);

        // Asked once more; nothing changes yet.
        $this->tap("oh:w:{$request->id}:0:{$handoff->id}", self::OPERATOR, $card->messageId);
        $this->assertSame(
            ["oh:wy:{$request->id}:0:{$handoff->id}", "oh:x:{$request->id}:0"],
            $this->telegram->lastRendered(self::OPERATOR)->callbackData(),
        );
        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->fresh()->status);

        $this->tap("oh:wy:{$request->id}:0:{$handoff->id}", self::OPERATOR, $card->messageId);

        $withdrawn = $handoff->fresh();
        $this->assertSame(Handoff::STATUS_CANCELLED, $withdrawn->status);
        $this->assertSame($this->operatorUser->id, $withdrawn->decided_by_user_id);
        $this->assertSame('telegram', AuditEvent::where('action', 'intake.supplier_handoff.withdrawn')->sole()->metadata['channel'] ?? null);
        $this->assertSame('🚫 أُلغيت الإحالة للمورد، والطلب متاح لك من جديد.', $this->ack());

        // The Operator's card has its ordinary actions back.
        $redrawn = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertStringNotContainsString('بانتظار المورد', $redrawn->text);
        $this->assertContains("st:done:{$request->id}:0", $redrawn->callbackData());
        $this->assertContains("oh:m:{$request->id}:0", $redrawn->callbackData());
        $this->assertTrue($request->fresh()->isOperatorActionable());

        // The supplier's card says so, and its old buttons act on nothing.
        $this->assertStringContainsString('تم إلغاء هذه الإحالة من LEVANT', (string) $this->telegram->lastRenderedText('-1001'));
        $this->tap('sh:y:'.$supplierToken, self::SUPPLIER);
        $this->assertSame('تعذر تنفيذ الإجراء أو انتهت صلاحيته.', $this->ack());
        $this->assertSame(Handoff::STATUS_CANCELLED, $handoff->fresh()->status);

        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'a withdrawal tells the requester nothing');
    }

    public function test_a_withdraw_button_only_ever_ends_its_own_handoff(): void
    {
        $request = $this->request();
        $this->tap("oh:p:{$request->id}:0");
        $first = Handoff::query()->sole();
        $this->tap("oh:wy:{$request->id}:0:{$first->id}");
        $this->tap("oh:p:{$request->id}:0");
        $second = Handoff::query()->whereKeyNot($first->id)->sole();

        $this->tap("oh:wy:{$request->id}:0:{$first->id}");
        $this->assertStringContainsString('انتهت هذه الإحالة مسبقاً', $this->ack());
        $this->tap("oh:w:{$request->id}:0:{$first->id}");
        $this->assertStringContainsString('انتهت هذه الإحالة مسبقاً', $this->ack());

        $this->assertSame(Handoff::STATUS_ACTIVE, $second->fresh()->status);
    }

    public function test_only_the_owning_operator_may_withdraw(): void
    {
        $this->operatorOn(self::COLLEAGUE, $this->company);
        $request = $this->request();
        $handoff = $this->webHandoff($request);

        // The colleague is not offered it: asking for it is answered that
        // another Operator holds it, with no card and no button…
        $this->say(self::COLLEAGUE, '/طلب '.$request->reference);
        $reply = $this->telegram->lastRendered(self::COLLEAGUE);
        $this->assertSame(app(IntakeMessageCatalog::class)->claimTakenByAnother(), $reply?->text);
        $this->assertSame([], $reply->callbackData());

        // …and a forged press is refused, both steps.
        $this->tap("oh:w:{$request->id}:0:{$handoff->id}", self::COLLEAGUE);
        $this->tap("oh:wy:{$request->id}:0:{$handoff->id}", self::COLLEAGUE);

        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->fresh()->status);
        $this->assertSame('not_owner', AuditEvent::where('action', 'intake.supplier_handoff.withdraw_denied')->sole()->metadata['reason'] ?? null);
    }

    /**
     * A «✅» on a Telegram handoff finishes the request exactly as on a web
     * one. This asserted the old rule — the request back with the Operator
     * and «تمت تسوية الدفع» sent to the requester — until the owner ruled
     * (2026-10-04) that the positive answer IS the completion and that a
     * requester never hears about a payment or the supplier.
     */
    public function test_a_telegram_handoff_is_answered_exactly_as_a_web_one(): void
    {
        $paid = $this->request();
        StarlinkAccount::createWithNumber(['account_number' => $paid->identifier_value, 'service_status' => 'فعال']);
        $this->tap("oh:p:{$paid->id}:0");
        $token = substr($this->telegram->lastRenderedCallbacks('-1001')[0], 5);
        $operatorMessages = count($this->telegram->renderedTexts(self::OPERATOR));

        $this->tap('sh:y:'.$token, self::SUPPLIER);

        $this->assertSame(Handoff::STATUS_RESOLVED, Handoff::query()->sole()->status);
        $this->assertSame('done', $paid->fresh()->status, 'the «✅» finished it');
        $this->assertCount($operatorMessages, $this->telegram->renderedTexts(self::OPERATOR), 'nothing is left for the Operator');
        $requester = implode("\n", $this->telegram->renderedTexts(self::SENDER));
        $this->assertStringContainsString('رقم الطلب: '.$paid->reference, $requester, 'the request\'s ordinary completion');
        $this->assertStringNotContainsString('تمت تسوية الدفع', $requester);
        $this->assertStringNotContainsString('المورد', $requester);
    }

    public function test_a_telegram_handoff_answered_no_is_the_operator_s_again_with_its_actions(): void
    {
        $unpaid = $this->request();
        $this->tap("oh:p:{$unpaid->id}:0");
        $token = substr($this->telegram->lastRenderedCallbacks('-1001')[0], 5);

        $this->tap('sh:n:'.$token, self::SUPPLIER);
        $this->say(self::SUPPLIER, 'لا يوجد رصيد كافٍ');

        $this->assertSame(Handoff::STATUS_UNRESOLVED, Handoff::query()->sole()->status);
        $this->assertSame('pending', $unpaid->fresh()->status);
        $this->assertTrue($unpaid->fresh()->isOperatorActionable());
        $notice = $this->telegram->lastRendered(self::OPERATOR);
        $this->assertStringContainsString('رد المورد على الإحالة', $notice->text);
        $this->assertStringContainsString('لا يوجد رصيد كافٍ', $notice->text, 'with the supplier\'s note');
        $this->assertContains("oh:m:{$unpaid->id}:0", $notice->callbackData(), 'the request is the Operator\'s again, handoff included');
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'the requester hears nothing');
    }

    public function test_a_reason_carrying_a_card_number_is_asked_again(): void
    {
        $request = $this->request();
        $this->tap("oh:o:{$request->id}:0");

        $this->say(self::OPERATOR, 'البطاقة 4111-1111-1111-1111');

        $this->assertSame(0, Handoff::query()->count());
        $this->assertStringContainsString('لا تُرسل أرقام البطاقات', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command, 'the question stays open');

        $this->say(self::OPERATOR, 'البطاقة مرفوضة');
        $this->assertSame('البطاقة مرفوضة', Handoff::query()->sole()->reason_text);
    }

    // ---- one typed line, one question ---------------------------------------------------

    public function test_the_words_prompt_does_not_open_over_an_ordinary_note(): void
    {
        $noted = $this->request();
        $handed = $this->request();
        $this->say(self::OPERATOR, '/ملاحظة '.$noted->reference);

        $this->tap("oh:o:{$handed->id}:0");

        $this->assertStringContainsString('لديك إدخال مفتوح', $this->ack());
        $this->assertSame('operator_note', IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);

        // The line reaches the note it was typed for, and nothing is handed off.
        $this->say(self::OPERATOR, 'تم التواصل مع العميل');
        $this->assertSame('تم التواصل مع العميل', $noted->fresh()->note);
        $this->assertSame(0, Handoff::query()->count());

        // The control: with the note written, the prompt opens.
        $this->tap("oh:o:{$handed->id}:0");
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);
    }

    public function test_the_words_prompt_does_not_open_over_a_conversion_reason(): void
    {
        $converting = $this->request(['command' => 'fault', 'payload' => ['problem' => 'بطء']]);
        $handed = $this->request();
        $this->tap("cv:{$converting->id}:0");
        $this->tap("cvt:{$converting->id}:0:r");
        $this->assertSame('operator_conversion', IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);

        $this->tap("oh:o:{$handed->id}:0");

        $this->assertStringContainsString('لديك إدخال مفتوح', $this->ack());
        $this->assertSame('operator_conversion', IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);
        $this->assertSame(0, Handoff::query()->count());
    }

    public function test_the_words_prompt_does_not_open_over_a_completion_card_question(): void
    {
        $finishing = $this->request();
        $handed = $this->request();
        $this->tap("st:done:{$finishing->id}:0");
        $this->tap("cf:cust:{$finishing->id}");
        $completion = IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command;
        $this->assertSame(CompletionCardService::COMMAND, $completion, 'fixture: the completion card asked its question');

        $this->tap("oh:o:{$handed->id}:0");

        $this->assertStringContainsString('لديك إدخال مفتوح', $this->ack());
        $this->assertSame($completion, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);

        // And a request with an outcome staged is not handed off either.
        $this->tap("oh:p:{$finishing->id}:0");
        $this->assertStringContainsString('تم اختيار إجراء لهذا الطلب مسبقاً', $this->ack());
        $this->assertSame(0, Handoff::query()->count());
    }

    public function test_the_words_prompt_does_not_open_beside_a_supplier_note_in_the_same_chat(): void
    {
        $noteHolder = $this->request();
        $handed = $this->request();
        $noteHandoff = $this->webHandoff($noteHolder);
        $noteHandoff->forceFill([
            'note_prompt_chat_id' => self::OPERATOR, 'note_prompt_open' => 1,
            'note_prompt_state' => Handoff::PROMPT_AWAITING, 'note_prompt_expires_at' => now()->addMinutes(10),
        ])->save();

        $this->tap("oh:o:{$handed->id}:0");

        $this->assertStringContainsString('أكمل ملاحظتك المفتوحة على إحالة للمورد', $this->ack());
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR)->first());

        // The control: an abandoned note holds nothing back.
        $this->travel(11)->minutes();
        $this->tap("oh:o:{$handed->id}:0");
        $this->assertSame(OperatorSupplierHandoffFlow::COMMAND, IntakeConversation::query()->where('telegram_id', self::OPERATOR)->sole()->command);
        $this->assertNull($noteHandoff->fresh()->note_prompt_open);
    }

    public function test_a_later_question_replaces_the_words_prompt_and_the_line_answers_only_it(): void
    {
        $handed = $this->request();
        $noted = $this->request();
        $this->tap("oh:o:{$handed->id}:0");
        $this->say(self::OPERATOR, '/ملاحظة '.$noted->reference);

        $this->say(self::OPERATOR, 'ملاحظة للعميل');

        $this->assertSame(0, Handoff::query()->count());
        $this->assertSame('ملاحظة للعميل', $noted->fresh()->note);
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** @return array{User,IntakeOperator} */
    private function operatorOn(string $chat, Classification $classification): array
    {
        $user = User::factory()->create(['name' => 'مشغّل '.$chat, 'telegram_chat_id' => $chat]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$classification->id]);

        return [$user, $operator->fresh()];
    }

    /** @param array<string,mixed> $attributes */
    private function request(array $attributes = []): IntakeSubmission
    {
        $this->sequence++;

        $submission = IntakeSubmission::create(array_merge([
            'reference' => sprintf('REQT%04d', $this->sequence), 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => (string) (270 + $this->sequence),
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id, 'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id,
            'entity' => $this->entity->name, 'distribution_place' => $this->place->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $this->operator->id,
        ], $attributes));
        $submission->forceFill(['confirmation_telegram_message_id' => 77])->save();

        return $submission->fresh();
    }

    private function webHandoff(IntakeSubmission $request): Handoff
    {
        return app(SupplierHandoffService::class)->create($this->operatorUser, $this->operator, $request->id, Handoff::REASON_PAYMENT_DUE, null, 0);
    }

    /** `/طلب <ref>`: the card as the Operator's chat draws it. */
    private function showCard(IntakeSubmission $request, string $chat = self::OPERATOR): RenderedTelegramMessage
    {
        $this->say($chat, '/طلب '.$request->reference);
        $card = $this->telegram->lastRendered($chat);
        $this->assertNotNull($card);
        $this->assertStringContainsString($request->reference, $card->text);

        return $card;
    }

    /** @return list<string> */
    private function handoffCallbacks(?RenderedTelegramMessage $card): array
    {
        return array_values(array_filter($card?->callbackData() ?? [], fn (string $data): bool => str_starts_with($data, 'oh:')));
    }

    /**
     * The buttons that ACT — everything but the copy buttons.
     *
     * @return list<string>
     */
    private function actionCallbacks(?RenderedTelegramMessage $card): array
    {
        return array_values(array_filter(
            $card?->callbackData() ?? [],
            fn (string $data): bool => preg_match('/^(st|cv|oh|cf):/', $data) === 1,
        ));
    }

    private function tap(string $data, string $from = self::OPERATOR, ?int $messageId = 555): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) $from],
            'message' => ['message_id' => $messageId ?? 555, 'chat' => ['id' => (int) $from]],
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
