<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Commands\FaultCommand;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * «الإبلاغ عن عطل» on a device LEVANT last saw stopped.
 *
 * A suspended line is the commonest "fault", and what it needs is a
 * reactivation. So once the device resolves, a fault on a device whose
 * `service_status` reads «إيقاف مؤقت» — as LEVANT last synced it — asks first:
 * «🔄 طلب إعادة تفعيل» or «🛠️ متابعة كبلاغ عطل». Reactivation files an
 * ordinary `stopped_device_reactivation` for the same resolved device —
 * no second identifier, no conversion record, and every rule of that request
 * (Supervisor approval, authorisation, routing) applying as from the menu.
 * Active, unknown, anything else: the fault as always.
 *
 * Fixture: a Sender on 770100 for «فرع الشمال», the Classification's
 * Supervisor on 770200, its Operator on 770300, and account 1300 there.
 */
final class StoppedDeviceFaultTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '770100';

    private const SUPERVISOR = '770200';

    private const OPERATOR = '770300';

    private const CHOICE = '⚠️ حسب آخر مزامنة مع Starlink، هذا الجهاز موقوف حالياً. هل تريد طلب إعادة تفعيل الخدمة أم متابعة بلاغ العطل؟';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        $spare = new DistributionPlace;
        $spare->forceFill(['entity_id' => $entity->id, 'name' => 'مخزن الشمال'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->entity = $entity->fresh();
        $this->place = $place->fresh();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'service_status' => 'فعال',
            'activated_at' => now()->subDay(),
        ])->save();

        $requester = User::factory()->create(['email' => 'stopped-fault@example.test', 'telegram_chat_id' => self::REQUESTER]);
        $requester->forceFill(['role' => User::ROLE_SENDER])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $requester->id, 'entity_id' => $this->entity->id, 'granted_at' => now()])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => self::REQUESTER, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id, 'user_id' => $requester->id, 'is_active' => true,
        ])->save();

        IntakePartySupervisor::create(['classification_id' => $this->classification->id, 'name' => 'المشرف', 'telegram_id' => self::SUPERVISOR, 'is_active' => true]);
        $operatorUser = User::factory()->create(['telegram_chat_id' => self::OPERATOR]);
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- 34: an active device is a fault, as always ----------------------------------

    public function test_a_fault_on_an_active_device_goes_straight_to_the_problem(): void
    {
        $this->startFault();

        $this->assertStringContainsString('ما المشكلة؟', $this->lastText());
        $this->assertStringNotContainsString('موقوف', $this->lastText());
        $this->assertSame('ask_problem', $this->conversation()->step);

        $filed = $this->finishFault();
        $this->assertSame('fault', $filed->command);
        $this->assertSame('not_required', $filed->approval_status);
    }

    // ---- 35: a suspended device asks first -------------------------------------------

    public function test_a_fault_on_a_device_last_seen_stopped_asks_whether_it_is_a_reactivation(): void
    {
        $this->stop();

        $this->startFault();

        $this->assertStringContainsString(self::CHOICE, $this->lastText());
        $this->assertSame(FaultCommand::STEP_STOPPED_CHOICE, $this->conversation()->step);
        $buttons = array_column($this->telegram->lastRenderedKeyboard(self::REQUESTER)[0] ?? [], 'text');
        $this->assertSame(['🔄 طلب إعادة تفعيل'], $buttons);
        $this->assertSame(['🛠️ متابعة كبلاغ عطل'], array_column($this->telegram->lastRenderedKeyboard(self::REQUESTER)[1] ?? [], 'text'));
        $this->assertSame(0, IntakeSubmission::query()->count(), 'nothing filed yet');
    }

    /** The status as LEVANT stores it, aliases included: the hamza-less spelling is the same stop. */
    public function test_the_stored_alias_of_a_stop_is_a_stop(): void
    {
        $this->account->forceFill(['service_status' => 'ايقاف مؤقت'])->saveQuietly();

        $this->startFault();

        $this->assertStringContainsString(self::CHOICE, $this->lastText());
    }

    // ---- 36–37: reactivation, on the same device, by the reactivation's own rules ---------

    public function test_reactivation_reuses_the_resolved_device_and_files_an_ordinary_reactivation(): void
    {
        $this->stop();
        $this->startFault();

        $this->choose(FaultCommand::CHOICE_REACTIVATE);
        $this->assertStringNotContainsString('رقم الحساب', $this->lastText(), 'no second identifier question');
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $review = $this->lastText();
        $this->assertStringContainsString('1300', $review);
        $this->assertSame('stopped_device_reactivation', $this->conversation()->command);
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $filed = IntakeSubmission::query()->sole();
        $this->assertSame('stopped_device_reactivation', $filed->command);
        $this->assertSame('1300', $filed->identifier_value);
        $this->assertSame('account_number', $filed->identifier_type);
        $this->assertSame([], $filed->payload ?? []);
        $this->assertSame(0, (int) $filed->command_revision, 'filed as a reactivation, never converted');
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
        $this->assertSame($this->entity->id, (int) $filed->entity_id, 'routed from the account row');
    }

    public function test_the_reactivation_waits_for_the_supervisor_like_any_other(): void
    {
        $this->stop();
        $this->startFault();
        $this->choose(FaultCommand::CHOICE_REACTIVATE);
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $filed = IntakeSubmission::query()->sole();
        $this->assertSame('pending', $filed->approval_status, 'SupervisorDirect, exactly as from the menu');
        $this->assertFalse($filed->isOperatorActionable());
        $this->assertStringContainsString($filed->reference, $this->textFor(self::SUPERVISOR), 'the Supervisor is asked');
        $this->assertStringNotContainsString($filed->reference, $this->textFor(self::OPERATOR), 'the Operator hears nothing before approval');
    }

    // ---- 38: or the fault after all ---------------------------------------------------

    public function test_continuing_as_a_fault_asks_the_problem_and_files_a_fault(): void
    {
        $this->stop();
        $this->startFault();

        $this->choose(FaultCommand::CHOICE_FAULT);

        $this->assertStringContainsString('ما المشكلة؟', $this->lastText());
        $filed = $this->finishFault();
        $this->assertSame('fault', $filed->command);
        $this->assertSame('1300', $filed->identifier_value);
        $this->assertSame('الجهاز لا يقلع', $filed->payload['problem'] ?? null);
    }

    public function test_a_typed_line_at_the_choice_asks_again(): void
    {
        $this->stop();
        $this->startFault();

        $this->bot()->handle($this->message(self::REQUESTER, 'نعم'));

        $this->assertStringContainsString(self::CHOICE, $this->lastText());
        $this->assertSame(FaultCommand::STEP_STOPPED_CHOICE, $this->conversation()->step);
        $this->assertNotNull($this->telegram->lastRenderedKeyboard(self::REQUESTER));
    }

    // ---- 39: unknown status is the normal flow ---------------------------------------

    public function test_an_unknown_or_other_status_is_the_normal_fault(): void
    {
        foreach ([null, 'محظور', 'غير مفعل بعد'] as $status) {
            IntakeConversation::query()->delete();
            RateLimiter::clear('intake:'.self::REQUESTER);
            $this->account->forceFill(['service_status' => $status])->saveQuietly();

            $this->startFault();

            $this->assertSame('ask_problem', $this->conversation()->step, 'status '.var_export($status, true));
        }
    }

    // ---- 41: a forged or stale choice does nothing ------------------------------------

    public function test_a_choice_outside_its_question_does_nothing(): void
    {
        // A fault on an active device: the question was never asked.
        $this->startFault();
        $this->choose(FaultCommand::CHOICE_REACTIVATE);

        $this->assertSame('fault', $this->conversation()->command);
        $this->assertSame('ask_problem', $this->conversation()->step);

        // A stop wizard holding a device: the button is not its own.
        IntakeConversation::query()->delete();
        $this->stop();
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:stop'));
        $this->bot()->handle($this->message(self::REQUESTER, '1300'));
        $this->choose(FaultCommand::CHOICE_REACTIVATE);
        $this->assertSame('device_stop', $this->conversation()->command);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_old_choice_button_is_stale_once_answered(): void
    {
        $this->stop();
        $this->startFault();
        $old = $this->customerCallback(self::REQUESTER, FaultCommand::CHOICE_REACTIVATE);
        $this->choose(FaultCommand::CHOICE_FAULT);

        $this->bot()->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => self::REQUESTER],
            'message' => ['message_id' => $this->customerCallbackMessageId(self::REQUESTER), 'chat' => ['id' => self::REQUESTER, 'type' => 'private']],
            'data' => $old,
        ]]);

        $this->assertSame('fault', $this->conversation()->command, 'the old screen\'s button acted on nothing');
        $this->assertSame('ask_problem', $this->conversation()->step);
    }

    // ---- the device edited from the review asks the same question -----------------------

    /**
     * Editing the device from the fault's review used to skip the question
     * and file a fault on a stopped line. Edited to a stopped device, it asks;
     * «متابعة كبلاغ عطل» returns to the review with the problem kept.
     */
    public function test_a_device_edited_to_a_stopped_one_asks_and_continuing_keeps_the_answers(): void
    {
        $this->reviewFaultOnAnActiveDevice('1301');
        $this->stop();

        $this->editDeviceTo('1300');

        $this->assertStringContainsString(self::CHOICE, $this->lastText());
        $this->assertSame(FaultCommand::STEP_STOPPED_CHOICE, $this->conversation()->step);
        $this->choose(FaultCommand::CHOICE_FAULT);
        $this->assertSame('review', $this->conversation()->step, 'the problem was asked again');
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $filed = IntakeSubmission::query()->sole();
        $this->assertSame(['fault', '1300', 'الجهاز لا يقلع'], [$filed->command, $filed->identifier_value, $filed->payload['problem'] ?? null]);
    }

    public function test_a_device_edited_to_a_stopped_one_may_become_a_reactivation(): void
    {
        $this->reviewFaultOnAnActiveDevice('1301');
        $this->stop();
        $this->editDeviceTo('1300');

        $this->choose(FaultCommand::CHOICE_REACTIVATE);

        $this->assertSame(['stopped_device_reactivation', 'review'], [$this->conversation()->command, $this->conversation()->step]);
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));
        $filed = IntakeSubmission::query()->sole();
        $this->assertSame(['stopped_device_reactivation', '1300', []], [$filed->command, $filed->identifier_value, $filed->payload ?? []]);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    public function test_a_device_edited_to_an_active_one_returns_straight_to_the_review(): void
    {
        $this->reviewFaultOnAnActiveDevice('1301');

        $this->editDeviceTo('1300');

        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame('1300', $this->conversation()->collected['attributes']['identifier_value'] ?? null);
    }

    // ---- helpers -----------------------------------------------------------------------

    /** A second active device in the same branch, and a fault on it up to its review. */
    private function reviewFaultOnAnActiveDevice(string $number): void
    {
        $other = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $other->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id, 'distribution_place_id' => $this->place->id,
            'service_status' => 'فعال', 'activated_at' => now()->subDay(),
        ])->save();
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:fault'));
        $this->bot()->handle($this->message(self::REQUESTER, $number));
        $this->bot()->handle($this->message(self::REQUESTER, 'الجهاز لا يقلع'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rq:priority:normal'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->assertSame('review', $this->conversation()->step);
    }

    private function editDeviceTo(string $number): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:edit_menu'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:edit:identifier'));
        $this->bot()->handle($this->message(self::REQUESTER, $number));
    }

    private function stop(): void
    {
        $this->account->forceFill(['service_status' => 'إيقاف مؤقت'])->saveQuietly();
    }

    private function startFault(): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:fault'));
        $this->bot()->handle($this->message(self::REQUESTER, '1300'));
    }

    private function choose(string $choice): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, $choice));
    }

    private function finishFault(): IntakeSubmission
    {
        $this->bot()->handle($this->message(self::REQUESTER, 'الجهاز لا يقلع'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rq:priority:normal'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    private function conversation(): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::REQUESTER)->sole();
    }

    private function lastText(): string
    {
        return (string) $this->telegram->lastRenderedText(self::REQUESTER);
    }

    private function textFor(string $chatId): string
    {
        return implode("\n", array_map(fn ($m) => $m->text, $this->telegram->renderHistoryFor($chatId)));
    }

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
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

    /** @return array<string,mixed> */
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
