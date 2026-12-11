<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryTelegramHandler;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The structured block arriving over Telegram.
 *
 * Two properties, and the first is the one that matters:
 *
 * **A chat id authorises nothing.** It is a lookup key. The chat resolves to a
 * platform user, that user must be active and must hold the permission, and the
 * service asks the same question again on a re-read row. An unknown chat, a
 * disabled account and a user without the permission all get the same refusal,
 * so the reply never confirms that a chat id belongs to somebody.
 *
 * **The reply names a number and nothing else.** No classification, no entity,
 * no place — the same rule the intake bot follows, for the same reason: this
 * channel is a third party's servers.
 *
 * The account fixture is built directly here rather than through the activation
 * workflow. What is under test is the handler's identity and reply rules, and a
 * full activation would add a page of setup that fails for reasons unrelated to
 * either.
 */
final class ActivationDataEntryTelegramTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const CHAT = '940';

    private const BLOCK = <<<'TXT'
        === START ===
        ACCOUNT_ID: ACC-DF-14897372-36983-66
        ACCOUNT_NAME: JAMEEL ALKURDI 1300
        DEVICE_KIT: KIT4059010954MQ
        DEVICE_SN: 4PBA059189104K8
        DEVICE_UT: ut21401101-03128002-9996f08d
        FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR
        STATUS: فعال
        DUE_DATE: 28/8/2026
        BILLING: bg.28.03
        KUNYA: ahmadsyria1300
        === END ===
        TXT;

    private FakeIntakeTelegramClient $telegram;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram = $this->fakeIntakeTelegram();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill(['device_type' => 'standard'])->save();

        /*
         * A finished activation and its work item, written directly.
         *
         * `activation_job_id` is NOT NULL and unique — a work item without an
         * activation is not a state the queue can be in, and a fixture that
         * faked one would be testing a shape production cannot produce. The
         * rows are inserted rather than driven through the workflow because
         * what is under test here is the handler's identity and reply rules,
         * and a full dispatch would add a page of setup that fails for reasons
         * unrelated to either.
         */
        $party = IntakeParty::create(['name' => 'مدارس']);
        $classificationId = $this->classificationFor($party);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ50001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'JAMEEL ALKURDI', 'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classificationId, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'done', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $this->account->id, 'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'JAMEEL ALKURDI',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Activated,
        ]);

        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'activation_job_id' => $job->id,
            'starlink_account_id' => $this->account->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();
    }

    public function test_a_permitted_employee_updates_the_account_and_is_told_the_number(): void
    {
        $this->userWith(permission: true);

        $handled = $this->handle(self::BLOCK);

        $this->assertTrue($handled);
        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
        $this->assertSame('تم تحديث الحساب 1300 بنجاح.', $this->lastMessage());
    }

    public function test_the_reply_names_no_classification_entity_or_place(): void
    {
        $this->userWith(permission: true);

        $this->handle(self::BLOCK);

        foreach (['التصنيف', 'الجهة', 'الجهة الفرعية', 'مكان التوزيع'] as $word) {
            $this->assertStringNotContainsString($word, $this->lastMessage(), "[{$word}] reached Telegram");
        }
    }

    public function test_a_user_without_the_permission_is_refused_and_writes_nothing(): void
    {
        $this->userWith(permission: false);

        $this->handle(self::BLOCK);

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame('غير مصرّح لك بتنفيذ هذا الإجراء.', $this->lastMessage());
    }

    public function test_a_disabled_user_is_refused_identically(): void
    {
        $user = $this->userWith(permission: true);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->handle(self::BLOCK);

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame('غير مصرّح لك بتنفيذ هذا الإجراء.', $this->lastMessage());
    }

    public function test_an_unknown_chat_is_refused_identically(): void
    {
        // No user at all. Byte-identical to the two refusals above, so the
        // reply cannot be used to learn whether a chat id is linked.
        $this->handle(self::BLOCK);

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame('غير مصرّح لك بتنفيذ هذا الإجراء.', $this->lastMessage());
    }

    public function test_a_chat_linked_to_somebody_else_cannot_borrow_their_permission(): void
    {
        /*
         * The permission belongs to the user, not to the chat. A second chat id
         * that is not on anybody's account resolves to nobody — there is no
         * path on which "some user somewhere holds this" is enough.
         */
        $this->userWith(permission: true);

        $handler = app(ActivationDataEntryTelegramHandler::class);
        $handler->handlePrivateMessage('999999', self::BLOCK);

        $this->assertNull($this->account->fresh()->kit_number);
    }

    public function test_an_ordinary_message_is_left_for_the_rest_of_the_bot(): void
    {
        // Claiming every message would answer "check the message and resend" to
        // somebody who typed hello, and would take the text away from the
        // wizard that was waiting for it.
        $this->userWith(permission: true);

        $this->assertFalse($this->handle('مرحبا'));
        $this->assertFalse($this->handle('/جديد'));
    }

    public function test_an_unreadable_block_gets_one_generic_refusal(): void
    {
        // Every reason, one answer. Which one it was goes to the audit trail;
        // in the chat the difference would say what exists.
        $this->userWith(permission: true);

        $this->handle(str_replace('KUNYA: ahmadsyria1300', 'KUNYA: ahmadaleppo1300', self::BLOCK));
        $unknownAlias = $this->lastMessage();

        $this->handle(str_replace("BILLING: bg.28.03\n", '', self::BLOCK));
        $missingField = $this->lastMessage();

        $this->assertSame('تعذّر استكمال البيانات. تحقّق من الرسالة وأعد الإرسال.', $unknownAlias);
        $this->assertSame($unknownAlias, $missingField);
    }

    public function test_a_resend_is_answered_as_already_done(): void
    {
        $this->userWith(permission: true);

        $this->handle(self::BLOCK);
        $this->handle(self::BLOCK);

        $this->assertSame('سبق استكمال بيانات هذا الحساب.', $this->lastMessage());
        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
    }

    // -- the group path ---------------------------------------------------------

    private const GROUP = '-1004258843647';

    public function test_a_block_posted_in_the_configured_group_is_processed(): void
    {
        // The whole point of the group door. Without it the message is dropped
        // by the private-chat guard and nothing answers.
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: self::CHAT));

        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
        $this->assertSame('تم تحديث الحساب 1300 بنجاح.', $this->lastMessage());
    }

    public function test_the_group_id_itself_authorises_nobody(): void
    {
        /*
         * The failure this design exists to prevent.
         *
         * A group's chat id is shared by everybody in it. If the actor were
         * read from the chat rather than from `from.id`, then linking that id
         * to any permitted user — or a stray row carrying it — would hand the
         * permission to the entire room, and rooms are things people get added
         * to.
         *
         * Here the group id is deliberately linked to a permitted platform
         * user, and the message is sent by somebody else. It must still be
         * refused.
         */
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $permitted = $this->userWith(permission: true);
        $permitted->forceFill(['telegram_chat_id' => self::GROUP])->save();

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: '999888777'));

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame('غير مصرّح لك بتنفيذ هذا الإجراء.', $this->lastMessage());
    }

    public function test_a_block_in_an_unconfigured_group_is_ignored(): void
    {
        // The Classification group, or any other. One door, not every door.
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: '-1004406491838'));

        $this->assertNull($this->account->fresh()->kit_number);
        // Silence, not an empty string. `lastMessage()` asserts a send
        // happened, so it cannot express "nothing was sent" — asking it here
        // would fail for the opposite reason to the one under test.
        $this->telegram->assertNothingRendered();
    }

    public function test_an_ordinary_group_message_starts_no_wizard(): void
    {
        // `/start` in the data-entry group must not open a request
        // conversation. The door is for blocks and nothing else.
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate('/جديد', from: self::CHAT));
        $this->bot()->handle($this->groupUpdate('/start', from: self::CHAT));

        $this->telegram->assertNothingRendered();
        $this->assertSame(0, IntakeConversation::query()->count());
    }

    public function test_the_group_door_is_shut_when_nothing_is_configured(): void
    {
        // The default, and the shape this workflow shipped in.
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: self::CHAT));

        $this->assertNull($this->account->fresh()->kit_number);
    }

    public function test_the_reply_goes_back_to_the_thread_it_came_from(): void
    {
        /*
         * Forum groups. A message from a topic is answered in that topic; a
         * message from General carries no thread id and is answered in General.
         * Nothing creates a topic and nothing stores an id — a persisted one
         * would be wrong the first time somebody moved the conversation.
         */
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: self::CHAT, threadId: 42));

        $this->telegram->assertRendered(fn (...$args): bool => ($args[2] ?? null) === 42);
    }

    public function test_a_general_message_is_answered_without_a_thread_id(): void
    {
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->bot()->handle($this->groupUpdate(self::BLOCK, from: self::CHAT));

        // Null, not zero and not an invented id: the client omits the parameter
        // entirely, which is what puts the reply in General.
        $this->telegram->assertRendered(fn (...$args): bool => ($args[2] ?? null) === null);
    }

    // -- through the real webhook ---------------------------------------------

    /**
     * The tests above call IntakeBotService directly, so they could not see
     * the controller send every topic message in any group to the relay first.
     * The Data Entry group is a forum: a block posted in one of its topics was
     * relayed, found no mapped thread and was dropped, while the same block in
     * General was applied.
     */
    public function test_a_block_posted_in_a_topic_reaches_the_bot_through_the_webhook(): void
    {
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        config()->set('starlink_intake.webhook_secret', 'test-intake-secret');
        $this->userWith(permission: true);

        $update = $this->groupUpdate(self::BLOCK, from: self::CHAT, threadId: 42);
        $update['update_id'] = 9001;
        $this->postJson('/api/starlink-intake/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-intake-secret'])
            ->assertOk();

        $this->assertNotNull($this->account->fresh()->kit_number, 'the block posted in a topic was applied');
    }

    public function test_a_redelivered_update_is_processed_once(): void
    {
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        config()->set('starlink_intake.webhook_secret', 'test-intake-secret');
        $this->userWith(permission: true);

        $update = $this->groupUpdate(self::BLOCK, from: self::CHAT);
        $update['update_id'] = 9002;
        $before = count($this->telegram->renderedTexts(self::GROUP));

        foreach ([1, 2] as $delivery) {
            $this->postJson('/api/starlink-intake/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-intake-secret'])
                ->assertOk();
        }

        $this->assertSame(1, count($this->telegram->renderedTexts(self::GROUP)) - $before, 'one reply for one update');

        // The control: a different update id is a new message and is answered.
        $update['update_id'] = 9003;
        $this->postJson('/api/starlink-intake/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-intake-secret'])
            ->assertOk();
        $this->assertSame(2, count($this->telegram->renderedTexts(self::GROUP)) - $before);
    }

    // -- the Data Entry topic saved on the bot settings page -------------------

    private const SAVED_GROUP = '-1003903727473';

    private const SAVED_TOPIC = 94;

    /** @return array<string, array{string}> */
    public static function legacyRooms(): array
    {
        return ['empty' => [''], 'different room' => [self::GROUP]];
    }

    #[DataProvider('legacyRooms')]
    public function test_the_saved_data_entry_topic_reaches_the_handler_through_the_webhook(string $legacyRoom): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', $legacyRoom);
        $this->userWith(permission: true);
        Log::spy();

        $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC));

        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, ActivationDataEntryTask::query()->sole()->status);
        $this->telegram->assertRendered(fn (...$args): bool => (string) $args[0] === self::SAVED_GROUP
            && $args[1] === 'تم تحديث الحساب 1300 بنجاح.' && $args[2] === self::SAVED_TOPIC);
        Log::shouldNotHaveReceived('warning', ['intake.relay.thread_not_found', Mockery::any()]);
        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /** @return array<string, array{string}> */
    public static function refusedActors(): array
    {
        return [
            'unknown' => ['unknown'],
            'disabled' => ['disabled'],
            'without permission' => ['unpermitted'],
            'group is not actor' => ['group'],
        ];
    }

    #[DataProvider('refusedActors')]
    public function test_the_saved_destination_does_not_authorise_its_members(string $actorKind): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        if ($actorKind !== 'unknown') {
            $user = $this->userWith(permission: $actorKind !== 'unpermitted');
            if ($actorKind === 'disabled') {
                $user->forceFill(['disabled_at' => now()])->save();
            } elseif ($actorKind === 'group') {
                $user->forceFill(['telegram_chat_id' => self::SAVED_GROUP])->save();
            }
        }
        $accountBefore = $this->account->fresh()->getAttributes();
        $taskBefore = ActivationDataEntryTask::query()->sole()->getAttributes();

        $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC));

        $this->assertSame($accountBefore, $this->account->fresh()->getAttributes());
        $this->assertSame($taskBefore, ActivationDataEntryTask::query()->sole()->getAttributes());
        $this->telegram->assertRendered(fn (...$args): bool => (string) $args[0] === self::SAVED_GROUP
            && $args[1] === 'غير مصرّح لك بتنفيذ هذا الإجراء.' && $args[2] === self::SAVED_TOPIC);
    }

    public function test_other_topics_and_rooms_do_not_become_data_entry_destinations(): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);
        Log::spy();

        foreach ([[self::SAVED_GROUP, 95], [self::GROUP, self::SAVED_TOPIC], [self::SAVED_GROUP, null]] as $index => [$chat, $topic]) {
            $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: $chat, threadId: $topic), 9100 + $index);
        }

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
        $this->telegram->assertNothingRendered();
        // Other forum topics still reach the existing relay path. General is
        // ignored, as before; the saved pair never claims the whole room.
        foreach ([[self::SAVED_GROUP, 95], [self::GROUP, self::SAVED_TOPIC]] as [$chat, $topic]) {
            Log::shouldHaveReceived('warning')->with('intake.relay.thread_not_found', [
                'telegram_chat_id' => $chat, 'topic_id' => $topic, 'reason' => 'topic_mapping_conflict',
            ])->once();
        }
    }

    /** @return array<string, array{?int}> */
    public static function legacyThreads(): array
    {
        return ['General' => [null], 'forum topic' => [42]];
    }

    #[DataProvider('legacyThreads')]
    public function test_a_saved_destination_preserves_the_explicit_legacy_room(?int $threadId): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', self::GROUP);
        $this->userWith(permission: true);

        $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, threadId: $threadId));

        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
        $this->telegram->assertRendered(fn (...$args): bool => (string) $args[0] === self::GROUP
            && $args[1] === 'تم تحديث الحساب 1300 بنجاح.' && $args[2] === $threadId);
    }

    /** @return array<string, array{?int}> */
    public static function missingDataEntryTopics(): array
    {
        return ['unset' => [null], 'zero' => [0]];
    }

    #[DataProvider('missingDataEntryTopics')]
    public function test_an_activation_group_without_a_positive_data_entry_topic_does_not_open_a_new_door(?int $topic): void
    {
        $this->savedDestination($topic);
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);

        $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC));

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
        $this->telegram->assertNothingRendered();
    }

    /** @return array<string, array{mixed}> */
    public static function invalidIncomingTopics(): array
    {
        return [
            'fractional number' => [94.5],
            'fractional string' => ['94.5'],
            'scientific notation' => ['9.4e1'],
            'nonnumeric' => ['not-a-topic'],
            'zero' => [0],
        ];
    }

    #[DataProvider('invalidIncomingTopics')]
    public function test_an_invalid_incoming_topic_is_not_coerced_into_the_saved_topic(mixed $topic): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);
        $update = $this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC);
        $update['message']['message_thread_id'] = $topic;

        $this->postGroupUpdate($update);

        $this->assertNull($this->account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
        $this->telegram->assertNothingRendered();
    }

    public function test_ordinary_text_in_the_saved_topic_is_not_a_wizard_or_a_customer_reply(): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);
        Log::spy();
        $accountBefore = $this->account->fresh()->getAttributes();
        $taskBefore = ActivationDataEntryTask::query()->sole()->getAttributes();

        foreach (['مرحبا', '/start', '/جديد'] as $index => $text) {
            $this->postGroupUpdate($this->groupUpdate($text, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC), 9100 + $index);
        }

        $this->assertSame($accountBefore, $this->account->fresh()->getAttributes());
        $this->assertSame($taskBefore, ActivationDataEntryTask::query()->sole()->getAttributes());
        $this->assertDatabaseCount('intake_conversations', 0);
        $this->assertDatabaseCount('intake_relay_threads', 0);
        $this->telegram->assertNothingRendered();
        Log::shouldNotHaveReceived('warning', ['intake.relay.thread_not_found', Mockery::any()]);
    }

    public function test_a_redelivered_update_in_the_saved_topic_is_processed_once(): void
    {
        $this->savedDestination();
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->userWith(permission: true);
        $update = $this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC);

        $this->postGroupUpdate($update);
        $this->postGroupUpdate($update);

        $this->assertSame('KIT4059010954MQ', $this->account->fresh()->kit_number);
        $this->assertCount(1, $this->telegram->renderHistoryFor(self::SAVED_GROUP));
        $this->assertDatabaseCount('intake_bot_settings', 1);
    }

    public function test_an_unknown_forum_topic_does_not_create_bot_settings(): void
    {
        config()->set('starlink_intake.activation_data_entry.group_chat_id', '');
        $this->assertDatabaseCount('intake_bot_settings', 0);

        $this->postGroupUpdate($this->groupUpdate(self::BLOCK, from: self::CHAT, chat: self::SAVED_GROUP, threadId: self::SAVED_TOPIC));

        $this->assertDatabaseCount('intake_bot_settings', 0);
        $this->assertNull($this->account->fresh()->kit_number);
        $this->telegram->assertNothingRendered();
    }

    // -- helpers ---------------------------------------------------------------

    private function savedDestination(?int $topic = self::SAVED_TOPIC): void
    {
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => self::SAVED_GROUP,
            'activation_group_topic_id' => null,
            'data_entry_group_topic_id' => $topic,
        ])->save();
    }

    /** @param array<string, mixed> $update */
    private function postGroupUpdate(array $update, int $updateId = 9100): void
    {
        config()->set('starlink_intake.webhook_secret', 'test-intake-secret');
        $update['update_id'] = $updateId;
        $this->postJson('/api/starlink-intake/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-intake-secret'])
            ->assertOk();
    }

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    /** @return array<string,mixed> */
    private function groupUpdate(
        string $text,
        string $from,
        ?string $chat = null,
        ?int $threadId = null,
    ): array {
        $message = [
            'message_id' => 5,
            'chat' => ['id' => $chat ?? self::GROUP, 'type' => 'supergroup', 'is_forum' => true],
            'from' => ['id' => $from, 'username' => 'ubad0'],
            'text' => $text,
        ];
        if ($threadId !== null) {
            $message['message_thread_id'] = $threadId;
        }

        return ['message' => $message];
    }

    private function handle(string $text): bool
    {
        return app(ActivationDataEntryTelegramHandler::class)->handlePrivateMessage(self::CHAT, $text);
    }

    private function userWith(bool $permission): User
    {
        $user = User::factory()->create(['email' => 'entry@example.test']);
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => self::CHAT])->save();
        $user = $user->fresh();

        if ($permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user,
                PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
                new GrantExplicitPermissionCommand,
            );
        }

        return $user->fresh();
    }

    private function lastMessage(): string
    {
        $sent = [];
        $this->telegram->assertRendered(function (...$args) use (&$sent): bool {
            $sent[] = (string) ($args[1] ?? '');

            return true;
        });

        return $sent === [] ? '' : (string) end($sent);
    }
}
