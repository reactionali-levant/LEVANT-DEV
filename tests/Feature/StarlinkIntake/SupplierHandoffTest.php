<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoffDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffDeliveryService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffTelegramHandler;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * «إحالة للمورد» — an Operator hands an existing request to the supplier for
 * one question, and the supplier answers it.
 *
 * The rules every test here is a case of: the request stays pending with its
 * command and approval untouched while the supplier holds it, and nobody else
 * may act on it; «✅» FINISHES the request through the completion boundary
 * (owner, 2026-10-04) — the requester hears only its ordinary completion and
 * the Operator nothing, unless the completion refused and the request is back
 * with them; «❌» needs the supplier's words, returns it to the Operator and
 * tells the requester nothing; one active handoff per request; a button only
 * ever decides the handoff it was drawn for, once. A requester never reads a
 * word about a payment or the supplier (`REQUESTER_NEVER_READS`).
 *
 * Fixture: the supplier (a Billing processor) on chat 900, a second supplier
 * on 901, the Operator on 701, the requester on 500 with a confirmation
 * anchor, the supplier group -1001 / topic 10, and account 271 (active) that
 * the device_stop request names.
 */
final class SupplierHandoffTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const SUPPLIER = '900';

    private const OTHER_SUPPLIER = '901';

    private const OPERATOR = '701';

    private const SENDER = '500';

    /**
     * The supplier/payment workflow, in every word a requester must never
     * read (owner, 2026-10-04). `الدفع` and `المورد` cover most of the list on
     * their own; the rest are named so a rewording cannot slip past.
     */
    public const REQUESTER_NEVER_READS = [
        'عليه دفع', 'جاري الدفع', 'بانتظار الدفع', 'بانتظار المورد', 'تمت تسوية الدفع',
        'تم الدفع', 'لم يتم الدفع', 'المورد', 'تحويل للمورد', 'إحالة', 'إضافة بطاقة',
        'بطاقة دفع', 'الدفع', 'دفعة', 'تسوية',
    ];

    private FakeIntakeTelegramClient $telegram;

    private Classification $company;

    private Entity $entity;

    private DistributionPlace $place;

    private User $operatorUser;

    private IntakeOperator $operator;

    private IntakeSubmission $request;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->entity = $this->company->entities()->create(['name' => 'فرع سري']);
        $this->place = $this->entity->distributionPlaces()->create(['name' => 'مستودع سري']);

        $this->operatorUser = User::factory()->create(['name' => 'المشغّل', 'telegram_chat_id' => self::OPERATOR]);
        $this->operator = IntakeOperator::create(['user_id' => $this->operatorUser->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$this->company->id]);

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271', 'service_status' => 'فعال']);
        $this->request = $this->request();
    }

    // ---- creating a handoff -----------------------------------------------------------

    public function test_the_operator_hands_a_request_to_the_supplier_and_nothing_else_moves(): void
    {
        $this->handOff()->assertCreated()
            ->assertJsonPath('request.stage', 'awaiting_supplier')
            ->assertJsonPath('request.display_status', 'بانتظار المورد')
            ->assertJsonPath('request.capabilities.can_set_status', false)
            ->assertJsonPath('request.capabilities.can_hand_off_to_supplier', false)
            ->assertJsonPath('request.supplier_handoffs.0.status', 'active')
            ->assertJsonPath('request.supplier_handoffs.0.supplier_delivery', 'sent');

        $fresh = $this->request->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('device_stop', $fresh->command, 'a handoff is not a conversion');
        $this->assertSame(0, (int) $fresh->command_revision);
        $this->assertSame('not_required', $fresh->approval_status);
        $this->assertFalse($fresh->isOperatorActionable());

        $card = $this->telegram->lastRendered('-1001');
        $this->assertNotNull($card);
        $this->assertStringContainsString('REQH0001', $card->text);
        $this->assertStringContainsString('عليه دفع', $card->text);
        $this->assertStringContainsString('ahmadsyria271@shamstar.site', $card->text);
        $this->assertSame(['sh:y', 'sh:n'], array_map(fn (string $data): string => substr($data, 0, 4), $this->telegram->lastRenderedCallbacks('-1001')));
        $this->assertSame(['✅ تم الدفع', '❌ لم يتم الدفع'], array_column($this->telegram->lastRenderedKeyboard('-1001')[0], 'text'));
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_handoff.created')->count());
    }

    public function test_the_supplier_card_carries_no_hierarchy(): void
    {
        $this->handOff();

        $card = (string) $this->telegram->lastRenderedText('-1001');
        foreach (['شركة الشام السرية', 'فرع سري', 'مستودع سري'] as $name) {
            $this->assertStringNotContainsString($name, $card, "{$name} reached the supplier");
        }
    }

    public function test_another_reason_needs_words_and_asks_its_own_question(): void
    {
        $this->handOff(['reason' => 'other', 'reason_text' => '  '])->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->assertSame(0, Handoff::count());

        $this->handOff(['reason' => 'other', 'reason_text' => 'الجهاز لا يظهر في الحساب'])->assertCreated();

        $this->assertStringContainsString('سبب آخر: الجهاز لا يظهر في الحساب', (string) $this->telegram->lastRenderedText('-1001'));
        $this->assertSame(['✅ تم الحل', '❌ لم يتم الحل'], array_column($this->telegram->lastRenderedKeyboard('-1001')[0], 'text'));
    }

    public function test_only_the_request_s_own_operator_may_hand_it_off(): void
    {
        $stranger = User::factory()->create(['telegram_chat_id' => '702']);
        $other = IntakeOperator::create(['user_id' => $stranger->id, 'telegram_id' => '702', 'is_active' => true]);
        $other->assignedClassifications()->sync([$this->company->id]);

        $this->handOff([], $stranger)->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->handOff([], User::factory()->create())->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertSame(0, Handoff::count());
        // The control: the owner may.
        $this->handOff()->assertCreated();
    }

    public function test_a_request_nobody_may_act_on_cannot_be_handed_off(): void
    {
        $this->handOff(['revision' => 3])->assertStatus(409)->assertJsonPath('code', 'stale_action');

        $this->request->forceFill(['approval_status' => IntakeSubmission::APPROVAL_PENDING])->save();
        $this->handOff()->assertStatus(409)->assertJsonPath('code', 'state_conflict');

        $this->request->forceFill(['approval_status' => 'not_required', 'status' => 'done'])->save();
        $this->handOff()->assertStatus(409)->assertJsonPath('code', 'state_conflict');

        $activation = $this->request(['reference' => 'REQH0002', 'command' => 'new_activation', 'identifier_type' => 'serial', 'identifier_value' => '4PBA05918910']);
        $this->handOff(['submission' => $activation->id])->assertStatus(409)->assertJsonPath('code', 'state_conflict');

        $this->assertSame(0, Handoff::count());
        $this->assertSame(['stale', 'awaiting_approval', 'not_pending', 'not_handoffable'], AuditEvent::where('action', 'intake.supplier_handoff.denied')->orderBy('id')->get()->pluck('metadata.reason')->all());
    }

    public function test_no_supplier_destination_is_refused_rather_than_stranding_the_request(): void
    {
        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);

        $this->handOff()->assertStatus(409)->assertJsonPath('code', 'supplier_destination_missing');
        $this->assertTrue($this->request->fresh()->isOperatorActionable());
    }

    // ---- one active handoff -------------------------------------------------------------

    public function test_one_active_handoff_per_request(): void
    {
        $this->handOff()->assertCreated();
        $this->handOff()->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(1, Handoff::count());
        // Refused as what it is, not as a request awaiting its Supervisor.
        $this->assertSame('already_with_supplier', AuditEvent::where('action', 'intake.supplier_handoff.denied')->sole()->metadata['reason']);

        // The schema, not only the service: a second active row cannot exist.
        $this->expectException(UniqueConstraintViolationException::class);
        (new Handoff)->forceFill([
            'submission_id' => $this->request->id, 'command_revision' => 0, 'reason_code' => 'payment_due',
            'status' => 'active', 'active_slot' => 1, 'action_token_hash' => hash('sha256', 'x'),
        ])->save();
    }

    // ---- while the supplier holds it -------------------------------------------------------

    public function test_the_operator_cannot_finish_or_convert_while_the_supplier_holds_it(): void
    {
        $this->handOff()->assertCreated();

        $this->signInVerified($this->operatorUser);
        $this->postJson("/api/platform/requests/{$this->request->id}/assigned", ['status' => 'done'])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->postJson("/api/platform/requests/{$this->request->id}/assigned", ['status' => 'not_done'])
            ->assertStatus(409);

        $this->assertFalse(app(CompletionCardService::class)->open($this->operator->fresh(), self::OPERATOR, $this->request->fresh(), 'done', 999, 0));
        $this->assertStringContainsString('محال إلى المورد', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame('pending', $this->request->fresh()->status);
    }

    public function test_the_requester_s_own_view_reads_in_progress(): void
    {
        $sender = User::factory()->create(['telegram_chat_id' => self::SENDER]);
        $sender->forceFill(['role' => User::ROLE_SENDER])->save();
        $this->request->forceFill(['created_by_user_id' => $sender->id])->save();
        $this->handOff()->assertCreated();

        $this->signInVerified($sender->fresh());
        $row = $this->getJson('/api/platform/requests?view=sender')->assertOk()->json('items.0');

        $this->assertNotNull($row);
        $this->assertSame('in_progress', $row['stage']);
        $this->assertStringNotContainsString('المورد', json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    /**
     * A Classification Supervisor is the customer's side of the business — and
     * files requests themselves — so their Request Center row reads «قيد
     * المعالجة» while the supplier holds a request, exactly as the Sender's
     * does. It used to read «بانتظار المورد».
     */
    public function test_the_supervisor_s_view_reads_in_progress_too(): void
    {
        $supervisorUser = User::factory()->create(['telegram_chat_id' => '600']);
        $supervisorUser->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $supervisorUser->id, 'classification_id' => $this->company->id, 'granted_at' => now()])->save();
        $supervisor = IntakePartySupervisor::create(['classification_id' => $this->company->id, 'name' => 'المشرف', 'telegram_id' => '600', 'is_active' => true]);
        $supervisor->forceFill(['user_id' => $supervisorUser->id])->save();
        $this->handOff()->assertCreated();

        $this->signInVerified($supervisorUser->fresh());
        $row = $this->getJson('/api/platform/requests?view=supervisor&status=not_required')->assertOk()->json('items.0');

        $this->assertNotNull($row, 'the request is in the Supervisor\'s view');
        $this->assertSame('in_progress', $row['stage']);
        $this->assertSame('قيد المعالجة', $row['display_status']);
        $this->assertArrayNotHasKey('supplier_handoffs', $row);
        $encoded = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (self::REQUESTER_NEVER_READS as $word) {
            $this->assertStringNotContainsString($word, $encoded, "the Supervisor read «{$word}»");
        }
        // The control: the Operator's own row still says where it is.
        $this->signInVerified($this->operatorUser->fresh());
        $this->assertSame('awaiting_supplier', $this->getJson('/api/platform/requests?view=operator')->assertOk()->json('items.0.stage'));
    }

    // ---- «✅» -----------------------------------------------------------------------------

    /**
     * The supplier's «✅» used to hand the request back to the Operator for a
     * second completion step and send the requester «تمت تسوية الدفع، وطلبك ما
     * زال قيد المتابعة». It now IS the completion, through the Operator's own
     * boundary, with the supplier as the actor.
     */
    /** @return array<string,array{bool}> */
    public static function requesterRelays(): array
    {
        return ['their relay is this Classification\'s' => [true], 'their relay is another Classification\'s' => [false]];
    }

    /**
     * The supplier's «✅» completion is copied into the requester's support
     * relay only when the request belongs to that relay's Classification
     * (owner, 2026-10-18; `RequestNoticeRelay`). It is delivered to the
     * requester either way, and the delivery's own state does not depend on it.
     */
    #[DataProvider('requesterRelays')]
    public function test_the_requesters_completion_reaches_only_their_own_classifications_relay(bool $home): void
    {
        $relayHome = $home ? $this->company : Classification::create(['name' => 'تصنيف المرسل']);
        /*
         * The requester's relay is the relay group of an Operator serving their
         * Classification (restored 2026-10-22, `intake_operators.relay_*`).
         * Between 2026-10-16 and then it was the Classification's Intake Group,
         * and this fixture followed it; it is back on the Operator.
         */
        $relayOperator = $this->operator;
        if (! $home) {
            $user = User::factory()->create(['telegram_chat_id' => '702']);
            $relayOperator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '702', 'is_active' => true]);
            $relayOperator->assignedClassifications()->sync([$relayHome->id]);
        }
        $relayOperator->forceFill(['relay_chat_id' => '-100555', 'relay_enabled' => true])->save();
        (new IntakeSender)->forceFill(['telegram_id' => self::SENDER, 'label' => 'المرسل', 'classification_id' => $relayHome->id, 'is_active' => true])->save();
        IntakeRelayThread::create(['telegram_chat_id' => '-100555', 'telegram_user_id' => self::SENDER, 'topic_id' => 31, 'classification_id' => $relayHome->id]);

        $this->handOff()->assertCreated();
        $this->press('y');

        $completion = app(CompletionCardCopy::class)->customerCompleted($this->request->fresh(), 'done');
        $this->assertSame($completion, $this->telegram->lastRenderedText(self::SENDER), 'told either way');
        $this->assertSame(ActivationDeliveryStatus::Sent->value, Delivery::query()->where('recipient', 'requester')->sole()->status);
        $this->assertSame($home ? [$completion] : [], $this->telegram->renderedTexts('-100555'), 'only the relay topic is ever written to this group here');
        // The copy is the relay rule's, never the send's own mirror into every thread on record.
        $this->assertFalse($this->telegram->lastRendered(self::SENDER)->mirrorToRelay);
    }

    public function test_a_yes_finishes_the_request_and_the_requester_hears_only_its_completion(): void
    {
        $this->handOff()->assertCreated();
        $operatorMessages = count($this->telegram->renderedTexts(self::OPERATOR));

        $this->press('y');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_RESOLVED, $handoff->status);
        $this->assertSame(Handoff::COMPLETION_REQUEST_COMPLETED, $handoff->completion_outcome);
        $this->assertNull($handoff->active_slot);
        $fresh = $this->request->fresh();
        $this->assertSame('done', $fresh->status, 'the answer IS the completion');
        $this->assertSame('device_stop', $fresh->command);
        $this->assertNotNull($fresh->status_updated_at);
        $this->assertSame($this->supplier()->id, (int) $fresh->status_updated_by_user_id, 'finished by the supplier, never in an Operator\'s name');
        $this->assertSame('إيقاف مؤقت', $this->account->fresh()->service_status, 'the lifecycle effect landed');
        $task = ActivationDataEntryTask::query()->where('submission_id', $fresh->id)->sole();
        $this->assertSame('device_stop', $task->operation, 'Data Entry owes the workbook this stop');

        // Nobody else: the Operator has nothing left to do.
        $this->assertCount($operatorMessages, $this->telegram->renderedTexts(self::OPERATOR), 'no Operator notice and no card');
        $this->assertSame(0, Delivery::query()->where('recipient', 'operator')->count());

        $requester = $this->telegram->lastRendered(self::SENDER);
        $this->assertNotNull($requester, 'the requester is told their request finished');
        $this->assertSame(77, $requester->replyToMessageId, 'threaded onto their confirmation');
        $this->assertSame(app(CompletionCardCopy::class)->customerCompleted($fresh, 'done'), $requester->text, 'the ordinary completion, word for word');
        $this->assertCount(1, $this->telegram->renderedTexts(self::SENDER));
        $this->assertNeverReadByTheRequester();

        // The card's buttons are gone and it says what was answered.
        $edit = $this->telegram->lastRendered('-1001');
        $this->assertTrue($edit?->isEdit());
        $this->assertNull($edit->keyboard);
        $this->assertStringContainsString('النتيجة: ✅ تم الدفع', $edit->text);

        $resolved = AuditEvent::where('action', 'intake.supplier_handoff.resolved')->sole();
        $this->assertSame(Handoff::COMPLETION_REQUEST_COMPLETED, $resolved->metadata['completion_outcome']);
        $completed = AuditEvent::where('action', 'intake.request.completed')->sole();
        $this->assertSame($this->supplier()->id, (int) $completed->actor_user_id, 'attributed to the supplier who answered');
        $this->assertSame('supplier_handoff', $completed->metadata['channel']);
        $this->assertSame($handoff->id, $completed->metadata['handoff_id']);
    }

    public function test_a_yes_to_another_question_finishes_a_fault_with_no_account_effect(): void
    {
        $fault = $this->request(['reference' => 'REQH0005', 'command' => 'fault', 'payload' => ['problem' => 'لا يعمل']]);
        $this->handOff(['submission' => $fault->id, 'reason' => 'other', 'reason_text' => 'الجهاز لا يظهر في الحساب'])->assertCreated();

        $this->press('y');

        $this->assertSame('done', $fault->fresh()->status);
        $this->assertSame(Handoff::COMPLETION_REQUEST_COMPLETED, Handoff::query()->sole()->completion_outcome);
        $this->assertSame('فعال', $this->account->fresh()->service_status, 'a fault writes nothing to the account');
        $this->assertSame(0, ActivationDataEntryTask::query()->count(), 'and owes Data Entry nothing');
        $this->assertSame(app(CompletionCardCopy::class)->customerCompleted($fault->fresh(), 'done'), $this->telegram->lastRenderedText(self::SENDER));
        $this->assertNeverReadByTheRequester();
    }

    /**
     * The completion refuses exactly as an Operator's «تم» would — here no
     * account carries the number — and writes nothing. The answer is still
     * recorded, and the request is back with its Operator, who is told why.
     */
    public function test_a_yes_that_cannot_finish_the_request_hands_it_back_and_says_why(): void
    {
        $orphan = $this->request(['reference' => 'REQH0006', 'identifier_value' => '999']);
        $this->handOff(['submission' => $orphan->id])->assertCreated();

        $this->press('y');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_RESOLVED, $handoff->status);
        $this->assertSame(Handoff::COMPLETION_ACCOUNT_NOT_MATCHED, $handoff->completion_outcome);
        $fresh = $orphan->fresh();
        $this->assertSame('pending', $fresh->status, 'nothing was completed');
        $this->assertNull($fresh->status_updated_by_user_id);
        $this->assertTrue($fresh->isOperatorActionable(), 'the Operator\'s again');
        $this->assertSame(0, ActivationDataEntryTask::query()->count());

        $notice = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('لا يوجد حساب بهذا الرقم', $notice);
        $this->assertStringContainsString('عاد إليك لإنهائه', $notice);
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'the requester hears nothing');
        $this->assertSame('✅ تم تسجيل الرد، وأُعيد الطلب إلى الفريق لإنهائه.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $this->assertSame('account_not_matched', AuditEvent::where('action', 'intake.request.completion_refused')->sole()->metadata['reason']);
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.completed')->count());

        // The control: the Operator finishes it as they always could.
        $this->signInVerified($this->operatorUser->fresh());
        $this->postJson("/api/platform/requests/{$orphan->id}/assigned", ['status' => 'not_done'])->assertOk();
        $this->assertSame('not_done', $orphan->fresh()->status);
    }

    /**
     * No draft can be opened while the supplier holds a request, so this is
     * the guard behind that rule: should one exist anyway, the Operator's
     * staged outcome is theirs to finish and the «✅» never overrides it.
     */
    public function test_a_yes_never_overrides_an_operator_s_staged_outcome(): void
    {
        $this->handOff()->assertCreated();
        (new IntakeCompletionDraft)->forceFill([
            'submission_id' => $this->request->id,
            'operator_telegram_id' => self::OPERATOR,
            'target_status' => IntakeSubmission::STATUS_NOT_DONE,
        ])->save();

        $this->press('y');

        $this->assertSame(Handoff::COMPLETION_DRAFT_STAGED, Handoff::query()->sole()->completion_outcome);
        $this->assertSame('pending', $this->request->fresh()->status);
        $this->assertSame(1, IntakeCompletionDraft::query()->count(), 'the Operator\'s draft is untouched');
        $this->assertSame('فعال', $this->account->fresh()->service_status);
        $this->assertStringContainsString('توجد نتيجة محددة له مسبقاً', (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER));
    }

    /**
     * A request that finished some other way while the supplier held it — no
     * surface allows that, so this is the guard behind them — owes nobody
     * anything: the answer is recorded, nothing is completed twice, and
     * neither the Operator nor the requester is told.
     */
    public function test_a_yes_on_a_request_already_finished_owes_nobody_anything(): void
    {
        $this->handOff()->assertCreated();
        IntakeSubmission::query()->whereKey($this->request->id)->update(['status' => 'not_done']);

        $this->press('y');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::COMPLETION_REQUEST_NOT_OPEN, $handoff->completion_outcome);
        $this->assertSame('not_done', $this->request->fresh()->status, 'not completed over');
        $this->assertSame(0, Delivery::query()->whereIn('recipient', ['operator', 'requester'])->count());
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.completed')->count());
    }

    public function test_a_duplicate_yes_is_answered_once(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();

        $this->press('y', $token);
        $this->press('y', $token);

        $this->assertSame('تمت الإجابة على هذه الإحالة مسبقاً.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $this->assertCount(1, $this->telegram->renderedTexts(self::SENDER), 'one completion message');
        $this->assertSame(1, Delivery::query()->where('status', 'sent')->whereIn('recipient', ['operator', 'requester'])->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_handoff.resolved')->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.request.completed')->count(), 'one completion');
        $this->assertSame(1, ActivationDataEntryTask::query()->count(), 'one Data Entry item');
    }

    public function test_once_a_yes_finished_it_no_operator_action_reopens_it(): void
    {
        $this->handOff()->assertCreated();
        $handoff = Handoff::query()->sole();
        $this->press('y');

        $this->withdraw($handoff->id)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->signInVerified($this->operatorUser->fresh());
        $this->postJson("/api/platform/requests/{$this->request->id}/assigned", ['status' => 'not_done'])->assertStatus(409);
        $this->assertFalse(app(CompletionCardService::class)->open($this->operator->fresh(), self::OPERATOR, $this->request->fresh(), 'not_done', 999, 0));
        $this->handOff()->assertStatus(409)->assertJsonPath('code', 'state_conflict');

        $this->assertSame('done', $this->request->fresh()->status);
        $this->assertSame(1, AuditEvent::where('action', 'intake.request.completed')->count());
        $this->assertCount(1, $this->telegram->renderedTexts(self::SENDER));
    }

    /**
     * The other order: the Operator withdrew first, so the old card's «✅»
     * decides nothing and completes nothing — exactly one terminal winner.
     */
    public function test_a_yes_after_a_withdrawal_completes_nothing(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();
        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->press('y', $token);

        $this->assertSame('pending', $this->request->fresh()->status);
        $this->assertSame(Handoff::STATUS_CANCELLED, Handoff::query()->sole()->status);
        $this->assertNull(Handoff::query()->sole()->completion_outcome);
        $this->assertSame('فعال', $this->account->fresh()->service_status);
        $this->assertSame(0, AuditEvent::where('action', 'intake.request.completed')->count());
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER));
    }

    public function test_only_a_supplier_may_answer(): void
    {
        $this->handOff()->assertCreated();

        $this->press('y', from: self::OPERATOR);
        $this->press('y', from: '123456');

        $this->assertSame(Handoff::STATUS_ACTIVE, Handoff::query()->sole()->status);
        $this->assertSame('غير مصرّح لك بهذا الإجراء.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        // The control: the supplier may.
        $this->press('y');
        $this->assertSame(Handoff::STATUS_RESOLVED, Handoff::query()->sole()->status);
    }

    public function test_an_old_card_never_decides_a_newer_handoff(): void
    {
        $this->handOff()->assertCreated();
        $old = $this->token();
        $this->press('n', $old);
        $this->privately(self::SUPPLIER, 'لا يوجد رصيد');

        $this->handOff()->assertCreated();
        $this->press('n', $old);
        $this->press('y', $old);

        $newest = Handoff::query()->latest('id')->first();
        $this->assertSame(Handoff::STATUS_ACTIVE, $newest->status, 'the old buttons decided nothing');
        $this->assertNull($newest->note_prompt_open);
        $this->assertNotSame(hash('sha256', $old), $newest->action_token_hash);
        $this->assertSame('pending', $this->request->fresh()->status, 'and completed nothing');
    }

    public function test_the_token_is_stored_only_as_its_hash(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();

        $row = Handoff::query()->sole();
        $this->assertSame(hash('sha256', $token), $row->action_token_hash);
        $this->assertStringNotContainsString($token, json_encode(DB::table('intake_supplier_handoffs')->get(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString($token, json_encode(AuditEvent::all()->toArray(), JSON_UNESCAPED_UNICODE));
    }

    // ---- «❌» ------------------------------------------------------------------------------

    public function test_a_no_needs_the_supplier_s_words_and_tells_only_the_operator(): void
    {
        $this->handOff()->assertCreated();

        $this->press('n');
        $this->assertSame(Handoff::STATUS_ACTIVE, Handoff::query()->sole()->status, 'nothing decided before the note');
        $this->assertStringContainsString('لم يتم الدفع', (string) $this->telegram->lastRenderedText(self::SUPPLIER));

        $this->privately(self::SUPPLIER, 'الحساب غير موجود لدينا');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_UNRESOLVED, $handoff->status);
        $this->assertSame('الحساب غير موجود لدينا', $handoff->outcome_note);
        $fresh = $this->request->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('device_stop', $fresh->command);
        $this->assertTrue($fresh->isOperatorActionable());

        $operatorNotice = (string) $this->telegram->lastRenderedText(self::OPERATOR);
        $this->assertStringContainsString('❌ لم يتم الدفع', $operatorNotice);
        $this->assertStringContainsString('الحساب غير موجود لدينا', $operatorNotice);
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'a negative answer never reaches the requester');
        $this->assertSame(0, Delivery::query()->where('recipient', 'requester')->count());

        $audit = AuditEvent::where('action', 'intake.supplier_handoff.unresolved')->sole();
        $this->assertSame(mb_strlen('الحساب غير موجود لدينا'), $audit->metadata['note_length']);
        $this->assertStringNotContainsString('الحساب غير موجود', json_encode($audit->metadata, JSON_UNESCAPED_UNICODE));
    }

    /**
     * The security review found the handoff's words unguarded where a supplier
     * task's are: a card number in «سبب آخر» or in the supplier's «❌» note was
     * stored, shown on the Request Center and forwarded to Telegram. LEVANT
     * never carries one, on either record.
     */
    public function test_no_card_number_is_taken_in_a_reason_or_a_note(): void
    {
        $this->handOff(['reason' => 'other', 'reason_text' => 'دفع ببطاقة 4111 1111 1111 1111'])
            ->assertStatus(422)->assertJsonPath('errors.reason_text.0', 'card_number');
        $this->assertSame(0, Handoff::query()->count());

        $this->handOff()->assertCreated();
        $this->press('n');
        $this->privately(self::SUPPLIER, 'حاولت ببطاقة 4111111111111111 ورُفضت');

        $this->assertStringContainsString('لا تُرسل أرقام البطاقات', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->status, 'asked again');
        $this->assertNull($handoff->outcome_note);

        // The control: the same words without the card are the answer.
        $this->privately(self::SUPPLIER, 'حاولت ببطاقة ورُفضت');
        $this->assertSame(Handoff::STATUS_UNRESOLVED, Handoff::query()->sole()->status);
        $everything = json_encode([DB::table('intake_supplier_handoffs')->get(), AuditEvent::all()->toArray(), $this->telegram->renderHistory()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('4111', str_replace(' ', '', (string) $everything));
    }

    public function test_a_cancelled_note_leaves_the_question_open(): void
    {
        $this->handOff()->assertCreated();
        $this->press('n');

        $this->privately(self::SUPPLIER, '/الغاء');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->status);
        $this->assertNull($handoff->note_prompt_open);
        // It can be answered afterwards.
        $this->press('y');
        $this->assertSame(Handoff::STATUS_RESOLVED, Handoff::query()->sole()->status);
    }

    public function test_an_empty_or_long_note_is_asked_for_again(): void
    {
        $this->handOff()->assertCreated();
        $this->press('n');

        $this->privately(self::SUPPLIER, '   ');
        $this->privately(self::SUPPLIER, str_repeat('ب', 501));

        $this->assertSame(Handoff::STATUS_ACTIVE, Handoff::query()->sole()->status);
        $this->assertSame(1, Handoff::query()->sole()->note_prompt_open);
    }

    public function test_one_supplier_s_note_cannot_be_written_by_another(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();
        $this->press('n', $token);

        $this->press('n', $token, self::OTHER_SUPPLIER);
        $this->assertSame('زميل يكتب الملاحظة على هذه الإحالة الآن.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);

        // The other supplier's private line is not a note for it.
        $this->privately(self::OTHER_SUPPLIER, 'ملاحظة من شخص آخر');
        $this->assertSame(Handoff::STATUS_ACTIVE, Handoff::query()->sole()->status);
    }

    public function test_a_yes_while_a_colleague_writes_a_no_wins_and_tells_them(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();
        $this->press('n', $token, self::OTHER_SUPPLIER);

        $this->press('y', $token);

        $this->assertSame(Handoff::STATUS_RESOLVED, Handoff::query()->sole()->status);
        $this->assertStringContainsString('تمت الإجابة', (string) $this->telegram->lastRenderedText(self::OTHER_SUPPLIER));
        // Their late note decides nothing.
        $this->privately(self::OTHER_SUPPLIER, 'متأخر');
        $this->assertNull(Handoff::query()->sole()->outcome_note);
    }

    /**
     * A supplier's abandoned note on one handoff does not stop their «❌» on
     * another: the expired one is released first — in its own statement,
     * before the new handoff is locked, so no transaction holds one handoff
     * while it updates another's row.
     */
    public function test_an_expired_note_elsewhere_does_not_hold_the_supplier_back(): void
    {
        $this->handOff()->assertCreated();
        $this->press('n');
        $first = Handoff::query()->sole();
        $this->travel(31)->minutes();

        $second = $this->request(['reference' => 'REQH0004', 'identifier_value' => '273']);
        $this->handOff(['submission' => $second->id])->assertCreated();
        $this->press('n');

        $this->assertNull($first->fresh()->note_prompt_open, 'the abandoned note let go of its slot');
        $open = Handoff::query()->where('submission_id', $second->id)->sole();
        $this->assertSame(1, $open->note_prompt_open);
        $this->assertSame(self::SUPPLIER, $open->note_prompt_chat_id);
    }

    public function test_an_expired_note_is_released_and_does_not_decide(): void
    {
        $this->handOff()->assertCreated();
        $this->press('n');
        $this->travel(31)->minutes();

        $this->privately(self::SUPPLIER, 'بعد انتهاء المهلة');

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->status);
        $this->assertNull($handoff->note_prompt_open);
    }

    // ---- durable delivery -----------------------------------------------------------------

    public function test_a_card_that_failed_is_retried_with_a_fresh_token(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === '-1001');
        $this->handOff()->assertCreated();

        $card = Delivery::query()->where('recipient', 'supplier')->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $card->status);
        $firstHash = Handoff::query()->sole()->action_token_hash;

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-handoffs-recover')->assertSuccessful();

        $this->assertSame(ActivationDeliveryStatus::Sent->value, $card->fresh()->status);
        $this->assertSame(2, $card->fresh()->attempt_count);
        $this->assertNotSame($firstHash, Handoff::query()->sole()->action_token_hash);
        $this->press('y');
        $this->assertSame(Handoff::STATUS_RESOLVED, Handoff::query()->sole()->status, 'the delivered buttons work');
    }

    public function test_a_failed_operator_notice_is_retried_and_an_uncertain_one_never_resent(): void
    {
        $this->handOff()->assertCreated();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::OPERATOR);
        $this->press('n');
        $this->privately(self::SUPPLIER, 'لا يوجد رصيد');

        $notice = Delivery::query()->where('recipient', 'operator')->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $notice->status);

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        app(SupplierHandoffDeliveryService::class)->recover(100);
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $notice->fresh()->status);

        $notice->forceFill(['status' => ActivationDeliveryStatus::Uncertain->value])->save();
        $this->travel(30)->minutes();
        app(SupplierHandoffDeliveryService::class)->recover(100);
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, $notice->fresh()->status);
        $this->assertCount(1, collect($this->telegram->renderHistoryFor(self::OPERATOR))->where('ok', true));
    }

    public function test_a_failed_completion_message_is_retried_and_an_uncertain_one_never_resent(): void
    {
        $this->handOff()->assertCreated();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SENDER);
        $this->press('y');

        $message = Delivery::query()->where('recipient', 'requester')->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $message->status);
        $this->assertSame('done', $this->request->fresh()->status, 'Telegram never undoes the completion');

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-handoffs-recover')->assertSuccessful();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $message->fresh()->status);
        $this->assertSame(app(CompletionCardCopy::class)->customerCompleted($this->request->fresh(), 'done'), $this->telegram->lastRenderedText(self::SENDER));

        $message->forceFill(['status' => ActivationDeliveryStatus::Uncertain->value])->save();
        $this->travel(30)->minutes();
        app(SupplierHandoffDeliveryService::class)->recover(100);
        $this->assertSame(ActivationDeliveryStatus::Uncertain->value, $message->fresh()->status);
        $this->assertCount(1, collect($this->telegram->renderHistoryFor(self::SENDER))->where('ok', true));
    }

    /**
     * Was: the requester's progress notice was not sent once the request
     * finished. There is no progress notice any more; the completion message
     * is not sent once the request no longer reads as that completion.
     */
    public function test_the_completion_message_is_not_sent_once_the_request_moved_off_done(): void
    {
        $this->handOff()->assertCreated();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SENDER);
        $this->press('y');
        $this->request->forceFill(['status' => 'not_done'])->save();

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        app(SupplierHandoffDeliveryService::class)->recover(100);

        $message = Delivery::query()->where('recipient', 'requester')->sole();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $message->status);
        $this->assertSame('request_changed', $message->error_code);
        $this->assertCount(0, collect($this->telegram->renderHistoryFor(self::SENDER))->where('ok', true));
    }

    // ---- «إلغاء الإحالة للمورد» — the Operator withdraws it ---------------------------

    public function test_the_owning_operator_withdraws_it_and_the_request_is_untouched(): void
    {
        $this->request->forceFill(['payload' => ['problem' => 'لا يعمل']])->save();
        $before = $this->request->fresh()->only(['status', 'command', 'command_revision', 'approval_status', 'payload']);
        $this->handOff()->assertCreated();
        $handoff = Handoff::query()->sole();
        $sentBefore = count($this->telegram->renderHistory());

        $this->withdraw($handoff->id)->assertOk()
            ->assertJsonPath('request.stage', 'in_progress')
            ->assertJsonPath('request.capabilities.can_set_status', true)
            ->assertJsonPath('request.capabilities.can_withdraw_supplier_handoff', false)
            ->assertJsonPath('request.supplier_handoffs.0.status', 'cancelled')
            ->assertJsonPath('request.supplier_handoffs.0.decided_by', 'المشغّل');

        $handoff->refresh();
        $this->assertSame(Handoff::STATUS_CANCELLED, $handoff->status);
        $this->assertNull($handoff->active_slot);
        $this->assertSame($this->operatorUser->id, $handoff->decided_by_user_id, 'who ended it — never a fake supplier');
        $this->assertNotNull($handoff->decided_at);
        $this->assertSame(1, Handoff::count(), 'the history stays');

        $fresh = $this->request->fresh();
        $this->assertSame($before, $fresh->only(['status', 'command', 'command_revision', 'approval_status', 'payload']));
        $this->assertTrue($fresh->isOperatorActionable(), 'back in the Operator\'s hands');

        // Nobody is told: the only new Telegram call is the card's own edit.
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER));
        $this->assertSame([], $this->telegram->renderedTexts(self::OPERATOR));
        $after = array_slice($this->telegram->renderHistory(), $sentBefore);
        $this->assertCount(1, $after);
        $this->assertTrue($after[0]->isEdit());
        $this->assertSame(0, Delivery::query()->whereIn('recipient', ['operator', 'requester'])->count());
        $this->assertSame(1, AuditEvent::where('action', 'intake.supplier_handoff.withdrawn')->count());

        // The slot is free: the request can be handed off again.
        $this->handOff()->assertCreated();
    }

    public function test_the_withdrawn_card_says_so_and_loses_its_buttons(): void
    {
        $this->handOff()->assertCreated();

        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $edit = $this->telegram->lastRendered('-1001');
        $this->assertTrue($edit?->isEdit());
        $this->assertNull($edit->keyboard);
        $this->assertStringContainsString('تم إلغاء هذه الإحالة من LEVANT', $edit->text);
    }

    public function test_an_edit_failure_does_not_undo_the_withdrawal(): void
    {
        $this->handOff()->assertCreated();
        $this->telegram->failEditsUnexpectedly();

        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->assertSame(Handoff::STATUS_CANCELLED, Handoff::query()->sole()->status);
        $this->assertTrue($this->request->fresh()->isOperatorActionable());
    }

    public function test_the_old_buttons_act_on_nothing_once_withdrawn(): void
    {
        $this->handOff()->assertCreated();
        $token = $this->token();
        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->press('y', $token);
        $this->press('n', $token);

        $handoff = Handoff::query()->sole();
        $this->assertSame(Handoff::STATUS_CANCELLED, $handoff->status);
        $this->assertNull($handoff->note_prompt_open);
        $this->assertNotSame(hash('sha256', $token), $handoff->action_token_hash, 'no live secret left behind');
        $this->assertSame('تعذر تنفيذ الإجراء أو انتهت صلاحيته.', $this->telegram->lastCallbackAcknowledgement()['text'] ?? null);
        $this->assertSame(0, Delivery::query()->whereIn('recipient', ['operator', 'requester'])->count());
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER));
    }

    public function test_an_unsent_card_is_superseded_and_never_retried(): void
    {
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === '-1001');
        $this->handOff()->assertCreated();
        $card = Delivery::query()->where('recipient', 'supplier')->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed->value, $card->status);

        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->assertSame(Delivery::STATUS_SUPERSEDED, $card->fresh()->status);
        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->artisan('intake:supplier-handoffs-recover')->assertSuccessful();
        $this->assertSame(Delivery::STATUS_SUPERSEDED, $card->fresh()->status);
        $this->assertCount(0, collect($this->telegram->renderHistoryFor('-1001'))->where('ok', true), 'no card for a withdrawn question');
    }

    public function test_a_card_still_owed_is_superseded_too(): void
    {
        $this->handOff()->assertCreated();
        // As if the first send had not happened yet.
        Delivery::query()->where('recipient', 'supplier')->update(['status' => 'pending', 'telegram_message_id' => null]);

        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->assertSame(Delivery::STATUS_SUPERSEDED, Delivery::query()->where('recipient', 'supplier')->sole()->status);
    }

    public function test_a_supplier_writing_a_note_is_told_it_is_moot(): void
    {
        $this->handOff()->assertCreated();
        $this->press('n');

        $this->withdraw(Handoff::query()->sole()->id)->assertOk();

        $this->assertStringContainsString('تمت الإجابة', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->privately(self::SUPPLIER, 'متأخر');
        $this->assertSame(Handoff::STATUS_CANCELLED, Handoff::query()->sole()->status);
        $this->assertNull(Handoff::query()->sole()->outcome_note);
    }

    public function test_only_the_owning_operator_in_scope_may_withdraw(): void
    {
        $this->handOff()->assertCreated();
        $handoff = Handoff::query()->sole();
        $stranger = User::factory()->create(['telegram_chat_id' => '702']);
        IntakeOperator::create(['user_id' => $stranger->id, 'telegram_id' => '702', 'is_active' => true])
            ->assignedClassifications()->sync([$this->company->id]);

        $this->withdraw($handoff->id, as: $stranger)->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->withdraw($handoff->id, as: User::factory()->create())->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        // The owner, moved off the Classification, may no longer manage it.
        $other = Classification::create(['name' => 'تصنيف آخر']);
        $this->operator->assignedClassifications()->sync([$other->id]);
        $this->withdraw($handoff->id)->assertStatus(404)->assertJsonPath('code', 'request_not_found');

        $this->assertSame(Handoff::STATUS_ACTIVE, $handoff->fresh()->status);
        // The control: back on it, the owner may.
        $this->operator->assignedClassifications()->sync([$this->company->id]);
        $this->withdraw($handoff->id)->assertOk();
    }

    public function test_a_stale_revision_or_an_ended_handoff_is_refused(): void
    {
        $this->handOff()->assertCreated();
        $first = Handoff::query()->sole();

        $this->withdraw($first->id, revision: 2)->assertStatus(409)->assertJsonPath('code', 'stale_action');

        $this->press('n');
        $this->privately(self::SUPPLIER, 'لا يوجد رصيد');
        $this->withdraw($first->id)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(Handoff::STATUS_UNRESOLVED, $first->fresh()->status, 'an answer is not rewritten');

        $this->handOff()->assertCreated();
        $second = Handoff::query()->latest('id')->first();

        // An ACTIVE handoff, named through another request of the same
        // Operator's: the URL's request is the one being acted on, and this
        // handoff is not its.
        $elsewhere = $this->request(['reference' => 'REQH0003', 'identifier_value' => '272']);
        $this->withdraw($second->id, submission: $elsewhere->id)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->assertSame(Handoff::STATUS_ACTIVE, $second->fresh()->status);

        $this->withdraw($second->id)->assertOk();
        $this->withdraw($second->id)->assertStatus(409)->assertJsonPath('code', 'state_conflict');

        $this->assertSame(
            ['stale', 'handoff_not_active', 'handoff_not_active', 'handoff_not_active'],
            AuditEvent::where('action', 'intake.supplier_handoff.withdraw_denied')->orderBy('id')->get()->pluck('metadata.reason')->all(),
        );
    }

    // ---- helpers ----------------------------------------------------------------------------

    private function supplier(): User
    {
        return User::query()->where('telegram_chat_id', self::SUPPLIER)->sole();
    }

    /** Every message the requester's chat ever received, against the forbidden list. */
    private function assertNeverReadByTheRequester(): void
    {
        $read = implode("\n", $this->telegram->renderedTexts(self::SENDER));
        foreach (self::REQUESTER_NEVER_READS as $word) {
            $this->assertStringNotContainsString($word, $read, "the requester read «{$word}»");
        }
    }

    /** @param array<string,mixed> $attributes */
    private function request(array $attributes = []): IntakeSubmission
    {
        $submission = IntakeSubmission::create(array_merge([
            'reference' => 'REQH0001', 'command' => 'device_stop',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id, 'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id,
            'entity' => $this->entity->name, 'distribution_place' => $this->place->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $this->operator->id,
        ], $attributes));
        $submission->forceFill(['confirmation_telegram_message_id' => 77])->save();

        return $submission->fresh();
    }

    /** @param array<string,mixed> $body */
    private function handOff(array $body = [], ?User $as = null): TestResponse
    {
        $id = $body['submission'] ?? $this->request->id;
        unset($body['submission']);
        $this->signInVerified(($as ?? $this->operatorUser)->fresh());

        return $this->postJson("/api/platform/requests/{$id}/supplier-handoff", array_merge([
            'reason' => 'payment_due',
            'revision' => 0,
        ], $body));
    }

    private function withdraw(int $handoffId, ?User $as = null, int $revision = 0, ?int $submission = null): TestResponse
    {
        $this->signInVerified(($as ?? $this->operatorUser)->fresh());

        return $this->postJson('/api/platform/requests/'.($submission ?? $this->request->id).'/supplier-handoff/withdraw', [
            'handoff_id' => $handoffId,
            'revision' => $revision,
        ]);
    }

    private function token(): string
    {
        $data = $this->telegram->lastRenderedCallbacks('-1001')[0] ?? '';
        $this->assertStringStartsWith('sh:y:', $data);

        return substr($data, 5);
    }

    private function press(string $answer, ?string $token = null, string $from = self::SUPPLIER): void
    {
        app(SupplierHandoffTelegramHandler::class)->handleCallback([
            'id' => 'cb'.random_int(1000, 99999),
            'data' => 'sh:'.$answer.':'.($token ?? $this->token()),
            'from' => ['id' => (int) $from],
        ]);
    }

    private function privately(string $chat, string $text): void
    {
        app(SupplierHandoffTelegramHandler::class)->handlePrivateMessage($chat, $text);
    }
}
