<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeLookupPrompt;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * Starting any request over an unfinished request draft starts it again at its
 * first question (owner, 2026-10-15).
 *
 * Starting a command overwrote the conversation row in place and kept the
 * message its wizard was drawn on, so the new first question was edited into
 * that message — often far up the chat — and nothing answered the sender's
 * command. The draft looked stuck. PR #67 fixed that for «تفعيل جديد» over
 * «تفعيل جديد» only; the owner's rule is every request over every request
 * draft, the same type or another.
 *
 * Reading is the other half of the rule (owner, 2026-10-16): help, the device
 * list and the lookups never replace, cancel or redraw a draft, and the
 * sender goes on from the step they were on.
 *
 * The request types come from the registry and their entry points from
 * `PublicRequestTypes`, so a type added later is covered here without being
 * named. The wizard is walked by the step it is on, not by a script, so these
 * hold whichever questions each type asks.
 *
 * Runs on the production path: the activation workflow and the entity-bound
 * router on, a Sender bound to a branch with one device in it.
 */
final class RequestDraftRestartTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700500';

    private const OTHER_CHAT = '700501';

    private const SERIAL = 'M1HT12345678';

    private const ACCOUNT = '1300';

    /** A stopped device, for the reactivation: one for an active device files nothing. */
    private const STOPPED_ACCOUNT = '1301';

    /** The main-menu message a menu button is tapped on — never a wizard screen. */
    private const MENU_MESSAGE = 4242;

    private Classification $classification;

    private Entity $north;

    private DistributionPlace $place;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');
        // Several whole walks in one test outrun the per-chat limit.
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = new Entity;
        $this->north->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->north->id, 'name' => 'مدرسة الزهور'])->save();
        // A second place, so the router asks rather than choosing the only one.
        (new DistributionPlace)->forceFill(['entity_id' => $this->north->id, 'name' => 'مخزن الشمال'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->place = $this->place->fresh();

        $account = StarlinkAccount::createWithNumber(['account_number' => self::ACCOUNT, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'distribution_place_id' => $this->place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
            // A package «تغيير الباقة» can name.
            'financial_value_amount' => '65.00',
        ])->save();

        $stopped = StarlinkAccount::createWithNumber(['account_number' => self::STOPPED_ACCOUNT, 'type' => 'legacy']);
        $stopped->forceFill($account->only(['device_type', 'classification_id', 'entity_id', 'distribution_place_id', 'allocation_status', 'activated_at']) + [
            'service_status' => 'إيقاف مؤقت',
            'inventory_service_status' => 'إيقاف مؤقت',
        ])->save();

        $this->linkSender(self::CHAT, 'restart-sender@example.test');
        $this->linkSender(self::OTHER_CHAT, 'other-sender@example.test');

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the registry is the list -------------------------------------------

    public function test_every_registered_request_type_has_its_entry_points_here(): void
    {
        $registry = app(CommandRegistry::class)->keys();
        $public = PublicRequestTypes::keys();
        sort($registry);
        sort($public);

        // A request type the registry knows but this suite cannot start would
        // be a type the restart rule is never proven for.
        $this->assertSame($registry, $public);
        // 7 -> 8: «إضافة حساب تقني» (2026-10-22), covered here through the
        // registry with no exception of its own.
        $this->assertCount(8, $registry);
        foreach (self::types() as [$type]) {
            foreach (['slash', 'arabic_slash', 'keyword'] as $way) {
                $this->assertSame($type, app(CommandRegistry::class)->resolve(self::typed($type, $way)), "{$type} {$way}");
            }
        }
    }

    // ---- every pair: the same type and every other ---------------------------

    #[DataProvider('pairs')]
    public function test_any_request_started_over_any_request_draft_starts_again_with_nothing_carried(string $from, string $to): void
    {
        $this->draft($from);
        $old = $this->conversation();
        $oldMessage = (int) $old->telegram_wizard_message_id;
        $mark = $this->mark();

        $this->say(self::typed($to, 'slash'));

        $this->assertRestartedInto($to, $old, $oldMessage, $mark);
    }

    // ---- every entry point ---------------------------------------------------

    #[DataProvider('starters')]
    public function test_the_slash_command_the_arabic_word_and_the_menu_button_restart_alike(string $to, string $way): void
    {
        // A draft of another type, so no entry point passes by being the old one.
        $from = $to === 'fault' ? 'device_stop' : 'fault';
        $this->draft($from);
        $old = $this->conversation();
        $oldMessage = (int) $old->telegram_wizard_message_id;
        $mark = $this->mark();

        $this->start($to, $way);

        $this->assertRestartedInto($to, $old, $oldMessage, $mark);
    }

    // ---- the old screen's buttons --------------------------------------------

    #[DataProvider('types')]
    public function test_a_button_from_the_discarded_screen_files_nothing_and_moves_nothing(string $from): void
    {
        $this->walkToTheReview($from);
        $oldMessage = (int) $this->conversation()->telegram_wizard_message_id;
        $oldButtons = $this->buttonsDrawnOn($oldMessage);
        $this->assertNotEmpty($oldButtons, 'the review screen drew no buttons to tap');

        $to = $from === 'fault' ? 'plan_change' : 'fault';
        $this->start($to, 'menu');
        $fresh = $this->conversation();

        // Each button exactly as it was drawn, revision and all, tapped on the
        // message it was drawn on.
        foreach ($oldButtons as $data) {
            $this->tapOn($oldMessage, $data);
        }

        $this->assertSame(0, IntakeSubmission::count());
        $now = $this->conversation();
        $this->assertSame($fresh->id, $now->id, 'an old button ended the new draft');
        $this->assertSame($to, $now->command);
        $this->assertSame('ask_identifier', $now->step);
        $this->assertSame([], $now->collected);
    }

    // ---- what is never touched -----------------------------------------------

    public function test_discarding_files_nothing_and_a_request_already_filed_is_untouched(): void
    {
        $this->walkToTheReview('fault');
        $this->tap('rv:send');
        $filed = IntakeSubmission::query()->sole();
        $before = $filed->only(['reference', 'command', 'status', 'identifier_value', 'payload', 'priority', 'created_by_user_id']);
        $this->assertNull($this->stored(), 'the filed draft is still open');

        // After a filed request a new one simply starts: there is no draft.
        $mark = $this->mark();
        $this->start('device_stop', 'menu');
        $this->assertNoNoticeSince($mark);

        $this->say(self::ACCOUNT);
        $this->start('new_activation', 'keyword');
        $this->say(self::SERIAL);
        $this->start('fault', 'arabic_slash');

        $this->assertSame(1, IntakeSubmission::count());
        $this->assertSame($before, $filed->fresh()->only(array_keys($before)));
    }

    #[DataProvider('types')]
    public function test_a_draft_being_sent_is_left_to_finish_whatever_is_started_over_it(string $from): void
    {
        $this->walkToTheReview($from);
        $conversation = $this->conversation();
        $conversation->forceFill(['step' => 'submitting'])->save();
        $collected = $conversation->fresh()->collected;
        $mark = $this->mark();

        foreach ([$from, $from === 'fault' ? 'new_activation' : 'fault'] as $to) {
            $this->start($to, 'slash');

            $now = $this->conversation();
            $this->assertSame($conversation->id, $now->id, "{$to} replaced a draft being sent");
            $this->assertSame('submitting', $now->step);
            $this->assertEquals($collected, $now->collected);
        }

        $notice = app(IntakeMessageCatalog::class)->submissionInProgress();
        $this->assertCount(2, array_filter($this->textsSince($mark), fn (string $text) => $text === $notice));
        $this->assertNoNoticeSince($mark);
    }

    public function test_cancel_is_unchanged(): void
    {
        foreach (['/cancel', '/إلغاء'] as $cancel) {
            $this->draft('fault');
            $oldMessage = (int) $this->conversation()->telegram_wizard_message_id;
            $mark = $this->mark();

            $this->say($cancel);

            $this->assertNull($this->stored(), $cancel);
            $closed = $this->editsOn($oldMessage, $mark);
            $this->assertCount(1, $closed, $cancel);
            $this->assertSame(app(IntakeMessageCatalog::class)->cancelled(), $closed[0]->text);
            $this->assertNull($closed[0]->keyboard);
            $this->assertNoNoticeSince($mark);
        }
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_another_senders_draft_is_unaffected(): void
    {
        $this->draft('fault', self::OTHER_CHAT);
        $theirs = $this->conversation(self::OTHER_CHAT);
        $this->draft('device_stop');
        $mark = count($this->telegram->renderHistoryFor(self::OTHER_CHAT));

        $this->start('new_activation', 'slash');
        $this->start('fault', 'menu');

        $after = $this->conversation(self::OTHER_CHAT);
        $this->assertSame($theirs->id, $after->id);
        $this->assertSame($theirs->step, $after->step);
        $this->assertEquals($theirs->collected, $after->collected);
        $this->assertSame((int) $theirs->state_version, (int) $after->state_version);
        $this->assertCount($mark, $this->telegram->renderHistoryFor(self::OTHER_CHAT), 'their chat was written to');
    }

    // ---- what is not a request ------------------------------------------------

    /**
     * Reading never costs the sender their draft.
     *
     * Help (which is also the menu), the device list and its pages, and a
     * typed status inquiry — with its reference or without — are single
     * answers: no conversation starts and none ends, so the sender comes back
     * to the question they were on. They are not request types, and nothing
     * here makes them one.
     *
     * Nor do they draw on the draft's screen. They used to be edited into it —
     * the draft's question replaced by help, its buttons made stale — so the
     * row survived and the sender could no longer see it. They are new
     * messages now, and the draft's next question is drawn below them.
     */
    #[DataProvider('readOnly')]
    public function test_a_read_only_command_keeps_the_draft(string $kind, string $value): void
    {
        $this->draft('fault');
        $before = $this->conversation();
        $filed = $this->fileForInquiry();
        $mark = $this->mark();

        $kind === 'tap'
            ? $this->tapOn(self::MENU_MESSAGE, $value)
            : $this->say(str_replace('{ref}', $filed, $value));

        $this->assertDraftUntouched($before, $mark);
        // The control: it answered.
        $this->assertNotSame([], $this->textsSince($mark), "{$value} answered nothing");

        // And the draft goes on from where it was, below the answer.
        $this->say('الجهاز لا يعمل');
        $this->assertSame('ask_priority', $this->conversation()->step);
        $this->assertDrawnBelow((int) $before->telegram_wizard_message_id);
    }

    /**
     * A lookup asked halfway through any request is answered, and the request
     * goes on from exactly where it was (owner, 2026-10-16).
     *
     * «/device», «استعلام عن جهاز» and «الاستعلام عن طلب» asked through the
     * conversation row — the draft's row — so checking a device threw the
     * request away. The question is kept beside the draft now
     * (`IntakeLookupPrompt`) and answered with new messages: the draft's row,
     * screen and buttons are as they were until the draft itself moves on,
     * and then its next question is drawn below, where the sender is looking.
     */
    #[DataProvider('lookupsOverEveryDraft')]
    public function test_a_lookup_over_any_request_draft_answers_and_leaves_the_draft_as_it_was(string $from, string $lookup): void
    {
        $this->draft($from);
        $before = $this->conversation();
        $reference = $this->fileForInquiry();
        $mark = $this->mark();

        $this->ask($lookup);
        $this->say($lookup === 'menu:status' ? $reference : self::ACCOUNT);

        $answer = $this->telegram->lastRendered(self::CHAT);
        $this->assertStringContainsString($lookup === 'menu:status' ? '📋 تفاصيل الطلب' : 'رقم الجهاز: '.self::ACCOUNT, $answer->text);
        $this->assertFalse($answer->isEdit(), 'the answer was drawn on a screen');
        $this->assertDraftUntouched($before, $mark);
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), 'the lookup stayed open after its answer');
        $this->assertSame(1, IntakeSubmission::count(), 'a lookup filed something');

        $this->answerTheQuestion($from);
        $this->assertNotSame($before->step, $this->conversation()->step, "the {$from} draft did not take its next answer");
        $this->assertDrawnBelow((int) $before->telegram_wizard_message_id);
    }

    /**
     * The draft's buttons stay live beside a lookup, and pressing one closes
     * the lookup: the newest question answers the next message. Once the draft
     * has moved below, the old screen's buttons are refused.
     */
    public function test_the_drafts_own_button_moves_it_on_and_closes_the_lookup(): void
    {
        $this->walkTo('fault', 'ask_priority');
        $screen = (int) $this->conversation()->telegram_wizard_message_id;
        $priority = $this->buttonsDrawnOn($screen);
        $this->assertNotEmpty($priority, 'the priority question drew no buttons');

        $this->say('/device');
        $this->tap('rq:priority:normal');

        $this->assertSame('awaiting_optional_note', $this->conversation()->step, "the draft's button was refused beside a lookup");
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), 'the lookup outlived a newer question');
        $this->assertDrawnBelow($screen);

        // The next message is the draft's note, not a device number.
        $this->say(self::ACCOUNT);
        $this->assertSame('review', $this->conversation()->step);

        $now = $this->conversation();
        foreach ($priority as $data) {
            $this->tapOn($screen, $data);
        }
        $this->assertSame('review', $this->conversation()->step, 'a button from the moved screen acted');
        $this->assertSame((int) $now->state_version, (int) $this->conversation()->state_version);
    }

    /**
     * A branch tapped from the draft's list moves it a step on in place
     * (`ConversationService::advance()`), and that too is a newer question
     * than the lookup's.
     */
    public function test_a_branch_tapped_on_the_drafts_list_closes_the_lookup(): void
    {
        $this->start('new_activation', 'menu');
        $this->say(self::SERIAL);
        $step = $this->conversation()->step;
        $this->assertContains($step, [RequestRoutingStateMachine::STEP_ENTITY, RequestRoutingStateMachine::STEP_PLACE]);
        $code = (string) ($step === RequestRoutingStateMachine::STEP_ENTITY ? $this->north : $this->place)->public_code;

        $this->tapOn(self::MENU_MESSAGE, 'menu:device');
        $this->tap(EntityChoice::CALLBACK_PREFIX.$code);

        $this->assertNotSame($step, $this->conversation()->step, 'the branch was refused beside a lookup');
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), 'the lookup outlived a newer question');
    }

    /**
     * An Operator is a participant too, and their messages go to the Operator
     * bot unless they belong to a customer flow. An open lookup is one: its
     * answer must not be handed to the Operator bot.
     */
    public function test_an_operators_lookup_is_answered_as_a_lookup(): void
    {
        $chat = '700502';
        $user = User::factory()->create(['telegram_chat_id' => $chat]);
        IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true])
            ->assignedClassifications()->sync([$this->classification->id]);
        IntakeSubmission::create([
            'reference' => 'OPRQ2345', 'command' => 'fault', 'identifier_type' => 'account_number',
            'identifier_value' => self::ACCOUNT, 'sender_telegram_id' => $chat, 'status' => 'pending',
        ]);

        $this->tapOn(self::MENU_MESSAGE, 'menu:status', $chat);
        $this->say('OPRQ2345', $chat);

        $this->assertStringContainsString('📋 تفاصيل الطلب', (string) $this->telegram->lastRendered($chat)?->text);
    }

    /**
     * The mark that moves a draft below is for one screen. A draft that ended
     * without being drawn again — pruned once expired — leaves its mark, and
     * the next request's screen is edited in place as usual, not moved.
     */
    public function test_a_mark_for_a_screen_that_is_gone_never_moves_a_later_one(): void
    {
        $this->draft('fault');
        $this->say('/help');
        $this->cancelQuietly();

        $this->start('fault', 'menu');
        $screen = (int) $this->conversation()->telegram_wizard_message_id;
        $this->say(self::ACCOUNT);

        $next = $this->telegram->lastRendered(self::CHAT);
        $this->assertTrue($next->isEdit(), 'a screen nothing was sent below was moved');
        $this->assertSame($screen, $next->messageId);
        $this->assertNotContains($screen, $this->strippedScreens());
    }

    /**
     * A miss asks again. Its reply says to check the number and send it again,
     * and with a draft underneath a lookup that closed on a miss would read
     * the resent number as the draft's answer.
     */
    public function test_a_lookup_that_misses_asks_again_and_never_answers_the_draft(): void
    {
        $this->draft('fault');
        $before = $this->conversation();
        $reference = $this->fileForInquiry();
        $mark = $this->mark();
        $messages = app(IntakeMessageCatalog::class);

        $this->say('/device');
        $this->say('4PBA99999999');
        $this->assertSame($messages->deviceNotFoundInScope(), $this->telegram->lastRendered(self::CHAT)->text);
        $this->say(self::ACCOUNT);
        $this->assertStringContainsString('رقم الجهاز: '.self::ACCOUNT, $this->telegram->lastRendered(self::CHAT)->text);

        $this->tapOn(self::MENU_MESSAGE, 'menu:status');
        $this->say('ZZZZ9999');
        $this->assertSame($messages->inquiryNotFoundAskAgain(), $this->telegram->lastRendered(self::CHAT)->text);
        $this->say($reference);
        $this->assertStringContainsString('📋 تفاصيل الطلب', $this->telegram->lastRendered(self::CHAT)->text);

        $this->assertDraftUntouched($before, $mark);
    }

    /**
     * «/الغاء» cancels the newest question. The lookup's prompt and its miss
     * both offer it, so cancelling the draft underneath would make a lookup
     * destroy a draft after all. The second one cancels the draft, as before.
     */
    public function test_cancel_over_a_lookup_cancels_the_lookup_and_keeps_the_draft(): void
    {
        $messages = app(IntakeMessageCatalog::class);
        $this->draft('fault');
        $before = $this->conversation();
        $mark = $this->mark();

        $this->tapOn(self::MENU_MESSAGE, 'menu:device');
        $this->say('/الغاء');

        $this->assertSame($messages->lookupCancelled(true), $this->telegram->lastRendered(self::CHAT)->text);
        $this->assertDraftUntouched($before, $mark);
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT));

        $this->say('/الغاء');
        $this->assertNull($this->stored());
        $this->assertSame($messages->cancelled(), $this->telegram->lastRendered(self::CHAT)->text);

        // With no draft there is nothing to keep, and it says so.
        $this->tapOn(self::MENU_MESSAGE, 'menu:status');
        $this->say('/cancel');
        $this->assertSame($messages->lookupCancelled(false), $this->telegram->lastRendered(self::CHAT)->text);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_lookup_leaves_a_draft_being_sent_alone(): void
    {
        $this->walkToTheReview('fault');
        $this->conversation()->forceFill(['step' => 'submitting'])->save();
        $before = $this->conversation();
        $mark = $this->mark();

        $this->say('/device');
        $this->say(self::ACCOUNT);

        $this->assertStringContainsString('رقم الجهاز: '.self::ACCOUNT, $this->telegram->lastRendered(self::CHAT)->text);
        $this->assertDraftUntouched($before, $mark);
    }

    public function test_a_lookup_is_its_own_chats_and_another_senders_draft_is_unaffected(): void
    {
        $this->draft('fault', self::OTHER_CHAT);
        $theirs = $this->conversation(self::OTHER_CHAT);
        $this->draft('device_stop');

        $this->say('/device');
        $this->tapOn(self::MENU_MESSAGE, 'menu:devices');
        $this->say('/help');
        $this->assertSame($theirs->state_version, $this->conversation(self::OTHER_CHAT)->state_version);

        // Their next message answers their own draft, not this chat's lookup.
        $this->say('الجهاز لا يعمل', self::OTHER_CHAT);
        $this->assertSame($theirs->id, $this->conversation(self::OTHER_CHAT)->id);
        $this->assertSame('ask_priority', $this->conversation(self::OTHER_CHAT)->step);
        $this->assertTrue(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), "another chat's message closed this lookup");
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::OTHER_CHAT));

        $this->say(self::ACCOUNT);
        $this->assertStringContainsString('رقم الجهاز: '.self::ACCOUNT, $this->telegram->lastRendered(self::CHAT)->text);

        // And each chat's draft goes on below its own reading, whatever the
        // other chat's draft did in between.
        $this->tap('rq:priority:normal', self::OTHER_CHAT);
        $this->assertSame('awaiting_optional_note', $this->conversation(self::OTHER_CHAT)->step);
        $screen = (int) $this->conversation()->telegram_wizard_message_id;
        $this->answerTheQuestion('device_stop');
        $this->assertDrawnBelow($screen);
    }

    /**
     * A lookup waits as long as a conversation would, and the draft keeps its
     * own clock — reading neither extends it nor ends it.
     */
    public function test_a_lookup_expires_like_a_conversation_and_never_moves_the_drafts_clock(): void
    {
        $this->draft('fault');
        $before = $this->conversation();
        $mark = $this->mark();

        $this->say('/device');
        $this->assertDraftUntouched($before, $mark);

        $this->travel((int) config('starlink_intake.conversation_ttl_minutes', 15) + 1)->minutes();
        $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), 'the lookup outlived its time');
        $this->assertNull(app(ConversationService::class)->current(self::CHAT), 'the draft outlived its time');

        // Neither is answered any more: the free-text inquiry takes it.
        $this->say('4PBA99999999');
        $this->assertSame(app(IntakeMessageCatalog::class)->inquiryNothingFound(), $this->telegram->lastRendered(self::CHAT)->text);
    }

    /**
     * A lookup's open question is not a draft.
     *
     * A request started over one closes it — no «draft discarded» line,
     * because nothing was being filed — and its first question is a new
     * message, never edited into the lookup's prompt. The lookup's answer is
     * not waited for any more: the next message is the request's.
     */
    public function test_a_request_started_over_a_lookup_question_closes_it_without_the_notice(): void
    {
        foreach (['/device', 'menu:device', 'menu:status'] as $lookup) {
            $this->ask($lookup);
            $prompt = $this->telegram->lastRendered(self::CHAT);
            $mark = $this->mark();

            $this->start('fault', 'menu');

            $this->assertSame('fault', $this->conversation()->command, $lookup);
            $this->assertSame('ask_identifier', $this->conversation()->step);
            $this->assertFalse(app(IntakeLookupPrompt::class)->isOpen(self::CHAT), "{$lookup} still waits under a request");
            $this->assertNoNoticeSince($mark);
            $first = $this->telegram->lastRendered(self::CHAT);
            $this->assertFalse($first->isEdit(), "the first question was edited into the {$lookup} prompt");
            $this->assertNotSame($prompt->messageId, $first->messageId);
            $this->assertSame([], $this->editsOn((int) $prompt->messageId, $mark), "the {$lookup} prompt was rewritten");

            $this->say(self::ACCOUNT);
            $this->assertNotSame('ask_identifier', $this->conversation()->step, "{$lookup} took the request's answer");
            $this->cancelQuietly();
        }
    }

    // ---- an expired draft ------------------------------------------------------

    public function test_an_expired_draft_is_discarded_the_same_way_and_never_drawn_on(): void
    {
        $this->draft('fault');
        $old = $this->conversation();
        $oldMessage = (int) $old->telegram_wizard_message_id;
        $this->travel((int) config('starlink_intake.conversation_ttl_minutes', 15) + 1)->minutes();
        $this->assertNull(IntakeConversation::query()->where('expires_at', '>', now())->first(), 'the draft did not expire');
        $mark = $this->mark();

        $this->start('new_activation', 'menu');

        $this->assertRestartedInto('new_activation', $old, $oldMessage, $mark);
    }

    // ---- New Activation's own questions after a restart -------------------------

    public function test_a_restart_with_book_number_on_counts_six_asks_it_and_files_only_the_new_answer(): void
    {
        $this->enableBookNumber();
        $this->walkTo('new_activation', 'ask_priority', bookNumber: 'OLD-1');
        $mark = $this->mark();

        $this->start('new_activation', 'slash');

        $first = $this->telegram->lastRendered(self::CHAT);
        $this->assertFalse($first->isEdit());
        $this->assertStringContainsString('(1/6)', $first->text);
        $this->walkTo('new_activation', 'ask_book_number', start: false);
        $this->assertSince($mark, '(5/6)', 'رقم الكتاب');
        $this->say('NEW-2');
        $this->assertSince($mark, '(6/6)', 'أولوية');
        $this->walkToTheReview('new_activation', start: false);
        $this->tap('rv:send');

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame(BookNumber::PROVIDED, $submission->book_number_status);
        $this->assertSame('NEW-2', $submission->book_number);
    }

    public function test_a_restart_with_book_number_off_counts_five_and_never_asks_it(): void
    {
        $this->walkTo('new_activation', 'ask_priority');
        $mark = $this->mark();

        $this->start('new_activation', 'menu');

        $this->assertStringContainsString('(1/5)', $this->telegram->lastRendered(self::CHAT)->text);
        $this->walkTo('new_activation', 'ask_priority', start: false);
        $this->assertSince($mark, '(5/5)', 'أولوية');
        $this->walkToTheReview('new_activation', start: false);
        $this->tap('rv:send');

        $this->telegram->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب'));
        $this->assertSame(BookNumber::NOT_ASKED, IntakeSubmission::query()->sole()->book_number_status);
    }

    /** Typed AT the book-number question, a request command is a restart, never a reference. */
    public function test_a_command_typed_at_the_book_number_question_restarts_rather_than_answering(): void
    {
        $this->enableBookNumber();
        foreach (['/new', '/جديد', 'جديد', '/fault', 'عطل'] as $command) {
            $this->walkTo('new_activation', 'ask_book_number');

            $this->say($command);

            $this->assertSame('ask_identifier', $this->conversation()->step, $command);
            $this->assertSame([], $this->conversation()->collected, $command);
            $this->cancelQuietly();
        }
        $this->assertSame(0, IntakeSubmission::count());
    }

    /** The question is decided per conversation, so a restarted draft reads the setting as it is now. */
    public function test_a_restarted_draft_decides_the_book_number_afresh_both_ways(): void
    {
        $this->walkTo('new_activation', 'ask_priority');

        $this->enableBookNumber();
        $this->start('new_activation', 'slash');
        $this->assertStringContainsString('(1/6)', $this->telegram->lastRendered(self::CHAT)->text);
        $this->walkTo('new_activation', 'ask_book_number', start: false);

        $this->classification->forceFill(['new_activation_book_number_enabled' => false])->save();
        $this->start('fault', 'menu');
        $this->start('new_activation', 'keyword');
        $this->assertStringContainsString('(1/5)', $this->telegram->lastRendered(self::CHAT)->text);
        $this->walkTo('new_activation', 'ask_priority', start: false);
    }

    // ---- data -----------------------------------------------------------------

    /** @return array<string,array{string}> */
    public static function types(): array
    {
        $types = [];
        foreach (PublicRequestTypes::keys() as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    /** @return array<string,array{string,string}> */
    public static function pairs(): array
    {
        $pairs = [];
        foreach (PublicRequestTypes::keys() as $from) {
            foreach (PublicRequestTypes::keys() as $to) {
                $pairs["{$from} -> {$to}"] = [$from, $to];
            }
        }

        return $pairs;
    }

    /** @return array<string,array{string,string}> */
    public static function starters(): array
    {
        $starters = [];
        foreach (PublicRequestTypes::keys() as $type) {
            foreach (['slash', 'arabic_slash', 'keyword', 'menu'] as $way) {
                $starters["{$type} by {$way}"] = [$type, $way];
            }
        }

        return $starters;
    }

    /** @return array<string,array{string,string}> */
    public static function lookupsOverEveryDraft(): array
    {
        $cases = [];
        foreach (PublicRequestTypes::keys() as $from) {
            foreach (['/device', 'menu:device', 'menu:status'] as $lookup) {
                $cases["{$lookup} over {$from}"] = [$from, $lookup];
            }
        }

        return $cases;
    }

    /** @return array<string,array{string,string}> */
    public static function readOnly(): array
    {
        return [
            'help typed' => ['say', '/help'],
            'help in Arabic' => ['say', 'مساعدة'],
            'the menu' => ['say', 'القائمة'],
            'device list typed' => ['say', '/devices'],
            'device list in Arabic' => ['say', 'أجهزتي'],
            'device list button' => ['tap', 'menu:devices'],
            'device list page' => ['tap', 'dv:list:0'],
            'status inquiry with its reference' => ['say', '/استعلام {ref}'],
            'status inquiry typed without one' => ['say', '/استعلام'],
        ];
    }

    private static function typed(string $type, string $way): string
    {
        $entry = PublicRequestTypes::all()[$type];

        return match ($way) {
            'slash' => '/'.$entry['command'],
            'arabic_slash' => $entry['slash'],
            'keyword' => $entry['keyword'],
        };
    }

    // ---- assertions -------------------------------------------------------------

    private function assertRestartedInto(string $to, IntakeConversation $old, int $oldMessage, int $mark): void
    {
        $this->assertGreaterThan(0, $oldMessage, 'the draft had no screen to close');

        $now = $this->conversation();
        $this->assertSame($to, $now->command);
        $this->assertSame('ask_identifier', $now->step);
        $this->assertSame([], $now->collected, 'an answer from the old draft was carried');
        $this->assertNotSame($old->id, $now->id, 'the old draft row was reused');

        // The old screen: closed with one line, no buttons.
        $closed = $this->editsOn($oldMessage, $mark);
        $this->assertCount(1, $closed, 'the old screen was not closed exactly once');
        $this->assertSame(app(IntakeMessageCatalog::class)->requestDraftDiscarded(), $closed[0]->text);
        $this->assertNull($closed[0]->keyboard);

        // The new first question: the handler's own, as a new message.
        $first = $this->telegram->lastRendered(self::CHAT);
        $this->assertFalse($first->isEdit(), 'the first question was edited into an old message');
        $this->assertNotSame($oldMessage, $first->messageId);
        $this->assertSame((int) $first->messageId, (int) $now->telegram_wizard_message_id);
        $this->assertSame(app(CommandRegistry::class)->handlerFor($to)->firstPrompt($now), $first->text);

        $this->assertSame(0, IntakeSubmission::count(), 'discarding a draft filed something');
    }

    /** The draft is the row it was, on the screen it was, with buttons still current. */
    private function assertDraftUntouched(IntakeConversation $before, int $mark): void
    {
        $now = $this->conversation();
        $this->assertSame($before->id, $now->id, 'the draft was replaced');
        $this->assertSame($before->command, $now->command);
        $this->assertSame($before->step, $now->step);
        $this->assertEquals($before->collected, $now->collected);
        $this->assertEquals($before->expires_at, $now->expires_at, "the draft's clock moved");
        $this->assertSame((int) $before->state_version, (int) $now->state_version, "the draft's buttons were made stale");
        $this->assertSame((int) $before->telegram_wizard_message_id, (int) $now->telegram_wizard_message_id);
        $this->assertSame([], $this->editsOn((int) $before->telegram_wizard_message_id, $mark), "the draft's screen was drawn over");
        $this->assertNoNoticeSince($mark);
    }

    /** The draft's newest question is a new message, and its old screen lost its buttons. */
    private function assertDrawnBelow(int $oldScreen): void
    {
        $next = $this->telegram->lastRendered(self::CHAT);
        $this->assertFalse($next->isEdit(), 'the draft went on in its screen up the chat');
        $this->assertNotSame($oldScreen, $next->messageId);
        $this->assertSame((int) $next->messageId, (int) $this->conversation()->telegram_wizard_message_id);
        $this->assertContains($oldScreen, $this->strippedScreens(), 'the old screen kept buttons that no longer work');
    }

    private function assertNoNoticeSince(int $mark): void
    {
        $notice = app(IntakeMessageCatalog::class)->requestDraftDiscarded();
        $this->assertNotContains($notice, $this->textsSince($mark), 'a draft was discarded');
    }

    /** A message rendered after $mark carried this counter beside this question. */
    private function assertSince(int $mark, string $counter, string $question): void
    {
        $hits = array_filter($this->textsSince($mark), fn (string $text) => str_contains($text, $counter) && str_contains($text, $question));
        $this->assertNotEmpty($hits, "no {$counter} «{$question}» after the restart");
    }

    // ---- walking ---------------------------------------------------------------

    /** Start a request and answer its first question, so the draft holds something. */
    private function draft(string $type, string $chat = self::CHAT): void
    {
        $this->start($type, 'menu', $chat);
        $this->say(self::deviceFor($type), $chat);

        $draft = $this->conversation($chat);
        $this->assertSame($type, $draft->command);
        $this->assertNotSame('ask_identifier', $draft->step, "the {$type} draft did not take its first answer");
        $this->assertNotSame([], $draft->collected);
        $this->assertNotNull($draft->telegram_wizard_message_id);
    }

    private function walkToTheReview(string $type, bool $start = true): void
    {
        $this->walkTo($type, 'review', start: $start);
    }

    /**
     * Answer whatever the wizard asks until it reaches $stop — by the step's
     * name, so the walk does not depend on which questions a type has.
     */
    private function walkTo(string $type, string $stop, ?string $bookNumber = null, bool $start = true): void
    {
        if ($start) {
            $this->start($type, 'menu');
        }

        for ($i = 0; $i < 12 && $this->conversation()->step !== $stop; $i++) {
            $this->answerTheQuestion($type, $bookNumber);
        }

        $this->assertSame($stop, $this->conversation()->step, "{$type} did not reach {$stop}");
    }

    /** Answer the question the wizard is on now, the way a sender would. */
    private function answerTheQuestion(string $type, ?string $bookNumber = null): void
    {
        match ($this->conversation()->step) {
            'ask_identifier' => $this->say(self::deviceFor($type)),
            RequestRoutingStateMachine::STEP_ENTITY => $this->say((string) $this->north->public_code),
            RequestRoutingStateMachine::STEP_PLACE => $this->say((string) $this->place->public_code),
            'ask_name' => $this->say('Ahmad Ali'),
            'ask_book_number' => $bookNumber === null ? $this->tap('na:book:none') : $this->say($bookNumber),
            'ask_problem' => $this->say('الجهاز لا يعمل'),
            'ask_stop_reason' => $this->say('انتهى العقد'),
            'ask_technical_email' => $this->say('tech@example.test'),
            'ask_technical_number' => $this->say('00123'),
            'ask_priority' => $this->tap('rq:priority:normal'),
            'awaiting_optional_note' => $this->tap('nt:skip'),
            default => $this->fail("the walk met a question it does not know: {$this->conversation()->step}"),
        };
    }

    /** The device a type's first question is answered with. */
    private static function deviceFor(string $type): string
    {
        return match ($type) {
            'new_activation' => self::SERIAL,
            'stopped_device_reactivation' => self::STOPPED_ACCOUNT,
            default => self::ACCOUNT,
        };
    }

    /** A lookup asked the way a sender would: typed, or tapped on the menu. */
    private function ask(string $lookup): void
    {
        str_starts_with($lookup, 'menu:') ? $this->tapOn(self::MENU_MESSAGE, $lookup) : $this->say($lookup);
    }

    private function start(string $type, string $way, string $chat = self::CHAT): void
    {
        $way === 'menu'
            ? $this->tapOn(self::MENU_MESSAGE, PublicRequestTypes::all()[$type]['callback'], $chat)
            : $this->say(self::typed($type, $way), $chat);
    }

    private function fileForInquiry(): string
    {
        $submission = IntakeSubmission::create([
            'reference' => 'RSTQ2345',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => self::ACCOUNT,
            'sender_telegram_id' => self::CHAT,
            'status' => 'pending',
        ]);

        return (string) $submission->reference;
    }

    private function enableBookNumber(): void
    {
        $this->classification->forceFill(['new_activation_book_number_enabled' => true])->save();
    }

    private function cancelQuietly(): void
    {
        IntakeConversation::query()->where('telegram_id', self::CHAT)->delete();
    }

    // ---- reading the fake --------------------------------------------------------

    private function mark(): int
    {
        return count($this->telegram->renderHistoryFor(self::CHAT));
    }

    /** @return list<string> */
    private function textsSince(int $mark): array
    {
        return array_map(
            fn (RenderedTelegramMessage $m) => $m->text,
            array_slice($this->telegram->renderHistoryFor(self::CHAT), $mark),
        );
    }

    /** @return list<RenderedTelegramMessage> */
    private function editsOn(int $messageId, int $mark): array
    {
        return array_values(array_filter(
            array_slice($this->telegram->renderHistoryFor(self::CHAT), $mark),
            fn (RenderedTelegramMessage $m) => $m->isEdit() && $m->messageId === $messageId,
        ));
    }

    /** @return list<int> the messages whose buttons were taken off */
    private function strippedScreens(): array
    {
        $stripped = array_filter(
            $this->telegram->otherCalls(),
            fn (array $call) => $call['method'] === 'editMessageReplyMarkupDetailed' && $call['arguments'][0] === self::CHAT,
        );

        return array_values(array_map(fn (array $call) => (int) $call['arguments'][1], $stripped));
    }

    /** @return list<string> the callback data of the newest keyboard drawn on that message */
    private function buttonsDrawnOn(int $messageId): array
    {
        foreach (array_reverse($this->telegram->renderHistoryFor(self::CHAT)) as $message) {
            if ($message->messageId === $messageId && $message->keyboard !== null) {
                return $message->callbackData();
            }
        }

        return [];
    }

    private function conversation(string $chat = self::CHAT): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', $chat)->firstOrFail();
    }

    private function stored(): ?IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->first();
    }

    private function say(string $text, string $chat = self::CHAT): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(100000, 999999),
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'username' => 'u'],
            'text' => $text,
        ]]);
    }

    /** A tap on whatever the wizard is drawn on now. */
    private function tap(string $data, string $chat = self::CHAT): void
    {
        $this->tapOn($this->customerCallbackMessageId($chat), $this->customerCallback($chat, $data), $chat);
    }

    /** A tap on one particular message, carrying exactly this data. */
    private function tapOn(int $messageId, string $data, string $chat = self::CHAT): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1, 999999),
            'from' => ['id' => $chat],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]]);
    }

    private function linkSender(string $chat, string $email): void
    {
        $user = User::factory()->create(['email' => $email, 'telegram_chat_id' => $chat]);
        $user->forceFill(['role' => User::ROLE_SENDER])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'entity_id' => $this->north->id, 'granted_at' => now()])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => $chat,
            'label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();
    }
}
