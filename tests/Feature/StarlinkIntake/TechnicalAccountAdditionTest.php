<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Commands\RequestApprovalPolicy;
use App\Modules\StarlinkIntake\Services\Commands\RequestDestinationMode;
use App\Modules\StarlinkIntake\Services\Commands\TechnicalAccountAdditionCommand;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * «إضافة حساب تقني» (owner, 2026-10-22): «رقم الجهاز» → «الإيميل» → «الرقم»,
 * the shared review, and then ordinary Operator work — no Supervisor, no
 * provider write, never converted or handed to the supplier, claimed like any
 * other request when several Operators serve it.
 */
final class TechnicalAccountAdditionTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const REQUESTER = '793100';

    private const OPERATOR = '793200';

    private const SECOND_OPERATOR = '793300';

    private const OUTSIDER = '793400';

    private const SUPERVISOR = '793500';

    private const GROUP = '-1007935';

    private const EMAIL = 'tech.user@example.test';

    private const NUMBER = '007700';

    private Classification $classification;

    private Entity $entity;

    private User $requester;

    private IntakeOperator $operator;

    private IntakeOperator $outsider;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $group = IntakeGroup::create(['name' => 'مجموعة الطلبات', 'telegram_chat_id' => self::GROUP]);
        $this->classification->forceFill(['intake_group_id' => $group->id])->save();
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        $this->account('700', $this->entity, $place);

        // Another branch of the same Classification, not the requester's.
        $foreign = new Entity;
        $foreign->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع آخر'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreign->id, 'name' => 'مكان آخر'])->save();
        $this->account('800', $foreign, $foreignPlace);

        $this->linkRequester();
        $supervisor = User::factory()->create(['telegram_chat_id' => self::SUPERVISOR]);
        $supervisor->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_linked_at' => now()])->save();
        IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ])->forceFill(['user_id' => $supervisor->id])->save();

        $this->operator = $this->operator(self::OPERATOR, $this->classification);
        $this->outsider = $this->operator(self::OUTSIDER, Classification::create(['name' => 'شركة الجنوب']));
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the type and its policy ------------------------------------------------

    public function test_it_is_a_public_request_type_with_its_policy(): void
    {
        $type = PublicRequestTypes::all()['technical_account_addition'] ?? null;
        $this->assertNotNull($type);
        $this->assertSame('technical', $type['command']);
        $this->assertSame('إضافة حساب تقني', $type['label']);
        $this->assertSame('إضافة حساب تقني', $type['keyword']);
        $this->assertSame('menu:technical', $type['callback']);

        $registry = app(CommandRegistry::class);
        foreach (['/technical', 'technical', '/إضافة-حساب-تقني', 'إضافة حساب تقني', 'اضافة حساب تقني'] as $word) {
            $this->assertSame('technical_account_addition', $registry->resolve($word), "«{$word}»");
        }
        $this->assertSame(RequestApprovalPolicy::NotRequired, $registry->approvalPolicyFor('technical_account_addition'));
        $this->assertFalse($registry->requiresSupervisorApproval('technical_account_addition'));
        $this->assertSame(RequestDestinationMode::ExistingAccount, $registry->destinationModeFor('technical_account_addition'));
        $this->assertTrue(IntakeSubmission::isOperatorWork('technical_account_addition'));
        $this->assertNull(RequestLifecycleEffect::forCommand('technical_account_addition'), 'completing it would write the account');
        $this->assertStringContainsString('إضافة حساب تقني', app(IntakeMessageCatalog::class)->help());
    }

    // ---- the three questions -------------------------------------------------------

    public function test_three_questions_then_the_shared_review_files_exactly_the_answers(): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:technical'));
        $this->assertStringContainsString('أرسل رقم الجهاز', $this->lastText());
        $this->assertSame('ask_identifier', $this->step());

        $this->say('700');
        $this->assertSame(TechnicalAccountAdditionCommand::STEP_EMAIL, $this->step());
        $this->assertStringContainsString('أرسل الإيميل.', $this->lastText());

        $this->say('ليس إيميلاً');
        $this->assertSame(TechnicalAccountAdditionCommand::STEP_EMAIL, $this->step(), 'an invalid e-mail advanced the wizard');
        $this->assertStringContainsString('ليس إيميلاً صحيحاً', $this->lastText());

        $this->say('  '.self::EMAIL.'  ');
        $this->assertSame(TechnicalAccountAdditionCommand::STEP_NUMBER, $this->step());
        $this->assertStringContainsString('أرسل الرقم.', $this->lastText());

        $this->say('  '.self::NUMBER.'  ');
        // No fourth question: the shared review's optional note, then the review.
        $this->assertSame('awaiting_optional_note', $this->step());
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->assertSame('review', $this->step());
        $review = $this->lastText();
        foreach (['إضافة حساب تقني', '700', self::EMAIL, self::NUMBER] as $shown) {
            $this->assertStringContainsString($shown, $review);
        }
        $this->assertStringNotContainsString('ما أولوية', implode("\n", $this->telegram->renderedTexts(self::REQUESTER)), 'a priority question was asked');

        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));

        $filed = IntakeSubmission::query()->sole();
        $this->assertSame('technical_account_addition', $filed->command);
        $this->assertSame([TechnicalAccountDetails::EMAIL_KEY => self::EMAIL, TechnicalAccountDetails::NUMBER_KEY => self::NUMBER], $filed->payload);
        $this->assertSame('account_number', $filed->identifier_type);
        $this->assertSame('700', $filed->identifier_value);
        $this->assertSame('normal', $filed->priority);
        // The destination is the account's, not anything the requester said.
        $this->assertSame((int) $this->classification->id, (int) $filed->classification_id);
        $this->assertSame((int) $this->entity->id, (int) $filed->entity_id);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $filed->approval_status);
    }

    public function test_the_number_is_kept_as_typed_and_bounded(): void
    {
        $this->assertSame('007700', TechnicalAccountDetails::number(' 007700 '));
        $this->assertSame('AB-12 / 0', TechnicalAccountDetails::number('AB-12 / 0'));
        $this->assertSame(str_repeat('9', 64), TechnicalAccountDetails::number(str_repeat('9', 64)));
        $this->assertNull(TechnicalAccountDetails::number(str_repeat('9', 65)));
        $this->assertNull(TechnicalAccountDetails::number("12\n34"));
        $this->assertNull(TechnicalAccountDetails::number('   '));
        $this->assertNull(TechnicalAccountDetails::number(7700));

        $this->assertSame(self::EMAIL, TechnicalAccountDetails::email(' '.self::EMAIL.' '));
        $this->assertNull(TechnicalAccountDetails::email('tech@'));
        $this->assertNull(TechnicalAccountDetails::email(''));

        // In the wizard: a line break is refused and the question stays.
        $this->toTheNumber();
        $this->say("12\n34");
        $this->assertSame(TechnicalAccountAdditionCommand::STEP_NUMBER, $this->step());
    }

    public function test_an_unknown_and_an_out_of_scope_device_get_one_reply(): void
    {
        $replies = [];
        foreach (['999999', '800'] as $device) {
            $this->bot()->handle($this->tap(self::REQUESTER, 'menu:technical'));
            $this->say($device);
            $this->assertSame('ask_identifier', $this->step(), "{$device} advanced the wizard");
            $replies[] = $this->lastText();
            $this->resetChats();
        }

        $this->assertSame($replies[0], $replies[1], 'out of scope reads differently from unknown');
        $this->assertStringContainsString('لم يتم العثور على جهاز', $replies[0]);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_starting_it_discards_an_open_draft(): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:fault'));
        $this->say('700');
        $this->assertSame('fault', IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('command'));

        $this->say('/technical');

        $draft = IntakeConversation::query()->where('telegram_id', self::REQUESTER)->sole();
        $this->assertSame('technical_account_addition', $draft->command);
        $this->assertSame('ask_identifier', $draft->step);
        $this->assertArrayNotHasKey('identifier_value', (array) $draft->collected);
    }

    // ---- who works it -------------------------------------------------------------

    public function test_no_supervisor_is_asked_and_the_one_operator_owns_it_with_the_answers_on_the_card(): void
    {
        $request = $this->file();

        $this->assertSame([], $this->telegram->renderHistoryFor(self::SUPERVISOR), 'a Supervisor was asked');
        $this->assertSame((int) $this->operator->id, (int) $request->owner_operator_id);

        $card = $this->lastCardFor(self::OPERATOR, $request);
        foreach ([$request->reference, 'إضافة حساب تقني', '700', 'الإيميل: '.self::EMAIL, 'الرقم: '.self::NUMBER, 'المُرسِل:'] as $line) {
            $this->assertStringContainsString($line, $card->text);
        }
        $this->assertContains("st:done:{$request->id}:0", $card->callbackData());
        // Not a conversion, not a supplier task.
        foreach ($card->callbackData() as $data) {
            $this->assertDoesNotMatchRegularExpression('/^(cv|oh):/', $data, 'a conversion or supplier button on its card');
        }
    }

    public function test_with_two_operators_it_is_claimed(): void
    {
        $second = $this->operator(self::SECOND_OPERATOR, $this->classification);

        $request = $this->file();

        $this->assertNull($request->owner_operator_id);
        foreach ([self::OPERATOR, self::SECOND_OPERATOR] as $chat) {
            $this->assertContains("cl:{$request->id}", $this->lastCardFor($chat, $request)->callbackData());
        }
        $this->operatorPress(self::SECOND_OPERATOR, "cl:{$request->id}");
        $this->assertSame((int) $second->id, (int) $request->fresh()->owner_operator_id);
    }

    public function test_an_operator_of_another_classification_never_sees_it(): void
    {
        $request = $this->file();

        $this->assertSame([], $this->telegram->renderHistoryFor(self::OUTSIDER));
        $this->bot()->handle($this->message(self::OUTSIDER, '/طلب '.$request->reference));
        $reply = (string) $this->telegram->lastRenderedText(self::OUTSIDER);
        $this->assertStringNotContainsString(self::EMAIL, $reply);
        $this->assertStringNotContainsString(self::NUMBER, $reply);

        $this->signInVerified($this->outsider->user);
        $items = $this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items');
        $this->assertNull(collect($items)->firstWhere('id', $request->id));
    }

    // ---- where the answers go, and where they do not ---------------------------------

    public function test_the_answers_reach_the_operator_and_no_one_else(): void
    {
        $request = $this->file();
        $projector = app(RequestCenterProjector::class);

        $this->assertSame(
            [TechnicalAccountDetails::EMAIL_KEY => self::EMAIL, TechnicalAccountDetails::NUMBER_KEY => self::NUMBER],
            $projector->forOperator($request, [])['technical_account'],
        );
        foreach (['sender' => $projector->forSender($request), 'supervisor' => $projector->forSupervisor($request, []), 'admin' => $projector->forAdmin($request, [])] as $view => $row) {
            $encoded = json_encode($row, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString(self::EMAIL, (string) $encoded, "the {$view} row carries the e-mail");
            $this->assertStringNotContainsString(self::NUMBER, (string) $encoded, "the {$view} row carries الرقم");
        }

        // Telegram beyond the Operator: the Intake Group's topic names the
        // device, not the answers; so does the requester's confirmation (their
        // own review showed them what they typed, before filing).
        $group = implode("\n", $this->telegram->renderedTexts(self::GROUP));
        $this->assertStringContainsString('700', $group, 'the Intake Group got nothing');
        $this->assertStringNotContainsString(self::EMAIL, $group);
        $this->assertStringNotContainsString(self::NUMBER, $group);
        $confirmations = array_values(array_filter(
            $this->telegram->renderedTexts(self::REQUESTER),
            static fn (string $text): bool => str_contains($text, 'تم استلام طلب إضافة الحساب التقني'),
        ));
        $this->assertCount(1, $confirmations);
        $this->assertStringContainsString($request->reference, $confirmations[0]);
        $this->assertStringNotContainsString(self::EMAIL, $confirmations[0]);
        $this->assertStringNotContainsString(self::NUMBER, $confirmations[0]);

        // The requester's «طلباتي» on the web.
        $this->signInVerified($this->requester);
        $row = collect($this->getJson('/api/platform/requests?view=sender')->assertOk()->json('items'))->firstWhere('id', $request->id);
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('technical_account', $row);
    }

    // ---- completion -------------------------------------------------------------------

    public function test_generic_completion_writes_nothing_to_the_account_or_the_supplier(): void
    {
        $request = $this->file();
        $before = StarlinkAccount::query()->where('account_number', '700')->sole()->only(['service_status', 'inventory_service_status', 'package']);

        $this->operatorPress(self::OPERATOR, "st:done:{$request->id}:0");
        $this->operatorPress(self::OPERATOR, "cf:done:{$request->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
        $this->assertSame($before, StarlinkAccount::query()->where('account_number', '700')->sole()->only(['service_status', 'inventory_service_status', 'package']));
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertDatabaseMissing('intake_supplier_handoffs', ['submission_id' => $request->id]);
        $this->assertDatabaseCount('intake_plan_change_executions', 0);
        $this->assertStringContainsString('تمت إضافة الحساب التقني للجهاز 700', implode("\n", $this->telegram->renderedTexts(self::REQUESTER)));
    }

    public function test_it_is_never_converted_or_handed_to_the_supplier(): void
    {
        $request = $this->file();

        $this->assertSame('not_convertible', app(RequestConversionService::class)->refusalFor($this->operator, $request, 0));
        $this->assertSame([], app(RequestConversionService::class)->targetsFor($request));
        $this->assertSame('not_handoffable', app(SupplierHandoffEligibility::class)->stateRefusal($request));

        // Control: a fault of the same device is both.
        $fault = $request->replicate(['reference']);
        $fault->forceFill(['reference' => 'TECHCTRL', 'command' => 'fault', 'payload' => ['problem' => 'لا يقلع']])->save();
        $this->assertNotSame([], app(RequestConversionService::class)->targetsFor($fault));
        $this->assertNull(app(SupplierHandoffEligibility::class)->stateRefusal($fault));
    }

    // ---- the web, and callers that skip the wizard --------------------------------------

    public function test_the_web_files_it_with_its_two_answers_and_nothing_else(): void
    {
        $this->signInVerified($this->requester);
        $request = ['type' => 'technical_account_addition', 'identifier_value' => '700'];

        $this->postJson('/api/platform/intake/my-requests', $request + ['technical_email' => self::EMAIL])
            ->assertStatus(422)->assertJsonValidationErrors('technical_number');
        $this->postJson('/api/platform/intake/my-requests', $request + ['technical_email' => 'tech@', 'technical_number' => self::NUMBER])
            ->assertStatus(422)->assertJsonValidationErrors('technical_email');
        foreach ([['entity_id' => $this->entity->id], ['classification_id' => $this->classification->id], ['problem' => 'لا'], ['stop_reason' => 'لا'], ['package' => 'unlimited']] as $forged) {
            $this->postJson('/api/platform/intake/my-requests', $request + ['technical_email' => self::EMAIL, 'technical_number' => self::NUMBER] + $forged)
                ->assertStatus(422);
        }
        // Its answers on another type are refused, not stored.
        $this->postJson('/api/platform/intake/my-requests', ['type' => 'fault', 'identifier_value' => '700', 'problem' => 'لا يقلع', 'technical_email' => self::EMAIL])
            ->assertStatus(422)->assertJsonValidationErrors('technical_email');
        $this->assertSame(0, IntakeSubmission::query()->count());

        $this->postJson('/api/platform/intake/my-requests', $request + ['technical_email' => self::EMAIL, 'technical_number' => self::NUMBER])
            ->assertCreated();
        $filed = IntakeSubmission::query()->sole();
        $this->assertSame([TechnicalAccountDetails::EMAIL_KEY => self::EMAIL, TechnicalAccountDetails::NUMBER_KEY => self::NUMBER], $filed->payload);
        $this->assertSame((int) $this->entity->id, (int) $filed->entity_id);
    }

    public function test_the_submission_service_refuses_answers_the_wizard_would_have(): void
    {
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->requester)['identity'];
        $this->assertNotNull($identity);
        $service = app(SenderRequestSubmissionService::class);
        $answers = ['identifier_type' => 'account_number', 'identifier_value' => '700', 'priority' => 'normal'];

        foreach ([[], [TechnicalAccountDetails::EMAIL_KEY => 'x', TechnicalAccountDetails::NUMBER_KEY => '1'], [TechnicalAccountDetails::EMAIL_KEY => self::EMAIL]] as $payload) {
            $result = $service->submit($identity, 'technical_account_addition', $answers + ['payload' => $payload], null, null, SenderRequestSubmissionService::SOURCE_TELEGRAM);
            $this->assertSame(SenderRequestSubmissionService::ERR_TECHNICAL_DETAILS_INVALID, $result['error']);
        }
        $this->assertSame(0, IntakeSubmission::query()->count());

        // Control, with an extra key that is not filed.
        $result = $service->submit($identity, 'technical_account_addition', $answers + ['payload' => [
            TechnicalAccountDetails::EMAIL_KEY => self::EMAIL,
            TechnicalAccountDetails::NUMBER_KEY => self::NUMBER,
            'problem' => 'ليس له',
        ]], null, null, SenderRequestSubmissionService::SOURCE_TELEGRAM);
        $this->assertNull($result['error']);
        $this->assertSame([TechnicalAccountDetails::EMAIL_KEY => self::EMAIL, TechnicalAccountDetails::NUMBER_KEY => self::NUMBER], $result['submission']->payload);
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function file(): IntakeSubmission
    {
        $this->toTheNumber();
        $this->say(self::NUMBER);
        $this->bot()->handle($this->tap(self::REQUESTER, 'nt:skip'));
        $this->bot()->handle($this->tap(self::REQUESTER, 'rv:send'));
        $this->resetChats();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    private function toTheNumber(): void
    {
        $this->bot()->handle($this->tap(self::REQUESTER, 'menu:technical'));
        $this->say('700');
        $this->say(self::EMAIL);
        $this->assertSame(TechnicalAccountAdditionCommand::STEP_NUMBER, $this->step());
    }

    private function lastCardFor(string $chat, IntakeSubmission $request): RenderedTelegramMessage
    {
        $cards = array_values(array_filter(
            $this->telegram->renderHistoryFor($chat),
            fn ($message): bool => str_contains($message->text, $request->reference) && str_contains($message->text, '📨 طلب —'),
        ));
        $this->assertNotEmpty($cards, "chat {$chat} never received the card");

        return $cards[array_key_last($cards)];
    }

    private function account(string $number, Entity $entity, DistributionPlace $place): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
            'is_active' => true,
        ])->saveQuietly();
    }

    private function linkRequester(): void
    {
        $this->requester = User::factory()->create(['email' => 'tech-requester@example.test', 'telegram_chat_id' => self::REQUESTER]);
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

    private function operator(string $chat, Classification $classification): IntakeOperator
    {
        $user = User::factory()->create(['telegram_chat_id' => $chat]);
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$classification->id]);

        return $operator->fresh();
    }

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    private function say(string $text): void
    {
        $this->bot()->handle($this->message(self::REQUESTER, $text));
    }

    private function step(): ?string
    {
        return IntakeConversation::query()->where('telegram_id', self::REQUESTER)->value('step');
    }

    private function lastText(): string
    {
        return (string) $this->telegram->lastRenderedText(self::REQUESTER);
    }

    private function operatorPress(string $chat, string $data): void
    {
        $this->bot()->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 999999),
            'from' => ['id' => (int) $chat],
            'message' => ['message_id' => 555, 'chat' => ['id' => (int) $chat]],
            'data' => $data,
        ]]);
    }

    private function resetChats(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::REQUESTER, self::OPERATOR, self::SECOND_OPERATOR, self::OUTSIDER] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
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
